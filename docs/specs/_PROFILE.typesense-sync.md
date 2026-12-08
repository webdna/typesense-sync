# Project profile — Typesense Sync (Craft CMS 5 plugin)

**This file is referenced from the front matter of every spec in `docs/specs/`.** It carries the
project-specific half of a spec's build contract, so individual specs can stay about their feature.

> **Agents: read this whole file before writing code.** The repo is new (30 Sep 2026). Stack,
> commands and layout below were created by the first spec's task 1.1 and are on disk. The Traps section is not invented: every entry is
> something that broke, or was guarded against, in one of the five hand-built Typesense modules
> this plugin replaces (chiefly `~/Projects/lll/modules/typesense`).

---

## 1. Stack

| Layer | Choice |
|---|---|
| Package | `webdna/typesense-sync`, type `craft-plugin`, handle `typesense-sync` |
| Namespace | `webdna\typesensesync\` → `src/` |
| CMS | Craft CMS `^5.6` |
| Language | PHP `^8.2` (CI matrix 8.2 and 8.4) |
| Typesense client | `typesense/typesense-php` `^6.0`, on Craft's Guzzle (`Craft::createGuzzleClient()`) |
| Typesense server | **30.0 or later** (analytics rule format and reference joins as of v30) |
| Tests | Codeception 5 with Craft's `craft\test\Craft` module — `unit` and `integration` suites |
| Static analysis | PHPStan 2 level 6 via `craftcms/phpstan`, **no baseline** |
| Coding standard | ECS via `craftcms/ecs` |
| Licence | Craft License (commercial, Plugin Store) |

## 2. Commands

**The host has no PHP.** Everything runs in the test containers defined by `docker-compose.yml`
(PHP 8.2 CLI, MySQL 8.0, Typesense 30.x):

```bash
docker compose up -d mysql typesense               # services for the integration suite
docker compose run --rm php composer install
docker compose run --rm php composer check         # ecs + phpstan + both codeception suites
docker compose run --rm php composer test:unit     # codecept run unit
docker compose run --rm php composer test:integration
docker compose run --rm php composer analyse       # phpstan
docker compose run --rm php composer cs            # ecs check (cs-fix to apply)
PHP_VERSION=8.4 docker compose run --rm php composer check   # the second CI leg
docker compose run --rm php composer test:commerce  # the Commerce leg: own vendor dir, PHPStan + commerce suite
docker compose up -d typesense-semantic && docker compose run --rm php composer test:semantic
                                                    # the real-model group (TS-2): never in check or CI
```

`composer check` never installs Commerce; `test:commerce` (`tests/commerce/run.sh`) installs it
into `vendor-commerce/` from a generated `composer.commerce.json`, so the main install proves the
plugin works without it (BR-5). Run the Commerce leg on both PHP versions too. It has no lock file
(`composer update` every run), so it takes the newest Craft, Commerce and PHPStan while `vendor/`
stays on `composer.lock`: a Commerce-leg PHPStan error with no code change is a newer PHPStan
(8 Dec 2026: 2.4.0 flagged `?? [null, null]` pairs as always non-null in `Analytics`; fixed in
code). Run one suite at a time: on 8 Dec a B5 run's Commerce and real-model legs exited 125 (a
docker error, no test ran) while another `docker compose run` was going.

`validate` needs `--no-plugins`: with plugins loaded, `craftcms/plugin-installer` throws
"$from (./vendor/craftcms) and $to (/app) must be absolute paths". On PHP 8.4, `composer cs` prints
~150 `Deprecated:` lines from ECS 10's vendored React packages (`craftcms/ecs` pins ECS 10); they are
noise — PHP_CodeSniffer resets `error_reporting(E_ALL)` itself, so no `-d` flag silences them. Judge
the run by its exit code and "No errors found".

Manual testing against a real site uses a composer **path repository** pointing at this repo from a
throwaway Craft 5 install — never from LLL (see Traps).

## 3. Where things go

| What | Where |
|---|---|
| Plugin class, settings model | `src/TypesenseSync.php`, `src/models/Settings.php` |
| Config parsing models | `src/models/` |
| Services | `src/services/` (registered as components in the plugin class) |
| Queue jobs | `src/jobs/` |
| Formatter contract + base | `src/formatters/` |
| Optional-plugin knowledge (Commerce) | `src/helpers/Commerce.php` — the only place Commerce's classes are named, as strings |
| Events | `src/events/` |
| Exceptions | `src/errors/` |
| Console controllers | `src/console/controllers/` |
| CP controllers | `src/controllers/` |
| Utility, element action, Twig variable | `src/utilities/`, `src/elements/actions/`, `src/variables/` |
| CP templates | `src/templates/` |
| Translations | `src/translations/en/typesense-sync.php` |
| Copy-in examples (not autoloaded) | `examples/config/`, `examples/formatters/`, `examples/alpine/` |
| Tests | `tests/unit/`, `tests/integration/`, `tests/_craft/` (test site config) |
| Specs | `docs/specs/YYYY-MM-DD-<slug>.md` — **the spec is the plan; there is no `docs/plans/`** |

## 4. Verification

```bash
# 1. Everything
docker compose run --rm php composer check
# expect: ECS "No errors found", PHPStan "[OK] No errors", and both Codeception suites "OK (N tests, M assertions)"

