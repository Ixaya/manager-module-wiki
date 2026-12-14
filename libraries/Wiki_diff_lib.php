<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Unified line diff between two bodies.
 *
 * Hand-rolled on purpose: the module's only allowed external dependency is the
 * Markdown parser, so the diff is the longest common subsequence of the two
 * line lists, reported in hunks with three context lines.
 */
class Wiki_diff_lib
{
	/** Cells the LCS table may hold before the middle block is reported whole. */
	protected const MAX_CELLS = 1000000;

	/**
	 * Unified diff of two texts, empty string when they are identical.
	 *
	 * A trailing newline does not count as a line of its own, so "a\n" and "a"
	 * compare equal; CRLF is normalised to LF before comparing.
	 */
	public function unified(string $old, string $new, string $old_label = 'a', string $new_label = 'b', int $context = 3): string
	{
		$ops = $this->compare($this->split_lines($old), $this->split_lines($new));

		$hunks = $this->group_hunks($ops, max(0, $context));
		if ($hunks === []) {
			return '';
		}

		[$old_before, $new_before] = $this->line_offsets($ops);

		$output = ['--- ' . $old_label, '+++ ' . $new_label];
		foreach ($hunks as [$start, $end]) {
			$output[] = $this->hunk_header($ops, $old_before, $new_before, $start, $end);

			for ($index = $start; $index <= $end; $index++) {
				$output[] = $ops[$index]['type'] . $ops[$index]['line'];
			}
		}

		return implode("\n", $output) . "\n";
	}

	/** @return array<int,string> */
	protected function split_lines(string $text): array
	{
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		if ($text === '') {
			return [];
		}

		if (str_ends_with($text, "\n")) {
			$text = substr($text, 0, -1);
		}

		return explode("\n", $text);
	}

	/**
	 * @param array<int,string> $old_lines
	 * @param array<int,string> $new_lines
	 * @return array<int,array{type:string,line:string}>
	 */
	protected function compare(array $old_lines, array $new_lines): array
	{
		$old_count = count($old_lines);
		$new_count = count($new_lines);

		$ops    = [];
		$prefix = 0;
		while ($prefix < $old_count && $prefix < $new_count && $old_lines[$prefix] === $new_lines[$prefix]) {
			$ops[] = ['type' => ' ', 'line' => $old_lines[$prefix]];
			$prefix++;
		}

		$suffix = 0;
		while (
			$suffix < $old_count - $prefix
			&& $suffix < $new_count - $prefix
			&& $old_lines[$old_count - 1 - $suffix] === $new_lines[$new_count - 1 - $suffix]
		) {
			$suffix++;
		}

		$middle_old = array_slice($old_lines, $prefix, $old_count - $prefix - $suffix);
		$middle_new = array_slice($new_lines, $prefix, $new_count - $prefix - $suffix);

		foreach ($this->compare_middle($middle_old, $middle_new) as $op) {
			$ops[] = $op;
		}

		for ($offset = $suffix; $offset > 0; $offset--) {
			$ops[] = ['type' => ' ', 'line' => $old_lines[$old_count - $offset]];
		}

		return $ops;
	}

	/**
	 * @param array<int,string> $old_lines
	 * @param array<int,string> $new_lines
	 * @return array<int,array{type:string,line:string}>
	 */
	protected function compare_middle(array $old_lines, array $new_lines): array
	{
		$old_count = count($old_lines);
		$new_count = count($new_lines);

		if ($old_count * $new_count > self::MAX_CELLS) {
			return $this->replace_block($old_lines, $new_lines);
		}

		$lengths = array_fill(0, $old_count + 1, array_fill(0, $new_count + 1, 0));
		for ($old_index = $old_count - 1; $old_index >= 0; $old_index--) {
			for ($new_index = $new_count - 1; $new_index >= 0; $new_index--) {
				$lengths[$old_index][$new_index] = $old_lines[$old_index] === $new_lines[$new_index]
					? $lengths[$old_index + 1][$new_index + 1] + 1
					: max($lengths[$old_index + 1][$new_index], $lengths[$old_index][$new_index + 1]);
			}
		}

		$ops       = [];
		$old_index = 0;
		$new_index = 0;
		while ($old_index < $old_count && $new_index < $new_count) {
			if ($old_lines[$old_index] === $new_lines[$new_index]) {
				$ops[] = ['type' => ' ', 'line' => $old_lines[$old_index]];
				$old_index++;
				$new_index++;
				continue;
			}

			if ($lengths[$old_index + 1][$new_index] >= $lengths[$old_index][$new_index + 1]) {
				$ops[] = ['type' => '-', 'line' => $old_lines[$old_index]];
				$old_index++;
				continue;
			}

			$ops[] = ['type' => '+', 'line' => $new_lines[$new_index]];
			$new_index++;
		}

		while ($old_index < $old_count) {
			$ops[] = ['type' => '-', 'line' => $old_lines[$old_index]];
			$old_index++;
		}

		while ($new_index < $new_count) {
			$ops[] = ['type' => '+', 'line' => $new_lines[$new_index]];
			$new_index++;
		}

		return $ops;
	}

