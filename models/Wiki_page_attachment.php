<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Rows of `wiki_page_attachments`: one stored file per row.
 *
 * Soft-deleted so a revision that links to the file keeps a row to resolve;
 * the model's own reads hide those rows, `get_deleted()` is the way back.
 */
class Wiki_page_attachment extends MY_Model
{
	public function __construct()
	{
		$this->table_name      = 'wiki_page_attachments';
		$this->use_last_update = false;
		$this->soft_delete     = true;
		parent::__construct();
	}

	/** @return ?array a page's live attachments, oldest first; null when the query failed */
	public function list_for_page(int $page_id): ?array
	{
		return $this->get_all(where: ['page_id' => $page_id], order_by: 'id ASC');
	}

	/**
	 * Every row of a page, deleted ones included, for the history view.
	 *
	 * @return ?array rows oldest first; null when the query failed
	 */
	public function list_for_page_with_deleted(int $page_id): ?array
	{
		$rows = $this->query(
			'SELECT * FROM ' . $this->table_name . ' WHERE page_id = ? ORDER BY id ASC',
			[$page_id],
		);

		return is_array($rows) ? $rows : null;
	}

	/** A soft-deleted row, which every model read filters out; null when there is none. */
	public function get_deleted(int $attachment_id): ?array
	{
		$rows = $this->query(
			'SELECT * FROM ' . $this->table_name . ' WHERE id = ? AND deleted = 1',
			[$attachment_id],
		);

		return is_array($rows) && $rows !== [] ? $rows[0] : null;
	}
}
