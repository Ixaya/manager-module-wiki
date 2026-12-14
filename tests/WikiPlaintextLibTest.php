<?php

/** The plain-text projection the search index reads: Markdown syntax, not content. */
class WikiPlaintextLibTest extends WikiTestCase
{
	protected Wiki_plaintext_lib $plaintext;

	protected function setUp(): void
	{
		parent::setUp();

		$this->CI->load->library('wiki/wiki_plaintext_lib');
		$this->plaintext = $this->CI->wiki_plaintext_lib;
	}

	public function test_headings_emphasis_and_inline_code_are_stripped(): void
	{
		$text = $this->plaintext->to_text("# Instalación\n\nPaso **uno** de la _guía_ con `código`.\n");

		$this->assertSame('Instalación Paso uno de la guía con código.', $text);
	}

	public function test_links_keep_their_text_and_wikilinks_their_label(): void
	{
		$text = $this->plaintext->to_text("[enlace](https://x.test/y) y [[guia/instalacion]] y [[otra|la otra]]\n");

		$this->assertSame('enlace y guia/instalacion y la otra', $text);
	}

	public function test_a_fenced_block_keeps_its_content(): void
	{
		$text = $this->plaintext->to_text("```bash\ncomposer install\n```\n");

		$this->assertSame('composer install', $text);
	}

	public function test_raw_html_is_syntax_and_entities_are_words(): void
	{
		$text = $this->plaintext->to_text('<p class="x">texto</p> &amp; más');

		$this->assertSame('texto & más', $text);
	}

	public function test_lists_and_quotes_keep_their_words(): void
	{
		$text = $this->plaintext->to_text("> cita\n\n- uno\n- dos\n\n1. tres\n");

		$this->assertSame('cita uno dos tres', $text);
	}

	public function test_accents_are_left_alone(): void
	{
		$text = $this->plaintext->to_text('instalación, año, vergüenza');

		$this->assertSame('instalación, año, vergüenza', $text, 'folding accents is the engine\'s job, not the projection\'s');
	}
}
