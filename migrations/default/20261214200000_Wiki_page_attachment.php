<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Gives `wiki_page_attachments` the soft-delete pair a `$soft_delete` model
 * needs, so a removed file keeps its row for the revision that referenced it.
 */
class Migration_Wiki_page_attachment extends MGR_Migration_builder
{
	public function up()
	{
		$this->start_ddl_transaction();

		$this->dbforge->add_column('wiki_page_attachments', [
			...$this->field(name: 'enabled', type: MgrFieldType::SmallInt, unsigned: true, default: 1),
			...$this->field(name: 'deleted', type: MgrFieldType::SmallInt, unsigned: true, default: 0),
		]);

		$this->end_ddl_transaction();
	}

	public function down()
	{
		$this->start_ddl_transaction();

		$this->dbforge->drop_column('wiki_page_attachments', 'deleted');
		$this->dbforge->drop_column('wiki_page_attachments', 'enabled');

		$this->end_ddl_transaction();
	}
}