# 2. No project-specific names leaked from LLL
grep -rniE 'members|marketplace|lll|legacy|goodStanding|companies|Features::' src/
# expect: no output

# 3. Composer metadata is Store-valid
docker compose run --rm php composer validate --strict --no-plugins
# expect: "./composer.json is valid"
```

## 5. Traps

### Typesense

- **Typesense binds a reference field to the *versioned* collection behind an alias, not to the
  alias.** Recreating a referenced collection alone breaks every join into it ("No reference field
  found") until the referencing collections are rebuilt too. Recreate dependants, in order, in the
  same run. **Keeping the old version does not keep the join:** a joined search names the alias
  (`$people(title)`), so the moment `people` points at `people_2` a join from a collection bound to
  `people_1` returns nothing. Build dependants against the new *physical* name (`people_2.id`) and
  swap every alias only once all are built — and expect the retrieved reference to read
  `people_2.id`, not the alias (verified on 30.0, 30 Sep 2026).
- **`typesense-php` v6 ignores `connection_timeout_seconds`.** Timeouts must be set on the Guzzle
  client handed to it, or an unreachable cluster hangs a CP request or a queue worker for the PHP
  default.
- **A scoped key's embedded parameters are readable base64.** Putting a filter in a key restricts
  what can be *fetched*; it hides nothing about the filter itself. Never embed a secret in one.
- **A scoped key is not limited by collection.** Its embedded filter and `exclude_fields` are its
  only isolation, so every key needs its own filter.
- **Never sign a scoped key with the admin key** — the derived key then inherits admin rights and is
  printed into page HTML.
- **A reindex rewrites whole documents.** Counter fields (view counts) are reset to zero unless they
  are read from the live collection first and written back.
- **A retrieved collection reports every field option filled in, and "no sorting field" as `""`**
  (30.0: `facet`, `index`, `infix`, `locale`, `optional`, `sort`, `stem`, `store`, …;
  `default_sorting_field: ""`). Compare a declaration only after `Collections::normalise()`, and
  never compare the sorting field with null, or every collection reads as changed.
- **Only "not found" means absent.** A failed read of an alias treated as a missing alias makes
  apply create an empty version and point search at it.
- **A prune that runs after a query returned nothing deletes the whole collection.** Skip the prune
  when the run built zero documents.
- **Analytics is off unless the server is started with it** (`--enable-search-analytics=true` and
  `--analytics-dir`), and **the API cannot tell you which**. Without the flags 30.0 *accepts* rules
  (`POST /analytics/rules`), lists them, answers `{"ok":true}` to events and flush, and records
  nothing; `POST /config {"enable-search-analytics":true}` answers success and changes nothing (it
  answers success to a made-up key too). Probed 5 Nov 2026, correcting the earlier "refuses every
  rule". Typesense Cloud switches it on per cluster. The test container sets both flags.
- **Analytics lands late and is rate-limited** (30.0, verified 30 Sep 2026). Whatever
  `--analytics-flush-interval` says, aggregated queries appeared after ~10 s and counters after
  ~30 s; `POST /analytics/flush` (admin) forces it, which is what the tests do. Events are capped
  per client IP (`--analytics-minute-rate-limit`, default 5 a minute) and answered "event rate
  limit reached" beyond it — harmless for real visitors, fatal for a test suite posting from one
  container, so the container raises it.
- **An analytics rule follows the alias it names.** After an alias swap the next event counted
  into the new version, so a recreate does not break a rule (verified on 30.0). `POST
  /analytics/rules` refuses a name that exists; `PUT /analytics/rules/<name>` creates or replaces
  in place. A query rule is refused until its destination collection exists. A retrieved rule
  carries keys the server filled in (`rule_tag`, `capture_search_requests`, `expand_query`), so
  compare only the declared ones.

- **A retrieved curation or synonym set item carries values the server filled in** (30.0:
  `remove_matched_tokens: false` on a curation item, `root: ""` on an all-equal synonym item). Compare
  a set only through `Rules::normaliseItem()`, or every set reads as out of step.
- **A collection cannot be created naming a curation or synonym set that does not exist** (30.0:
  "Synonym set `x` not found."), and a retrieved schema always reports `curation_sets` and
  `synonym_sets`, `[]` when nothing is linked (probed 29 Oct 2026). `Rules::ensureSets()` runs
  before every build; compare lists only through `Collections::normaliseSets()`.
- **A one-way synonym's `root` is the term that is *searched*:** `root: "nursing home", synonyms:
  ["care home"]` makes *nursing home* find *care home* and never the reverse (probed 30.0, 29 Oct 2026).
- **30.0 honours a curation rule's `synonyms: true` but leaves it out of a read; 30.2 returns it, with
  `stem: false`** (probed both, 30 Oct 2026). The test container is 30.0, so a test cannot read the
  option back: assert on `desiredSet()` and on search, and compare only through
  `Rules::countDiffering()`, which skips the key where the read lacks it.
- **A stopwords set can never be empty, and a search naming a missing one fails** (30.0, probed 5 Nov
  2026). `PUT /stopwords/<name>` with `stopwords: []` is refused ("Parameter `stopwords` is empty");
  a search, or a scoped key, naming a set that does not exist answers "Could not find the stopword
  set named `<name>`." — every search, not just ones containing a stopword. So the set must exist
  before any key can name it: an empty list is pushed as `Rules::EMPTY_STOPWORD`, one inert token,
  and `ensureSets()` makes it before every build. Deleting the set by hand breaks search until the
  next apply or save. **Since 1.2.0 every scoped key names it** (`Search::scopedKeyParams()`, BR-3),
  so a site upgrading from 1.1.0 has no working search between deploying the code and its first
  `collections/apply` — nothing else makes the set for an existing collection. The README's deploy
  step (BR-24) must say so.
- **A stopwords set reads back changed** (30.0): `GET /stopwords/<name>` wraps it as
  `{"stopwords": {"id", "stopwords": [...]}}`, the words lower case, each once, in no stable order
  (so the Stopwords form lists them alphabetically, and a test compares them canonicalised),
  and a phrase split into its words. **It is folded too** (probed 5 Nov 2026): punctuation
  stripped (`don't` → `dont`, `care-home` → `carehome`, `x.y` → `xy`), compatibility forms and
  Latin letters made ASCII (`café` → `cafe`, `straße` → `strasse`, `æble` → `aeble`, `ø` → `o`,
  `²` → `2`, `ﬁ` → `fi`), other scripts kept (`٣`). `Stopword::fold()` (NFKC + ICU `Latin-ASCII`)
  reproduces every probed pair; it is for comparing only, never storing. So nothing read from a
  30.0 set can fail BR-2. A scoped key's embedded `stopwords` beats the request's, empty or
  naming another set. **The ASCII fold depends on the set's locale** (probed 6 Nov 2026): with no
  locale or `en` it folds as above; with `fr` or `de` it keeps the accents (`café`, `école`) and
  only lower-cases (`ß` still reads `ss`). So `Stopword::fold()` is right only for an unlocalised
  or English set; compare a set in another locale on lower case alone, and show what the server
  read back rather than predicting it.
