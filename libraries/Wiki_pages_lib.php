<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Page service of the wiki module: tree CRUD, append-only revisions, rollback
 * and diff.
 *
 * A save always writes a revision; no method here updates a revision's body,
 * and a rollback is a new revision carrying an old body. Bodies are rendered
 * only through Wiki_markdown_lib, which escapes raw HTML, so preview and page
 * cannot disagree.
 */
class Wiki_pages_lib
{
	public const VISIBILITIES = ['public', 'internal'];

	protected const SEGMENT_PATTERN    = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
	protected const MAX_SEGMENT_LENGTH = 100;

	/** @var CI_Controller */
	protected $CI;

	protected Wiki_page $page_model;
	protected Wiki_page_revision $revision_model;
	protected Wiki_markdown_lib $markdown;
	protected Wiki_diff_lib $diff;
	protected Wiki_links_lib $links;
	protected Wiki_search_lib $search;

	public function __construct()
	{
		$this->CI = &get_instance();

		$this->CI->load->model('wiki/wiki_page');
		$this->CI->load->model('wiki/wiki_page_revision');
		$this->CI->load->library('wiki/wiki_markdown_lib');
		$this->CI->load->library('wiki/wiki_diff_lib');
		$this->CI->load->library('wiki/wiki_links_lib');
		$this->CI->load->library('wiki/wiki_search_lib');

		$this->page_model     = $this->CI->wiki_page;
		$this->revision_model = $this->CI->wiki_page_revision;
		$this->markdown       = $this->CI->wiki_markdown_lib;
		$this->diff           = $this->CI->wiki_diff_lib;
		$this->links          = $this->CI->wiki_links_lib;
		$this->search         = $this->CI->wiki_search_lib;
	}

	/**
	 * Creates a page and its first revision.
	 *
	 * @param array{parent_slug?:string|null,segment?:string,title?:string,body_markdown?:string,visibility?:string|null,position?:int|null,reason?:string|null} $data
	 * @return array the stored page row
	 * @throws InvalidArgumentException when the input or the target slug is not usable
	 */
	public function create(array $data, int $author_id): array
	{
		$segment    = $this->require_segment($data['segment'] ?? null);
		$title      = $this->require_title($data['title'] ?? null);
		$body       = $this->require_body($data['body_markdown'] ?? null);
		$visibility = $this->resolve_visibility($data['visibility'] ?? null);
		$reason     = $this->resolve_reason($data['reason'] ?? null, 'Created');

		[$parent_id, $parent_slug] = $this->resolve_parent($data['parent_slug'] ?? null);

		$slug = $this->compose_slug($parent_slug, $segment);
		if ($this->page_model->get_by_slug($slug) !== null) {
			throw new InvalidArgumentException("Wiki_pages_lib: slug '{$slug}' is already taken.");
		}

		$position = $this->resolve_position($data['position'] ?? null, $parent_id);

		$page_id = $this->transactional(function () use ($parent_id, $position, $slug, $title, $body, $visibility, $author_id, $reason): int {
			$inserted = $this->page_model->insert([
				'parent_id'     => $parent_id,
				'position'      => $position,
				'slug'          => $slug,
				'title'         => $title,
				'body_markdown' => $body,
				'visibility'    => $visibility,
				'create_date'   => mgr_get_now_date_time_sql_format(),
			]);

			if ($inserted === false) {
				throw new RuntimeException('Wiki_pages_lib: the page could not be inserted.');
			}

			$this->write_revision((int) $inserted, $body, $author_id, $reason);
			$this->index_page((int) $inserted);

			return (int) $inserted;
		});

		return $this->require_page($page_id);
	}

