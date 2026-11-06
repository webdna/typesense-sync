---
spec: Semantic search
slug: semantic-search
status: approved
version: 1.0
date: 2026-11-06
author: Claude, with Sam Birch
client: webdna (Plugin Store product); first site St Monica Trust
approver: Sam Birch
profile: _PROFILE.typesense-sync.md
related: [_scope/semantic-search.md, 2026-09-30-typesense-sync.md, 2026-10-29-typesense-rules.md, 2026-11-05-search-insights.md]
---

# Semantic search

> **Status:** approved (Sam, 6 Nov 2026) - **Version:** 1.0 - **Profile:** `_PROFILE.typesense-sync.md` - **Release:** 1.3.0
> A visitor who searches in their own words finds the page they meant even when it shares none of
> those words, while a search for a page's exact title still puts that page first.

---

## 1. How it works

A developer switches a collection to **search by meaning** with one setting: which of its text
fields the meaning is read from, and which model reads it. From then on every search the plugin
signs for that collection blends two searches into one list, the existing word search and a search
by meaning. "Somewhere quiet to read" finds the library garden page. "Library garden" still puts
the library garden page first, because word matches carry most of the weight. The site's search
code does not change: the blend travels inside the search key the plugin already hands the page,
so it applies whatever the page's own script asks for.

The meaning of each page is worked out by Typesense itself when the page is indexed, using one of
two kinds of **model**. A **built-in model** runs on the Typesense server: no outside service and no
fee per page, but the server needs more memory. A **provider** such as OpenAI is called over the
internet: the server stays small, but each indexed page and each search costs a small fee to the
provider, on the site owner's own account. The plugin supports both. St Monica Trust, the first
site, uses a built-in model.

Switching on, or changing the model or the fields, means every page's meaning must be worked out
again. The plugin does this with its existing safe rebuild: a new copy of the collection is built
beside the live one, and search moves to it only when it is complete, with joins, synonyms and
rules carried across. Before building anything it checks the server can actually do it, with a
one-page trial. A refused provider key or a server without enough memory is reported in plain
words, and live search is left untouched.

Meaning search always finds a *nearest* page, even for nonsense. Left alone, that would make
"asdf" return results and would empty 1.2's list of searches that found nothing without anything
having improved. So weak matches are cut off by a **threshold**. Each built-in model ships with a
threshold tuned against real failed searches, and a developer can change it.

**Rejected:** declaring Typesense's own embedding field by hand in the collection's `schema` (less
plugin code, but every site would need Typesense's vocabulary, and the plugin could neither
validate nor redact it). Putting the blend in **presets** (a site that sends its own field list,
as the bundled example does, would silently lose it). Leaving the blend to the site's own search
script (breaks "no change to its code").

**Vocabulary**

| Term | Means |
|---|---|
| Search by meaning | Finding pages by what the words mean rather than which words they are. Typesense calls it semantic or vector search. |
| Meaning field | The extra field Typesense fills with each page's meaning. The plugin names it `embedding`, and visitors never see it. |
| Model | What turns text into meaning: a built-in model on the Typesense server, or a provider's over the internet. |
| Blend | One result list from word search and meaning search together. The **weight** says how much meaning counts (0 to 1, default 0.3). |
| Threshold | How close a page's meaning must be to the search to count as a match. Weaker matches are left out. |
| Trial | The plugin's one-page test build, run before any real build, to catch a refused key or too little memory. |

---

## 2. Scope

**In scope**

- A `semantic` setting per collection: source fields, model, the provider's key and address from
  the environment, the weight and the threshold.
- Blended search through every scoped key the plugin signs, with the meaning field never sent to
  the browser.
- Spotting a change of model or source fields, and rebuilding through the existing versioned rebuild.
  Switching off removes the field without a rebuild.
- The trial before any build that adds or changes a meaning field, with plain-language errors.
- The provider key kept out of everything the plugin prints, logs or shows.
- The utility and `collections/status` showing which collections search by meaning, and with what.
- Tuned thresholds for the built-in models, from St Monica's real failed searches.
- README guidance on memory, cost, and what each save costs. An example config. The CHANGELOG and
  the store listing.

**Out of scope**

| Not doing | Why |
|---|---|
| Image and voice search | The same machinery, but no site needs them. |
| Written answers to questions (conversational search) | A provider call per answer: a far larger cost and accuracy commitment. Its own scope note if wanted. |
| Turning a sentence into filters (natural-language search) | Same reason. |
| Choosing or tuning a model for a site | The plugin supports the models. Picking one is the site's decision; the README recommends. |
| Hosting a model service, or custom ONNX models | Built-in models or a provider only. |
| Google, Vertex and Azure providers | OpenAI and OpenAI-compatible addresses cover the known need. Others are a config passthrough later if asked. |
| Falling back to word search when a provider is down | Typesense fails the search, and the key fixes the blend, so the page cannot drop it. A built-in model has no outside dependency, and the README says so. |
| A per-search weight or threshold from the page | The key fixes both (BR-9). A site wanting several blends declares them as separate keys later. |
| Showing the weight or threshold in the CP as editable | Config-file only, like every collection setting. |

