<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Rows of `wiki_page_links`: the inverse index backlinks are read from.
 *
 * One row per link a page's body makes: `to_slug` is the target as written
 * (normalised), `to_page_id` the page it resolved to at save time, NULL when
 * nothing was there — a red link keeps its row so the UI can offer to create
 * the page instead of losing the reference.
 */
class Wiki_page_link extends MY_Model
{
	public function __construct()
	{
		$this->table_name      = 'wiki_page_links';
		$this->use_last_update = false;
		parent::__construct();
	}

	/** Drops every link a page makes, before rewriting them. */
	public function delete_for_page(int $page_id): int
	{
		$deleted = $this->query('DELETE FROM ' . $this->table_name . ' WHERE from_page_id = ?', [$page_id]);

		return is_int($deleted) ? $deleted : 0;
	}

	/**
	 * Link rows of one page with whatever they currently resolve to.
	 *
	 * @return ?array rows of id, to_slug, to_page_id, target_slug, target_title; null when the query failed
	 */
	public function outgoing(int $page_id): ?array
	{
		$rows = $this->query(
			'SELECT l.id, l.to_slug, l.to_page_id, p.slug AS target_slug, p.title AS target_title'
			. ' FROM ' . $this->table_name . ' l'
			. ' LEFT JOIN wiki_pages p ON p.id = l.to_page_id'
			. ' WHERE l.from_page_id = ? ORDER BY l.to_slug',
			[$page_id],
		);

		return is_array($rows) ? $rows : null;
	}

	/**
	 * The pages pointing at one page: the inverse read a backlinks block shows.
	 *
	 * @return ?array rows of from_page_id, slug, title; null when the query failed
	 */
	public function backlinks(int $page_id): ?array
	{
		$rows = $this->query(
			'SELECT l.from_page_id, p.slug, p.title'
			. ' FROM ' . $this->table_name . ' l'
			. ' INNER JOIN wiki_pages p ON p.id = l.from_page_id'
			. ' WHERE l.to_page_id = ? ORDER BY p.slug',
			[$page_id],
		);

		return is_array($rows) ? $rows : null;
	}
}
