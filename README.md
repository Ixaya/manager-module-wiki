# ixaya/manager-module-wiki

The wiki's data model and the page service on top of it, as a
[Ixaya Manager](https://github.com/Ixaya/Manager) module: hierarchical Markdown
pages, append-only revisions, the link table backlinks are built from, and
per-page attachments. The schema and its migration were version 0.1; **0.2 adds
the page service** — tree CRUD, Markdown rendering, revisions, rollback, diff and
preview. The search index and the attachment upload build on it.

| | |
|---|---|
| package | `ixaya/manager-module-wiki`, `type: manager-module` |
| module | `wiki` — the name its `module.json` declares |
| contract | `1` |
| framework | `manager: ^2.5` |
| tables | `wiki_pages`, `wiki_page_revisions`, `wiki_page_links`, `wiki_page_attachments`, under the declared `wiki_` prefix |
| service | `$this->load->library('wiki/wiki_pages_lib')` |
| dependencies | `league/commonmark ^2.10` (BSD-3-Clause) and `ext-mbstring` |

## What is in here

| Path | What it is |
|---|---|
| `module.json` | the manifest: contract v1 fields plus the `wiki_` table prefix |
| `composer.json` | the package. `league/commonmark` and `ext-mbstring` live **here**, never in the framework's `require`: a project that does not install the wiki does not get a Markdown parser |
| `migrations/default/20261214173000_Wiki_schema.php` | `up()` creates the four tables with their indexes and foreign keys, `down()` drops them in reverse |
| `libraries/Wiki_pages_lib.php` | the page service: CRUD, move, delete, revisions, rollback, diff, render, preview |
| `libraries/Wiki_markdown_lib.php` | the only Markdown renderer: raw HTML escaped, unsafe link schemes dropped, no setter |
| `libraries/Wiki_diff_lib.php` | unified line diff of two bodies, hand-rolled because the module allows one external dependency |
| `models/Wiki_page.php`, `models/Wiki_page_revision.php` | the two tables the service reads and writes |
| `config/attachments.php` | the attachment policy: accepted MIME types and the largest accepted upload |
| `tests/`, `phpunit.xml`, `phpstan.neon` | the suite and the static-analysis gate, run inside a consumer project |
| `LICENSE` | MIT, Copyright (c) 2026 Ixaya |

`league/commonmark` resolves to **2.10.12** today. It is the only external
dependency, and it needs `ext-mbstring`, which the module declares for itself
rather than inheriting it from whatever host happens to have it.

## The page service

```php
$this->load->library('wiki/wiki_pages_lib');

$page = $this->wiki_pages_lib->create(
	['parent_slug' => '/guia', 'segment' => 'instalacion', 'title' => 'Instalación', 'body_markdown' => "# Instalación\n"],
	author_id: $user_id,
);

$this->wiki_pages_lib->update($page['id'], ['body_markdown' => "Nuevo cuerpo\n"], author_id: $user_id);
$this->wiki_pages_lib->rollback($page['id'], 1, author_id: $user_id);          // new revision, same body as 1
$this->wiki_pages_lib->diff($page['id'], 1, 3);                                // unified diff
$this->wiki_pages_lib->preview($markdown) === $this->wiki_pages_lib->render($page['id']);
```

| Method | What it does |
|---|---|
| `create(array $data, int $author_id)` | creates the page and its revision 1 |
| `update(int $page_id, array $data, int $author_id)` | saves title, body, visibility or position; **every call writes a revision** |
| `move(int $page_id, ?string $parent_slug, string $segment, ?int $position)` | rewrites the slug of the page and of every descendant |
| `delete(int $page_id)` | removes the page, its subtree and their revisions; returns the page count |
| `find(int $page_id)` / `find_by_slug(string $slug)` | one page, or null |
| `children(?int $parent_id)` | a parent's children in tree order |
| `revisions(int $page_id)` / `revision(int $page_id, int $revision_no)` | the history, newest first; one revision |
| `rollback(int $page_id, int $revision_no, int $author_id, ?string $reason)` | restores an old body **as a new revision** |
| `diff(int $page_id, int $from_revision, int $to_revision)` | unified diff, empty when the two bodies are equal |
| `render(int $page_id)` / `preview(string $body_markdown)` | HTML through the one renderer, so preview cannot lie |

Input is validated and every failure is an exception with an English message:
`InvalidArgumentException` for unusable input (unknown page, taken slug, a
segment that is not lowercase letters/digits/hyphens, a title over 255
characters, an unknown visibility), `RuntimeException` when a database step
fails and the transaction was rolled back.

Two rules the service keeps, because they are the ones a wiki breaks first:

1. **Nothing updates a revision's body.** `update()` and `rollback()` insert the
   next `revision_no`; the history is append-only, and a rollback is a *new*
   revision carrying an old body — the count never goes down.
2. **The Markdown policy has no switch.** `Wiki_markdown_lib` builds its
   converter with `html_input => 'escape'` and `allow_unsafe_links => false` and
   exposes no way to change either. A page body is user input: `<script>` comes
   out escaped and a `javascript:` link keeps its text, not its target.

The service does **not** maintain `wiki_page_links` and does not fill
`search_text`: both belong to the search card, which rewrites them on save and
recomputes backlinks on rename and move.

## The schema

### `wiki_pages`

| Column | Type | Notes |
|---|---|---|
| `id` | unsigned INT, PK, auto | |
| `parent_id` | unsigned INT, NULL | FK → `wiki_pages.id`, `ON DELETE RESTRICT` |
| `position` | unsigned INT, NOT NULL, default 0 | order among siblings |
| `slug` | VARCHAR(255), NOT NULL, unique | the page's full path, rooted at the wiki |
| `title` | VARCHAR(255), NOT NULL | |
| `body_markdown` | MEDIUMTEXT, NOT NULL | the current body, as authored |
| `search_text` | MEDIUMTEXT, NULL | plain-text projection, filled on save; the full-text index is the search card's |
| `visibility` | ENUM(`public`,`internal`), NOT NULL, default `internal` | native ENUM on MySQL/MariaDB only |
| `create_date` | TIMESTAMP, NULL, default now | |
| `last_update` | TIMESTAMP, NULL, default now, on update now | |

Indexes: primary on `id`, unique on `slug`, plain on `(parent_id, position)`.

### `wiki_page_revisions`

| Column | Type | Notes |
|---|---|---|
| `id` | unsigned INT, PK, auto | |
| `page_id` | unsigned INT, NOT NULL | FK → `wiki_pages.id`, `ON DELETE RESTRICT` |
| `revision_no` | unsigned INT, NOT NULL | per page, from 1 |
| `body_markdown` | MEDIUMTEXT, NOT NULL | the body as it was |
| `author_id` | unsigned INT, NOT NULL | the acting user's id; no FK, see the decisions below |
| `reason` | VARCHAR(255), NULL | why the page was saved |
| `create_date` | TIMESTAMP, NULL, default now | |

Indexes: primary on `id`, unique on `(page_id, revision_no)`. There is no
`last_update`: a revision is written once and never edited.

### `wiki_page_links`

| Column | Type | Notes |
|---|---|---|
| `id` | unsigned INT, PK, auto | |
| `from_page_id` | unsigned INT, NOT NULL | FK → `wiki_pages.id`, `ON DELETE CASCADE` |
| `to_slug` | VARCHAR(255), NOT NULL | the target as written in the body |
| `to_page_id` | unsigned INT, NULL | FK → `wiki_pages.id`, `ON DELETE SET NULL` |
| `create_date` | TIMESTAMP, NULL, default now | |

Indexes: primary on `id`, unique on `(from_page_id, to_slug)`, plain on
`to_page_id` and on `to_slug` — the two ways a backlink is looked up.

### `wiki_page_attachments`

| Column | Type | Notes |
|---|---|---|
| `id` | unsigned INT, PK, auto | |
| `page_id` | unsigned INT, NOT NULL | FK → `wiki_pages.id`, `ON DELETE CASCADE` |
| `file_name` | VARCHAR(255), NOT NULL | the name the uploader saw |
| `mime_type` | VARCHAR(127), NOT NULL | as accepted by the policy |
| `size_bytes` | unsigned INT, NOT NULL | |
| `storage_path` | VARCHAR(350), NOT NULL | relative to the module's private storage |
| `create_date` | TIMESTAMP, NULL, default now | |

Indexes: primary on `id`, plain on `page_id`.

## What the code using this schema must keep

1. **Hierarchy lives in `parent_id`.** `slug` is the full path for lookups, and
   it is a stored copy: moving a page rewrites `parent_id` and the slugs of the
   page **and its descendants**, all in one transaction. Nothing resolves
   ancestry by slug prefix, so a move is a bounded update, not a string rewrite
   of the whole wiki.
2. **The body is never `UPDATE`d without a revision.** A save inserts into
   `wiki_page_revisions` with the next `revision_no` and then updates
   `wiki_pages.body_markdown`; a rollback inserts *another* revision. The
   history table only ever grows.
3. **Links are rebuilt from the body when a page is saved.** The search card
   deletes the page's rows from `wiki_page_links`, re-parses its body and inserts
   one row per target. `to_page_id` stays NULL for a target that does not exist
   yet — the row keeps the `to_slug`, and a later page at that slug resolves it.
4. **`search_text` is what a search reads.** `body_markdown` keeps the source,
   `search_text` holds the plain text extracted from it.
5. **Attachments obey `config/attachments.php`.** The map is authoritative in
   both directions: an undeclared MIME type is refused, and the stored extension
   comes from the map, never from the uploaded file name.

Two deletes are deliberately refused by the database: a page with children
(`parent_id`, `RESTRICT`) and a page with history (`wiki_page_revisions`,
`RESTRICT`). `delete()` is the one place that loses them, and it does so
explicitly: revisions first, then pages deepest-first, inside one transaction.

## Decisions

- **2026-12-14 — `create_date` / `last_update`, not `created_at` / `updated_at`.**
  They are the framework's own timestamp names and `modify_field_timestamp()`
  gives them the same `DEFAULT CURRENT_TIMESTAMP` / `ON UPDATE` the framework's
  shipped tables carry.
- **2026-12-14 — `slug` is rooted at the wiki, not at the site.** `/guia/instalacion`,
  not `/wiki/guia/instalacion`: the public URL is the module's route prefix plus
  the slug, so the table does not hardcode where the wiki is mounted.
- **2026-12-14 — `author_id` carries no foreign key.** Ion Auth's table name and
  column set are the consuming project's configuration; an FK to `user` would
  bind the wiki to one project's choice of it.
- **2026-12-14 — `visibility` is a native `ENUM` where the engine has one.**
  MySQL/MariaDB enforce it; PostgreSQL, SQL Server and SQLite get a plain string
  column without a check, so the service validates the value as well. The
  database's default is `internal`, so a row written without one is not public.
- **2026-12-14 — attachments get their own table.** The framework's `attachment`
  table is a polymorphic upload registry with no size column; sizing an upload
  is exactly what the wiki's policy needs to record, and a module does not alter
  a framework table.
- **2026-12-14 — no full-text index in this migration.** A MySQL `FULLTEXT`
  index has no cross-engine equivalent the builder can express, and the search
  card owns the index anyway: this migration only fixes the column
  (`search_text`, `MEDIUMTEXT`) that it will index.
- **2026-12-14 — `league/commonmark` in the module, `ext-mbstring` declared with
  it.** A wiki without the parser is not a wiki, and a framework that shipped the
  parser to every project would charge every project for a module it did not
  install.

- **2026-12-14 — every save writes a revision, including a metadata-only one.**
  The history is one entry per save, which is exactly what the history list in
  the UI shows; a save that wrote nothing would leave the list claiming an edit
  that has no record.
- **2026-12-14 — segments are strict `[a-z0-9-]`, not slugified for the caller.**
  A stored slug is a URL and a unique key; normalising accented input silently
  would make two different titles collide without telling anyone. The caller
  turns a title into a segment.
- **2026-12-14 — `delete()` removes the subtree and its revisions in one
  transaction.** The two `RESTRICT` keys already make an accidental delete
  impossible; the deliberate one clears the history first, deepest page first,
  and rolls back as a whole if any step fails.
- **2026-12-14 — `revision_no` is assigned under a row lock.** The page row is
  locked (`FOR UPDATE`) inside the transaction on MySQL/MariaDB and PostgreSQL,
  so two concurrent saves queue instead of colliding on
  `(page_id, revision_no)`; SQLite and SQL Server have no `FOR UPDATE` and rely
  on the transaction alone.
- **2026-12-14 — the diff is hand-rolled.** `sebastian/diff` would be a second
  external dependency, and the module allows one; the LCS over lines is short
  enough to own and test.
- **2026-12-14 — the page service leaves links and `search_text` alone.** Both
  are the search card's: it rewrites them on save and recomputes backlinks on
  rename and move, which is where a second writer would break them.

## Tests and static analysis

The suite is an integration suite: it runs inside a project that has the module
installed, against that project's test database.

```bash
cd <project>
MGR_PROJECT_ROOT="$PWD" vendor/bin/phpunit -c vendor/ixaya/manager-module-wiki/phpunit.xml --testdox
vendor/bin/phpstan analyse -c vendor/ixaya/manager-module-wiki/phpstan.neon --no-progress
```

`MGR_PROJECT_ROOT` is how the module's bootstrap reaches the project's
`tests/Bootstrap.php`; without it the run stops and says so instead of testing
nothing. The tables are the real ones, so migrate first:

```bash
bin/cli_run.sh manager/tools migrate
```

`phpstan.neon` analyses the module at level 5 using the project's bootstrap and
symbol trees. It ignores `property.notFound` for the same reason the framework's
own gate does: a library reaches its loaded models as `$this->CI->wiki_page`, and
that name only exists at runtime.

## Migrate, revert, re-migrate

The module registry has to be on (`application/config/modules.php`, as contract
v1 describes), the module enabled, and the PHP `mbstring` extension present:

```bash
bin/cli_run.sh manager/tools migrate                        # up()
bin/cli_run.sh manager/tools migrate 0 modules:wiki 1       # down(), to version 0
bin/cli_run.sh manager/tools migrate                        # up() again
```

`modules:wiki` is the module key in the in-place layout (`application/modules/wiki`);
a module installed by Composer is labelled by its full install path, which
`manager/tools plan` prints.

One behaviour to know about the runner, not this module: after `migrate 0` the
recorded version stays as a row at `0` instead of the row disappearing. It is
tracked outside this package and re-running `migrate` after it re-creates the
tables, as the third command above does.

`down()` drops the four tables and everything in them; it has no `has_data()`
guard, so a rollback against a wiki with content loses that content. Run it
deliberately.

## Remove

Roll back first, while the module is still enabled — a disabled module is not a
migration target — then disable, then remove:

```bash
bin/cli_run.sh manager/tools migrate 0 modules:wiki 1
bin/cli_run.sh manager/tools modules disable wiki
bin/cli_run.sh manager/tools modules remove ixaya/manager-module-wiki
```

## Licence

MIT — see [LICENSE](LICENSE). Copyright (c) 2026 Ixaya.
