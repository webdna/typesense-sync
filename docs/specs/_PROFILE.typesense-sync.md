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
```

`composer check` never installs Commerce; `test:commerce` (`tests/commerce/run.sh`) installs it
into `vendor-commerce/` from a generated `composer.commerce.json`, so the main install proves the
plugin works without it (BR-5). Run the Commerce leg on both PHP versions too.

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
