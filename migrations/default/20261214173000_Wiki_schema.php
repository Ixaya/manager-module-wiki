<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Wiki_schema extends MGR_Migration_builder
{
	public function up()
	{
		$this->start_ddl_transaction();

		$this->dbforge->add_field([
			...$this->field_id('id'),
			...$this->field(name: 'parent_id', type: MgrFieldType::Int, unsigned: true, nullable: true),
			...$this->field(name: 'position', type: MgrFieldType::Int, unsigned: true, default: 0),
			...$this->field(name: 'slug', type: MgrFieldType::VarChar, constraint: 255, unique: true),
			...$this->field(name: 'title', type: MgrFieldType::VarChar, constraint: 255),
			...$this->field(name: 'body_markdown', type: MgrFieldType::MediumText),
			...$this->field(name: 'search_text', type: MgrFieldType::MediumText, nullable: true),
			...$this->field(
				name: 'visibility',
				type: MgrFieldType::Enum,
				enum_values: ['public', 'internal'],
				default: 'internal',
			),
			...$this->field(name: 'create_date', type: MgrFieldType::Timestamp, nullable: true),
			...$this->field(name: 'last_update', type: MgrFieldType::Timestamp, nullable: true),
		]);

		$this->dbforge->add_key('id', true);
		$this->dbforge->add_key(['parent_id', 'position']);
		$this->dbforge->create_table('wiki_pages');

		$this->modify_field_timestamp(table: 'wiki_pages', column: 'create_date', on_update: false);
		$this->modify_field_timestamp(table: 'wiki_pages', column: 'last_update');
		$this->add_foreign_key(
			table: 'wiki_pages',
			column: 'parent_id',
			ref_table: 'wiki_pages',
			on_delete: 'RESTRICT',
		);

		$this->dbforge->add_field([
			...$this->field_id('id'),
			...$this->field(name: 'page_id', type: MgrFieldType::Int, unsigned: true),
			...$this->field(name: 'revision_no', type: MgrFieldType::Int, unsigned: true),
			...$this->field(name: 'body_markdown', type: MgrFieldType::MediumText),
			...$this->field(name: 'author_id', type: MgrFieldType::Int, unsigned: true),
			...$this->field(name: 'reason', type: MgrFieldType::VarChar, constraint: 255, nullable: true),
			...$this->field(name: 'create_date', type: MgrFieldType::Timestamp, nullable: true),
		]);

		$this->dbforge->add_key('id', true);
		$this->dbforge->create_table('wiki_page_revisions');

		$this->modify_field_timestamp(table: 'wiki_page_revisions', column: 'create_date', on_update: false);
		$this->add_index(table: 'wiki_page_revisions', columns: ['page_id', 'revision_no'], unique: true);
		$this->add_foreign_key(
			table: 'wiki_page_revisions',
			column: 'page_id',
			ref_table: 'wiki_pages',
			on_delete: 'RESTRICT',
		);

		$this->dbforge->add_field([
			...$this->field_id('id'),
			...$this->field(name: 'from_page_id', type: MgrFieldType::Int, unsigned: true),
			...$this->field(name: 'to_slug', type: MgrFieldType::VarChar, constraint: 255),
			...$this->field(name: 'to_page_id', type: MgrFieldType::Int, unsigned: true, nullable: true),
			...$this->field(name: 'create_date', type: MgrFieldType::Timestamp, nullable: true),
		]);

		$this->dbforge->add_key('id', true);
		$this->dbforge->create_table('wiki_page_links');

		$this->modify_field_timestamp(table: 'wiki_page_links', column: 'create_date', on_update: false);
		$this->add_index(table: 'wiki_page_links', columns: ['from_page_id', 'to_slug'], unique: true);
		$this->add_index(table: 'wiki_page_links', columns: ['to_page_id']);
		$this->add_index(table: 'wiki_page_links', columns: ['to_slug']);
		$this->add_foreign_key(
			table: 'wiki_page_links',
			column: 'from_page_id',
			ref_table: 'wiki_pages',
			on_delete: 'CASCADE',
		);
		// A deleted target keeps the row: to_slug still resolves when the page comes back.
		$this->add_foreign_key(
			table: 'wiki_page_links',
			column: 'to_page_id',
			ref_table: 'wiki_pages',
			on_delete: 'SET NULL',
		);

		$this->dbforge->add_field([
			...$this->field_id('id'),
			...$this->field(name: 'page_id', type: MgrFieldType::Int, unsigned: true),
			...$this->field(name: 'file_name', type: MgrFieldType::VarChar, constraint: 255),
			...$this->field(name: 'mime_type', type: MgrFieldType::VarChar, constraint: 127),
			...$this->field(name: 'size_bytes', type: MgrFieldType::Int, unsigned: true),
			...$this->field(name: 'storage_path', type: MgrFieldType::VarChar, constraint: 350),
			...$this->field(name: 'create_date', type: MgrFieldType::Timestamp, nullable: true),
		]);

		$this->dbforge->add_key('id', true);
		$this->dbforge->create_table('wiki_page_attachments');

		$this->modify_field_timestamp(table: 'wiki_page_attachments', column: 'create_date', on_update: false);
		$this->add_index(table: 'wiki_page_attachments', columns: ['page_id']);
		$this->add_foreign_key(
			table: 'wiki_page_attachments',
			column: 'page_id',
			ref_table: 'wiki_pages',
			on_delete: 'CASCADE',
		);

		$this->end_ddl_transaction();
	}

	public function down()
	{
		$this->start_ddl_transaction();

		$this->dbforge->drop_table('wiki_page_attachments');
		$this->dbforge->drop_table('wiki_page_links');
		$this->modify_field_timestamp(
			table: 'wiki_page_revisions',
			column: 'create_date',
			on_update: false,
			default: false,
		);
		$this->dbforge->drop_table('wiki_page_revisions');
		$this->modify_field_timestamp(table: 'wiki_pages', column: 'last_update', on_update: false, default: false);
		$this->modify_field_timestamp(table: 'wiki_pages', column: 'create_date', on_update: false, default: false);
		$this->dbforge->drop_table('wiki_pages');

		$this->end_ddl_transaction();
	}
}