	/**
	 * Saves a page. Every call writes a revision, also when only the title or
	 * the visibility changed, so the history has one entry per save.
	 *
	 * @param array{title?:string,body_markdown?:string,visibility?:string,position?:int,reason?:string|null} $data
	 * @return array{page:array,revision:array} the saved page and the revision it wrote
	 * @throws InvalidArgumentException when the page does not exist or the input is not usable
	 */
	public function update(int $page_id, array $data, int $author_id): array
	{
		$page = $this->require_page($page_id);

		$changes = [];
		if (array_key_exists('title', $data)) {
			$changes['title'] = $this->require_title($data['title']);
		}

		if (array_key_exists('visibility', $data)) {
			$changes['visibility'] = $this->resolve_visibility($data['visibility']);
		}

		if (array_key_exists('position', $data)) {
			$changes['position'] = $this->require_position($data['position']);
		}

		$body             = array_key_exists('body_markdown', $data)
			? $this->require_body($data['body_markdown'])
			: (string) $page['body_markdown'];
		$changes['body_markdown'] = $body;

		$reason = $this->resolve_reason($data['reason'] ?? null, 'Edited');

		$revision = $this->transactional(function () use ($page_id, $changes, $body, $author_id, $reason): array {
			$written = $this->write_revision($page_id, $body, $author_id, $reason);

			if (!$this->page_model->update($changes, $page_id)) {
				throw new RuntimeException('Wiki_pages_lib: the page could not be updated.');
			}

			$this->index_page($page_id);

			return $written;
		});

		return ['page' => $this->require_page($page_id), 'revision' => $revision];
	}

	/**
	 * Moves a page, rewriting the slugs of its whole subtree.
	 *
	 * @param string|null $parent_slug destination parent, null for the root
	 * @return array the moved page row
	 * @throws InvalidArgumentException on a cycle, a taken slug or unusable input
	 */
	public function move(int $page_id, ?string $parent_slug, string $segment, ?int $position = null): array
	{
		$page    = $this->require_page($page_id);
		$segment = $this->require_segment($segment);

		[$parent_id, $resolved_parent_slug] = $this->resolve_parent($parent_slug);

		$old_slug = (string) $page['slug'];
		$new_slug = $this->compose_slug($resolved_parent_slug, $segment);

		if ($resolved_parent_slug === $old_slug || str_starts_with((string) $resolved_parent_slug, $old_slug . '/')) {
			throw new InvalidArgumentException('Wiki_pages_lib: a page cannot move under itself or under one of its children.');
		}

		$subtree = $this->page_model->subtree($old_slug);
		if ($subtree === null) {
			throw new RuntimeException('Wiki_pages_lib: the subtree could not be read.');
		}

		$prefix_length = strlen($old_slug);
		$moved_ids     = [];
		$renames       = [];
		foreach ($subtree as $row) {
			$moved_ids[]               = (int) $row['id'];
			$renames[(int) $row['id']] = $new_slug . substr((string) $row['slug'], $prefix_length);
		}

		$this->require_free_slugs($renames, $moved_ids);

		// No link row is touched here on purpose: a row points at the target's
		// id, so the backlinks travel with the page and the references keep
		// resolving without a path to rewrite. See Wiki_links_lib.
		$this->transactional(function () use ($page_id, $parent_id, $position, $renames): void {
			foreach ($renames as $id => $slug) {
				$changes = ['slug' => $slug];
				if ($id === $page_id) {
					$changes['parent_id'] = $parent_id;
					if ($position !== null) {
						$changes['position'] = $this->require_position($position);
					}
				}

				if (!$this->page_model->update($changes, $id)) {
					throw new RuntimeException('Wiki_pages_lib: the page could not be moved.');
				}
			}
		});

		return $this->require_page($page_id);
	}

