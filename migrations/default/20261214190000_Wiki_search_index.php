<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * The full-text index of `wiki_pages`, in each engine's own terms.
 *
 * | driver | what `up()` creates |
 * |---|---|
 * | PostgreSQL | the `wiki_es` text search configuration (Spanish stemmer, plus `unaccent` when that extension can be installed) and a GIN index over a weighted `tsvector` expression of `title` and `search_text` |
 * | SQLite | an FTS5 external-content table over `wiki_pages` and the three triggers that keep it in step |
 * | MySQL / MariaDB | the accent-insensitive collation the FULLTEXT index needs, and one FULLTEXT index per searched column |
 * | anything else | nothing: Wiki_search_lib reports the degradation and runs on `LIKE` |
 *
 * All the engine-specific statements go through `_ddl()`, which spells the same
 * way on every driver, because the builder's `add_index()` has no FULLTEXT or
 * GIN form and an expression index cannot be expressed with it.
 *
 * `down()` removes what `up()` created. It does **not** drop the `unaccent`
 * extension (another part of the project may use it) and it does not put
 * `title`/`search_text` back to their previous collation, because that would
 * rewrite the table to gain nothing: the columns stay readable and comparable.
 */
class Migration_Wiki_search_index extends MGR_Migration_builder
{
	/**
	 * The weighted vector the GIN index is built on. Wiki_search_lib spells the
	 * same expression in its query — if one side changes, the planner stops
	 * using the index, so both sides are commented with this name.
	 */
	protected const PG_VECTOR = "(setweight(to_tsvector('wiki_es', coalesce(title, '')), 'A')"
		. " || setweight(to_tsvector('wiki_es', coalesce(search_text, '')), 'B'))";

	protected const PG_INDEX = 'wiki_pages_fts_idx';
	protected const PG_CONFIG = 'wiki_es';

	protected const SQLITE_TABLE = 'wiki_pages_fts';

	public function up()
	{
		// CREATE EXTENSION cannot be attempted inside the DDL transaction: on
		// PostgreSQL one failed statement aborts it, and a managed instance
		// without superuser rights legitimately refuses this one. Trying it
		// first leaves the migration able to finish either way.
		$accent_dictionary = $this->db_driver === MgrDriver::Postgres && $this->ensure_unaccent();

		$this->start_ddl_transaction();

		match ($this->db_driver) {
			MgrDriver::Postgres                  => $this->up_postgres($accent_dictionary),
			MgrDriver::SQLite                    => $this->up_sqlite(),
			MgrDriver::MySQL, MgrDriver::MariaDB => $this->up_mysql(),
			default                              => null,
		};

		$this->end_ddl_transaction();
	}

	public function down()
	{
		$this->start_ddl_transaction();

		match ($this->db_driver) {
			MgrDriver::Postgres                  => $this->down_postgres(),
			MgrDriver::SQLite                    => $this->down_sqlite(),
			MgrDriver::MySQL, MgrDriver::MariaDB => $this->down_mysql(),
			default                              => null,
		};

		$this->end_ddl_transaction();
	}

	// ── PostgreSQL ───────────────────────────────────────────────────────────

	protected function up_postgres(bool $accent_dictionary): void
	{
		if (!$this->pg_config_exists(self::PG_CONFIG)) {
			// COPY = spanish keeps the language's stopwords and stemmer.
			$this->_ddl('CREATE TEXT SEARCH CONFIGURATION ' . self::PG_CONFIG . ' (COPY = spanish);');

			if ($accent_dictionary) {
				// unaccent first, then the stemmer: the stemmer folds most
				// accents already, this covers what it leaves (ñ, ü, symbols).
				$this->_ddl(
					'ALTER TEXT SEARCH CONFIGURATION ' . self::PG_CONFIG
					. ' ALTER MAPPING FOR hword, hword_part, word WITH unaccent, spanish_stem;',
				);
			}
		}

		$this->_ddl(
			'CREATE INDEX IF NOT EXISTS ' . self::PG_INDEX . ' ON wiki_pages USING GIN (' . self::PG_VECTOR . ');',
		);
	}

	protected function down_postgres(): void
	{
		$this->_ddl('DROP INDEX IF EXISTS ' . self::PG_INDEX . ';');

		if ($this->pg_config_exists(self::PG_CONFIG)) {
			$this->_ddl('DROP TEXT SEARCH CONFIGURATION ' . self::PG_CONFIG . ';');
		}
	}

	/** Whether the `unaccent` extension is usable, installing it when it is not there yet. */
	protected function ensure_unaccent(): bool
	{
		$installed = $this->db->query("SELECT 1 AS present FROM pg_extension WHERE extname = 'unaccent'");
		if (is_object($installed) && $installed->result_array() !== []) {
			return true;
		}

		try {
			$this->_ddl('CREATE EXTENSION IF NOT EXISTS unaccent;');
		} catch (RuntimeException $exception) {
			// A managed instance without the contrib package, or without the
			// rights to install it: the Spanish stemmer still folds most
			// accents, and the search keeps working without this dictionary.
			log_message('debug', 'Wiki search: unaccent could not be installed, the wiki_es configuration uses the stemmer alone. ' . $exception->getMessage());

			return false;
		}

		return true;
	}

