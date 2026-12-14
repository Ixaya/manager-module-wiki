<?php

defined('BASEPATH') or exit('No direct script access allowed');

use League\CommonMark\Node\Inline\AbstractInline;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * `[[target]]` and `[[target|label]]` as first-class inline nodes.
 *
 * A node of our own, not raw HTML: `html_input: 'escape'` is the policy of the
 * page body and it must keep applying to everything a reader wrote. Output
 * built here is ours, so it is escaped by this renderer, not by the policy.
 */
final class Wiki_wikilink extends AbstractInline
{
	/** The target as written, normalised to a slug path. */
	public string $target;

	/** The text the anchor shows. */
	public string $label;

	/** Where the target resolves to, or null for a red link. */
	public ?string $slug;

	public function __construct(string $target, string $label, ?string $slug = null)
	{
		parent::__construct();

		$this->target = $target;
		$this->label  = $label;
		$this->slug   = $slug;
	}
}

/** Prints a wikilink: a link when it resolves, a marked anchor when it does not. */
final class Wiki_wikilink_renderer implements NodeRendererInterface
{
	public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
	{
		if (!$node instanceof Wiki_wikilink) {
			throw new InvalidArgumentException('Wiki_wikilink_renderer: the node is not a wikilink.');
		}

		$label = htmlspecialchars($node->label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		if ($node->slug === null) {
			return '<a class="wiki-link wiki-link-missing" data-wiki-slug="'
				. htmlspecialchars($node->target, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $label . '</a>';
		}

		return '<a class="wiki-link" href="'
			. htmlspecialchars(Wiki_links_lib::LINK_BASE . $node->slug, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
			. '" data-wiki-slug="' . htmlspecialchars($node->slug, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
			. '">' . $label . '</a>';
	}
}

/**
 * Matches a wikilink while CommonMark walks the paragraph and hands the
 * resolution to the caller's lookup, so the renderer's output is the same as
 * the index's idea of the link.
 */
final class Wiki_wikilink_parser implements InlineParserInterface
{
	/** @var callable(string):?array */
	protected $lookup;

	/** @param callable(string):?array $lookup target => page row, or null */
	public function __construct(callable $lookup)
	{
		$this->lookup = $lookup;
	}

	public function getMatchDefinition(): InlineParserMatch
	{
		return InlineParserMatch::string('[[');
	}

	public function parse(InlineParserContext $inlineContext): bool
	{
		$cursor = $inlineContext->getCursor();
		$state  = $cursor->saveState();

		$cursor->advanceBy(2);

		$rest = $cursor->getRemainder();
		if (preg_match('/^([^\[\]|\n]{1,255})(?:\|([^\[\]\n]{0,255}))?\]\]/', $rest, $match) !== 1) {
			$cursor->restoreState($state);

			return false;
		}

		$cursor->advanceBy((int) mb_strlen($match[0], 'UTF-8'));

		$target = trim($match[1]);
		$label  = trim((string) ($match[2] ?? ''));
		$page   = ($this->lookup)($target);

		$normalised = Wiki_links_lib::normalise($target);
		if ($normalised === '') {
			$cursor->restoreState($state);

			return false;
		}

		$inlineContext->getContainer()->appendChild(new Wiki_wikilink(
			$normalised,
			$label === '' ? $target : $label,
			$page === null ? null : (string) $page['slug'],
		));

		return true;
	}
}
