<?php

use PHPUnit\Framework\TestCase;

/** Unified diff between two bodies, with the exact hunks it must produce. */
class WikiDiffLibTest extends TestCase
{
	protected Wiki_diff_lib $diff;

	protected function setUp(): void
	{
		parent::setUp();

		$CI = &get_instance();
		$CI->load->library('wiki/wiki_diff_lib');
		$this->diff = $CI->wiki_diff_lib;
	}

	public function test_identical_bodies_produce_no_diff(): void
	{
		$this->assertSame('', $this->diff->unified("one\ntwo\n", "one\ntwo\n", 'revision 1', 'revision 2'));
	}

	public function test_one_changed_line(): void
	{
		$expected = "--- revision 1\n"
			. "+++ revision 2\n"
			. "@@ -1,3 +1,3 @@\n"
			. " one\n"
			. "-two\n"
			. "+TWO\n"
			. " three\n";

		$this->assertSame($expected, $this->diff->unified("one\ntwo\nthree\n", "one\nTWO\nthree\n", 'revision 1', 'revision 2'));
	}

	public function test_line_added_at_the_end(): void
	{
		$expected = "--- a\n"
			. "+++ b\n"
			. "@@ -1,2 +1,3 @@\n"
			. " one\n"
			. " two\n"
			. "+three\n";

		$this->assertSame($expected, $this->diff->unified("one\ntwo\n", "one\ntwo\nthree\n"));
	}

	public function test_line_removed(): void
	{
		$expected = "--- a\n"
			. "+++ b\n"
			. "@@ -1,3 +1,2 @@\n"
			. " one\n"
			. "-two\n"
			. " three\n";

		$this->assertSame($expected, $this->diff->unified("one\ntwo\nthree\n", "one\nthree\n"));
	}

	public function test_changes_far_apart_are_two_hunks(): void
	{
		$old = "a\nb\nc\nd\ne\nf\ng\nh\ni\nj\nk\nl\nm\n";
		$new = "A\nb\nc\nd\ne\nf\ng\nh\ni\nj\nk\nl\nM\n";

		$expected = "--- a\n"
			. "+++ b\n"
			. "@@ -1,4 +1,4 @@\n"
			. "-a\n"
			. "+A\n"
			. " b\n"
			. " c\n"
			. " d\n"
			. "@@ -10,4 +10,4 @@\n"
			. " j\n"
			. " k\n"
			. " l\n"
			. "-m\n"
			. "+M\n";

		$this->assertSame($expected, $this->diff->unified($old, $new));
	}

	public function test_body_added_to_an_empty_page(): void
	{
		$expected = "--- a\n"
			. "+++ b\n"
			. "@@ -0,0 +1,2 @@\n"
			. "+one\n"
			. "+two\n";

		$this->assertSame($expected, $this->diff->unified('', "one\ntwo\n"));
	}

	public function test_a_trailing_newline_alone_is_not_a_change(): void
	{
		$this->assertSame('', $this->diff->unified("one\n", 'one'));
	}
}
