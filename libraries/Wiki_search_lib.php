<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Full-text search over the page tree, with the database's own engine.
 *
 * | driver | engine | accents | ranking |
 * |---|---|---|---|
 * | PostgreSQL | `tsvector` + GIN index on a weighted expression | `wiki_es` text search configuration (Spanish stemmer + `unaccent`) | `ts_rank`, title weighted `A`, body `B` |
 * | SQLite | FTS5 external-content table | `unicode61 remove_diacritics 2` | `bm25(fts, 3.0, 1.0)` |
 * | MySQL / MariaDB | InnoDB FULLTEXT on `title` and `search_text` | the column collation (`utf8mb4_unicode_ci`, set by the migration) | `3 × title match + body match` |
 * | anything else, or a missing index | `LIKE '%term%'` | whatever the column collation does | title matches first |
 *
 * The last row is the honest part: when an engine has no full-text support, or
 * the migration that creates the index has not run, the search **says so**
 * (`engine` and `degraded_reason` in the result) instead of pretending. Nothing
 * here folds accents in PHP: `replace()` on the query would make the index
 * useless and would fold words the language does not fold.
 *
 * What is indexed is the page title plus `search_text`, the plain-text
 * projection Wiki_plaintext_lib writes on every save. Only rows saved after the
 * migration carry that projection until reindex() runs over the old ones.
 */
class Wiki_search_lib
{
	public const ENGINE_POSTGRES = 'postgres';
	public const ENGINE_FTS5     = 'fts5';
	public const ENGINE_FULLTEXT = 'fulltext';
	public const ENGINE_LIKE     = 'like';

	/** Created by the search-index migration; the query and the GIN index must spell it the same. */
	public const PG_CONFIG = 'wiki_es';
	public const PG_INDEX  = 'wiki_pages_fts_idx';

	public const MYSQL_TITLE_INDEX  = 'wiki_pages_title_ft';
	public const MYSQL_SEARCH_INDEX = 'wiki_pages_search_ft';

	public const SQLITE_FTS_TABLE = 'wiki_pages_fts';

	/** `innodb_ft_min_token_size` default: shorter words are never tokenised, so they cannot be matched. */
	public const MYSQL_MIN_TERM = 3;

	/**
	 * The page visibility vocabulary. Repeated from Wiki_pages_lib on purpose:
	 * the search library must not depend on that one being loaded, and a test
	 * fails if the two lists ever drift apart.
	 */
	public const VISIBILITIES = ['public', 'internal'];

	protected const MAX_QUERY_LENGTH = 200;
	protected const MAX_LIMIT        = 100;

	/** @var CI_Controller */
	protected $CI;

	protected Wiki_page $page_model;
	protected Wiki_plaintext_lib $plaintext;
	protected MgrDriver $driver;

	/** Resolved once per request: the probe costs a query. */
	protected ?string $engine = null;
	protected string $degraded_reason = '';
	protected string $probe_reason    = '';

	public function __construct()
	{
		$this->CI = &get_instance();

		$this->CI->load->model('wiki/wiki_page');
		$this->CI->load->library('wiki/wiki_plaintext_lib');

		$this->page_model = $this->CI->wiki_page;
		$this->plaintext  = $this->CI->wiki_plaintext_lib;
		$this->driver     = MgrDriver::fromCI(
			$this->CI->db->dbdriver ?? '',
			subdriver: $this->CI->db->subdriver ?? null,
		);
	}

