<?php

defined('BASEPATH') or exit('No direct script access allowed');

use League\CommonMark\CommonMarkConverter;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\MarkdownConverter;

require_once __DIR__ . '/Wiki_wikilink_node.php';

/**
 * Renders a wiki page body to HTML.
 *
 * The body is user input, so the policy lives here and has no setter: raw HTML
 * is escaped and unsafe link schemes are dropped. The preview and the stored
 * page go through this same method, which is what keeps them identical.
 *
 * Wikilinks are the one thing that needs the page tree: a caller passes a
 * lookup that answers "is there a page at this target?". A resolved target
 * becomes a link, an unresolved one a marked (red) anchor that keeps its text —
 * never a dropped reference. Without a lookup the body renders through the
 * plain converter, so `[[x]]` stays literal text.
 */
class Wiki_markdown_lib
{
	/**
	 * CommonMark's defaults allow raw HTML and javascript: links; these two
	 * keys are the whole policy and are deliberately not configurable.
	 */
	protected const CONFIG = [
		'html_input'         => 'escape',
		'allow_unsafe_links' => false,
	];

	protected CommonMarkConverter $converter;

	public function __construct()
	{
		$this->converter = new CommonMarkConverter(self::CONFIG);
	}

	/**
	 * The body as HTML, with raw HTML escaped and unsafe links neutralised.
	 *
	 * @param callable(string):?array $link_lookup target => page row, or null for a red link
	 */
	public function render(string $markdown, ?callable $link_lookup = null): string
	{
		if ($link_lookup === null || !str_contains($markdown, '[[')) {
			return $this->converter->convert($markdown)->getContent();
		}

		$environment = new Environment(self::CONFIG);
		$environment->addExtension(new CommonMarkCoreExtension());
		$environment->addRenderer(Wiki_wikilink::class, new Wiki_wikilink_renderer());
		// Ahead of the `[` link parser: `[[x]]` is one token, and CommonMark's
		// bracket parser would otherwise take the first `[` and leave the run
		// as literal text.
		$environment->addInlineParser(new Wiki_wikilink_parser($link_lookup), 100);

		return (new MarkdownConverter($environment))->convert($markdown)->getContent();
	}
}
