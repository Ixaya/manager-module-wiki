<?php

/** The page service end to end: tree CRUD, revisions, rollback, diff, render. */
class WikiPagesLibTest extends WikiTestCase
{
	public function test_create_builds_the_hierarchy_and_the_first_revision(): void
	{
		$root = $this->pages->create([
			'segment'       => $this->unique_segment('guia'),
			'title'         => 'Guía',
			'body_markdown' => "# Guía\n",
		], author_id: 7);
		$this->track((string) $root['slug']);

		$child = $this->pages->create([
			'parent_slug'   => (string) $root['slug'],
			'segment'       => 'instalacion',
			'title'         => 'Instalación',
			'body_markdown' => "Paso uno.\n",
			'visibility'    => 'public',
		], author_id: 7);
		$this->track((string) $child['slug']);

		$this->assertSame($root['slug'] . '/instalacion', $child['slug']);
		$this->assertSame((int) $root['id'], (int) $child['parent_id']);
		$this->assertSame('public', $child['visibility']);
		$this->assertSame('internal', $root['visibility'], 'a page without a visibility is internal, never public');
		$this->assertSame(0, (int) $root['position']);
		$this->assertSame(0, (int) $child['position'], 'the first child takes position 0');

		$second = $this->pages->create([
			'parent_slug'   => (string) $root['slug'],
			'segment'       => 'avanzado',
			'title'         => 'Avanzado',
			'body_markdown' => "Paso dos.\n",
		], author_id: 7);
		$this->track((string) $second['slug']);
		$this->assertSame(1, (int) $second['position'], 'the next sibling goes after the first');

		$revisions = $this->pages->revisions((int) $child['id']);
		$this->assertCount(1, $revisions);
		$this->assertSame(1, (int) $revisions[0]['revision_no']);
		$this->assertSame("Paso uno.\n", $revisions[0]['body_markdown']);
		$this->assertSame(7, (int) $revisions[0]['author_id']);
		$this->assertSame('Created', $revisions[0]['reason']);
	}

	public function test_update_writes_a_revision_per_save_and_never_rewrites_one(): void
	{
		$page = $this->pages->create([
			'segment'       => $this->unique_segment('revision'),
			'title'         => 'Revisiones',
			'body_markdown' => "primera\n",
		], author_id: 7);
		$this->track((string) $page['slug']);
		$page_id = (int) $page['id'];

		$this->pages->update($page_id, ['body_markdown' => "segunda\n"], author_id: 8);
		$saved = $this->pages->update($page_id, ['title' => 'Renombrada'], author_id: 9);

		$this->assertSame(3, (int) $saved['revision']['revision_no'], 'a metadata-only save still writes a revision');
		$this->assertSame('Renombrada', $saved['page']['title']);
		$this->assertSame("segunda\n", $saved['page']['body_markdown']);

		$this->assertSame("primera\n", $this->revision_body($page_id, 1));
		$this->assertSame("segunda\n", $this->revision_body($page_id, 2));
		$this->assertSame('Edited', $this->revision($page_id, 2)['reason']);
	}

	public function test_rollback_restores_the_body_and_adds_a_revision(): void
	{
		$page = $this->pages->create([
			'segment'       => $this->unique_segment('rollback'),
			'title'         => 'Rollback',
			'body_markdown' => "alpha\n",
		], author_id: 7);
		$this->track((string) $page['slug']);
		$page_id = (int) $page['id'];

		$this->pages->update($page_id, ['body_markdown' => "beta\n"], author_id: 7);
		$this->pages->update($page_id, ['body_markdown' => "gamma\n"], author_id: 7);
		$before = $this->pages->revisions($page_id);

		$revision = $this->pages->rollback($page_id, 1, author_id: 9);

		$this->assertSame(4, (int) $revision['revision_no'], 'rollback is a new revision');
		$this->assertSame("alpha\n", $revision['body_markdown']);
		$this->assertSame('Rollback to revision 1', $revision['reason']);
		$this->assertSame(9, (int) $revision['author_id']);
		$this->assertSame("alpha\n", $this->page($page_id)['body_markdown']);

		$after = $this->pages->revisions($page_id);
		$this->assertCount(4, $after, 'the revision count only grows');
		$this->assertGreaterThan(count($before), count($after));
		$this->assertSame("alpha\n", $this->revision_body($page_id, 1));
		$this->assertSame("beta\n", $this->revision_body($page_id, 2), 'an old revision keeps its body');
		$this->assertSame("gamma\n", $this->revision_body($page_id, 3));
	}