	/**
	 * The engine this database is actually searched with.
	 *
	 * Answered by a probe, not by the driver name: a driver can support
	 * full-text and still lack the index the migration creates.
	 */
	public function engine(): string
	{
		if ($this->engine !== null) {
			return $this->engine;
		}

		$ready = match ($this->driver) {
			MgrDriver::Postgres                       => $this->postgres_ready(),
			MgrDriver::SQLite                         => $this->sqlite_ready(),
			MgrDriver::MySQL, MgrDriver::MariaDB      => $this->mysql_ready(),
			default                                   => false,
		};

		$this->engine = match ($this->driver) {
			MgrDriver::Postgres                  => $ready ? self::ENGINE_POSTGRES : self::ENGINE_LIKE,
			MgrDriver::SQLite                    => $ready ? self::ENGINE_FTS5 : self::ENGINE_LIKE,
			MgrDriver::MySQL, MgrDriver::MariaDB => $ready ? self::ENGINE_FULLTEXT : self::ENGINE_LIKE,
			default                              => self::ENGINE_LIKE,
		};

		if (!$ready) {
			$this->degraded_reason = $this->probe_reason !== ''
				? $this->probe_reason
				: 'this database driver has no full-text engine: the search runs on LIKE';
		}

		return $this->engine;
	}

	/** Why the search is running on `LIKE`, or '' when the native engine is in use. */
	public function degraded_reason(): string
	{
		$this->engine();

		return $this->degraded_reason;
	}

	/**
	 * Searches the pages.
	 *
	 * @return array{engine:string,degraded:bool,degraded_reason:string,query:string,ignored_terms:array<int,string>,total:int,limit:int,offset:int,rows:array<int,array>}
	 * @throws InvalidArgumentException on an empty or oversized query
	 */
	public function search(string $query, ?string $visibility = null, int $limit = 20, int $offset = 0): array
	{
		$query = trim($query);
		if ($query === '') {
			throw new InvalidArgumentException('Wiki_search_lib: the query is empty.');
		}

		if (mb_strlen($query, 'UTF-8') > self::MAX_QUERY_LENGTH) {
			throw new InvalidArgumentException('Wiki_search_lib: the query is longer than ' . self::MAX_QUERY_LENGTH . ' characters.');
		}

		if ($visibility !== null && !in_array($visibility, self::VISIBILITIES, true)) {
			throw new InvalidArgumentException('Wiki_search_lib: visibility must be one of ' . implode(', ', self::VISIBILITIES) . '.');
		}

		$limit  = max(1, min($limit, self::MAX_LIMIT));
		$offset = max(0, $offset);

		$engine   = $this->engine();
		$reason   = $this->degraded_reason();
		$ignored  = [];

		if ($engine === self::ENGINE_FULLTEXT) {
			[$query_for_engine, $ignored] = $this->mysql_terms($query);
			if ($query_for_engine === '') {
				$engine = self::ENGINE_LIKE;
				$reason = 'every term is shorter than innodb_ft_min_token_size (' . self::MYSQL_MIN_TERM . '), which the full-text index does not tokenise';
			}
		} else {
			$query_for_engine = $query;
		}

		[$total, $rows] = match ($engine) {
			self::ENGINE_POSTGRES => $this->search_postgres($query_for_engine, $visibility, $limit, $offset),
			self::ENGINE_FTS5     => $this->search_sqlite($query_for_engine, $visibility, $limit, $offset),
			self::ENGINE_FULLTEXT => $this->search_mysql($query_for_engine, $visibility, $limit, $offset),
			default               => $this->search_like($query, $visibility, $limit, $offset),
		};

		return [
			'engine'          => $engine,
			'degraded'        => $engine === self::ENGINE_LIKE,
			'degraded_reason' => $engine === self::ENGINE_LIKE ? $reason : '',
			'query'           => $query,
			'ignored_terms'   => $ignored,
			'total'           => $total,
			'limit'           => $limit,
			'offset'          => $offset,
			'rows'            => $rows,
		];
	}

	/**
	 * Writes the plain-text projection of a body, which is what the index reads.
	 *
	 * Runs inside the caller's transaction, right after the body is stored, so
	 * the index can never describe an older body than the page.
	 */
	public function index(int $page_id, string $markdown): void
	{
		$text = $this->plaintext->to_text($markdown);

		if (!$this->page_model->update(['search_text' => $text], $page_id)) {
			throw new RuntimeException("Wiki_search_lib: the search projection of page {$page_id} could not be written.");
		}
	}