- **`StopwordSet::$words` must be given a list** (Craft model typecasting, found 6 Nov 2026): a
  textarea string assigned to it becomes a list of ONE word, newlines and all, which validation
  then refuses as "One word per entry". Split it first with `StopwordSet::normaliseWords($text)`.
- **Signing a key reads the database** (since 1.2.0, found 6 Nov 2026): the stopword pick comes
  from `typesensesync_stopwordpicks`, so 1.2 code running before its migration, or a test after
  `Install::safeDown()`, would throw on every page's key. `Search` reads a failed pick as none
  (warning logged) so search keeps working; anything new a key reads from Craft must do the same.
- **An embedded `stopwords: ''` is not "none"** (30.0, probed 6 Nov 2026): a scoped key embedding
  it, or a request sending `stopwords=`, fails every search with "Could not find the stopword set
  named ``." — unlike `preset`, where `''` means none and shuts the request out. So a key for a
  collection with no pick embeds no `stopwords` at all, and the request may then name a set for its
  own search (insights BR-3). A key embedding a real set still beats the request's `stopwords=`,
  empty or another set, in a single search and in each search of a multi-search.
- **A stopwords set's shape and PUT** (30.0, probed 6 Nov 2026): `GET /stopwords` is
  `{"stopwords": [{id, locale?, stopwords: [...]}, ...]}` — every set WITH its words, so one call
  draws a list of sets. `locale` round-trips as sent, any string (`zz-nonsense` is accepted), and is
  left out of the read when empty. **A PUT to an existing name replaces the whole set, locale
  included**: a PUT without `locale` drops the old one. A missing set is 404 "Stopword `<name>` not
  found." on GET and DELETE alike.
