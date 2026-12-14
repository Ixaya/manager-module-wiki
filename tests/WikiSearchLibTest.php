<?php

/**
 * Search: accents folded by the engine's own configuration, title first,
 * pagination, and a degradation that reports itself.
 */
class WikiSearchLibTest extends WikiTestCase
{
	protected Wiki_search_lib $search;

	protected function setUp(): void
	{
		parent::setUp();

		$this->CI->load->library('wiki/wiki_search_lib');
		$this->search = $this->CI->wiki_search_lib;
	}

	public function test_the_native_engine_is_in_use_not_the_degraded_one(): void
	{
		$this->assertContains($this->search->engine(), [
			Wiki_search_lib::ENGINE_POSTGRES,
			Wiki_search_lib::ENGINE_FTS5,
			Wiki_search_lib::ENGINE_FULLTEXT,
		], 'the fixture ran the migration, so a native full-text engine must answer');
		$this->assertSame('', $this->search->degraded_reason());
	}

	/** The criterion of the card: with and without accents, the same rows. */
	public function test_searching_with_and_without_accents_returns_the_same_rows(): void
	{
		$token = $this->token();

		$accented = $this->create_page('Guía', "la instalación correcta {$token}\n");
		$plain    = $this->create_page('Notas', "instalacion sin acento {$token}\n");

		$with_accents = $this->search->search("instalación {$token}", limit: 50);
		$without      = $this->search->search("instalacion {$token}", limit: 50);

		$with_ids    = array_column($with_accents['rows'], 'id');
		$without_ids = array_column($without['rows'], 'id');

		$this->assertContains((int) $accented['id'], $with_ids);
		$this->assertContains((int) $plain['id'], $with_ids);
		$this->assertSame($with_ids, $without_ids, 'the two spellings must find exactly the same pages');
		$this->assertSame($with_accents['total'], $without['total']);
	}

	public function test_an_uppercase_query_finds_the_lowercase_page(): void
	{
		$token = $this->token();
		$page  = $this->create_page('Referencia', "el procedimiento {$token}\n");

		$result = $this->search->search(mb_strtoupper("procedimiento {$token}"), limit: 50);

		$this->assertContains((int) $page['id'], array_column($result['rows'], 'id'));
	}

	public function test_a_title_match_ranks_ahead_of_a_body_match(): void
	{
		$token = $this->token();

		$in_body  = $this->create_page('Guía general', "el texto menciona {$token} una vez\n");
		$in_title = $this->create_page("Manual {$token}", 'un cuerpo que no lo menciona');

		$result = $this->search->search($token);

		$this->assertGreaterThanOrEqual(2, $result['total']);
		$this->assertSame((int) $in_title['id'], $result['rows'][0]['id'], 'the page with the query in its title comes first');
		$this->assertContains((int) $in_body['id'], array_column($result['rows'], 'id'));
	}

	public function test_pagination_splits_the_result_set(): void
	{
		$token = $this->token();
		$pages = [];
		for ($i = 1; $i <= 3; $i++) {
			$pages[] = (int) $this->create_page("Página {$i}", "contenido {$token} número {$i}\n")['id'];
		}

		$first  = $this->search->search($token, limit: 2, offset: 0);
		$second = $this->search->search($token, limit: 2, offset: 2);

		$this->assertSame(3, $first['total']);
		$this->assertCount(2, $first['rows']);
		$this->assertSame(3, $second['total'], 'the total counts every match, not the page of results');
		$this->assertCount(1, $second['rows']);

		$returned = array_merge(array_column($first['rows'], 'id'), array_column($second['rows'], 'id'));
		$this->assertCount(3, $returned, 'the two pages of results together hold every match once');
		$sorted = $returned;
		sort($sorted);
		$expected = $pages;
		sort($expected);
		$this->assertSame($expected, $sorted);
	}

	public function test_the_visibility_filter_is_applied(): void
	{
		$token   = $this->token();
		$public  = $this->create_page('Público', "contenido {$token}\n", visibility: 'public');
		$private = $this->create_page('Interno', "contenido {$token}\n", visibility: 'internal');

		$result = $this->search->search($token, visibility: 'public');

		$ids = array_column($result['rows'], 'id');
		$this->assertContains((int) $public['id'], $ids);
		$this->assertNotContains((int) $private['id'], $ids);
	}

	public function test_saving_a_page_writes_the_plain_text_projection(): void
	{
		$page = $this->create_page('Proyección', "# Título\n\nPaso **uno** de la _guía_ con `código`.\n");

		$row = $this->pages->find((int) $page['id']);
		$this->assertNotNull($row);
		$this->assertIsString($row['search_text']);
		$this->assertStringContainsString('Paso uno de la guía con código.', (string) $row['search_text']);
		$this->assertStringNotContainsString('#', (string) $row['search_text'], 'no Markdown syntax reaches the index');
		$this->assertStringNotContainsString('**', (string) $row['search_text']);

		$this->pages->update((int) $page['id'], ['body_markdown' => "un cuerpo nuevo con `marca`\n"], author_id: 7);

		$updated = $this->pages->find((int) $page['id']);
		$this->assertNotNull($updated);
		$this->assertStringContainsString('un cuerpo nuevo con marca', (string) $updated['search_text'], 'a save reprojects');
	}

	public function test_reindex_rebuilds_the_projection_of_every_page(): void
	{
		$page = $this->create_page('Reindex', "cuerpo con **negrita**\n");

		$this->CI->db->query('UPDATE wiki_pages SET search_text = NULL WHERE id = ?', [(int) $page['id']]);

		$rebuilt = $this->search->reindex((int) $page['id']);
		$row     = $this->pages->find((int) $page['id']);

		$this->assertSame(1, $rebuilt);
		$this->assertNotNull($row);
		$this->assertSame('cuerpo con negrita', (string) $row['search_text']);
	}

	public function test_the_degraded_path_says_so_and_still_finds_the_page(): void
	{
		require_once __DIR__ . '/support/Wiki_search_lib_like_probe.php';

		$token = $this->token();
		$page  = $this->create_page('Degradada', "contenido {$token} en el cuerpo\n");
		$probe = new Wiki_search_lib_like_probe();

		$result = $probe->search($token);

		$this->assertSame(Wiki_search_lib::ENGINE_LIKE, $result['engine']);
		$this->assertTrue($result['degraded']);
		$this->assertNotSame('', $result['degraded_reason'], 'a degraded search must say why');
		$this->assertContains((int) $page['id'], array_column($result['rows'], 'id'));
	}

	public function test_an_empty_query_is_refused(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('the query is empty');

		$this->search->search('   ');
	}

	public function test_an_unknown_visibility_is_refused(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('visibility must be one of');

		$this->search->search('algo', visibility: 'secret');
	}

	public function test_the_visibility_vocabulary_matches_the_page_service(): void
	{
		$this->assertSame(
			Wiki_pages_lib::VISIBILITIES,
			Wiki_search_lib::VISIBILITIES,
			'the search library repeats the list so it can load without the page service; it must not drift',
		);
	}

	/** @return array the page row */
	private function create_page(string $title, string $body, string $visibility = 'internal'): array
	{
		$page = $this->pages->create([
			'segment'       => $this->unique_segment('busqueda'),
			'title'         => $title,
			'body_markdown' => $body,
			'visibility'    => $visibility,
		], author_id: 7);

		$this->track((string) $page['slug']);

		return $page;
	}

	/** A token with no punctuation and no accent, so every engine tokenises it the same way. */
	private function token(): string
	{
		return 'token' . bin2hex(random_bytes(4));
	}
}