	/**
	 * Rebuilds the projection of every page, or of one.
	 *
	 * This is the backfill for rows saved before the index existed, and it is
	 * also what makes SQLite's FTS table pick up those rows (its triggers fire
	 * on the update this method does).
	 *
	 * @return int pages reprojected
	 */
	public function reindex(?int $page_id = null): int
	{
		$rows = $page_id === null
			? $this->page_model->get_all(fields: 'id, body_markdown', order_by: 'id ASC')
			: $this->page_model->get_all(fields: 'id, body_markdown', where: ['id' => $page_id]);

		if ($rows === null) {
			throw new RuntimeException('Wiki_search_lib: the pages could not be read for reindexing.');
		}

		foreach ($rows as $row) {
			$this->index((int) $row['id'], (string) $row['body_markdown']);
		}

		return count($rows);
	}

	// ── Per-engine queries ───────────────────────────────────────────────────

	/** @return array{0:int,1:array<int,array>} */
	protected function search_postgres(string $query, ?string $visibility, int $limit, int $offset): array
	{
		$vector = $this->postgres_vector();
		$where  = $vector . " @@ plainto_tsquery('" . self::PG_CONFIG . "', ?)";
		$params = [$query];
		if ($visibility !== null) {
			$where .= ' AND visibility = ?';
			$params[] = $visibility;
		}

		$total = $this->count_query('SELECT count(*) AS total FROM wiki_pages WHERE ' . $where, $params);

		$rows = $this->rows_query(
			'SELECT id, parent_id, slug, title, visibility,'
			. ' ts_rank(' . $vector . ", plainto_tsquery('" . self::PG_CONFIG . "', ?)) AS score"
			. ' FROM wiki_pages WHERE ' . $where
			. ' ORDER BY score DESC, title ASC, id ASC' . $this->paginate($limit, $offset),
			[$query, ...$params],
		);

		return [$total, $rows];
	}

	/** @return array{0:int,1:array<int,array>} */
	protected function search_sqlite(string $query, ?string $visibility, int $limit, int $offset): array
	{
		$match  = $this->fts5_query($query);
		$where  = self::SQLITE_FTS_TABLE . ' MATCH ?';
		$params = [$match];
		if ($visibility !== null) {
			$where .= ' AND p.visibility = ?';
			$params[] = $visibility;
		}

		$join  = ' FROM ' . self::SQLITE_FTS_TABLE . ' f INNER JOIN wiki_pages p ON p.id = f.rowid WHERE ';
		$total = $this->count_query('SELECT count(*) AS total' . $join . $where, $params);

		$rows = $this->rows_query(
			'SELECT p.id, p.parent_id, p.slug, p.title, p.visibility,'
			. ' bm25(' . self::SQLITE_FTS_TABLE . ', 3.0, 1.0) AS score'
			. $join . $where
			. ' ORDER BY score ASC, p.title ASC, p.id ASC' . $this->paginate($limit, $offset),
			$params,
		);

		return [$total, $rows];
	}

