<?php

use PHPUnit\Framework\TestCase;

/** The Markdown policy: raw HTML escaped, unsafe link schemes dropped. */
class WikiMarkdownLibTest extends TestCase
{
	protected Wiki_markdown_lib $markdown;

	protected function setUp(): void
	{
		parent::setUp();

		$CI = &get_instance();
		$CI->load->library('wiki/wiki_markdown_lib');
		$this->markdown = $CI->wiki_markdown_lib;
	}

	public function test_script_tag_is_escaped_not_executable(): void
	{
		$html = $this->markdown->render("<script>alert('xss')</script>\n");

		$this->assertStringNotContainsString('<script', $html);
		$this->assertSame("&lt;script&gt;alert('xss')&lt;/script&gt;\n", $html);
	}

	public function test_html_attributes_are_escaped(): void
	{
		$html = $this->markdown->render("<img src=x onerror=alert(1)>\n");

		$this->assertStringNotContainsString('<img', $html);
		$this->assertStringContainsString('&lt;img', $html);
	}

	public function test_javascript_link_keeps_the_text_and_loses_the_target(): void
	{
		$html = $this->markdown->render("[click](javascript:alert(1))\n");

		$this->assertStringNotContainsString('javascript:', $html);
		$this->assertStringNotContainsString('href', $html);
		$this->assertStringContainsString('click', $html);
	}

	public function test_data_uri_image_is_dropped(): void
	{
		$html = $this->markdown->render("[img](data:text/html;base64,PHNjcmlwdD4=)\n");

		$this->assertStringNotContainsString('data:', $html);
		$this->assertStringNotContainsString('href', $html);
	}

	public function test_markdown_syntax_still_renders(): void
	{
		$this->assertSame("<h1>Title</h1>\n<p>Body</p>\n", $this->markdown->render("# Title\n\nBody\n"));
		$this->assertSame("<p><strong>bold</strong> and <em>italic</em></p>\n", $this->markdown->render("**bold** and *italic*\n"));
	}

	public function test_safe_external_link_is_rendered(): void
	{
		$html = $this->markdown->render("[ixaya](https://ixaya.com)\n");

		$this->assertSame("<p><a href=\"https://ixaya.com\">ixaya</a></p>\n", $html);
	}

	public function test_code_spans_show_markup_without_executing_it(): void
	{
		$this->assertSame("<p><code>&lt;script&gt;</code></p>\n", $this->markdown->render("`<script>`\n"));
	}
}