- **`typesense-php` 6's stopwords API is not like the set classes**: `$client->stopwords->get($name)`,
  `getAll()`, `put(['name' => $name, 'stopwords' => [...]])`, `delete($name)` — no
  `$client->stopwords[$name]`. `put()` sends `name` in the body too, which 30.0 accepts. A missing
  set is `ObjectNotFound`.
- **A preset that does not exist is silent** (30.0, probed 5 Nov 2026). A search or a scoped key
  naming a missing preset answers 200 with the server's defaults (10 per page, no sort), unlike a
  missing stopwords set, so a deleted or never-pushed preset shows only in `Presets::state()`.
  A preset changed on the server applies at once to keys already signed: a key names a preset,
  it does not copy it.
- **Precedence with a preset embedded in a scoped key** (30.0, probed 5 Nov 2026): a parameter the
  request sends (`per_page`, `sort_by`, `query_by`) overrides the preset's value for it (BR-10);
  a parameter embedded in the key itself beats the request; and the key's embedded `preset` beats
  the request's `preset=`, whether that names another preset or is empty. **A key that embeds no
  `preset` lets the request choose one**, so every key embeds it, `""` when the collection has
  none — an embedded empty preset also shuts the request's out. In a multi-search the embedded
  preset applies to each search, and a search's own `per_page` still overrides it.
- **30.0 accepts any preset value**: `q`, `filter_by`, `collection`, `searches`, `value: []` are all
  stored, and only a missing `value` is refused ("Parameter `value` is required."). BR-9's checks are
  the plugin's alone (`CollectionConfig::presetProblems()`). A preset's `filter_by` is ANDed with
  the key's (it narrows, never widens), and a value reads back exactly as sent — `"5"` stays a
  string, keys sorted — so compare only through `Presets::matches()`.
- **`typesense-php` 6's presets API**: `$client->presets->retrieve()` (`{presets: [{name, value}]}`),
  `upsert($name, ['value' => …])`, `$client->presets[$name]->retrieve()` / `->delete()`; a missing
  preset is a 404 "Not found.".
- **An analytics rule needs both its collections to exist first** (30.0, probed 5 Nov 2026): a PUT
  naming a searched collection that does not exist is refused ("Collection <name> does not exist"),
  and one whose destination does not exist is refused ("Destination collection does not exist").
  So the destination is always created before its rule, and a rule waits for its collection to be
  live (`Analytics::apply()` reports it `blocked`; `ensureInsights()` skips it quietly).

