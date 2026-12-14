<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Projects a Markdown body to the plain text the search index reads.
 *
 * The database only ever sees this projection plus the page title, so what a
 * search can match is decided here and nowhere else: no Markdown syntax reaches
 * the index, and the projection is a pure function, so every existing row can
 * be recomputed with Wiki_search_lib::reindex().
 *
 * It is deliberately not a Markdown parser: the renderer is Wiki_markdown_lib
 * (league/commonmark), and this file only removes syntax.
 */
class Wiki_plaintext_lib
{
	/** Fenced code blocks keep their content — it is text a reader searches for. */
	protected const FENCE = '/^[ 	]*(?:```|~~~)[`~]*[^\n]*\n(.*?)^[ 	]*(?:```|~~~)[`~]*[ 	]*$/ms';

	public function to_text(string $markdown): string
	{
		$text = str_replace(["\r\n", "\r"], "\n", $markdown);

		// Code fences first: everything inside them is literal text.
		$text = (string) preg_replace(self::FENCE, "\n\$1\n", $text);

		// Images keep their alt text, links and wikilinks their label.
		$text = (string) preg_replace('/!\[([^\]\n]*)\]\([^)\n]*\)/', '$1', $text);
		$text = (string) preg_replace('/\[([^\]\n]*)\]\([^)\n]*\)/', '$1', $text);
		$text = (string) preg_replace_callback(
			'/\[\[([^\[\]|\n]+)(?:\|([^\[\]\n]*))?\]\]/',
			static fn (array $hit): string => trim((string) ($hit[2] ?? '')) !== '' ? $hit[2] : $hit[1],
			$text,
		);

		// Inline code, then emphasis markers, which never are content.
		$text = (string) preg_replace('/`+([^`\n]+)`+/', '$1', $text);
		$text = (string) preg_replace('/(\*\*|__|~~)(.+?)\1/s', '$2', $text);
		$text = (string) preg_replace('/(?<![\w*])\*([^*\n]+?)\*(?![\w*])/', '$1', $text);
		$text = (string) preg_replace('/(?<![\w_])_([^_\n]+?)_(?![\w_])/', '$1', $text);

		// Line-leading syntax: headings, blockquotes, list items, table rules.
		$text = (string) preg_replace('/^[ \t]*#{1,6}[ \t]+/m', '', $text);
		$text = (string) preg_replace('/^[ \t]*>[ \t]?/m', '', $text);
		$text = (string) preg_replace('/^[ \t]*(?:[-*+]|\d+[.)])[ \t]+/m', '', $text);
		$text = (string) preg_replace('/^[ \t]*(?:\|?[ \t]*:?-{2,}:?[ \t]*)+\|?[ \t]*$/m', '', $text);
		$text = str_replace('|', ' ', $text);

		// Raw HTML tags are syntax, not content; entities are written words.
		$text = (string) preg_replace('/<\/?[a-zA-Z][^>\n]*>/', ' ', $text);
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return trim((string) preg_replace('/\s+/u', ' ', $text));
	}
}