**Later**

- Per-preset weights (several blends on one collection).
- A provider fallback to word search, if Typesense gains one.
- "Similar pages" (a page's own meaning as the search).

---

## 3. User journeys

**Who this is for**

| Group | What they get |
|---|---|
| Site visitors | Fewer searches that find nothing when they use their own words. |
| Developers | One setting per collection. The rebuild, the trial and the key handling are done for them. |
| Whoever pays for the server or provider | More server memory (built-in) or a fee per indexed page, per saved page and per search (provider). A full rebuild re-pays for every page. |
| Editors | Nothing to do. Insights (1.2) keeps telling them what still finds nothing. |
| Whoever runs deploys | A rebuild to run once per collection when it is switched on, and again when its model or fields change. |

**1. Switching it on**
   1. The developer adds `semantic` to a collection in the config file, naming the source fields and
      a model, and deploys.
   2. The deploy's `collections/apply` reports the collection as needing a rebuild ("meaning settings
      changed"), or adds the field in place if the server can do that safely (BR-6).
   3. The developer runs the rebuild, from the utility or `collections/recreate`. The trial passes,
      the new copy builds with every page's meaning, and search moves to it.
   4. The utility shows the collection as searching by meaning, with its model and fields.

**2. Searching in your own words**
   1. A visitor types "somewhere quiet to read" into the site's existing search box.
   2. The library garden page is in the results, though it contains none of those words.
   3. They type "library garden", and that page is first.
   4. They type "asdf", and the search finds nothing, as before.

**3. A refused key or a small server**
   1. The developer switches on a provider model with a mistyped key, or a built-in model on a small
      server, and runs the rebuild.
   2. The trial fails. The utility (or console) says which, in plain words, with the key masked.
   3. Live search carries on unchanged. Nothing new is left on the server.

**4. Changing the model**
   1. The developer changes the model or the source fields and deploys.
   2. `apply` reports the collection needs a rebuild and says why. Search keeps working on the
      old meaning until the rebuild is run.

**5. Switching it off**
   1. The developer removes `semantic` and deploys. `apply` drops the meaning field in place.
   2. The very next key signed is word-only. No rebuild is needed.

**First run - the empty state.** A collection without `semantic` behaves exactly as in 1.2. The
utility shows no meaning line for it, and its keys carry nothing new. A site upgrading to 1.3.0
with no `semantic` anywhere sees no change at all.

---

## 4. Data model

No new storage. The `semantic` setting lives in the config file. The meaning field lives in
Typesense, which fills it. The plugin never sends a vector and never stores one in Craft.

**Why this shape.** The meaning is derived from the source fields by the server at index time, so
storing it in Craft would be a second copy that can only go stale. The whole setting is
config-file-only, like the rest of a collection's declaration, which keeps a provider key out of
project config.

**The `semantic` key** (inside a collection's config)

| Key | Type | Notes |
|---|---|---|
| `from` | list of field names | Required, non-empty. The order matters: Typesense joins them in this order. |
| `model` | string | Required. `ts/<name>` = built-in; `openai/<name>` = OpenAI or OpenAI-compatible. |
| `apiKey` | string, `$ENV` reference | Required for a provider model, refused for a built-in one. |
| `url` | string or `$ENV` reference | Optional. An OpenAI-compatible address. Only with an `openai/` model. |
| `indexingPrefix`, `queryPrefix` | string | Optional. Passed through, for models that want them (the e5 family). |
| `weight` | float, 0 to 1 | Default 0.3, Typesense's own. |
| `distanceThreshold` | float, 0 to 2, or null | Default: the plugin's tuned value for a built-in model (BR-12), none for a provider. |

**States** (of a collection's meaning, as the utility shows it)

| From | Event | To | Side effects |
|---|---|---|---|
| Word only | `semantic` declared, deployed | Needs rebuild (or Added in place, BR-6) | `apply` reports it. Search is unchanged until the rebuild. |
| Needs rebuild | Rebuild: trial passes, build completes | By meaning | Alias swapped, old version dropped (existing behaviour). |
| Needs rebuild | Trial or build fails | Needs rebuild | Message shown. Nothing live changes; new version deleted. |
| By meaning | model / from / url / prefixes changed | Needs rebuild | Keys still blend on the old meaning field until rebuilt. |
| By meaning | weight / threshold changed | By meaning | No rebuild. The next key signed carries the new values. |
| By meaning | `semantic` removed, `apply` | Word only | Field dropped in place. |

---

## 5. Rules

| # | Rule |
|---|---|
| BR-1 | **The `semantic` key** is a new collection key (`CollectionConfig::KEYS`) with the keys in §4 and no others. An unknown key inside it is a problem, named, like every other config key. `from` must be non-empty. `model` must start `ts/` or `openai/`. `weight` must be within 0-1 and `distanceThreshold` within 0-2. Each failure is a `getProblems()` line naming the collection and the key. |
| BR-2 | **The meaning field is named `embedding` and is the plugin's.** A formatter or the collection's `schema` declaring a field of that name is a problem. Every `from` field must be among the collection's desired fields with type `string` or `string[]`; otherwise a problem names it. |
| BR-3 | **A provider key comes from the environment.** `apiKey` must be a `$VAR` reference. A literal value is a problem ("Put the key in the environment and refer to it as $NAME"). A built-in model given an `apiKey` or `url` is a problem. |
| BR-4 | **The resolved provider key is never printed.** Not in `apply --dry-run`'s schema, the utility, console output, a log line, an exception message, a diff, or an event the plugin fires for display. Wherever a schema or a Typesense message passes to output, it goes through one scrubber that replaces every resolved `semantic` key with `••••` and its last four characters (`Settings::getMaskedApiKey()`'s form). The utility and status show the `$VAR` name, never a value. The key is sent only in the schema sent to Typesense. |
| BR-5 | **Comparing a live meaning field.** `Collections::normalise()` and `Settings::comparableField()` carry `embed.from` (order kept), `model_config.model_name`, `url`, `indexing_prefix` and `query_prefix`. They never carry `api_key`, whatever the server reads back (P1 decides whether it is masked). Any other value the server fills in is dropped before comparing, after the profile's "a retrieved collection reports every option filled in" trap. |
| BR-6 | **What needs a rebuild.** A difference in anything BR-5 compares is `needsRecreate`, with the reason "meaning settings changed (<what>)". Adding `semantic` to a live collection is an **alter** (the field added in place, no reindex) only if P1 shows the server embeds the existing documents itself without blocking search. Otherwise it is `needsRecreate` with the reason "meaning field added". Removing `semantic` is always an alter that drops the field. `weight` and `distanceThreshold` never touch the schema. |
| BR-7 | **A key rotation is not a schema change** (BR-5 cannot see it). A rotated provider key reaches the server through `collections/apply --collection=<h> --semantic-key`, which re-sends the field's whole `embed` declaration via the PATCH Typesense documents for key updates. That is only if P1 shows the PATCH does not re-embed every document; otherwise rotation is a rebuild, and the README says so. |
| BR-8 | **The trial.** Before any create, recreate or alter that adds or changes a meaning field, the plugin creates `<prefix>_semantic_trial_<random>` with the field, imports one document built from the collection's first source element, and deletes the collection, always, even on failure. A refusal stops the run before anything else is created. The scrubbed message (BR-4) is classified into one of four sentences: "The provider refused the key", "The model is not known to the server", "The server does not have enough memory for this model", "The provider could not be reached". Anything else is passed through, scrubbed, after "Typesense refused the meaning field:". The console exits 1; the utility shows it as an error. |
| BR-9 | **The blend is in the key.** Every scoped key the plugin signs for a semantic collection embeds a `vector_query` of `embedding:([], alpha: <weight>[, distance_threshold: <t>])` and makes `embedding` part of the search's fields, so a page's own `query_by` cannot leave meaning out. **Mechanism by P1:** if Typesense honours an embedded `vector_query` while the request supplies `query_by` without `embedding`, the key embeds only that. Otherwise the key also embeds `query_by` (the key's preset's `query_by` plus `embedding`) with matching `query_by_weights` (the preset's plus one weight equal to its lowest), a page's own `query_by` is ignored for that collection, the README says so in its search section, and a semantic collection whose `search.preset` has no `query_by` is a problem. The page's own `vector_query` never overrides the key's. |
| BR-10 | **Vectors never reach the browser.** Every key for a semantic collection embeds `exclude_fields` containing `embedding`, merged with the collection's own `search.excludeFields` and the caller's. A search response from such a key carries no `embedding` value. |
| BR-11 | **The weight** is `semantic.weight`, default 0.3, embedded as the `alpha` in BR-9. It is not read from a preset or the request. |
| BR-12 | **The threshold.** A built-in model has a plugin default in one table (`Semantic::THRESHOLDS`, model name → distance), set in task 6.1 from St Monica's replay. A built-in model missing from the table, or any provider model, has no default. A semantic collection with no effective threshold gets a warning (not a problem): "searches will always find something; set semantic.distanceThreshold". `distanceThreshold: null` set explicitly silences the warning. |
| BR-13 | **Indexing a semantic collection is slower, so its imports are smaller and wait longer.** Imports into a collection with a meaning field use the batch size and request timeout P1 measures (provisionally 50 documents and 120 s). The timeout is set on the Guzzle request, never `connection_timeout_seconds` (profile trap). A timed-out batch is a failed batch under the existing rules: a recreate deletes its new version, and a sync retries. |
| BR-14 | **Joins, links, picks, presets and counters survive.** Switching on, changing and switching off go through the existing apply and recreate paths unchanged: dependants rebuilt in order, set links carried, the stopword pick kept, counters read back before the swap. No new path builds a collection. |
| BR-15 | **The utility and `collections/status`** show, per semantic collection, one line: "Searches by meaning: <model>, from <fields> (weight <w>, threshold <t or 'none'>)". If the provider key is in use, they add "key $NAME". A collection needing a rebuild for meaning shows the BR-6 reason, in the existing needs-rebuild style. A collection without `semantic` shows nothing new. |
| BR-16 | **Insights are unchanged.** A blended search that returns no hit is a search that found nothing, exactly as today. BR-12's threshold is what keeps that list meaningful. The README's insights section says so. |
| BR-17 | **No outside call is added by the plugin.** The server calls the provider. The plugin's own requests stay with Typesense. A provider outage fails blended searches for that collection (Typesense's behaviour), and the README says so beside the choice of model. |

**Non-functional**

- Server floor stays Typesense 30.0. P1 records the memory a built-in model needs on 30.0, and the
  README states it with the date it was measured.
- A provider model costs per indexed document, per saved element (a save re-indexes it), per search
  and per rebuild. The README states that sentence plainly, without prices, which belong to the provider.
- The scoped key stays readable base64 (profile trap). It carries the weight and threshold, never a
  secret.

---

## 6. Interfaces

No new routes or screens. The surface is the config key (§4), two outputs and one console option.

| Surface | New or reuse | Notes |
|---|---|---|
| `semantic` collection key | New | §4, BR-1 to BR-3. |
| `collections/apply` / `recreate` / `status` | Reuse | Trial (BR-8), reasons (BR-6), status line (BR-15). New option `--semantic-key` on apply (BR-7). |
| `setup` | Reuse | Runs the trial through its create step, so it is covered with no change of its own. |
| Utility, collection rows | Reuse | BR-15 line; BR-8 errors in the existing error style. |
| `craft.typesense.searchConfig()` | Reuse | Same signature. The key it signs carries BR-9 and BR-10. |
| `examples/config/semantic.php` | New | Copy-in example: one built-in, one provider (commented). |

**Design source.** None supplied. The utility line extends the existing collection rows' pattern.

**Copy ownership.** Claude drafts every sentence above (status line, the four trial sentences,
warnings, README); Sam approves at the 6.2 review, as for 1.2.

---

## 7. Test plan

### Client-verified criteria

| # | Given / When / Then | Proved by |
|---|---|---|
| AC-1 | Given a collection searching by meaning, when a visitor searches with words found on no page but meaning one page, then that page is in the results. | TS-2 |
| AC-2 | Given the same collection, when a visitor searches a page's exact title, then that page is first. | TS-2 |
| AC-3 | Given the same collection, when a visitor searches nonsense, then the search finds nothing. | TS-2 |
| AC-4 | Given a collection with a join, synonyms and a rule, when a developer switches meaning on and rebuilds, then search uses meaning with no change to the site's search code, and the join, synonyms and rule still work. | TS-1 |
| AC-5 | Given a refused provider key or a server without the memory, when the developer rebuilds, then they are told which in plain words, the key does not appear in full, and live search is unchanged. | TS-3 |
| AC-6 | Given a collection searching by meaning, when a developer opens the utility or runs status, then they see its model, fields, weight and threshold, and never the key. | TS-1, TS-3 |
| AC-7 | Given St Monica's 20 most frequent searches that found nothing, when each is run before and after on a copy of their collection, then Sam judges most of them improved, and none of their 20 most frequent successful searches got worse. | TS-5 |

### Test data and preconditions

- **Stub embedder** (to make): an OpenAI-compatible service in `docker-compose.yml` (`embedder`)
  returning deterministic vectors (a hashed bag of words) and answering 401 to a key other than
  `stub-key`. It lets the integration suite exercise the provider route, the key scrubbing and the
  refusals without a model download or a real account.
- **Real-model Typesense** (to make): a `typesense-semantic` service with the memory P1 measures,
  used only by the `real-model` group. It caches the model download in a volume.
- **Meaning fixture** (to make): eight pages, including "The library garden" (text about benches,
  shade and reading, never "quiet"), so AC-1 to AC-3 have a known answer.
- **craft5 sandbox** (exists): the browser pass, as "Harbour & Co".
- **St Monica content and searches** (owed, Appendix A): a copy of one collection's documents and
  their Insights top-20 lists.

### Scenarios

**TS-1 - Switching on keeps everything else** - *covers AC-4, AC-6, BR-5, BR-6, BR-9, BR-10, BR-14, BR-15* - Type: integration (stub embedder)

| # | Step | Expected |
|---|---|---|
| 1 | Declare `people` and `articles` (joined), a synonym set and a rule on `articles`; apply; index. | Both live; a joined search returns author names. |
| 2 | Add `semantic` to `articles` (stub model); run `apply --dry-run`. | Reported per BR-6. The printed schema shows the key masked. |
| 3 | Recreate `articles`. | New version built; alias swapped; sets still linked; joined search still returns authors. |
| 4 | Sign a key with `searchConfig('articles')`; search with only `q` and the request's own `query_by=title`. | The response has a `vector_distance` on hits and no `embedding` value. |
| 5 | Run `collections/status`; render the utility. | Both show the BR-15 line with "key $TYPESENSE_TEST_EMBED_KEY", and the value appears nowhere. |
| 6 | Run `apply` again. | Up to date: no change reported. |

*Success criterion: steps 3-6 all as expected with nothing re-declared by the test.*

**TS-2 - Meaning, exact titles and nonsense** - *covers AC-1, AC-2, AC-3, BR-9, BR-11, BR-12* - Type: integration, `real-model` group (built-in model)

| # | Step | Expected |
|---|---|---|
| 1 | Index the meaning fixture with St Monica's chosen built-in model and its BR-12 threshold. | Built. |
| 2 | Search "somewhere quiet to read". | "The library garden" is among the hits. |
| 3 | Search "The library garden". | It is the first hit. |
| 4 | Search "asdf qwerty". | No hits. |
| 5 | Set `distanceThreshold: null`; sign again; search "asdf qwerty". | Hits come back (proving the threshold did step 4). |

*Success criterion: steps 2-5 as expected on 30.0.*

**TS-3 - The trial refuses before anything changes** - *covers AC-5, AC-6, BR-4, BR-8* - Type: integration (stub embedder)

| # | Step | Expected |
|---|---|---|
| 1 | Live `articles` word-only; point `apiKey` at an env var holding a wrong key; recreate. | Exit 1, "The provider refused the key", key shown as `••••` + last four. |
| 2 | List collections and aliases. | No trial or new version left; the alias is unchanged. |
| 3 | Search with a signed key. | Word search works as before. |
| 4 | Read the log and the utility's error. | The full key appears in neither. |
| 5 | Repeat with `model: 'ts/does-not-exist'`. | "The model is not known to the server". |

*Success criterion: nothing on the server changed in either run, and the key is in no output.*

**TS-4 - Changing and switching off** - *covers BR-6, BR-7, BR-11, BR-15* - Type: integration

| # | Step | Expected |
|---|---|---|
| 1 | Change `from` order on a semantic collection; apply. | `needsRecreate`, "meaning settings changed (from)". Keys still blend. |
| 2 | Change only `weight`; apply; sign a key. | No change reported; the key's `vector_query` carries the new alpha. |
| 3 | Remove `semantic`; apply. | Field dropped in place; the next key carries no `vector_query` or `embedding`. |
| 4 | `apply --semantic-key` (the BR-7 path P1 allows). | Behaves as BR-7 settles it. |

*Success criterion: each step's report and key as expected.*

**TS-5 - St Monica replay** - *covers AC-7, BR-12, BR-16* - Type: manual (a human judges relevance)

| # | Step | Expected |
|---|---|---|
| 1 | Load St Monica's collection copy on local Typesense, word-only; run the 20 failed and 20 successful searches; save the top 5 of each. | Baseline file. |
| 2 | Switch on the chosen built-in model; rebuild; tune the threshold until nonsense finds nothing and the failed list's best hits stay; re-run both lists. | After file, and the threshold recorded for BR-12. |
| 3 | Sam reviews the before/after side by side. | Most failed searches judged improved; no successful search judged worse. |

*Success criterion: Sam's judgement in step 3, recorded in task 6.1's line.*

### Negative and edge cases

| # | Condition | Expected behaviour |
|---|---|---|
| TN-1 | `from` names a missing field, an `int32` field, or is empty. | Problem naming it (BR-1, BR-2); apply and recreate refuse. |
| TN-2 | A formatter declares `embedding`. | Problem (BR-2). |
| TN-3 | A literal `apiKey`; an `apiKey` on a `ts/` model. | Problem (BR-3). |
| TN-4 | Unknown key inside `semantic` (`modle`). | Problem naming it (BR-1). |
| TN-5 | A Typesense error message that echoes the key. | Scrubbed in every output (BR-4). |
| TN-6 | The trial collection already exists from a killed run. | A fresh random name is used; the leftover is reported by the utility's orphans line (existing) and never reused. |
| TN-7 | The embedder is slow (stub delays 5 s per batch). | Imports succeed under BR-13's timeout; a delay beyond it fails the batch, and recreate deletes its version. |
| TN-8 | A page sends `vector_query` or `exclude_fields=` empty. | The key's values win (BR-9, BR-10). |
| TN-9 | Two collections join, and only the referenced one gains `semantic`. | Dependants rebuilt in the same run; the join still resolves (BR-14). |
| TN-10 | The provider is down at search time (stub stopped). | That collection's search fails with Typesense's error; other collections are unaffected (BR-17). |
| TN-11 | A semantic collection with a counter field. | Counts survive the recreate (BR-14). |
| TN-12 | A built-in model on a server without the memory (P1's small container). | "The server does not have enough memory for this model" (BR-8), and nothing is created. |
| TN-13 | BR-9's fallback applies, and the collection's `search.preset` has no `query_by` (or no preset). | Problem naming the collection (BR-9); apply and recreate refuse. |

### Automated checks

- **Unit:** `CollectionConfig` parsing and problems (TN-1 to TN-4), `normalise()` and
  `comparableField()` with embed attributes, the scrubber (TN-5), key params (BR-9 to BR-11), the
  BR-12 warning.
- **Integration (stub embedder):** TS-1, TS-3, TS-4, TN-6 to TN-11. They run in `composer check`.
- **Integration, `real-model` group:** TS-2 and TN-12. Excluded from `composer check` (model download,
  memory) and run by `composer test:semantic`; required before release (B5 #4).
- **Manual:** TS-5, and the craft5 browser pass of the utility line (6.2).
- **Test hooks the build must add:** the utility's semantic line carries `data-semantic="<handle>"`.
  The trial's four sentences are translation keys, so tests assert the key, not the wording.
  `Semantic::THRESHOLDS` is a public constant that TS-2 reads.

### Regression checks

| Journey | Why at risk |
|---|---|
| Every existing collection's `apply` reads "up to date" | `normalise()` gains keys; a filled-in server value not dropped makes every collection read as changed. |
| Joined search after a recreate | BR-14's recreate now builds a field the server computes, and dependants rebuild in the same run. |
| Scoped keys for word-only collections | `scopedKeyParams()` gains a branch; a leak would add `vector_query` to a collection without the field, which fails every search. |
| Stopwords and preset precedence in keys | Embedding `query_by` (BR-9 fallback) changes what the request can override (profile precedence traps). |
| `apply --dry-run` output | Now passes through the scrubber. |

---

## 8. Build order

| Phase | What it delivers | Depends on |
|---|---|---|
| 1 | The probe: P1's answers, recorded as profile Traps, and this spec revised where they differ | - |
| 2 | Config: the `semantic` key, its problems, the field it generates, comparison, the scrubber | 1 |
| 3 | Building: the trial, apply/recreate reasons, import sizing, key rotation | 2 |
| 4 | Searching: the blend, the exclusion and the threshold in every key | 2 |
| 5 | Showing it: utility and status line | 3, 4 |
| 6 | Tuning and release: St Monica replay, thresholds, README, example, CHANGELOG, store listing, browser pass | 5 + Appendix A rows |

The probe is first because BR-6, BR-7, BR-9 and BR-13 each carry a mechanism it decides. Phases 3
and 4 are independent and may run in either order.

### Tasks

- [ ] **1.1 Probe P1** - `docker-compose.yml` (a probe-only service, memory raised), notes into
      `_PROFILE.typesense-sync.md` Traps, this spec. Answer on 30.0, by curl:
      **(a)** Does `PATCH` adding an embed field to a collection with documents embed them, and does search
      keep answering meanwhile? (→ BR-6)
      **(b)** Is `model_config.api_key` returned, masked or left out on `GET /collections/<n>`? (→ BR-5, BR-4)
      **(c)** With a scoped key embedding `vector_query`, does a request's `query_by` lacking `embedding`
      still blend, or fail? Which `query_by` wins when both name it? (→ BR-9)
      **(d)** Does a PATCH re-sending the same embed declaration with a new `api_key` re-embed? (→ BR-7)
      **(e)** The memory floor for `ts/all-MiniLM-L12-v2` and `ts/e5-small`, and the exact refusal text
      below it. (→ BR-8 sentences, README)
      **(f)** Embedding throughput per batch on CPU, and the refusal shapes for a bad key and an unknown
      model (via an OpenAI-compatible `url`). (→ BR-13, BR-8)
      **(g)** Any value the server fills into a retrieved embed field. (→ BR-5)
      Rules: BR-5 to BR-9, BR-13 - Verify: each answer dated in the profile; spec v0.2 with any rule changed and its change-log line
- [ ] **1.2 Stub embedder** - `tests/embedder/` (a tiny PHP service), `docker-compose.yml`, `codeception.yml` env
      Rules: (test data) - Verify: `curl` from the php container returns a vector for `stub-key` and 401 otherwise
- [ ] **2.1 The `semantic` key** - `src/models/CollectionConfig.php`, `src/models/Settings.php` (problems, warnings), new `src/models/SemanticConfig.php`
      Rules: BR-1, BR-2, BR-3, BR-12 (warning only) - Verify: B5 #1, TN-1 to TN-4
- [ ] **2.2 The generated field and its comparison** - `src/services/Collections.php` (`getDesiredFields`, `normalise`), `Settings::comparableField`
      Rules: BR-2, BR-5, BR-6 (reasons) - Verify: B5 #1, regression row 1
- [ ] **2.3 The scrubber** - new `src/helpers/Secrets.php`, wired into `Collections::failure()`, `Client::describeFailure()`, the console dry-run printers
      Rules: BR-4 - Verify: TN-5, TS-3 step 4
- [ ] **3.1 The trial** - new `src/services/Semantic.php` (`trial()`), called from `apply()`, `recreate()`, `setup`
      Rules: BR-8 - Verify: TS-3, TN-6, TN-12
- [ ] **3.2 Apply and recreate for meaning** - `src/services/Collections.php`, `src/services/Sync.php` (import batch and timeout)
      Rules: BR-6, BR-13, BR-14 - Verify: TS-1, TS-4 steps 1-3, TN-7, TN-9, TN-11
- [ ] **3.3 Key rotation** - `src/console/controllers/CollectionsController.php` (`--semantic-key`)
      Rules: BR-7 - Verify: TS-4 step 4
- [ ] **4.1 The blend in the key** - `src/services/Search.php` (`scopedKeyParams`, `RESERVED_PARAMS`)
      Rules: BR-9, BR-10, BR-11, BR-12 - Verify: TS-1 step 4, TS-4 step 2, TN-8, TN-13, regression rows 3-4
- [ ] **5.1 Utility and status** - `src/utilities/Utility.php`, `src/templates/_utility.twig`, `CollectionsController::actionStatus`, translations
      Rules: BR-15 - Verify: TS-1 step 5, B5 #1
- [ ] **6.1 St Monica replay and thresholds** - `Semantic::THRESHOLDS`, `composer test:semantic`, `tests/integration/SemanticRealModelTest.php`
      Rules: BR-12, BR-16 - Verify: TS-5, TS-2 (B5 #4)
- [ ] **6.2 Release** - `README.md` (semantic section: models, memory, cost sentence, provider outage, insights note, BR-9 note if the fallback applies), `examples/config/semantic.php`, `CHANGELOG.md` 1.3.0, `docs/store-listing.md`; the craft5 browser pass of the utility line; Sam approves copy
      Rules: BR-16, BR-17, non-functional - Verify: B5 #1-#3, ExamplesTest, ReadmeTest

---

# Appendix A - Open questions

| # | Question | Owner | State |
|---|---|---|---|
| 1 | St Monica's Typesense Cloud cluster: which RAM tier the chosen built-in model needs (P1(e) gives the floor), and the client agreeing the running cost. | Sam, with St Monica | Open - blocking St Monica's switch-on (not the build or the release) |
| 2 | A copy of one St Monica collection's documents and its Insights top-20 failed and successful searches, for TS-5. | Sam, with St Monica | Open - blocking task 6.1 |
| 3 | Which built-in model St Monica uses (`ts/all-MiniLM-L12-v2` recommended for English text; P1(e) may favour `ts/e5-small`). | Sam | Open - blocking task 6.1 |
| 4 | The seven P1 questions. Each answer changes BR-5/6/7/9/13 only where marked. | Claude (task 1.1) | Open - blocking phases 2-4 |

**Assumptions**

- Claude drafts all copy and Sam approves it at 6.2. The utility line extends the existing row style.
- Nothing is emailed or notified. The plugin sends nothing new.
- The README recommends a model but the plugin picks none (out of scope).
- A site's first switch-on is done by a developer at a quiet time. A rebuild of a large collection on a
  built-in model may take a long time, and search stays on the old version throughout.
- OpenAI-compatible covers the provider need. No other provider family is asked for.
- Search-as-you-type on a semantic collection embeds each keystroke's query on the server. With a
  built-in model that is CPU only, and P1(f)'s figures go in the README. The plugin does not throttle it.

---

# Appendix B - build scaffolding

## B1. Before writing anything

Read `_PROFILE.typesense-sync.md` whole. Its Typesense traps decide most of this feature, and its
working conventions apply: commit, never push. Work only in the worktree
`.claude/worktrees/1.3.0-semantic-search` on `feature/1.3.0-semantic-search`. Main is held for the
1.2.0 tag.

## B2. Context to load

1. This spec, then `_scope/semantic-search.md`, for what was promised.
2. `src/models/CollectionConfig.php` - `KEYS` (25), `search` sub-keys (40), `presetProblems()` (198): where `semantic` joins and how problems are worded.
3. `src/models/Settings.php` - `getProblems()` (562), `comparableField()` (1096), `FIELD_DEFAULTS` (69), `getMaskedApiKey()` (240), `env()` (1247).
4. `src/services/Collections.php` - `getDesiredFields()` (83), `buildSchema()` (147), `diff()` (226), `apply()` (337, alter at 436), `recreate()` / `recreatePlan()` / `build()` (500-750), `normalise()` (910), `failure()`.
5. `src/services/Search.php` - `scopedKeyParams()` (162-262), `RESERVED_PARAMS` (43): where BR-9/10 go, and the precedence the profile records.
6. `src/services/Client.php` - `describeFailure()` (354), `serverProblem()` (162): the scrubber's other entry, and the pre-flight pattern.
7. `src/console/Controller.php` and `src/console/controllers/CollectionsController.php` (54/94/137) - pre-flight order and exit codes.
8. `src/utilities/Utility.php` `describeCollection()` (162) and `src/templates/_utility.twig`.
9. `docker-compose.yml` and `tests/integration/RecreateTest.php`, `SearchTest.php` - the harness TS-1/3/4 extend.
10. Typesense 30.0 vector search docs (`typesense.org/docs/30.0/api/vector-search.html`): field shape, hybrid `alpha`, `distance_threshold`, remote parameters.

## B3. Guardrails

- **Do not compare `api_key`** - a masked or absent read-back would make every semantic collection read as changed on every deploy.
- **Do not let anything print a schema or a Typesense message without the scrubber** - the provider key is the client's billing credential, and the console output lands in deploy logs.
- **Do not add `vector_query` to a key for a collection without the meaning field** - Typesense fails the whole search, for every visitor.
- **Do not build a second path that creates collections** - BR-14 holds only because apply and recreate are the only builders. A semantic-only path would drop joins and links.
- **Do not leave the trial collection behind on any path** - it holds the embed field and its key on the server, and the utility would show it as an orphan forever.
- **Do not use `connection_timeout_seconds` for BR-13** - typesense-php 6 ignores it, and an import hangs a queue worker.
- **Do not run the `real-model` group inside `composer check`** - it downloads a model and needs memory CI does not have, so the suite would fail for reasons unrelated to the change.
- **Do not touch `~/Projects/lll`, or main's checkout** - lll is a separate adoption, and main is held for Monday's 1.2.0 tag.

## B4. Definition of done

- [ ] Every AC in §7 passes (AC-7 by Sam's recorded judgement)
- [ ] Every BR in §5 is enforced, not merely intended
- [ ] TN-1 to TN-12 behave as specified
- [ ] The regression checks pass
- [ ] The test hooks in §7 exist
- [ ] B5 runs clean on PHP 8.2 and 8.4, the Commerce leg included
- [ ] Appendix A rows 2-4 closed (row 1 may stay open: it blocks St Monica, not the release)

## B5. Verification

```bash
# 1. Everything, both PHP legs and Commerce
docker compose run --rm php composer check
PHP_VERSION=8.4 docker compose run --rm php composer check
docker compose run --rm php composer test:commerce
# expect: ECS "No errors found", PHPStan "[OK] No errors", both suites "OK (N tests, M assertions)"

# 2. No LLL names leaked
grep -rniE 'members|marketplace|lll|legacy|goodStanding|companies|Features::' src/
# expect: no output

# 3. Store-valid metadata
docker compose run --rm php composer validate --strict --no-plugins
# expect: "./composer.json is valid"

# 4. Real-model group (TS-2, TN-12)
docker compose up -d typesense-semantic && docker compose run --rm php composer test:semantic
# expect: "OK (N tests, M assertions)"

# 5. No key in output (BR-4)
docker compose run --rm php php craft typesense-sync/collections/apply --dry-run 2>&1 | grep -c "$TYPESENSE_TEST_EMBED_KEY"
# expect: 0
```

| Manual check | Proves |
|---|---|
| TS-5 replay, Sam's verdict recorded in task 6.1 | AC-7 |
| craft5 utility: semantic line, masked key, a refused trial's message | AC-5, AC-6 in the browser |

## B6. Out of bounds

- `~/Projects/lll` and main's checkout of this repo.
- The insights, rules, synonyms and stopwords code, except where §5 names them.
- Any real provider account. Tests use the stub, and nothing in the repo holds a real key.

---

## Change log

| Date | Version | Change | By |
|---|---|---|---|
| 2026-11-06 | 0.1 | First draft from the scope note and Sam's answers: St Monica first on a built-in model; provider accounts are the client's; a `semantic` key; the blend in the key; tuned thresholds; replay as the proof | Claude, with Sam Birch |
| 2026-11-06 | 1.0 | Approved by Sam. Appendix A rows 1-4 stay open: each blocks a named task or St Monica's switch-on, not the start of the build | Claude, with Sam Birch |