	/**
	 * Deletes a page, its whole subtree and their revisions.
	 *
	 * @return int pages removed
	 * @throws InvalidArgumentException when the page does not exist
	 */
	public function delete(int $page_id): int
	{
		$page    = $this->require_page($page_id);
		$subtree = $this->page_model->subtree((string) $page['slug']);
		if ($subtree === null) {
			throw new RuntimeException('Wiki_pages_lib: the subtree could not be read.');
		}

		// Deepest first: the parent_id foreign key is RESTRICT, and the
		// revision key is RESTRICT too, so both go explicitly.
		usort(
			$subtree,
			static fn (array $left, array $right): int => substr_count((string) $right['slug'], '/') <=> substr_count((string) $left['slug'], '/'),
		);

		$page_ids = array_map(static fn (array $row): int => (int) $row['id'], $subtree);

		return $this->transactional(function () use ($subtree, $page_ids): int {
			$this->revision_model->delete_for_pages($page_ids);

			foreach ($subtree as $row) {
				if (!$this->page_model->delete((int) $row['id'])) {
					throw new RuntimeException('Wiki_pages_lib: the page could not be deleted.');
				}
			}

			return count($subtree);
		});
	}

	/**
	 * Restores an old revision as a new one; the old rows stay untouched.
	 *
	 * @return array the new revision row
	 * @throws InvalidArgumentException when the page or the revision does not exist
	 */
	public function rollback(int $page_id, int $revision_no, int $author_id, ?string $reason = null): array
	{
		$revision = $this->revision_model->get_by_no($page_id, $revision_no);
		if ($revision === null) {
			throw new InvalidArgumentException("Wiki_pages_lib: revision {$revision_no} of page {$page_id} does not exist.");
		}

		$saved = $this->update(
			$page_id,
			[
				'body_markdown' => (string) $revision['body_markdown'],
				'reason'        => $reason ?? "Rollback to revision {$revision_no}",
			],
			$author_id,
		);

		return $saved['revision'];
	}

	/** The page row, or null. */
	public function find(int $page_id): ?array
	{
		return $this->page_model->get($page_id);
	}

	/** The page row at a full slug, or null. */
	public function find_by_slug(string $slug): ?array
	{
		return $this->page_model->get_by_slug($this->normalise_slug($slug));
	}

	/**
	 * @return array the parent's children in tree order; empty when it has none
	 * @throws RuntimeException when the query failed
	 */
	public function children(?int $parent_id = null): array
	{
		$rows = $this->page_model->children_of($parent_id);
		if ($rows === null) {
			throw new RuntimeException('Wiki_pages_lib: the children could not be read.');
		}

		return $rows;
	}

	/**
	 * @return array the page's revisions, newest first
	 * @throws InvalidArgumentException when the page does not exist
	 */
	public function revisions(int $page_id): array
	{
		$this->require_page($page_id);

		$rows = $this->revision_model->list_for_page($page_id);
		if ($rows === null) {
			throw new RuntimeException('Wiki_pages_lib: the revisions could not be read.');
		}

		return $rows;
	}

	/** The revision row, or null when the page has no such revision. */
	public function revision(int $page_id, int $revision_no): ?array
	{
		return $this->revision_model->get_by_no($page_id, $revision_no);
	}

	/**
	 * Unified diff between two revisions of a page, empty when they are equal.
	 *
	 * @throws InvalidArgumentException when either revision does not exist
	 */
	public function diff(int $page_id, int $from_revision, int $to_revision): string
	{
		$from = $this->revision_model->get_by_no($page_id, $from_revision);
		if ($from === null) {
			throw new InvalidArgumentException("Wiki_pages_lib: revision {$from_revision} of page {$page_id} does not exist.");
		}

		$to = $this->revision_model->get_by_no($page_id, $to_revision);
		if ($to === null) {
			throw new InvalidArgumentException("Wiki_pages_lib: revision {$to_revision} of page {$page_id} does not exist.");
		}

		return $this->diff->unified(
			(string) $from['body_markdown'],
			(string) $to['body_markdown'],
			old_label: "revision {$from_revision}",
			new_label: "revision {$to_revision}",
		);
	}

	/**
	 * The page's current body as HTML.
	 *
	 * Wikilinks are resolved from what the index stored at save, falling back to
	 * the tree only for a target this page has not been saved with yet — so a
	 * link never contradicts links() and never goes red because its target was
	 * renamed. A missing target is a marked anchor that keeps its text.
	 *
	 * @throws InvalidArgumentException when the page does not exist
	 */
	public function render(int $page_id): string
	{
		$page          = $this->require_page($page_id);
		$body_markdown = (string) $page['body_markdown'];

		return $this->markdown->render($body_markdown, $this->links->resolver_for_page($page_id));
	}