**Embedding fields (semantic search spec P1, probed on 30.0 by curl, 6 Nov 2026; provider route through
an OpenAI-compatible stub that logged every call, built-in route on `ts/all-MiniLM-L12-v2` and `ts/e5-small`).**

- **Never add an embed field to a live collection by alter** (P1 a). The PATCH does embed every existing
  document itself, synchronously inside the request (2,000 docs: provider calls of 200 then 50 inputs,
  several at once), search keeps answering, and writes queue until it ends. But: **a provider failing
  partway answers 200 and adds the field anyway**, leaving most documents with no vector (5 of 20
  sampled had one), after retrying quietly (32 calls); and **a re-added field reuses whatever vector a
  document still stores under that name, even another model's**: dropping the field leaves every
  document's old vector stored, and re-adding it with a *different* model embedded only the 1,601
  documents that had none. Add the field by rebuilding.
- **Dropped vectors stay in the documents** until each is rewritten: `GET /documents/<id>` still shows
  them, but search hits never do, with or without `exclude_fields`. A search-only scoped key cannot
  GET by id, so switching off by drop leaks nothing to the browser.
- **`model_config.api_key` reads back masked**: the first five characters kept and every other character
  starred, length kept (`stub-key-abc…1234` → `stub-` + 34 stars), in `GET /collections/<n>`, the
  collection list and the PATCH response alike (P1 b). It can never be compared, and it gives away
  five characters and the length.
