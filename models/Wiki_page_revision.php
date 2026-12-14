<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** Rows of `wiki_page_revisions`: append-only history, one row per save. */
class Wiki_page_revision extends MY_Model
{
	public function __construct()
	{
		$this->table_name      = 'wiki_page_revisions';
		$this->use_last_update = false;
		parent::__construct();
	}

	/** Highest revision number of a page, 0 when it has none. */
	public function latest_no(int $page_id): int
	{
		$row = $this->get_min_max(field: 'revision_no', where: ['page_id' => $page_id], field_alias: 'page_revision');
		$max = is_array($row) ? ($row['max_page_revision'] ?? null) : null;

		return $max === null ? 0 : (int) $max;
	}

	/** One revision of one page, or null. */
	public function get_by_no(int $page_id, int $revision_no): ?array
	{
		$row = $this->get_where(['page_id' => $page_id, 'revision_no' => $revision_no]);

		return is_array($row) ? $row : null;
	}

	/** @return ?array the page's revisions, newest first; null when the query failed */
	public function list_for_page(int $page_id): ?array
	{
		return $this->get_all(where: ['page_id' => $page_id], order_by: 'revision_no DESC');
	}

	/** Deletes the history of the given pages, for a page delete. */
	public function delete_for_pages(array $page_ids): int
	{
		$page_ids = array_values(array_map('intval', $page_ids));
		if ($page_ids === []) {
			return 0;
		}

		$placeholders = implode(', ', array_fill(0, count($page_ids), '?'));
		$deleted      = $this->query(
			'DELETE FROM ' . $this->table_name . ' WHERE page_id IN (' . $placeholders . ')',
			$page_ids,
		);

		return is_int($deleted) ? $deleted : 0;
	}
}