	/** A body as HTML, through the same renderer a saved page uses. */
	public function preview(string $body_markdown): string
	{
		return $this->markdown->render($body_markdown, $this->links->resolver($body_markdown));
	}

	/**
	 * The pages that link to this one, from the inverse index.
	 *
	 * @return array<int,array{from_page_id:int,slug:string,title:string}>
	 * @throws InvalidArgumentException when the page does not exist
	 */
	public function backlinks(int $page_id): array
	{
		$this->require_page($page_id);

		return $this->links->backlinks($page_id);
	}

	/**
	 * The links this page makes, each with the status of its last resolution.
	 *
	 * @return array<int,array{slug:string,label:string,exists:bool,href:?string}>
	 * @throws InvalidArgumentException when the page does not exist
	 */
	public function links(int $page_id): array
	{
		$this->require_page($page_id);

		return $this->links->outgoing($page_id);
	}

	/**
	 * Runs $work in one transaction; any failure rolls back and rethrows.
	 *
	 * The module's models use the default connection group, whose handle is the
	 * super-object's, so this transaction covers their writes.
	 *
	 * @template T
	 * @param callable():T $work
	 * @return T
	 */
	protected function transactional(callable $work): mixed
	{
		$this->CI->db->trans_start();

		try {
			$result = $work();
		} catch (Throwable $exception) {
			$this->CI->db->trans_rollback();
			throw $exception;
		}

		$this->CI->db->trans_complete();

		if ($this->CI->db->trans_status() === false) {
			throw new RuntimeException('Wiki_pages_lib: the transaction failed and was rolled back.');
		}

		return $result;
	}

	/**
	 * Writes everything the page's body feeds downstream: the rows of the link
	 * index and the plain-text projection the search index reads.
	 *
	 * Called inside the caller's transaction, after the body is stored, so the
	 * index never describes an older body than the page.
	 */
	protected function index_page(int $page_id): void
	{
		$page = $this->page_model->get($page_id);
		if ($page === null) {
			throw new RuntimeException("Wiki_pages_lib: page {$page_id} could not be read for indexing.");
		}

		$body = (string) $page['body_markdown'];

		$this->links->sync($page_id, $body);
		$this->search->index($page_id, $body);
	}

	/** Writes the next revision of a page, inside the caller's transaction. */
	protected function write_revision(int $page_id, string $body, int $author_id, ?string $reason): array
	{
		if (!$this->page_model->lock_for_update($page_id)) {
			throw new RuntimeException("Wiki_pages_lib: page {$page_id} could not be locked for its revision.");
		}

		$revision_no = $this->revision_model->latest_no($page_id) + 1;

		$inserted = $this->revision_model->insert([
			'page_id'       => $page_id,
			'revision_no'   => $revision_no,
			'body_markdown' => $body,
			'author_id'     => $author_id,
			'reason'        => $reason,
			'create_date'   => mgr_get_now_date_time_sql_format(),
		]);

		if ($inserted === false) {
			throw new RuntimeException('Wiki_pages_lib: the revision could not be written.');
		}

		$revision = $this->revision_model->get_by_no($page_id, $revision_no);
		if ($revision === null) {
			throw new RuntimeException('Wiki_pages_lib: the revision could not be read back.');
		}

		return $revision;
	}

	/**
	 * @param array<int,string> $renames   page id => target slug
	 * @param array<int,int>    $moved_ids pages whose slug is allowed to collide
	 */
	protected function require_free_slugs(array $renames, array $moved_ids): void
	{
		$taken = $this->page_model->find_by_slugs(array_values($renames));
		if ($taken === null) {
			throw new RuntimeException('Wiki_pages_lib: the target slugs could not be checked.');
		}

		foreach ($taken as $row) {
			if (in_array((int) $row['id'], $moved_ids, true)) {
				continue;
			}

			throw new InvalidArgumentException("Wiki_pages_lib: slug '{$row['slug']}' is already taken.");
		}
	}