- **The provider key leaks in clear in three places the read-back does not cover**: a refused create
  or alter quotes the provider's message (`OpenAI API error: Incorrect API key provided: <the whole
  key>` from a provider that echoes it); a document whose embedding failed comes back with an
  `embedding_error` carrying the provider's message *and* the request (its input text and URL); and
  **Typesense's own server log prints every schema change with the key in clear** (`collection.cpp …
  Schema changes: {… "api_key":"<key>" …}`). The first two reach the plugin and must pass its scrubber;
  the third is the server operator's, and the README says so.
- **A key-rotation PATCH is broken on 30.0; rotate with one PATCH that drops and re-adds** (P1 d).
  PATCHing the same embed declaration with only a new `api_key` is accepted unchecked (a wrong key
  too), re-embeds nothing (no provider call), and the next write uses the new key, but **every search
  needing the embedder then fails "Text embedder was not found."** until the server restarts, and
  **after a restart the embedder uses the original key while the read-back shows the new one**. Any
  other change without a drop is refused ("Field `embedding` is already part of the schema: To change
  this field, drop it first before adding it back to the schema."), model and URL included. **One
  PATCH with `{"name":"embedding","drop":true}` followed by the full new declaration works**: atomic
  (a wrong key is refused with the provider's message and leaves the old field and key in place),
  validated by the server (one provider call), every stored vector reused (one call for 2,000 docs),
  and the new key survives a restart. It reuses vectors whatever the model, so it is a rotation only
  when everything but the key is unchanged.
- **Provider calls on 30.0 are not a fixed count** (semantic search 3.3, 9 Nov 2026, observed on
  the stub, cause not traced). On a server that had not restarted, a write and a search of texts an
  earlier run had embedded ("Hopper", in a new collection) made **no** provider call, which looks
  like a server-wide cache of remote embeddings by text. The server checks a field's key by
  embedding its own text, `"typesense"`, and the same drop-and-add made 1 call after a restart, 0 on
  the next run, and 2 on later runs. **A test counting provider calls uses texts the server has
  never embedded** (random words), and asserts *which* texts were sent rather than how many checks
  there were. The same applies to the mutated plain PATCH: once
  it has broken the embedder ("Text embedder was not found."), restart the test container.
- **A scoped key embedding only `vector_query` fails every search whose request names its own
  `query_by` without the embedding field** ("Vector query could not find any embedded fields.") (P1 c).
  So the key must embed `query_by` with the embedding field in it. With it embedded, the key's
  `query_by`, `query_by_weights`, `prefix`, `exclude_fields` and `vector_query` (alpha, threshold) all
  beat the request's, in a single search and in each search of a multi-search; a request's
  `include_fields=embedding` cannot bring the vector back. A key that does not embed `vector_query`
  lets the request set its own alpha.
- **A meaning key depends on the LIVE schema, not the declaration** (semantic search 4.1, 9 Nov
  2026). Declared but not yet rebuilt, the collection has no `embedding`, and a key blending on it
  fails every search, so `Search` blends only once the live version has the field, and reads
  remote-or-built-in from that field. The read is cached under `Search::LIVE_MEANING_TAG`
  (300 s; a failed read is "no field" for 60 s) and forgotten by `Search::forgetLiveMeaning()` after
  every create, alter and alias swap the plugin makes. **Anything new that changes a live schema or
  moves an alias must call it**, or keys go on blending (or not) on the old version for up to five
  minutes. A schema changed outside the plugin is picked up only by the TTL.
- **`Collections::apply()` does not push presets**; the console's `collections/apply` does, through
  `Presets::apply()`. A missing preset is silent (above), so a service-level test that relies on a
  preset's `per_page` must push it itself.
- **A provider (remote) model refuses prefix search on the embedding field**: "Prefix search is not
  supported for remote embedders. Please set `prefix=false` …". A blanket `prefix=false` kills prefix
  matching on the word fields too (text_match 0), so give `prefix` per `query_by` field, `false` for
  the embedding (`true,true,false`). A built-in model needs no `prefix` at all.
- **A key that searches the embedding field fails on a collection without one**: "Field `embedding`
  does not have a vector query index." In a multi-search only that search fails.
- **`distance_threshold` drops only matches that come from meaning.** A document matched by its words
  stays even when its vector is farther than the threshold (it shows no `vector_distance`), so a
  threshold never hides an exact title; nonsense with no word match finds nothing (L12 at 0.8 on four
  pages: "asdf qwerty" no hits, four without the threshold; "somewhere quiet to read" → The library
  garden first).
- **A retrieved embed field gains `num_dim`, `hnsw_params: {M: 16, ef_construction: 200}` and
  `vec_dist: "cosine"`**, besides the usual field options (P1 g). `model_config` reads back as sent
  (`indexing_prefix` / `query_prefix` too, `""` when sent empty, absent when not sent); a field added
  by alter reads back exactly like one created whole (only the PATCH *response* adds
  `async_reference`, `cascade_delete`, `nested`, `nested_array` and an empty field-level
  `model_config`). A declared `num_dim` is silently replaced by the model's (16 → 384). `embed.from`
  naming an `int32` field is refused by the server ("Property `embed.from` can only refer to string,
  string array or image (for supported models) fields."). A document whose source fields are empty
  still gets a vector.
- **Refusals while creating an embed field** (P1 f): a refused key, an unknown provider model and an
  unreachable provider all answer **400 `OpenAI API error: <provider's message>`** (the stub's 401 and
  404 are not passed through): the key → the provider's own wording (OpenAI: "Incorrect API key
  provided"); unknown model → "The model `x` does not exist"; a closed port → `OpenAI API error: `
  and nothing after; an unresolvable host → `OpenAI API error: {"message": "Bad request."}`. A missing
  `api_key` → "Property `embed.model_config.api_key is missing or is not a string.". Built-in: an
  unknown `ts/` model → **404 "Model not found"**; an unknown namespace (`vertex/x`) → "Model file not
  found". A refused create leaves nothing behind. Creating a provider field costs one validation call
  (input `"typesense"`).
- **Embedding failures during an import are per document, inside an HTTP 200**: `success: false`,
  `code` 500 (provider error), 408 (`"API timeout."`) or the provider's, with `embedding_error`; the
  documents that embedded stay. Typesense batches remote calls itself (200 inputs by default) and
  honours the import parameters `remote_embedding_batch_size`, `remote_embedding_timeout_ms` and
  `remote_embedding_num_tries`.
- **A client timing out an import does not stop it** (semantic search 3.2, TN-7, 9 Nov 2026): the
  server goes on embedding the batch, and a delete of that collection waits behind it. A cleanup
  delete on the ordinary request timeout then times out and leaves the version behind, so delete a
  meaning collection's unfinished version through the import client (120 s).