	/**
	 * @param array<int,string> $old_lines
	 * @param array<int,string> $new_lines
	 * @return array<int,array{type:string,line:string}>
	 */
	protected function replace_block(array $old_lines, array $new_lines): array
	{
		$ops = [];
		foreach ($old_lines as $line) {
			$ops[] = ['type' => '-', 'line' => $line];
		}

		foreach ($new_lines as $line) {
			$ops[] = ['type' => '+', 'line' => $line];
		}

		return $ops;
	}

	/**
	 * Groups changed ops into hunks, merging the ones closer than twice the
	 * context window.
	 *
	 * @param array<int,array{type:string,line:string}> $ops
	 * @return array<int,array{0:int,1:int}> inclusive op ranges
	 */
	protected function group_hunks(array $ops, int $context): array
	{
		$changes = [];
		foreach ($ops as $index => $op) {
			if ($op['type'] !== ' ') {
				$changes[] = $index;
			}
		}

		if ($changes === []) {
			return [];
		}

		$last   = count($ops) - 1;
		$window = $context * 2;

		$hunks = [];
		$start = $changes[0];
		$end   = $changes[0];
		for ($position = 1; $position < count($changes); $position++) {
			if ($changes[$position] - $end > $window) {
				$hunks[] = [max(0, $start - $context), min($last, $end + $context)];
				$start   = $changes[$position];
			}

			$end = $changes[$position];
		}

		$hunks[] = [max(0, $start - $context), min($last, $end + $context)];

		return $hunks;
	}

	/**
	 * Lines of each side consumed before every op, for the hunk headers.
	 *
	 * @param array<int,array{type:string,line:string}> $ops
	 * @return array{0:array<int,int>,1:array<int,int>}
	 */
	protected function line_offsets(array $ops): array
	{
		$old_before = [];
		$new_before = [];
		$old_lines  = 0;
		$new_lines  = 0;

		foreach ($ops as $index => $op) {
			$old_before[$index] = $old_lines;
			$new_before[$index] = $new_lines;

			if ($op['type'] !== '+') {
				$old_lines++;
			}

			if ($op['type'] !== '-') {
				$new_lines++;
			}
		}

		return [$old_before, $new_before];
	}

	/**
	 * @param array<int,array{type:string,line:string}> $ops
	 * @param array<int,int> $old_before
	 * @param array<int,int> $new_before
	 */
	protected function hunk_header(array $ops, array $old_before, array $new_before, int $start, int $end): string
	{
		$old_lines = 0;
		$new_lines = 0;
		for ($index = $start; $index <= $end; $index++) {
			if ($ops[$index]['type'] !== '+') {
				$old_lines++;
			}

			if ($ops[$index]['type'] !== '-') {
				$new_lines++;
			}
		}

		return '@@ -' . $this->range($old_before[$start], $old_lines) . ' +' . $this->range($new_before[$start], $new_lines) . ' @@';
	}

	/** Unified-diff range: "<from>,<count>", "<line>" for one, "<line-before>,0" for none. */
	protected function range(int $lines_before, int $count): string
	{
		if ($count === 0) {
			return $lines_before . ',0';
		}

		return $count === 1 ? (string) ($lines_before + 1) : ($lines_before + 1) . ',' . $count;
	}
}