	/** @throws InvalidArgumentException when there is no such page */
	protected function require_page(int $page_id): array
	{
		$page = $this->page_model->get($page_id);
		if ($page === null) {
			throw new InvalidArgumentException("Wiki_pages_lib: page {$page_id} does not exist.");
		}

		return $page;
	}

	/** @return array{0:?int,1:?string} the parent id and its slug */
	protected function resolve_parent(?string $parent_slug): array
	{
		$parent_slug = $parent_slug === null ? '' : $this->normalise_slug($parent_slug);
		if ($parent_slug === '') {
			return [null, null];
		}

		$parent = $this->page_model->get_by_slug($parent_slug);
		if ($parent === null) {
			throw new InvalidArgumentException("Wiki_pages_lib: parent page '{$parent_slug}' does not exist.");
		}

		return [(int) $parent['id'], $parent_slug];
	}

	protected function require_title(mixed $title): string
	{
		$title = is_string($title) ? trim($title) : '';
		if ($title === '') {
			throw new InvalidArgumentException('Wiki_pages_lib: title is required.');
		}

		if (mb_strlen($title) > 255) {
			throw new InvalidArgumentException('Wiki_pages_lib: title is longer than 255 characters.');
		}

		return $title;
	}

	protected function require_segment(mixed $segment): string
	{
		$segment = is_string($segment) ? trim($segment, " \t\n\r/") : '';
		if ($segment === '') {
			throw new InvalidArgumentException('Wiki_pages_lib: segment is required.');
		}

		if (mb_strlen($segment) > self::MAX_SEGMENT_LENGTH) {
			throw new InvalidArgumentException('Wiki_pages_lib: segment is longer than ' . self::MAX_SEGMENT_LENGTH . ' characters.');
		}

		if (preg_match(self::SEGMENT_PATTERN, $segment) !== 1) {
			throw new InvalidArgumentException("Wiki_pages_lib: segment '{$segment}' must be lowercase letters, digits and single hyphens.");
		}

		return $segment;
	}

	protected function require_body(mixed $body): string
	{
		if (!is_string($body)) {
			throw new InvalidArgumentException('Wiki_pages_lib: body_markdown must be a string.');
		}

		return $body;
	}

	protected function require_position(mixed $position): int
	{
		if (!is_int($position) || $position < 0) {
			throw new InvalidArgumentException('Wiki_pages_lib: position must be a non-negative integer.');
		}

		return $position;
	}

	/** New pages default to internal, so a public wiki is never the accident. */
	protected function resolve_visibility(mixed $visibility): string
	{
		if ($visibility === null || $visibility === '') {
			return 'internal';
		}

		if (!is_string($visibility) || !in_array($visibility, self::VISIBILITIES, true)) {
			throw new InvalidArgumentException('Wiki_pages_lib: visibility must be one of ' . implode(', ', self::VISIBILITIES) . '.');
		}

		return $visibility;
	}

	protected function resolve_position(mixed $position, ?int $parent_id): int
	{
		if ($position === null) {
			return $this->page_model->next_position($parent_id);
		}

		return $this->require_position($position);
	}

	protected function resolve_reason(mixed $reason, string $default): string
	{
		$reason = is_string($reason) ? trim($reason) : '';
		if ($reason === '') {
			return $default;
		}

		if (mb_strlen($reason) > 255) {
			throw new InvalidArgumentException('Wiki_pages_lib: reason is longer than 255 characters.');
		}

		return $reason;
	}

	protected function normalise_slug(string $slug): string
	{
		$slug = '/' . trim(trim($slug), '/');

		return $slug === '/' ? '' : $slug;
	}

	protected function compose_slug(?string $parent_slug, string $segment): string
	{
		return $parent_slug === null ? '/' . $segment : $parent_slug . '/' . $segment;
	}
}
