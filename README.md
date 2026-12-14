# ixaya/manager-module-wiki

The wiki's data model, the page service on top of it, and its search and
backlinks, as an [Ixaya Manager](https://github.com/Ixaya/Manager) module:
hierarchical Markdown pages, append-only revisions, the reference index
backlinks are read from, and per-page attachments. The schema and its migration
were version 0.1; **0.2 added the page service** — tree CRUD, Markdown
rendering, revisions, rollback, diff and preview; **0.3 adds full-text search
with the database's own engine and wikilinks with backlinks**, both maintained
on save; **0.4 adds the attachment service** — content-checked upload against
the configured types and size, a generated storage name, and a download that is
an `attachment` unless the file is an image.

| | | |
|---|---|---|
| package | `ixaya/manager-module-wiki`, `type: ixaya-manager-module` |
| module | `wiki` — the name its `module.json` declares |
| contract | `1` |
| framework | `manager: ^2.5` |
| tables | `wiki_pages`, `wiki_page_revisions`, `wiki_page_links`, `wiki_page_attachments`, under the declared `wiki_` prefix |
| services | `wiki_pages_lib`, `wiki_search_lib`, `wiki_links_lib`, `wiki_attachments_lib` |
| dependencies | `league/commonmark ^2.10` (BSD-3-Clause) and `ext-mbstring` — nothing else, no search server |

## What is in here

| Path | What it is |
|---|---|
| `module.json` | the manifest: contract v1 fields plus the `wiki_` table prefix |
| `composer.json` | the package. `league/commonmark` and `ext-mbstring` live **here**, never in the framework's `require`: a project that does not install the wiki does not get a Markdown parser |
| `migrations/default/20261214173000_Wiki_schema.php` | `up()` creates the four tables with their indexes and foreign keys, `down()` drops them in reverse |
| `migrations/default/20261214190000_Wiki_search_index.php` | the full-text index of each engine: a GIN index over a weighted `tsvector` on PostgreSQL, FTS5 plus its triggers on SQLite, FULLTEXT on MySQL/MariaDB |
| `migrations/default/20261214200000_Wiki_page_attachment.php` | adds the soft-delete pair (`enabled`, `deleted`) to `wiki_page_attachments` |
| `libraries/Wiki_pages_lib.php` | the page service: CRUD, move, delete, revisions, rollback, diff, render, preview, links, backlinks |
| `libraries/Wiki_search_lib.php` | full-text search: engine detection, ranking, pagination, `reindex()`, and an honest `LIKE` fallback |
| `libraries/Wiki_links_lib.php` | wikilinks: extraction, resolution at save, the inverse index, and the resolver the renderer uses |
| `libraries/Wiki_plaintext_lib.php` | the plain-text projection `search_text` holds — syntax out, words in |
| `libraries/Wiki_attachments_lib.php` | the attachment service: content-checked upload, generated storage name, download headers, soft delete |
| `libraries/Wiki_markdown_lib.php` | the only Markdown renderer: raw HTML escaped, unsafe link schemes dropped, no setter |
| `libraries/Wiki_wikilink_node.php` | the `[[x]]` node, its renderer and its inline parser, for the Markdown renderer |
| `libraries/Wiki_diff_lib.php` | unified line diff of two bodies, hand-rolled because the module allows one external dependency |
| `models/Wiki_page.php`, `models/Wiki_page_revision.php`, `models/Wiki_page_link.php`, `models/Wiki_page_attachment.php` | the tables the services read and write |
| `config/attachments.php` | the attachment policy: accepted MIME types, largest upload, storage root, URL prefix |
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
| `links(int $page_id)` | the references the page makes, with where each one stands now |
| `backlinks(int $page_id)` | the pages that link to this one, from the inverse index |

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

Links and `search_text` are written by the page service itself, inside the same
transaction as the body (see *Search* and *Wikilinks and backlinks*): a save
that wrote the body and lost the index would leave the wiki lying about itself.

## Search

```php
$this->load->library('wiki/wiki_search_lib');

$result = $this->wiki_search_lib->search('instalacion', limit: 20, offset: 0);
$result['rows'];              // id, parent_id, slug, title, visibility, score
$result['total'];             // every match, not the page of results
$result['engine'];            // postgres | fts5 | fulltext | like
$result['degraded'];          // true when the answer came from LIKE
$result['degraded_reason'];   // and why, in a sentence
```

Full text is the **database's own engine**. No Elasticsearch, no Meilisearch, no
Algolia: a wiki that needs a second server to be searched is a wiki that stops
being searchable the day that server is not there.

| driver | what the migration creates | accents folded by | ranking |
|---|---|---|---|
| PostgreSQL | `wiki_es` text search configuration (Spanish stemmer + `unaccent`) and a GIN index over a weighted `tsvector` of title (`A`) and `search_text` (`B`) | the configuration, engine-side | `ts_rank` on the weighted vector, so a title match scores higher |
| SQLite | an FTS5 external-content table and the three triggers that keep it in step | `unicode61 remove_diacritics 2`, in the index and in the query | `bm25(fts, 3.0, 1.0)` |
| MySQL / MariaDB | one `FULLTEXT` index per searched column, and `utf8mb4_unicode_ci` on those two columns | the column collation, at comparison level | `3 × title match + body match` |
| anything else | nothing | the column collation, whatever it is | title matches first |

`instalación` finds `instalacion` and the other way round on all three, and the
folding is never done in PHP: a `replace()` on the query would leave the index
unable to answer and would fold words the language does not fold.

**When an engine cannot do it, the search says so.** SQL Server (no full-text
index in this migration) and any database whose index is missing run the same
query with `LIKE`: `engine` comes back `like`, `degraded` is `true`, and
`degraded_reason` names the missing index. Two measured limits of that path:
`LIKE` folds accents only if the column collation does (on PostgreSQL and SQLite
it does not), and it scans the table.

Operational notes, all measured:

- **A row saved before 0.3 has `search_text` NULL** and is only found by title.
  `$this->wiki_search_lib->reindex()` reprojects every page (or one); run it once
  after migrating. On SQLite the same call is what makes the FTS table pick those
  rows up.
- **MySQL/MariaDB tokenise nothing shorter than `innodb_ft_min_token_size`** (3 by
  default). Terms shorter than that are dropped from the query and reported in
  `ignored_terms`; a query made only of them falls back to `LIKE` instead of
  returning a silent empty page.
- **MariaDB keeps deleted documents in the InnoDB FTS index** until the table is
  rebuilt, so `OPTIMIZE TABLE wiki_pages` after a bulk delete; the migration does
  not run it, because on a large existing table it is a full rebuild.
- **`wiki_es` exists on PostgreSQL either way.** `CREATE EXTENSION unaccent` needs
  a privilege a managed instance may not grant; when it fails the configuration is
  created from `spanish` alone, which still folds most accents (the stemmer maps
  `instalación` and `instalacion` to `instal`) but not `ñ`.

## Wikilinks and backlinks

`[[guia/instalacion]]` and `[[guia/instalacion|la guía]]` are resolved **when the
page is saved**, in the same transaction as the body, into one row of
`wiki_page_links` per target:

- a target that exists is stored with `to_page_id`, and renders as a link;
- a target that does not exist is stored with `to_page_id = NULL` and renders as
  a marked anchor (`class="wiki-link wiki-link-missing"`, no `href`) — the
  reference is kept, never dropped, so the UI can offer to create the page.

A target is a **slug path**, not a title: slugs are unique and titles are not.
`[[Instalación]]` is lowercased to `/instalación`, which is not the slug
`/instalacion` — slugify the title before writing the link.

**A rename cannot rot a backlink, because the row points at the page's id.** Move
`/guia` to `/manual/guia` and every `backlinks()` of the moved page still returns
the pages that link to it, while nothing answers on the old route; `links()` and
`render()` follow the row and report the page where it now lives. The obvious
alternative — rewriting `to_slug` on a move — loses: the body still says
`[[guia]]`, so the next render would call that link red while the index calls it
resolved. The row keeps the target as written and the identity is the id.

Two consequences worth knowing:

- A page deleted leaves its incoming rows with `to_page_id = NULL` (the foreign
  key sets it), so the links pointing at it go red without any code running.
- A red row is re-checked against the tree when you read it, so a page created
  afterwards is reported as existing; a link whose target was resolved keeps that
  page even if the target's slug changes, which is the point.

Rendering: anchors use `Wiki_links_lib::LINK_BASE` (`/wiki`) plus the slug, and
carry `data-wiki-slug` so a different route can be rewritten client-side. The
wikilink is a node of its own, not raw HTML, so `html_input: 'escape'` keeps
applying to everything the author typed.

## The attachment service

```php
$this->load->library('wiki/wiki_attachments_lib');

$attachment = $this->wiki_attachments_lib->upload($page_id);        // reads $_FILES['userfile']
$this->wiki_attachments_lib->url($attachment['id']);                // /wiki/attachments/12
$this->wiki_attachments_lib->serve($attachment['id']);              // headers + bytes
$this->wiki_attachments_lib->delete($attachment['id']);             // marks it, keeps the row and the file
```

| Method | What it does |
|---|---|
| `upload(int $page_id, string $field_name = 'userfile')` | validates and stores the request's file; returns the row |
| `find(int $attachment_id, bool $include_deleted = false)` | one row, or null |
| `list_for_page(int $page_id, bool $include_deleted = false)` | a page's attachments, oldest first |
| `delete(int $attachment_id)` | soft delete: `deleted = 1`, `enabled = 0`, row and bytes stay |
| `headers(array $attachment)` | the response headers, in the order they are sent |
| `serve(int $attachment_id)` | sends those headers and then the bytes |
| `path(array $attachment)` / `url(int $attachment_id)` | absolute path of the stored file / public path |
| `allowed_mime_types()` / `max_bytes()` / `storage_root()` | the policy in force, read from configuration |

**What is accepted is decided by the bytes.** The type comes from
`mgr_detect_mime_from_file()`, never from the name or the client's declared
type; a type that is not a key of `wiki_attachments_allowed_mime` is refused
with `InvalidArgumentException` naming the detected type, so a `.php` renamed
to `.png` is a message and a 400, not a fatal error. An accepted `text/*` file
that carries `<?php`, `<?=`, `<script`, `<%` or `<!ENTITY` is refused too:
`text/plain` is an allowed type, and the tag is what makes it code.

**The name on disk and in the URL is not the client's.** The stored file is
`<32 hex>.<extension from the config map>` under
`private/wiki/attachments/<Y>/<M>/`, so the path carries no part of the original
name and the file lives outside the web root. The public path is the row id.

**The download is a download.** `headers()` always sends
`X-Content-Type-Options: nosniff` and the row's `Content-Type`;
`Content-Disposition` is `inline` **only** for the four raster types and
`attachment` for everything else, PDFs included, with an ASCII `filename=` plus
`filename*=UTF-8''`. `Content-Length` is the stored size.

**A delete keeps the record.** `delete()` marks the row instead of removing it,
and the bytes stay: a revision that links to `/wiki/attachments/12` still
resolves to a record that says the file was removed, instead of to a dangling
id. `find(..., include_deleted: true)` and `list_for_page(..., include_deleted:
true)` are how a history view reads them back. Purging the bytes is a retention
job's decision, not this service's.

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
| `search_text` | MEDIUMTEXT, NULL | plain-text projection, written on save; `utf8mb4_unicode_ci` on MySQL/MariaDB so its FULLTEXT index folds accents |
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
| `storage_path` | VARCHAR(350), NOT NULL | storage URI under the module's `private/` root, `<32 hex>.<ext>` |
| `create_date` | TIMESTAMP, NULL, default now | |
| `enabled` | unsigned SMALLINT, NOT NULL, default 1 | 0 for a removed file; the framework's soft-delete pair |
| `deleted` | unsigned SMALLINT, NOT NULL, default 0 | 1 for a removed file; every model read filters it out |

Indexes: primary on `id`, plain on `page_id`. `enabled` and `deleted` arrive in
the second migration, so a table created by the first one is upgraded rather
than rebuilt.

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
3. **Links are rebuilt from the body when a page is saved.** `Wiki_links_lib`
   deletes the page's rows from `wiki_page_links`, re-parses its body and inserts
   one row per target. `to_page_id` stays NULL for a target that does not exist
   yet — the row keeps the `to_slug`, and a later page at that slug resolves it.
   The row's identity is the id, which is why a rename does not have to rewrite
   any path.
4. **`search_text` is what a search reads.** `body_markdown` keeps the source,
   `search_text` holds the plain text extracted from it, written in the same
   transaction as the body.
5. **Attachments obey `config/attachments.php`.** The map is authoritative in
   both directions: an undeclared MIME type is refused, and the stored extension
   comes from the map, never from the uploaded file name.
6. **A removed attachment keeps its row.** Nothing deletes from
   `wiki_page_attachments` except the `ON DELETE CASCADE` of its page; the
   service marks `deleted = 1, enabled = 0`, so an old revision that links to
   the file still has a record to resolve.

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
- **2026-12-14 — no full-text index in the 0.1 migration.** A MySQL `FULLTEXT`
  index has no cross-engine equivalent the builder can express, so the schema
  migration only fixed the column (`search_text`, `MEDIUMTEXT`). The index is
  0.3's own migration, one branch per engine.
- **2026-12-14 — the 0.2 page service left links and `search_text` alone.** 0.2
  had no writer for either; **0.3 supersedes it**: the page service writes both
  inside the save transaction, because a save that wrote the body and lost the
  index would leave the wiki disagreeing with itself.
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
  *(Superseded by 0.3, which implements exactly that inside the page service.)*
- **2026-12-14 — the search engine is the database's, and the degradation is
  reported.** Postgres `tsvector` + GIN, SQLite FTS5, MySQL/MariaDB FULLTEXT, and
  `LIKE` only when there is nothing better — with `engine`, `degraded` and
  `degraded_reason` on every result. A second search server would be a second
  thing to deploy, monitor and keep in sync with a wiki that already owns its
  text.
- **2026-12-14 — accents are folded by the engine, never by `replace()`.** The
  PostgreSQL side uses a `wiki_es` configuration (Spanish stemmer, plus
  `unaccent` when it can be installed); SQLite uses `unicode61 remove_diacritics 2`;
  MySQL/MariaDB get `utf8mb4_unicode_ci` on the two searched columns, which the
  migration changes on purpose. Folding in PHP would leave the index unable to
  answer the folded query.
- **2026-12-14 — the search index is an expression / a generated table, not a
  column the service must remember to update.** PostgreSQL indexes
  `setweight(to_tsvector(...)) || setweight(...)`, so the index cannot disagree
  with the row; MySQL/MariaDB index the columns themselves; SQLite keeps an FTS5
  table in step with triggers. Only `search_text` is written by PHP.
- **2026-12-14 — a link row points at a page id; a rename rewrites nothing.** The
  first implementation rewrote `to_slug` inside the move transaction; that made
  the rendered link contradict the index (the body still says `[[old]]`) and it is
  the kind of "recalculation" that rots on the next save of any linking page. With
  `to_page_id` as the identity, backlinks follow the page for free.
- **2026-12-14 — a wikilink is a Markdown node, not injected HTML.** Under
  `html_input: 'escape'` an `HtmlInline` would be escaped as if the author had
  typed it; a node of the module's own with its own renderer keeps the escaping
  policy intact and still emits the anchor.
- **2026-12-14 — a target is a slug, not a title.** Two pages may share a title,
  and a title-to-page tie-break nobody can predict is worse than asking the caller
  to slugify.
- **2026-12-14 — an upload is accepted on its bytes, not its extension.** The
  detected type has to be a key of the configured map, and the stored extension
  is the map's value. A refused upload is an `InvalidArgumentException` the
  caller answers with a message: the module has no path that turns a bad upload
  into a fatal error.
- **2026-12-14 — the storage name is generated, the original name is only
  metadata.** `mgr_generate_hash(32)` plus the configured extension under
  `private/`, so nothing a client sends reaches the path; the name the user saw
  is kept in `file_name` for the download and is sanitised before it does.
- **2026-12-14 — storage goes through the framework's `upload_lib->put_file()`.**
  The module validates the content and the size itself, then hands the bytes to
  the library, which owns the naming, path and PHP-family rules. Writing the
  file by hand would duplicate those rules and drift from them.
- **2026-12-14 — the soft delete is the framework's `enabled` + `deleted` pair.**
  `MY_Model::$soft_delete` then hides removed rows from every read for free;
  `find()`/`list_for_page()` with `include_deleted: true` read the tombstones
  with a bound query, which is the exception the model documents.
- **2026-12-14 — the download headers are built in the module, not borrowed from
  `upload_lib->display_file()`.** That method re-detects the type from the file
  and serves a PDF inline when asked; the wiki's policy is the row's validated
  type, `inline` only for the raster types, and a header list a test can assert
  without a live SAPI.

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

The suite was measured on **MariaDB 11.4.4** (`pdo/mysql`) and **PostgreSQL 19**
(native `postgre`), 48 tests each: the search assertions are the same on both and
the engine-specific SQL is what differs. SQLite could not be run through this
suite here — the PHP build has `sqlite3` but not `pdo_sqlite`, and the
framework's own base migrations do not run on SQLite — so its branch is proven at
engine level instead: the real migration and the real `Wiki_search_lib` executed
against a real SQLite database (FTS5 table, triggers, accent folding, `bm25`
ranking, pagination, and the `LIKE` fallback once the table is dropped).

Two things worth re-measuring rather than trusting:

```sql
-- PostgreSQL: the plan must say Bitmap Index Scan on wiki_pages_fts_idx
EXPLAIN (ANALYZE, BUFFERS) <the SELECT from Wiki_search_lib::search_postgres()>;

-- MySQL/MariaDB: the plan must show type=fulltext for the DERIVED and UNION rows
EXPLAIN <the SELECT from Wiki_search_lib::search_mysql()>;
```

Both were measured on 5000 pages with the planner free to choose: PostgreSQL uses
the GIN index (a sequential scan would have been chosen if the expression did not
match the index byte for byte), and MariaDB uses both `FULLTEXT` indexes through
the id `UNION` — an `OR` over the two `MATCH()` calls is planned as a full scan
there, which is why the query is shaped that way.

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
deliberately. The search migration's `down()` drops only what it created (the GIN
index and the `wiki_es` configuration, the FTS5 table and its triggers, the two
FULLTEXT indexes); it leaves the `unaccent` extension in place, because another
part of the project may use it, and leaves `title`/`search_text` on
`utf8mb4_unicode_ci`, because rewriting the table to get back the previous
collation would gain nothing.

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