	protected function pg_config_exists(string $name): bool
	{
		$result = $this->db->query('SELECT 1 AS present FROM pg_ts_config WHERE cfgname = ?', [$name]);
		if (!is_object($result)) {
			return false;
		}

		return $result->result_array() !== [];
	}

	// ── SQLite ───────────────────────────────────────────────────────────────

	protected function up_sqlite(): void
	{
		// remove_diacritics 2 folds accents in the index *and* in the query, which
		// is what makes `instalación` and `instalacion` the same token here.
		$this->_ddl(
			'CREATE VIRTUAL TABLE IF NOT EXISTS ' . self::SQLITE_TABLE . ' USING fts5('
			. "title, search_text, content='wiki_pages', content_rowid='id',"
			. ' tokenize="unicode61 remove_diacritics 2");',
		);

		// External-content FTS5 keeps no copy of the text: these triggers are
		// what keep the index and the table saying the same thing.
		$this->_ddl(
			'CREATE TRIGGER IF NOT EXISTS ' . self::SQLITE_TABLE . '_ai AFTER INSERT ON wiki_pages BEGIN'
			. ' INSERT INTO ' . self::SQLITE_TABLE . ' (rowid, title, search_text)'
			. ' VALUES (new.id, new.title, new.search_text); END;',
		);
		$this->_ddl(
			'CREATE TRIGGER IF NOT EXISTS ' . self::SQLITE_TABLE . '_ad AFTER DELETE ON wiki_pages BEGIN'
			. " INSERT INTO " . self::SQLITE_TABLE . " (" . self::SQLITE_TABLE . ", rowid, title, search_text)"
			. " VALUES ('delete', old.id, old.title, old.search_text); END;",
		);
		$this->_ddl(
			'CREATE TRIGGER IF NOT EXISTS ' . self::SQLITE_TABLE . '_au AFTER UPDATE ON wiki_pages BEGIN'
			. " INSERT INTO " . self::SQLITE_TABLE . " (" . self::SQLITE_TABLE . ", rowid, title, search_text)"
			. " VALUES ('delete', old.id, old.title, old.search_text);"
			. ' INSERT INTO ' . self::SQLITE_TABLE . ' (rowid, title, search_text)'
			. ' VALUES (new.id, new.title, new.search_text); END;',
		);

		// Indexes the rows that were already there.
		$this->_ddl('INSERT INTO ' . self::SQLITE_TABLE . ' (' . self::SQLITE_TABLE . ") VALUES ('rebuild');");
	}

	protected function down_sqlite(): void
	{
		$this->_ddl('DROP TRIGGER IF EXISTS ' . self::SQLITE_TABLE . '_au;');
		$this->_ddl('DROP TRIGGER IF EXISTS ' . self::SQLITE_TABLE . '_ad;');
		$this->_ddl('DROP TRIGGER IF EXISTS ' . self::SQLITE_TABLE . '_ai;');
		$this->_ddl('DROP TABLE IF EXISTS ' . self::SQLITE_TABLE . ';');
	}

	// ── MySQL / MariaDB ──────────────────────────────────────────────────────

	protected function up_mysql(): void
	{
		// InnoDB FULLTEXT folds accents through the column collation, measured:
		// under the connection's default (…_as_cs) `instalacion` does not find
		// `instalación`. utf8mb4_unicode_ci is accent- and case-insensitive at
		// comparison level, so the index and the query agree without touching
		// the text itself.
		$this->_ddl(
			'ALTER TABLE wiki_pages MODIFY title VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,'
			. ' MODIFY search_text MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL;',
		);

		foreach (['wiki_pages_title_ft' => 'title', 'wiki_pages_search_ft' => 'search_text'] as $index => $column) {
			if ($this->mysql_index_exists($index)) {
				continue;
			}

			$this->_ddl('ALTER TABLE wiki_pages ADD FULLTEXT INDEX ' . $index . ' (' . $column . ');');
		}
	}

	protected function down_mysql(): void
	{
		foreach (['wiki_pages_title_ft', 'wiki_pages_search_ft'] as $index) {
			if (!$this->mysql_index_exists($index)) {
				continue;
			}

			$this->_ddl('ALTER TABLE wiki_pages DROP INDEX ' . $index . ';');
		}
	}

	protected function mysql_index_exists(string $index): bool
	{
		$result = $this->db->query(
			'SELECT 1 AS present FROM information_schema.statistics'
			. ' WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
			['wiki_pages', $index],
		);

		if (!is_object($result)) {
			return false;
		}

		return $result->result_array() !== [];
	}
}
