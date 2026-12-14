<?php

defined('BASEPATH') or exit('No direct script access allowed');

use League\CommonMark\CommonMarkConverter;

/**
 * Renders a wiki page body to HTML.
 *
 * The body is user input, so the policy lives here and has no setter: raw HTML
 * is escaped and unsafe link schemes are dropped. The preview and the stored
 * page go through this same method, which is what keeps them identical.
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

	/** The body as HTML, with raw HTML escaped and unsafe links neutralised. */
	public function render(string $markdown): string
	{
		return $this->converter->convert($markdown)->getContent();
	}
}
