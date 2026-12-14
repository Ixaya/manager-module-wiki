<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Wikilinks: `[[slug]]` and `[[slug|label]]` inside a page body.
 *
 * Two things this class keeps straight, because they are what a wiki breaks
 * first:
 *
 * 1. **Resolution happens at save.** Wiki_pages_lib calls sync() inside the same
 *    transaction as the body, so `wiki_page_links` always describes the body
 *    that was just written. A target with no page keeps its row with a NULL
 *    `to_page_id`: the reference is marked, never dropped.
 * 2. **The link's identity is the page it resolved to, not the text.** A
 *    backlink is read from `to_page_id`, so renaming or moving the target page
 *    carries every backlink with it and there is no path text left to go stale.
 *    Rewriting `to_slug` on a move was the other obvious design; it loses, and
 *    the reason is measurable: the body still says `[[old]]`, so the next
 *    render would call the link red while the index calls it resolved.
 *
 * A target is a **slug path**, not a title: `/guia/instalacion`. Slugs are
 * unique and titles are not, so resolving by title would need a tie-break
 * nobody can predict. The text is lowercased and its whitespace runs become
 * hyphens, and that is all the normalisation there is — an accented target
 * (`[[instalación]]`) will not match the slug `/instalacion`, which is why the
 * caller slugifies a title before writing the link.
 */
class Wiki_links_lib
{
	/** `[[target]]` or `[[target|label]]`; one line, no nesting. */
	public const PATTERN = '/\[\[([^\[\]|\n]+)(?:\|([^\[\]\n]*))?\]\]/';

	/** Longest accepted target, matching the column it is stored in. */
	protected const MAX_TARGET_LENGTH = 255;

	/**
	 * Route base the UI mounts pages at. The anchor also carries
	 * `data-wiki-slug`, so a different route can be rewritten client-side
	 * without changing this.
	 */
	public const LINK_BASE = '/wiki';

	/** @var CI_Controller */
	protected $CI;

	protected Wiki_page $page_model;
	protected Wiki_page_link $link_model;

	public function __construct()
	{
		$this->CI = &get_instance();

		$this->CI->load->model('wiki/wiki_page');
		$this->CI->load->model('wiki/wiki_page_link');

		$this->page_model = $this->CI->wiki_page;
		$this->link_model = $this->CI->wiki_page_link;
	}

	/**
	 * The links a body makes, deduplicated, in the order they appear.
	 *
	 * @return array<int,array{target:string,label:?string}>
	 */
	public function extract(string $markdown): array
	{
		$matches = [];
		if (preg_match_all(self::PATTERN, $markdown, $matches, PREG_SET_ORDER) === false) {
			throw new RuntimeException('Wiki_links_lib: the body could not be scanned for wikilinks.');
		}

		$links = [];
		foreach ($matches as $match) {
			$target = self::normalise((string) $match[1]);
			if ($target === '' || array_key_exists($target, $links)) {
				continue;
			}

			$label          = trim((string) ($match[2] ?? ''));
			$links[$target] = [
				'target' => $target,
				'label'  => $label === '' ? null : $label,
			];
		}

		return array_values($links);
	}

	/** `/guia/instalacion` for `  Guia/Instalacion `; '' when the target is not usable. */
	public static function normalise(string $target): string
	{
		$target = (string) preg_replace('/\s+/u', '-', trim($target));
		$target = trim(mb_strtolower($target, 'UTF-8'), '/');

		if ($target === '' || mb_strlen($target, 'UTF-8') > self::MAX_TARGET_LENGTH) {
			return '';
		}

		return '/' . $target;
	}

	/**
	 * Resolves slug paths to pages in one query.
	 *
	 * @param array<int,string> $targets normalised slugs
	 * @return array<string,?array> slug => page row, null when no page is at that slug
	 */
	public function resolve_targets(array $targets): array
	{
		$rows = $this->page_model->find_by_slugs($targets);
		if ($rows === null) {
			throw new RuntimeException('Wiki_links_lib: the link targets could not be resolved.');
		}

		$by_slug = [];
		foreach ($rows as $row) {
			$by_slug[(string) $row['slug']] = $row;
		}

		$resolved = [];
		foreach ($targets as $target) {
			$resolved[$target] = $by_slug[$target] ?? null;
		}

		return $resolved;
	}