- **A client timing out a create does not stop it either, and a retry resends the same name**
  (semantic search 6.2, craft5, 2 Dec 2026). On a fresh server the first create of a built-in
  model's field (download plus load) outlasted the request timeout; typesense-php retried, the retry
  was answered "A collection with name `x` already exists", and the first create then finished with
  nothing deleting it. Send any create that may load a model through the import client (no
  retries), and treat a timed-out one as still running: on the test server a delete sent meanwhile
  waited behind the create and removed it.
- **The built-in model memory check reads the whole host, never a container's limit** (P1 e). It
  refuses (400 "Memory required to load the model exceeds free memory available.") when *used RAM +
  used swap* (`sysinfo()`, less jemalloc's unused reserve) + 1.15 × the model file reaches total RAM
  (`embedder_manager.cpp` 153-162, v30.0). On a Docker VM shared with other containers and deep in swap
  it refused a 128 MB model at a 4 GB container limit (used 21.3 GB "of" 12.6 GB);
  `TYPESENSE_SKIP_MEM_CHECK=1` turns it off. **Below the real floor in a memory-limited container there
  is no refusal: the whole server is OOM-killed (exit 137)**, every collection's search with it.
- **A built-in model's floor is about 320 MB for an otherwise empty server** (P1 e, 6 Nov 2026, swap
  off): `ts/all-MiniLM-L12-v2` was OOM-killed loading at 256 MB and ran at 320 MB; `ts/e5-small` loaded
  at 256 MB, died on its first import, and ran at 320 MB. Loaded on an idle server L12 added ~190 MB and
  e5-small ~160 MB (both 128 MB files, 384 dimensions, `/data/models/ts_<name>`); both loaded with
  1,000 docs of ~200 words peaked at 588 MB. A collection's own data comes on top.
- **Built-in embedding throughput on CPU is about 13 documents a second** (P1 f): 2.5-6 s per import
  batch of 50 docs of ~200 words, both models alike (10 CPUs on a shared, swapping VM: a floor, not a
  promise). The first hybrid search after a model loads takes 0.1 s (L12) to 1 s (e5-small); later ones
  4-73 ms on 1,000 docs, against 4-10 ms word-only.

### Tooling

- **Craft 5's `TestSetup::configureCraft()` needs `CRAFT_ROOT_PATH` and `CRAFT_TESTS_PATH` defined,
  and every `CRAFT_*_PATH` directory to exist** (it `realpath()`s them). Older webdna harnesses
  (spam-blocker) omit both and fail with "Undefined constant".
- **Codeception 5 reads `bootstrap:` at the top level of `codeception.yml`.** Under `settings:` it is
  silently ignored and Craft's constants are never defined.
