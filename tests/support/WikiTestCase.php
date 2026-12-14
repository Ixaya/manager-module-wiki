<?php

use PHPUnit\Framework\TestCase;

/**
 * Base for tests that call the page service inside a booted Manager project.
 *
 * The suite is an integration suite against the project's test database: no
 * mocks, and the schema has to be migrated first.
 */
abstract class WikiTestCase extends TestCase
{
	protected CI_Controller $CI;

	protected Wiki_pages_lib $pages;

	/** @var array<int,string> slugs this test created, removed in tearDown */
	protected array $tracked_slugs = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->CI = &get_instance();
		$this->CI->load->library('wiki/wiki_pages_lib');
		$this->pages = $this->CI->wiki_pages_lib;

		if (!$this->CI->db->table_exists('wiki_pages')) {
			$this->fail('wiki_pages does not exist: run `bin/cli_run.sh manager/tools migrate` in the project first.');
		}
	}

	protected function tearDown(): void
	{
		foreach ($this->tracked_slugs as $slug) {
			$page = $this->pages->find_by_slug($slug);
			if ($page !== null) {
				$this->pages->delete((int) $page['id']);
			}
		}

		$this->tracked_slugs = [];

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
}
