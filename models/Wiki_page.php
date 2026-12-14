<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** Rows of `wiki_pages`: the page tree, addressed by its stored full slug. */
class Wiki_page extends MY_Model
{
	public function __construct()
	{
		$this->table_name = 'wiki_pages';
		parent::__construct();
	}

	/** The page at a full slug, or null. */
	public function get_by_slug(string $slug): ?array
	{
		$row = $this->get_where(['slug' => $slug]);

		return is_array($row) ? $row : null;
	}

	/** @return ?array children ordered as they appear in the tree; null when the query failed */
	public function children_of(?int $parent_id): ?array
	{
		return $this->get_all(where: ['parent_id' => $parent_id], order_by: 'position ASC, id ASC');
	}

	/** Next free position among a parent's children. */
	public function next_position(?int $parent_id): int
	{
		$row = $this->get_min_max(field: 'position', where: ['parent_id' => $parent_id], field_alias: 'page_position');
		$max = is_array($row) ? ($row['max_page_position'] ?? null) : null;

		return $max === null ? 0 : (int) $max + 1;
	}

	/**
	 * The page and every descendant, matched by the stored slug prefix.
	 *
	 * @return ?array rows of id, parent_id, position and slug; null when the query failed
	 */
	public function subtree(string $slug): ?array
	{
		$rows = $this->query(
			'SELECT id, parent_id, position, slug FROM ' . $this->table_name . ' WHERE slug = ? OR slug LIKE ? ORDER BY slug',
			[$slug, $slug . '/%'],
		);

		return is_array($rows) ? $rows : null;
	}

	/**
	 * Rows holding any of the given slugs, used to refuse a move that would
	 * collide.
	 *
	 * @param array<int,string> $slugs
	 * @return ?array rows of id and slug; null when the query failed
	 */
	public function find_by_slugs(array $slugs): ?array
	{
		$slugs = array_values(array_filter($slugs, static fn (string $slug): bool => $slug !== ''));
		if ($slugs === []) {
			return [];
		}

		$placeholders = implode(', ', array_fill(0, count($slugs), '?'));
		$rows         = $this->query(
			'SELECT id, slug FROM ' . $this->table_name . ' WHERE slug IN (' . $placeholders . ')',
			$slugs,
		);

		return is_array($rows) ? $rows : null;
	}

	/**
	 * Locks the page until the transaction ends, so two saves of one page
	 * cannot pick the same revision number.
	 */
	public function lock_for_update(int $page_id): bool
	{
		$driver = MgrDriver::fromCI($this->my_db->dbdriver ?? '', subdriver: $this->my_db->subdriver ?? null);
		if (!in_array($driver, [MgrDriver::MySQL, MgrDriver::Postgres], true)) {
			// SQLite and SQL Server have no FOR UPDATE: their serialisation is
			// the caller's transaction alone.
			return $this->get($page_id) !== null;
		}

		$rows = $this->query('SELECT id FROM ' . $this->table_name . ' WHERE id = ? FOR UPDATE', [$page_id]);

		return is_array($rows) && $rows !== [];
	}
}