- **Codecept "redirects" itself to the vendor dir named in composer.json** ("Redirecting to
  Composer-installed version in vendor/codeception"). Run from `vendor-commerce/` it silently
  switches to the main install, which has no Commerce ("No plugin exists with the handle
  commerce"); the Commerce leg passes `--no-redirect`.
- **The two legs disagree about Commerce's classes.** Without Commerce, PHPStan rejects a
  `@var class-string` on Commerce's class name; with it, the loadability check reads as always
  true. `Commerce::productClass()` narrows with `is_subclass_of()`, and only the Commerce leg's
  config ignores its two "always true" identifiers.
- **In the Commerce harness, a variant set with `setVariants()` on a new product is not saved**
  (Commerce 5.7: the variant has no id and no errors). The product then has no default
  variant, so price and SKU read null. A test needing variant data saves the `Variant` itself
  (`ownerId` and `primaryOwnerId` = the product), then re-saves the product.
- **The examples are autoloaded only in dev** (`autoload-dev`: `modules\search\formatters\` →
  `examples/formatters/`). The tests and PHPStan load them, and a site never does. Load an example
  config with `tests/Support/Examples.php`, never a copy in a fixture.
- **Under the Craft test harness, `Craft::getLogger()` is Codeception's Yii2 `Logger`**, which
  keeps only its last five lines, as formatted text, and nothing in `->messages`. To assert a log
  line, swap in a plain `yii\log\Logger(['flushInterval' => 0])` with `Craft::setLogger()` for
  the call and restore it after (unit `SyncTest::logged()`).
- **A committed race between two connections cannot be staged in the integration suite.**
  `codeception.yml` has `transaction: true`, and the Yii2 module gives every Yii connection to the
  test database ONE shared PDO inside the test's transaction (a cloned `Connection` writes inside
  it, and its row is rolled back with the test's savepoint). A bare `new PDO(...)` is outside it,
  but blocks on the test's own gap locks (`_before`'s table-wide `Db::delete`: "Lock wait timeout
  exceeded") and, under REPEATABLE READ, the test could not see its row anyway. Stage the
  collision on the same connection from an `EVENT_BEFORE_INSERT` handler, which still drives
  "validation passed, then the unique key refused" (`RulesControllerTest`, TN-15).
- **`craftcms/phpstan` does not require PHPStan** — it only suggests it. `phpstan/phpstan` is its
  own dev requirement.

### Craft

- **Destructive element handlers must skip drafts and revisions.** A CP save hard-deletes its
  provisional draft, which fires the same delete event as a real delete; unguarded, that deleted
  real content in LLL.
- **User status changes write the `users` table without saving the element.** Activate, suspend,
  lock, unlock and group assignment fire no save event, so an index fed only by saves goes stale.
- **A bulk resave sets `resaving`**, and syncing on it queues one job per element. Skip it; a full
  reindex is the tool for that.
- **Nested entries (Matrix) have no section.** Resolving them as sources indexes fragments of pages.
- **Absolute URLs in documents break multi-environment clusters.** One Typesense cluster commonly
  serves every environment; store root-relative URLs.
- **Craft applies `config/<handle>.php` over the plugin's Settings model and silently drops an
  unknown key** (`Plugins::createPlugin()` → `setAttributes($settings, false)`; verified in Craft 5,
  30 Sep 2026). A typo'd key simply does nothing, so `Settings::getProblems()` names unknown keys
  itself — at the top level and inside every collection, source and override. A new config key
  must be added to the model's property list or the matching `KEYS` constant, or it is reported.
- **A CP settings save writes only the posted keys** (`toArray(array_keys($posted))`), and a
  crafted POST can name any attribute. `Settings::fields()` leaves `collections`, `sources` and
  `analytics` out, which is what keeps them out of project config.
- **Craft's queue runs a job once unless it implements `RetryableJobInterface`** (yii2-queue
  `attempts` defaults to 1). A retryable job that throws stays reserved and is picked up again
  only after its TTR expires, so the TTR is the retry backoff.
- **A static or page cache that outlives a scoped key's TTL** serves an expired key and search
  silently fails for anonymous visitors.
- **Craft's editable table writes a text cell into its `<textarea>` unescaped** (`editableTable.twig`
  passes `html: value` to `tag()`; its visible preview div escapes). A value containing
  `</textarea>` breaks out of the field (verified Craft 5, 6 Nov 2026, insights task 4.2). Hand the
  table each value as `Template::raw(Html::encode($value))`: the preview prints it once, the
  textarea gets it encoded (`SynonymsController::wordRows()`). Plain `|e` double-escapes the preview.
- **Craft draws no tab strip for a single tab.** A page whose user may see only one tab shows
  none; assert on the page's content, not on the tab link.
- **`cpUrl()` writes the path two ways** (insights task 1.9, 6 Nov 2026): with
  `omitScriptNameInUrls` it appends the path raw, otherwise it puts it in `?p=` and query-encodes
  it. A path segment from outside (a stopword set's name) must be `rawurlencode()`d in the first
  case and left alone in the second, or `%20` arrives as `%2520`
  (`StopwordsController::editUrl()`). A `?` in it cannot survive `?p=` at all. In a test, a
  `new Request(['pathInfo' => …])` skips Yii's path decoding, so give it the decoded path.
- **`{% js %}` is not in a template's rendered string**: an admin table's `tableData` is checked in
  the response's template variables, not the HTML.

## 6. Working conventions

- **Commit, never push.** Sam pushes and owns the GitHub repo, Packagist and the Plugin Store
  listing. The repo has no remote until Sam creates one.
- One spec task per session; tick the spec, commit, then hand over.
- **Do not touch `~/Projects/lll` from this repo's work.** LLL adopting the plugin is a separate,
  later piece of work; reading it for reference is fine.