	/**
	 * Rewrites a page's rows of `wiki_page_links` from its current body.
	 *
	 * Runs inside the caller's transaction; the returned count is the number of
	 * links the body makes, red ones included.
	 */
	public function sync(int $page_id, string $markdown): int
	{
		$links    = $this->extract($markdown);
		$resolved = $this->resolve_targets(array_map(static fn (array $link): string => $link['target'], $links));
		$now      = mgr_get_now_date_time_sql_format();

		$this->link_model->delete_for_page($page_id);

		foreach ($links as $link) {
			$page = $resolved[$link['target']] ?? null;

			$inserted = $this->link_model->insert([
				'from_page_id' => $page_id,
				'to_slug'      => $link['target'],
				'to_page_id'   => $page === null ? null : (int) $page['id'],
				'create_date'  => $now,
			]);

			if ($inserted === false) {
				throw new RuntimeException('Wiki_links_lib: a link row could not be written.');
			}
		}

		return count($links);
	}

	/**
	 * Where each of a page's links stands, keyed by the target as written.
	 *
	 * A row that resolved keeps that page for good — the slug it reports is the
	 * page's current one, so a rename is visible without touching the row. A row
	 * that did not resolve is checked against the tree now, so a page created
	 * afterwards is not reported as missing forever.
	 *
	 * @return array<string,array{exists:bool,slug:string,title:string}>
	 */
	public function resolutions(int $page_id): array
	{
		$rows = $this->link_model->outgoing($page_id);
		if ($rows === null) {
			throw new RuntimeException('Wiki_links_lib: the links of the page could not be read.');
		}

		$unresolved = [];
		foreach ($rows as $row) {
			if ($row['to_page_id'] === null) {
				$unresolved[] = (string) $row['to_slug'];
			}
		}

		$live = $unresolved === [] ? [] : $this->resolve_targets($unresolved);

		$resolutions = [];
		foreach ($rows as $row) {
			$target = (string) $row['to_slug'];

			if ($row['to_page_id'] !== null) {
				$resolutions[$target] = [
					'exists' => true,
					'slug'   => (string) ($row['target_slug'] ?? $target),
					'title'  => (string) ($row['target_title'] ?? $target),
				];

				continue;
			}

			$page = $live[$target] ?? null;
			$resolutions[$target] = [
				'exists' => $page !== null,
				'slug'   => $page === null ? $target : (string) $page['slug'],
				'title'  => $page === null ? $target : (string) $page['title'],
			];
		}

		return $resolutions;
	}

	/**
	 * The pages that link to this one, read from the reference itself.
	 *
	 * Nothing has to be recalculated when a page is renamed or moved: the row
	 * points at the page id, so the backlinks of the page's new route are the
	 * ones it had on the old one, in the same instant the slug changes.
	 *
	 * @return array<int,array{from_page_id:int,slug:string,title:string}>
	 */
	public function backlinks(int $page_id): array
	{
		$rows = $this->link_model->backlinks($page_id);
		if ($rows === null) {
			throw new RuntimeException('Wiki_links_lib: the backlinks could not be read.');
		}

		return $rows;
	}

	/**
	 * The links a page makes, each with where it stands today.
	 *
	 * @return array<int,array{slug:string,label:string,exists:bool,href:?string}>
	 */
	public function outgoing(int $page_id): array
	{
		$links = [];
		foreach ($this->resolutions($page_id) as $resolution) {
			$links[] = [
				'slug'   => $resolution['slug'],
				'label'  => $resolution['title'],
				'exists' => $resolution['exists'],
				'href'   => $resolution['exists'] ? self::LINK_BASE . $resolution['slug'] : null,
			];
		}

		return $links;
	}

	/**
	 * A resolver for rendering a saved page: the stored resolution first, the
	 * tree only for a target the page has not been saved with yet.
	 *
	 * This is what keeps a rendered page and links() telling the same story, and
	 * it is why a rename does not turn the references of other pages red.
	 *
	 * @return callable(string):?array
	 */
	public function resolver_for_page(int $page_id): callable
	{
		$resolutions = $this->resolutions($page_id);

		return function (string $target) use ($resolutions): ?array {
			$normalised = self::normalise($target);

			if (array_key_exists($normalised, $resolutions)) {
				$resolution = $resolutions[$normalised];

				return $resolution['exists'] ? ['slug' => $resolution['slug'], 'title' => $resolution['title']] : null;
			}

			$page = $this->resolve_targets([$normalised])[$normalised] ?? null;

			return $page === null ? null : ['slug' => (string) $page['slug'], 'title' => (string) $page['title']];
		};
	}

	/**
	 * A resolver for a body that is not stored yet (the editor's preview): the
	 * tree answers every target.
	 *
	 * @return callable(string):?array
	 */
	public function resolver(string $markdown): callable
	{
		$links    = $this->extract($markdown);
		$resolved = $this->resolve_targets(array_map(static fn (array $link): string => $link['target'], $links));

		return static fn (string $target): ?array => $resolved[self::normalise($target)] ?? null;
	}
}
