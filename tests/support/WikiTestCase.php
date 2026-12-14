<?php

use PHPUnit\Framework\TestCase;

/**
 * Base for tests that call the wiki services inside a booted Manager project.
 *
 * The suite is an integration suite against the project's test database: no
 * mocks, and the schema has to be migrated first.
 */
abstract class WikiTestCase extends TestCase
{
	protected CI_Controller $CI;

	protected Wiki_pages_lib $pages;

	protected Wiki_attachments_lib $attachments;

	/** @var array<int,string> slugs this test created, removed in tearDown */
	protected array $tracked_slugs = [];

	/** @var array<int,string> absolute paths of the files this test stored */
	protected array $stored_files = [];

	/** @var array<int,string> temp files this test faked an upload with */
	protected array $upload_tmp_paths = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->CI = &get_instance();
		$this->CI->load->library('wiki/wiki_pages_lib');
		$this->CI->load->library('wiki/wiki_attachments_lib');
		$this->pages       = $this->CI->wiki_pages_lib;
		$this->attachments = $this->CI->wiki_attachments_lib;

		if (!$this->CI->db->table_exists('wiki_pages')) {
			$this->fail('wiki_pages does not exist: run `bin/cli_run.sh manager/tools migrate` in the project first.');
		}
	}

	protected function tearDown(): void
	{
		foreach ($this->stored_files as $file) {
			if (is_file($file)) {
				unlink($file);
			}
		}

		foreach ($this->tracked_slugs as $slug) {
			$page = $this->pages->find_by_slug($slug);
			if ($page !== null) {
				$this->pages->delete((int) $page['id']);
			}
		}

		foreach ($this->upload_tmp_paths as $tmp_path) {
			if (is_file($tmp_path)) {
				unlink($tmp_path);
			}
		}

		$this->tracked_slugs    = [];
		$this->stored_files     = [];
		$this->upload_tmp_paths = [];
		$_FILES                 = [];

		parent::tearDown();
	}

	/** Registers a slug for the tearDown cleanup; call it after every create or move. */
	protected function track(string $slug): string
	{
		$this->tracked_slugs[] = $slug;

		return $slug;
	}

	/** A segment no other run has used, so repeated runs do not collide. */
	protected function unique_segment(string $prefix): string
	{
		return $prefix . '-' . bin2hex(random_bytes(4));
	}

	/** Creates a page and returns its id, tracking it for cleanup. */
	protected function create_attachment_page(string $prefix, string $body_markdown = "Adjuntos.\n"): int
	{
		$page = $this->pages->create([
			'segment'       => $this->unique_segment($prefix),
			'title'         => ucfirst($prefix),
			'body_markdown' => $body_markdown,
		], author_id: 7);
		$this->track((string) $page['slug']);

		return (int) $page['id'];
	}

	/**
	 * Puts bytes in `$_FILES` the way a client upload would, so the service
	 * reads them through the framework helper.
	 */
	protected function fake_upload(string $bytes, string $client_name, string $field_name = 'userfile'): string
	{
		$tmp_path = (string) tempnam(sys_get_temp_dir(), 'wiki-attachment-');
		file_put_contents($tmp_path, $bytes);
		$this->upload_tmp_paths[] = $tmp_path;

		$_FILES[$field_name] = [
			'name'     => $client_name,
			'type'     => 'application/octet-stream',
			'tmp_name' => $tmp_path,
			'error'    => UPLOAD_ERR_OK,
			'size'     => strlen($bytes),
		];

		return $tmp_path;
	}

	/** Registers a stored file for the tearDown cleanup; returns the row. */
	protected function track_attachment(array $attachment): array
	{
		$this->stored_files[] = mgr_file_path((string) $attachment['storage_path']);

		return $attachment;
	}

	/** Number of files under the configured storage root, for orphan checks. */
	protected function stored_file_count(): int
	{
		$root = mgr_file_path($this->attachments->storage_root());
		if (!is_dir($root)) {
			return 0;
		}

		$count    = 0;
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if ($file->isFile()) {
				$count++;
			}
		}

		return $count;
	}
}