	/** @return array{0:int,1:array<int,array>} */
	protected function search_mysql(string $query, ?string $visibility, int $limit, int $offset): array
	{
		// Two FULLTEXT indexes, one per column: `OR` over two MATCH() calls is
		// planned as a full scan (measured on MariaDB 11.4.4), so the candidate
		// ids come from a UNION, which uses both indexes, and the score is
		// computed over the few rows it returns.
		$hit    = 'SELECT id FROM wiki_pages WHERE MATCH(title) AGAINST (? IN BOOLEAN MODE)'
			. ' UNION SELECT id FROM wiki_pages WHERE MATCH(search_text) AGAINST (? IN BOOLEAN MODE)';
		$score  = '(3 * MATCH(p.title) AGAINST (? IN BOOLEAN MODE) + MATCH(p.search_text) AGAINST (? IN BOOLEAN MODE))';

		$where  = '';
		$params = [$query, $query, $query, $query];
		if ($visibility !== null) {
			$where    = ' WHERE p.visibility = ?';
			$params[] = $visibility;
		}

		$total = $this->count_query(
			'SELECT count(*) AS total FROM wiki_pages p INNER JOIN (' . $hit . ') hits ON hits.id = p.id' . $where,
			[$query, $query, ...($visibility === null ? [] : [$visibility])],
		);

		$rows = $this->rows_query(
			'SELECT p.id, p.parent_id, p.slug, p.title, p.visibility, ' . $score . ' AS score'
			. ' FROM wiki_pages p INNER JOIN (' . $hit . ') hits ON hits.id = p.id' . $where
			. ' ORDER BY score DESC, p.title ASC, p.id ASC' . $this->paginate($limit, $offset),
			$params,
		);

		return [$total, $rows];
	}

	/** @return array{0:int,1:array<int,array>} */
	protected function search_like(string $query, ?string $visibility, int $limit, int $offset): array
	{
		$needle = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query) . '%';
		$where  = '(title LIKE ? OR coalesce(search_text, \'\') LIKE ?)';
		$params = [$needle, $needle];
		if ($visibility !== null) {
			$where .= ' AND visibility = ?';
			$params[] = $visibility;
		}

		$total = $this->count_query('SELECT count(*) AS total FROM wiki_pages WHERE ' . $where, $params);

		$rows = $this->rows_query(
			'SELECT id, parent_id, slug, title, visibility,'
			. ' (CASE WHEN title LIKE ? THEN 1 ELSE 0 END) AS score'
			. ' FROM wiki_pages WHERE ' . $where
			. ' ORDER BY score DESC, title ASC, id ASC' . $this->paginate($limit, $offset),
			[$needle, ...$params],
		);

