<?php

/**
 * Wikilinks and the inverse index: resolution at save, red links that survive,
 * backlinks that follow a page when it is renamed or moved.
 */
class WikiLinksLibTest extends WikiTestCase
{
	protected Wiki_links_lib $links;
	protected Wiki_search_lib $search;

	protected function setUp(): void
	{
		parent::setUp();

		$this->CI->load->library('wiki/wiki_links_lib');
		$this->CI->load->library('wiki/wiki_search_lib');

		$this->links  = $this->CI->wiki_links_lib;
		$this->search = $this->CI->wiki_search_lib;
	}

	public function test_a_link_is_resolved_at_save_and_a_missing_target_is_marked(): void
	{
		$target = $this->create_page('Destino', 'el destino', 'destino');
		$source = $this->create_page(
			'Origen',
			"ver [[{$target['slug']}]] y [[/no-existe-{$this->token()}]]\n",
			'origen',
		);

		$links = $this->pages->links((int) $source['id']);

		$this->assertCount(2, $links, 'both references are indexed, the red one included');
		$this->assertSame((string) $target['slug'], $links[0]['slug']);
		$this->assertTrue($links[0]['exists']);
		$this->assertSame(Wiki_links_lib::LINK_BASE . $target['slug'], $links[0]['href']);
		$this->assertFalse($links[1]['exists'], 'a target with no page is stored, unresolved');
		$this->assertNull($links[1]['href'], 'a red link is not clickable');

		$html = $this->pages->render((int) $source['id']);

		$this->assertStringContainsString('class="wiki-link"', $html);
		$this->assertStringContainsString('href="' . Wiki_links_lib::LINK_BASE . $target['slug'] . '"', $html);
		$this->assertStringContainsString('class="wiki-link wiki-link-missing"', $html);
		$this->assertStringNotContainsString('href=""', $html);
	}

	public function test_a_red_link_is_kept_when_the_page_is_saved_again(): void
	{
		$missing = '/todavia-no-' . $this->token();
		$source  = $this->create_page('Origen', "ver [[{$missing}]]\n", 'origen');

		$this->pages->update((int) $source['id'], ['body_markdown' => "ver [[{$missing}]] otra vez\n"], author_id: 7);

		$links = $this->pages->links((int) $source['id']);

		$this->assertCount(1, $links, 'a re-save does not drop the reference');
		$this->assertSame($missing, $links[0]['slug']);
		$this->assertFalse($links[0]['exists']);
	}

	/** The criterion of the card: rename the linked page, backlinks follow the new route. */
	public function test_renaming_a_linked_page_moves_its_backlinks_to_the_new_route(): void
	{
		$linked = $this->create_page('Renombrada', 'el contenido', 'renombrada');
		$source = $this->create_page('Enlazadora', "ver [[{$linked['slug']}]]\n", 'enlazadora');

		$old_slug = (string) $linked['slug'];

		$before = $this->pages->backlinks((int) $linked['id']);
		$this->assertCount(1, $before, 'the backlink exists before the rename');
		$this->assertSame((string) $source['slug'], $before[0]['slug']);

		$moved = $this->pages->move((int) $linked['id'], null, $this->unique_segment('nueva'));
		$this->track((string) $moved['slug']);
		$new_slug = (string) $moved['slug'];

		$this->assertNotSame($old_slug, $new_slug);

		$after = $this->pages->backlinks((int) $moved['id']);
		$this->assertCount(1, $after, 'the backlink of the new route is still the page that links');
		$this->assertSame((string) $source['slug'], $after[0]['slug']);

		$this->assertNull($this->pages->find_by_slug($old_slug), 'nothing answers on the old route');
		$this->assertSame(1, $this->rows_resolving_to((int) $linked['id']), 'the reference points at the page, not at a path');

		$links = $this->pages->links((int) $source['id']);
		$this->assertCount(1, $links);
		$this->assertSame($new_slug, $links[0]['slug'], 'the reference reports the page where it is now');
		$this->assertTrue($links[0]['exists']);

		$this->assertStringContainsString(
			'href="' . Wiki_links_lib::LINK_BASE . $new_slug . '"',
			$this->pages->render((int) $source['id']),
			'the rendered body points at where the page is now',
		);
	}

	public function test_deleting_a_linked_page_leaves_the_reference_marked(): void
	{
		$linked = $this->create_page('Effmera', 'el contenido', 'efimera');
		$source = $this->create_page('Enlazadora', "ver [[{$linked['slug']}]]\n", 'enlazadora');

		$this->pages->delete((int) $linked['id']);

		$links = $this->pages->links((int) $source['id']);

		$this->assertCount(1, $links, 'the row survives its target: the foreign key sets it to NULL');
		$this->assertFalse($links[0]['exists']);
		$this->assertStringContainsString('wiki-link-missing', $this->pages->render((int) $source['id']));
	}

	public function test_a_wikilink_with_a_label_keeps_the_label(): void
	{
		$target = $this->create_page('Destino', 'el contenido', 'destino');
		$source = $this->create_page('Origen', "ver [[{$target['slug']}|la guía]]\n", 'origen');

		$this->assertStringContainsString('>la guía</a>', $this->pages->render((int) $source['id']));
		$this->assertSame($this->pages->render((int) $source['id']), $this->pages->preview((string) $source['body_markdown']));
	}

	public function test_a_link_target_is_a_slug_not_a_title(): void
	{
		$this->create_page('Instalación', 'el contenido', 'instalacion');

		$source = $this->create_page('Origen', "ver [[Instalación]]\n", 'origen');
		$links  = $this->pages->links((int) $source['id']);

		$this->assertCount(1, $links);
		$this->assertSame('/instalación', $links[0]['slug'], 'the target is lowercased, not slugified');
		$this->assertFalse($links[0]['exists'], 'a title is not a slug: that page lives at /instalacion');
	}

	public function test_the_extract_keeps_one_link_per_target(): void
	{
		$extracted = $this->links->extract("[[a]] [[A]] [[a|otra]] [[b]]\n");

		$this->assertCount(2, $extracted);
		$this->assertSame('/a', $extracted[0]['target']);
		$this->assertSame('/b', $extracted[1]['target']);
	}

	/** @return array the page row */
	private function create_page(string $title, string $body, string $prefix): array
	{
		$page = $this->pages->create([
			'segment'       => $this->unique_segment($prefix),
			'title'         => $title,
			'body_markdown' => $body,
		], author_id: 7);

		$this->track((string) $page['slug']);

		return $page;
	}

	private function token(): string
	{
		return bin2hex(random_bytes(3));
	}

	/** How many index rows resolve to a page, read straight from the table. */
	private function rows_resolving_to(int $page_id): int
	{
		$rows = $this->CI->db
			->query('SELECT count(*) AS total FROM wiki_page_links WHERE to_page_id = ?', [$page_id])
			->result_array();

		return (int) ($rows[0]['total'] ?? 0);
	}
}