	public function test_move_rewrites_the_slugs_of_the_whole_subtree(): void
	{
		$source = $this->pages->create([
			'segment'       => $this->unique_segment('source'),
			'title'         => 'Source',
			'body_markdown' => "source\n",
		], author_id: 7);
		$this->track((string) $source['slug']);

		$guide = $this->pages->create([
			'parent_slug'   => (string) $source['slug'],
			'segment'       => 'guia',
			'title'         => 'Guía',
			'body_markdown' => "guia\n",
		], author_id: 7);
		$this->track((string) $guide['slug']);

		$install = $this->pages->create([
			'parent_slug'   => (string) $guide['slug'],
			'segment'       => 'instalacion',
			'title'         => 'Instalación',
			'body_markdown' => "instalacion\n",
		], author_id: 7);
		$this->track((string) $install['slug']);

		$target = $this->pages->create([
			'segment'       => $this->unique_segment('target'),
			'title'         => 'Target',
			'body_markdown' => "target\n",
		], author_id: 7);
		$this->track((string) $target['slug']);

		$moved = $this->pages->move((int) $source['id'], (string) $target['slug'], 'manual');
		$this->track((string) $moved['slug']);

		$expected_root = $target['slug'] . '/manual';
		$this->assertSame($expected_root, $moved['slug']);
		$this->assertSame((int) $target['id'], (int) $moved['parent_id']);
		$this->assertSame($expected_root . '/guia', $this->page((int) $guide['id'])['slug']);
		$this->assertSame($expected_root . '/guia/instalacion', $this->page((int) $install['id'])['slug']);
		$this->assertSame((int) $source['id'], (int) $this->page((int) $guide['id'])['parent_id'], 'the tree shape travels with the move');
		$this->assertNull($this->pages->find_by_slug((string) $source['slug']), 'the old slug is free again');
	}

	public function test_move_under_its_own_child_is_refused(): void
	{
		$root = $this->pages->create([
			'segment'       => $this->unique_segment('cycle'),
			'title'         => 'Root',
			'body_markdown' => "root\n",
		], author_id: 7);
		$this->track((string) $root['slug']);

		$child = $this->pages->create([
			'parent_slug'   => (string) $root['slug'],
			'segment'       => 'child',
			'title'         => 'Child',
			'body_markdown' => "child\n",
		], author_id: 7);
		$this->track((string) $child['slug']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('cannot move under itself');

		$this->pages->move((int) $root['id'], (string) $child['slug'], 'child');
	}

	public function test_delete_removes_the_subtree_and_its_revisions(): void
	{
		$root = $this->pages->create([
			'segment'       => $this->unique_segment('delete'),
			'title'         => 'Delete',
			'body_markdown' => "root\n",
		], author_id: 7);

		$child = $this->pages->create([
			'parent_slug'   => (string) $root['slug'],
			'segment'       => 'child',
			'title'         => 'Child',
			'body_markdown' => "child\n",
		], author_id: 7);

		$deleted = $this->pages->delete((int) $root['id']);

		$this->assertSame(2, $deleted);
		$this->assertNull($this->pages->find((int) $root['id']));
		$this->assertNull($this->pages->find((int) $child['id']));
		$this->assertSame(0, $this->revision_count((int) $child['id']), 'no revision survives its page');
	}

	public function test_script_in_the_body_is_escaped_and_preview_matches_the_page(): void
	{
		$body = "<script>alert('xss')</script>\n\nCuerpo normal.\n";

		$page = $this->pages->create([
			'segment'       => $this->unique_segment('escaping'),
			'title'         => 'Escaping',
			'body_markdown' => $body,
		], author_id: 7);
		$this->track((string) $page['slug']);

		$rendered = $this->pages->render((int) $page['id']);

		$this->assertStringNotContainsString('<script', $rendered);
		$this->assertStringContainsString('&lt;script&gt;', $rendered);
		$this->assertStringContainsString('<p>Cuerpo normal.</p>', $rendered);
		$this->assertSame($this->pages->preview($body), $rendered, 'the preview renders exactly what a saved page renders');
	}

	public function test_diff_between_two_revisions_is_unified(): void
	{
		$page = $this->pages->create([
			'segment'       => $this->unique_segment('diff'),
			'title'         => 'Diff',
			'body_markdown' => "one\ntwo\nthree\n",
		], author_id: 7);
		$this->track((string) $page['slug']);
		$page_id = (int) $page['id'];

		$this->pages->update($page_id, ['body_markdown' => "one\nTWO\nthree\n"], author_id: 7);

		$expected = "--- revision 1\n"
			. "+++ revision 2\n"
			. "@@ -1,3 +1,3 @@\n"
			. " one\n"
			. "-two\n"
			. "+TWO\n"
			. " three\n";

		$this->assertSame($expected, $this->pages->diff($page_id, 1, 2));
		$this->assertSame('', $this->pages->diff($page_id, 2, 2));
	}

	public function test_a_taken_slug_is_refused(): void
	{
		$segment = $this->unique_segment('taken');
		$page    = $this->pages->create([
			'segment'       => $segment,
			'title'         => 'Taken',
			'body_markdown' => "taken\n",
		], author_id: 7);
		$this->track((string) $page['slug']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('already taken');

		$this->pages->create([
			'segment'       => $segment,
			'title'         => 'Taken again',
			'body_markdown' => "taken\n",
		], author_id: 7);
	}

	private function page(int $page_id): array
	{
		$page = $this->pages->find($page_id);
		$this->assertNotNull($page, "page {$page_id} must exist");

		return $page;
	}

	/** @return array */
	private function revision(int $page_id, int $revision_no): array
	{
		$revision = $this->pages->revision($page_id, $revision_no);
		$this->assertNotNull($revision, "revision {$revision_no} of page {$page_id} must exist");

		return $revision;
	}

	private function revision_body(int $page_id, int $revision_no): string
	{
		return (string) $this->revision($page_id, $revision_no)['body_markdown'];
	}

	private function revision_count(int $page_id): int
	{
		$this->CI->load->model('wiki/wiki_page_revision');

		return (int) $this->CI->wiki_page_revision->count_all(['page_id' => $page_id]);
	}
}