		return [$total, $rows];
	}

	// ── Pieces of SQL ────────────────────────────────────────────────────────

	/** The weighted vector the GIN index is built on; the query must spell it exactly. */
	protected function postgres_vector(): string
	{
		return "(setweight(to_tsvector('" . self::PG_CONFIG . "', coalesce(title, '')), 'A')"
			. " || setweight(to_tsvector('" . self::PG_CONFIG . "', coalesce(search_text, '')), 'B'))";
	}

	/**
	 * Splits a query into the terms MySQL can actually match.
	 *
	 * Terms under `innodb_ft_min_token_size` are not in the index, so requiring
	 * one (`+de*`) would return nothing at all; they are dropped and reported
	 * instead of silently narrowing the result to zero.
	 *
	 * @return array{0:string,1:array<int,string>} the boolean-mode query and the ignored terms
	 */
	protected function mysql_terms(string $query): array
	{
		$terms   = [];
		$ignored = [];

		foreach (preg_split('/\s+/u', $query) ?: [] as $term) {
			$term = (string) preg_replace('/[+\-><()~*"@\'\\\\%_]/', '', $term);
			$term = trim($term);

			if ($term === '') {
				continue;
			}

			if (mb_strlen($term, 'UTF-8') < self::MYSQL_MIN_TERM) {
				$ignored[] = $term;
				continue;
			}

			$terms[] = '+' . $term . '*';
		}

		return [implode(' ', $terms), $ignored];
	}

	/** FTS5 phrases: each term quoted, all of them required, prefix-matched. */
	protected function fts5_query(string $query): string
	{
		$terms = [];
		foreach (preg_split('/\s+/u', $query) ?: [] as $term) {
			$term = trim((string) preg_replace('/["\'\\\\%_]/', '', $term));
			if ($term === '') {
				continue;
			}

			$terms[] = '"' . $term . '"*';
		}

		return implode(' ', $terms);
	}

	// ── Capability probes ────────────────────────────────────────────────────

	protected function postgres_ready(): bool
	{
		if (!$this->probe('SELECT 1 AS present FROM pg_indexes WHERE schemaname = current_schema() AND indexname = ?', [self::PG_INDEX])) {
			$this->probe_reason = 'the GIN index ' . self::PG_INDEX . ' is missing: run the wiki migrations';

			return false;
		}

		if (!$this->probe('SELECT 1 AS present FROM pg_ts_config WHERE cfgname = ?', [self::PG_CONFIG])) {
			$this->probe_reason = 'the text search configuration ' . self::PG_CONFIG . ' is missing: run the wiki migrations';

			return false;
		}

		return true;
	}

	protected function sqlite_ready(): bool
	{
		if (!$this->probe("SELECT 1 AS present FROM sqlite_master WHERE type = 'table' AND name = ?", [self::SQLITE_FTS_TABLE])) {
			$this->probe_reason = 'the FTS5 table ' . self::SQLITE_FTS_TABLE . ' is missing: run the wiki migrations';

			return false;
		}

		return true;
	}

	protected function mysql_ready(): bool
	{
		foreach ([self::MYSQL_TITLE_INDEX, self::MYSQL_SEARCH_INDEX] as $index) {
			$found = $this->probe(
				'SELECT 1 AS present FROM information_schema.statistics'
				. ' WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
				['wiki_pages', $index],
			);

			if (!$found) {
				$this->probe_reason = 'the FULLTEXT index ' . $index . ' is missing: run the wiki migrations';

				return false;
			}
		}

		return true;
	}

	/** @param array<int,mixed> $params */
	protected function probe(string $sql, array $params): bool
	{
		$result = $this->CI->db->query($sql, $params);
		if (!is_object($result)) {
			return false;
		}

		return $result->result_array() !== [];
	}

	/**
	 * `LIMIT`/`OFFSET` spelled for the engine.
	 *
	 * Both values are already ints and clamped, so they are written into the SQL
	 * instead of bound: MySQL does not accept a placeholder there, and every
	 * engine spells the clause differently (SQL Server has no `LIMIT`).
	 */
	protected function paginate(int $limit, int $offset): string
	{
		if ($this->driver === MgrDriver::SQLServer) {
			return ' OFFSET ' . $offset . ' ROWS FETCH NEXT ' . $limit . ' ROWS ONLY';
		}

		return ' LIMIT ' . $limit . ' OFFSET ' . $offset;
	}

	/**
	 * @param array<int,mixed> $params
	 * @throws RuntimeException when the count query failed
	 */
	protected function count_query(string $sql, array $params): int
	{
		$rows = $this->page_model->query($sql, $params);
		if (!is_array($rows)) {
			throw new RuntimeException('Wiki_search_lib: the search count query failed.');
		}

		return $rows === [] ? 0 : (int) ($rows[0]['total'] ?? 0);
	}

	/**
	 * Runs a read and hands back plain arrays, casting what the drivers are
	 * inconsistent about (PostgreSQL returns every column as a string).
	 *
	 * @param array<int,mixed> $params
	 * @return array<int,array>
	 */
	protected function rows_query(string $sql, array $params): array
	{
		$rows = $this->page_model->query($sql, $params);
		if (!is_array($rows)) {
			throw new RuntimeException('Wiki_search_lib: the search query failed.');
		}

		$out = [];
		foreach ($rows as $row) {
			$out[] = [
				'id'         => (int) $row['id'],
				'parent_id'  => $row['parent_id'] === null ? null : (int) $row['parent_id'],
				'slug'       => (string) $row['slug'],
				'title'      => (string) $row['title'],
				'visibility' => (string) $row['visibility'],
				'score'      => isset($row['score']) ? (float) $row['score'] : null,
			];
		}

		return $out;
	}
}
