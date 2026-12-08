---
spec: Semantic search
slug: semantic-search
status: approved
version: 1.2
date: 2026-11-06
author: Sam Birch
client: webdna (Plugin Store product); first site St Monica Trust
approver: Sam Birch
profile: _PROFILE.typesense-sync.md
related: [_scope/semantic-search.md, 2026-09-30-typesense-sync.md, 2026-10-29-typesense-rules.md, 2026-11-05-search-insights.md]
---

# Semantic search

> **Status:** approved (Sam, 6 Nov 2026), v1.1 revised by the probe P1 - **Version:** 1.1 - **Profile:** `_PROFILE.typesense-sync.md` - **Release:** 1.3.0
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
- Tuned thresholds for the built-in models, from a replay on the craft5 demo site's content
  (Sam, 2 Dec 2026); St Monica's own searches are replayed before their switch-on.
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
   2. The deploy's `collections/apply` reports the collection as needing a rebuild ("meaning field
      added", BR-6). Search is unchanged until the rebuild.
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
| Word only | `semantic` declared, deployed | Needs rebuild | `apply` reports it (BR-6). Search is unchanged until the rebuild. |
| Needs rebuild | Rebuild: trial passes, build completes | By meaning | Alias swapped, old version dropped (existing behaviour). |
| Needs rebuild | Trial or build fails | Needs rebuild | Message shown. Nothing live changes; new version deleted. |
| By meaning | model / from / url / prefixes changed | Needs rebuild | Keys still blend on the old meaning field until rebuilt. |
| By meaning | weight / threshold changed | By meaning | No rebuild. The next key signed carries the new values. |
| By meaning | provider key rotated, `apply --semantic-key` | By meaning | One PATCH swaps the key; nothing is re-embedded (BR-7). |
| By meaning | `semantic` removed, `apply` | Word only | Field dropped in place. |

---

## 5. Rules

| # | Rule |
|---|---|
| BR-1 | **The `semantic` key** is a new collection key (`CollectionConfig::KEYS`) with the keys in §4 and no others. An unknown key inside it is a problem, named, like every other config key. `from` must be non-empty. `model` must start `ts/` or `openai/`. `weight` must be within 0-1 and `distanceThreshold` within 0-2. Each failure is a `getProblems()` line naming the collection and the key. |
| BR-2 | **The meaning field is named `embedding` and is the plugin's.** A formatter or the collection's `schema` declaring a field of that name is a problem. Every `from` field must be among the collection's desired fields with type `string` or `string[]`; otherwise a problem names it. |
| BR-3 | **A provider key comes from the environment.** `apiKey` must be a `$VAR` reference. A literal value is a problem ("Put the key in the environment and refer to it as $NAME"). A built-in model given an `apiKey` or `url` is a problem. |
| BR-4 | **The resolved provider key is never printed.** Not in `apply --dry-run`'s schema, the utility, console output, a log line, an exception message, a diff, or an event the plugin fires for display. Wherever a schema or a Typesense message passes to output, it goes through one scrubber that replaces every resolved `semantic` key with `••••` and its last four characters (`Settings::getMaskedApiKey()`'s form). The utility and status show the `$VAR` name, never a value. The key is sent only in the schema sent to Typesense. **Where it comes back (P1):** a refused create or alter quotes the provider's message, which may contain the whole key; a document whose embedding failed returns an `embedding_error` with the provider's message and the request. Both pass the scrubber, as does any import failure line. The server's read-back masks the key itself (first five characters, then stars), so a retrieved schema needs no scrubbing for it but goes through the scrubber anyway. Typesense's own server log prints every schema change with the key in clear: outside the plugin, and the README says so. |
| BR-5 | **Comparing a live meaning field.** `Collections::normalise()` and `Settings::comparableField()` carry `embed.from` (order kept), `model_config.model_name`, `url`, `indexing_prefix` and `query_prefix`. They never carry `api_key`: the server reads it back masked (P1). The values the server fills in, `num_dim`, `hnsw_params` and `vec_dist`, are dropped before comparing, after the profile's "a retrieved collection reports every option filled in" trap, and an empty prefix (`""`) compares equal to none. The plugin never declares `num_dim` (the server replaces it with the model's). |
| BR-6 | **What needs a rebuild.** A difference in anything BR-5 compares is `needsRecreate`, with the reason "meaning settings changed (<what>)". Adding `semantic` to a live collection is always `needsRecreate`, with the reason "meaning field added", never an alter. P1 found the server does embed existing documents during an alter while search keeps answering, but an alter whose provider fails partway answers success with most documents left without a vector, a re-added field reuses whatever vector a document still stores under that name (even another model's), and writes queue until the alter ends. Removing `semantic` is always an alter that drops the field. The dropped vectors stay stored in each document until it is next written, but search never returns them. `weight` and `distanceThreshold` never touch the schema. |
| BR-7 | **A key rotation is not a schema change** (BR-5 cannot see it). A rotated provider key reaches the server through `collections/apply --collection=<h> --semantic-key`, which sends **one PATCH holding `{"name":"embedding","drop":true}` followed by the field's whole new declaration**. P1 found this atomic (a refused key leaves the old field and key in place), checked by the server (one provider call), free of re-embedding (every stored vector reused), and lasting across a restart. **Never the plain PATCH** of the declaration with a new `api_key` that Typesense documents for key updates: on 30.0 it is accepted unchecked, breaks every search needing the embedder ("Text embedder was not found.") until the server restarts, and after a restart the embedder goes back to the old key while the read-back shows the new one. Because the swap reuses vectors whatever the model, `--semantic-key` runs only when BR-5 finds the live field equal to the declared one, and otherwise refuses: "Meaning settings changed: rebuild instead". It needs no trial: the server checks the key, and a refusal changes nothing. The refusal passes the scrubber (BR-4) and is classified like BR-8's. |
| BR-8 | **The trial.** Before any create or recreate that builds a meaning field (BR-6 leaves no alter that adds one; BR-7's rotation needs none), the plugin creates `<prefix>_semantic_trial_<random>` with the field, imports one document built from the collection's first source element, and deletes the collection, always, even on failure. A refusal stops the run before anything else is created. The scrubbed message (BR-4) is classified, by the 30.0 texts P1 recorded, into one of five sentences. **"The provider refused the key"**: `OpenAI API error:` followed by a message naming an API key (OpenAI: "Incorrect API key provided"). **"The model is not known to the server"**: "Model not found" (built-in), "Model file not found", or `OpenAI API error:` with "model" and "does not exist" or "not found". **"The server does not have enough memory for this model"**: "Memory required to load the model exceeds free memory available." **"The provider could not be reached"**: `OpenAI API error:` with nothing after it, or followed only by `{"message": "Bad request."}`. **"Typesense stopped answering while loading the model; it may have run out of memory"**: the connection drops during the trial. Anything else is passed through, scrubbed, after "Typesense refused the meaning field:". For the trial's document, an `embedding_error` is classified the same way. **Added in 6.2 (Sam, 2 Dec 2026):** a sixth, **"Typesense is still loading the model; try again in a minute"**: the create outlasted the client (cURL's timeout), as a first model load can. The create goes through the import client (120 s, never retried: a retry resends the same name and is answered "already exists" while the first create runs), and after a timed-out create the plugin watches for the trial collection for up to 120 s and deletes it; any other failed create is followed by a delete too. The console exits 1; the utility shows it as an error: its recreate is queued, so it runs the trials of the collection and its dependants in the request first (`Collections::trial()`), refuses with the sentence, and queues nothing. **What the trial cannot catch (README):** the server's memory check reads the whole host (RAM plus swap), never a container's limit. In a memory-limited container below the floor, loading a model OOM-kills the server, trial or not; and on a busy shared host the check can refuse a model that would fit (`TYPESENSE_SKIP_MEM_CHECK`). |
| BR-9 | **The blend is in the key.** Every scoped key the plugin signs for a semantic collection embeds a `vector_query` of `embedding:([], alpha: <weight>[, distance_threshold: <t>])` and makes `embedding` part of the search's fields, so a page's own `query_by` cannot leave meaning out. **Mechanism (settled by P1):** an embedded `vector_query` alone fails every search whose request names its own `query_by` without `embedding` ("Vector query could not find any embedded fields."), so the key also embeds `query_by` (the key's preset's `query_by` plus `embedding`) with matching `query_by_weights` (the preset's, or 1 per field when it has none, plus one weight equal to their lowest). A page's own `query_by` and `query_by_weights` are ignored for that collection, and the README says so in its search section. A semantic collection whose `search.preset` has no `query_by` (or that has no preset) is a problem. **For a provider (`openai/`) model the key also embeds `prefix`**, one value per `query_by` field: the preset's `prefix` for the word fields (`true` where it has none) and `false` for `embedding`. Typesense refuses prefix search on a remote embedder, and a blanket `false` would end prefix matching on the word fields too. A built-in model embeds no `prefix`. The key's embedded values beat the request's in a single search and in each search of a multi-search, so the page's own `vector_query` never overrides the key's (P1). |
| BR-10 | **Vectors never reach the browser.** Every key for a semantic collection embeds `exclude_fields` containing `embedding`, merged with the collection's own `search.excludeFields` and the caller's. A search response from such a key carries no `embedding` value. |
| BR-11 | **The weight** is `semantic.weight`, default 0.3, embedded as the `alpha` in BR-9. It is not read from a preset or the request. |
| BR-12 | **The threshold.** A built-in model has a plugin default in one table (`Semantic::THRESHOLDS`, model name → distance), set in task 6.1 from the craft5 replay (TS-5). A built-in model missing from the table, or any provider model, has no default. A semantic collection with no effective threshold gets a warning (not a problem): "searches will always find something; set semantic.distanceThreshold". `distanceThreshold: null` set explicitly silences the warning. The threshold drops only matches that come from meaning: a page matched by its words stays whatever its distance (P1), so a threshold never hides an exact title. |
| BR-13 | **Indexing a semantic collection is slower, so its imports are smaller and wait longer.** Imports into a collection with a meaning field use batches of 50 documents and a 120 s request timeout. P1 measured 2.5-6 s per batch of 50 documents of about 200 words on a built-in model on CPU, about 13 documents a second, so the timeout leaves a twentyfold margin for a smaller server. The timeout is set on the Guzzle request, never `connection_timeout_seconds` (profile trap). A timed-out batch is a failed batch under the existing rules: a recreate deletes its new version, and a sync retries. A document whose embedding failed comes back inside an HTTP 200 as `success: false` (code 500, 408 "API timeout." or the provider's) with an `embedding_error`. It is a failed document under the existing rules, and its line passes the scrubber (BR-4). The plugin sends none of Typesense's `remote_embedding_*` import parameters: the server's defaults stand. |
| BR-14 | **Joins, links, picks, presets and counters survive.** Switching on, changing and switching off go through the existing apply and recreate paths unchanged: dependants rebuilt in order, set links carried, the stopword pick kept, counters read back before the swap. No new path builds a collection. |
| BR-15 | **The utility and `collections/status`** show, per semantic collection, one line: "Searches by meaning: <model>, from <fields> (weight <w>, threshold <t or 'none'>)". If the provider key is in use, they add "key $NAME". A collection needing a rebuild for meaning shows the BR-6 reason, in the existing needs-rebuild style. A collection without `semantic` shows nothing new. |
| BR-16 | **Insights are unchanged.** A blended search that returns no hit is a search that found nothing, exactly as today. BR-12's threshold is what keeps that list meaningful. The README's insights section says so. |
| BR-17 | **No outside call is added by the plugin.** The server calls the provider. The plugin's own requests stay with Typesense. A provider outage fails blended searches for that collection (Typesense's behaviour), and the README says so beside the choice of model. |

**Non-functional**

- Server floor stays Typesense 30.0. The README states the memory a built-in model needs, with the
  date it was measured. P1 (6 Nov 2026, 30.0) found about 320 MB for an otherwise empty server with
  `ts/all-MiniLM-L12-v2` or `ts/e5-small` (each adds about 160-190 MB once loaded), plus the
  collection's own data. It also found that the first search after a model loads takes 0.1-1 s.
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
| AC-7 | Given 20 searches that find nothing and 20 that succeed on craft5's `content` collection, when each is run before and after switching on `ts/all-MiniLM-L12-v2`, then Sam judges most of the 20 failed searches improved, and none of the 20 successful searches got worse. | TS-5 |

### Test data and preconditions

- **Stub embedder** (to make): an OpenAI-compatible service in `docker-compose.yml` (`embedder`)
  returning deterministic vectors (a hashed bag of words) and answering 401 to a key other than
  `stub-key` (or `stub-key-2`, the rotation target), with a call log and delay / fail / down switches
  (`tests/embedder/router.php`). It lets the integration suite exercise the provider route, the key scrubbing and the
  refusals without a model download or a real account.
- **Real-model Typesense** (to make): a `typesense-semantic` service with at least 1 GB, used only by the
  `real-model` group, with `TYPESENSE_SKIP_MEM_CHECK=1`. Without that variable the server's host-wide
  memory check refuses every model on a busy Docker VM (profile trap). It caches the model download in
  a volume. The probe's `typesense-probe` service (task 1.1) is the pattern.
- **Meaning fixture** (to make): eight pages, including "The library garden" (text about benches,
  shade and reading, never "quiet"), so AC-1 to AC-3 have a known answer.
- **craft5 sandbox** (exists): the browser pass, as "Harbour & Co".
- **craft5 replay set** (task 6.1): craft5's `content` collection (Harbour & Co news and landing
  pages: 13 documents live on 2 Dec 2026, 37 once `_store-screenshots/seed/replay-content.php`
  added 24 journal entries, per TS-5 step 1) and `tests/_data/semantic/replay.json`, 20 searches
  that find nothing, 20 that succeed and 7 nonsense ones, taken from craft5's Insights where it has
  them ("candle") and written for the site's content otherwise.

### Scenarios

**TS-1 - Switching on keeps everything else** - *covers AC-4, AC-6, BR-5, BR-6, BR-9, BR-10, BR-14, BR-15* - Type: integration (stub embedder)

| # | Step | Expected |
|---|---|---|
| 1 | Declare `people` and `articles` (joined), a synonym set and a rule on `articles`; apply; index. | Both live; a joined search returns author names. |
| 2 | Add `semantic` to `articles` (stub model); run `apply --dry-run`. | `needsRecreate`, "meaning field added" (BR-6); nothing altered. The printed schema shows the key masked. |
| 3 | Recreate `articles`. | New version built; alias swapped; sets still linked; joined search still returns authors. |
| 4 | Sign a key with `searchConfig('articles')`; search with only `q` and the request's own `query_by=title`. | The response has a `vector_distance` on hits and no `embedding` value. |
| 5 | Run `collections/status`; render the utility. | Both show the BR-15 line with "key $TYPESENSE_TEST_EMBED_KEY", and the value appears nowhere. |
| 6 | Run `apply` again. | Up to date: no change reported. |

*Success criterion: steps 3-6 all as expected with nothing re-declared by the test.*

**TS-2 - Meaning, exact titles and nonsense** - *covers AC-1, AC-2, AC-3, BR-9, BR-11, BR-12* - Type: integration, `real-model` group (built-in model)

| # | Step | Expected |
|---|---|---|
| 1 | Index the meaning fixture with `ts/all-MiniLM-L12-v2` and its BR-12 threshold. | Built. |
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
| 4 | Point the key's env var at a second accepted stub key; `apply --semantic-key`. | One PATCH (drop + add); the stub sees one validation call and no re-embedding; the next write and the next blended search reach the stub with the new key (BR-7). |
| 5 | Repeat with a refused key. | Exit 1, "The provider refused the key", scrubbed; the live field still uses the old key, and search works. |
| 6 | Change `from`, then run `apply --semantic-key` before rebuilding. | Refused, "Meaning settings changed: rebuild instead"; nothing sent. |

*Success criterion: each step's report and key as expected.*

**TS-5 - craft5 replay** - *covers AC-7, BR-12, BR-16* - Type: manual (a human judges relevance)

| # | Step | Expected |
|---|---|---|
| 1 | On craft5's local Typesense (30.0, no cloud cluster needed: the model's floor is about 320 MB), `content` word-only; run `replay.json`'s 20 failed and 20 successful searches through the site's key; save the top 5 of each. If 22 documents cannot tell a good match from nonsense, add Harbour entries to craft5 first and say so in 6.1's line. | Baseline file. |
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
| TN-6 | The trial collection already exists from a killed run. | A fresh random name is used; the leftover is never reused, and the utility names it under "Trial collections left on the server" (`data-ts-trial-leftover`). *Corrected in 6.2:* the existing orphans line lists Craft's rows for undeclared collections, never server collections, so it could not show a trial. |
| TN-7 | The embedder is slow (stub delays 5 s per batch). | Imports succeed under BR-13's timeout; a delay beyond it fails the batch, and recreate deletes its version. |
| TN-8 | A page sends `vector_query` or `exclude_fields=` empty. | The key's values win (BR-9, BR-10). |
| TN-9 | Two collections join, and only the referenced one gains `semantic`. | Dependants rebuilt in the same run; the join still resolves (BR-14). |
| TN-10 | The provider is down at search time (stub stopped). | That collection's search fails with Typesense's error; other collections are unaffected (BR-17). |
| TN-11 | A semantic collection with a counter field. | Counts survive the recreate (BR-14). |
| TN-12 | Typesense refuses the trial for memory ("Memory required to load the model exceeds free memory available.", the 30.0 text P1 recorded). | "The server does not have enough memory for this model" (BR-8), and nothing is created. Proved by classifying the recorded text in a unit test: a small container cannot produce it, because the check reads the host and the server is OOM-killed instead (profile trap). |
| TN-13 | A semantic collection whose `search.preset` has no `query_by` (or no preset). | Problem naming the collection (BR-9); apply and recreate refuse. |
| TN-14 | A provider-model collection searched by a page that sends `prefix=true`. | The key's per-field `prefix` wins (false for `embedding`); the search answers, with prefix matching on the word fields (BR-9). |
| TN-15 | The connection to Typesense drops during the trial, as when the server is OOM-killed loading a model. | "Typesense stopped answering while loading the model; it may have run out of memory" (BR-8). Unit test on the classifier. |

### Automated checks

- **Unit:** `CollectionConfig` parsing and problems (TN-1 to TN-4), `normalise()` and
  `comparableField()` with embed attributes (the P1 read-backs as fixtures), the scrubber (TN-5), key
  params (BR-9 to BR-11), the BR-12 warning, the BR-8 classifier against every 30.0 text in the
  profile (TN-12, TN-15).
- **Integration (stub embedder):** TS-1, TS-3, TS-4, TN-6 to TN-11, TN-14. They run in `composer check`.
- **Integration, `real-model` group:** TS-2. Excluded from `composer check` (model download,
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
| 6 | Tuning and release: craft5 replay, thresholds, README, example, CHANGELOG, store listing, browser pass | 5 + Appendix A rows |

The probe is first because BR-6, BR-7, BR-9 and BR-13 each carry a mechanism it decides. Phases 3
and 4 are independent and may run in either order.

### Tasks

- [x] **1.1 Probe P1** - `docker-compose.yml` (a probe-only service, memory raised), notes into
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
      Rules: BR-5 to BR-9, BR-13 - Verify: each answer dated in the profile; spec v1.1 with any rule changed and its change-log line
      *Done 6 Nov 2026:* `typesense-probe` service (compose profile `probe`, `PROBE_MEM`, swap pinned,
      `TYPESENSE_SKIP_MEM_CHECK`), driven by curl with a throwaway logging stub embedder. (a) the alter
      embeds and search answers, but it is unsafe, so adding is always a rebuild (BR-6); (b) masked, first
      five characters kept; (c) the key must embed `query_by`, and a provider also needs a per-field
      `prefix` (BR-9); (d) the plain rotation PATCH is broken, and a single drop-and-add PATCH works (BR-7);
      (e) about 320 MB, and the host-wide memory check (BR-8, TN-12); (f) about 13 docs/s, 50 docs and
      120 s confirmed, refusal texts recorded (BR-8, BR-13); (g) `num_dim`, `hnsw_params`, `vec_dist`
      (BR-5). Twelve dated entries under the profile's "Embedding fields".
- [x] **1.2 Stub embedder** - `tests/embedder/` (a tiny PHP service), `docker-compose.yml`, `codeception.yml` env
      Rules: (test data) - Verify: `curl` from the php container returns a vector for `stub-key` and 401 otherwise
      *As built (6 Nov):* `tests/embedder/router.php` under `php -S` with 8 workers (the `embedder` service,
      Typesense model `openai/<any>`, url `http://embedder:8000`). Accepts `stub-key` and `stub-key-2`
      (TS-4's rotation); a 401 echoes the key, `unknown-model` is a 404. Switches for the tests:
      `/_stub/calls` (GET the log of every call - key, model, input count; DELETE to empty it) and
      `/_stub/config` (PUT `delay` seconds per call for TN-7, `failAfter` n for a mid-import outage,
      `down` → 503 for TN-10; DELETE resets). The env is the php service's (`TYPESENSE_TEST_EMBEDDER_URL`,
      `_EMBED_KEY`, `_EMBED_KEY_ROTATED`); `codeception.yml` already reads it (`params: env`) and needed no
      change. Checked by curl from the php container (vector for both keys, 401, 404, delay, failAfter,
      down, 20 parallel calls all logged) and end to end on 30.0: create refused with the key echoed,
      create, import, hybrid search, search failing while `down`.
- [x] **2.1 The `semantic` key** - `src/models/CollectionConfig.php`, `src/models/Settings.php` (problems, warnings), new `src/models/SemanticConfig.php`
      Rules: BR-1, BR-2, BR-3, BR-12 (warning only) - Verify: B5 #1, TN-1 to TN-4
      *As built (6 Nov):* `SemanticConfig` (`KEYS`, `FIELD = 'embedding'`, `fromConfig()`, static
      `problems()` for BR-1/BR-3, `getApiKey()` / `getUrl()` resolved, `getDistanceThreshold()`,
      `lacksThreshold()`) on `CollectionConfig::$semantic`. BR-3 also refuses a `$VAR` that is not
      set, and a literal key is never quoted back. BR-2 is `Settings::meaningFieldProblems()`, inside
      `schemaProblems()`: `from` checked against the formatters' fields with the extras replacing
      theirs, as `getDesiredFields()` builds them, and skipped when nothing routes in or a formatter's
      schema threw. **`embedding` is reserved only on a collection that declares `semantic`**, so a
      1.2 site's own vector field stays valid. `Semantic::THRESHOLDS` lives in a new
      `src/services/Semantic.php`, empty until 6.1 and not registered as a component until 3.1. The
      README configuration reference has a `semantic` row (`ReadmeTest`); the full section is 6.2's.
      Tests: `SemanticConfigTest` (11) and eight in `SettingsTest`, with fixture `EmbeddingFormatter`.
- [x] **2.2 The generated field and its comparison** - `src/services/Collections.php` (`getDesiredFields`, `normalise`), `Settings::comparableField`
      Rules: BR-2, BR-5, BR-6 (reasons) - Verify: B5 #1, regression row 1
      *As built (6 Nov):* `SemanticConfig::fieldDefinition()` is the field (`float[]`, `embed.from`,
      `model_config` with `model_name`; `api_key` and `url` resolved for a provider model only; a
      prefix sent only when non-empty; no `num_dim`). `getDesiredFields()` appends it **last**, after
      the ksort, and only while something routes in. The comparison is one helper,
      `SemanticConfig::comparableEmbed()` (`from` in order, `model_name` / `url` / `indexing_prefix` /
      `query_prefix`, `""` = none, never `api_key`), used by both `normalise()` (a whitelist, so the
      server's `num_dim` / `hnsw_params` / `vec_dist` already fall out) and `comparableField()` (which
      unsets them). BR-6 is `diff()`'s `meaningReason()`: a desired `embed` field absent live, **or
      live without `embed`** (a 1.2 site's own vector), is "meaning field added"; a difference is
      "meaning settings changed (<keys>)", named by the `semantic` keys (`from, model, url,
      indexingPrefix, queryPrefix`, KEYS order). The field stays in `added` / `changed` as well, so
      status still lists it. Keyed on `embed`, not the name, so any embed field is never altered in.
      Removing `semantic` is the existing alter (drop, no reindex). **`Collections::result()` masks
      every meaning field's `api_key` as `***`** (`maskedPayload()`), so `apply --dry-run`'s printed
      create payload (`CollectionsController.php:414`) never holds the key; the schema sent to the
      server is a separate array and keeps it (closed in a follow-up commit after a security
      review; 2.3's general scrubber still covers refusals and messages). Read-back fixture in the unit
      test is 30.0's own (captured 6 Nov). Tests: 11 in unit `CollectionsTest`, 2 in integration
      `CollectionsTest` (regression row 1 on 30.0 + the stub; adding refused and left unaltered;
      removing alters). Mutations caught: comparing `api_key` (5 fail), no "added" reason (2),
      `normalise()` ignoring `embed` (5). composer check green on 8.2 + 8.4 (unit 353, integration
      232), Commerce 7.
- [x] **2.3 The scrubber** - new `src/helpers/Secrets.php`, wired into `Collections::failure()`, `Client::describeFailure()`, the console dry-run printers
      Rules: BR-4 - Verify: TN-5, TS-3 step 4
      *As built (9 Nov 2026):* `Secrets::keys(Settings)` is every collection's resolved `semantic`
      key, longest first, and never throws. `mask()` is `••••` + the last four characters (none for a key of
      four or fewer). `scrub()` / `scrubArray()` replace four forms of each key: as sent, JSON-escaped,
      URL-encoded, and **the server's masked read-back** (first five characters, then stars, which
      gives away five characters and the length). `strtr()` replaces a key that contains another
      whole. Wired at the **sources**, so every sink downstream (utility rows, `UtilityController`,
      the console, queue jobs) gets clean text: `Collections::failure()`, `Sync::failure()`, each
      rejected-document reason in `Sync::import()` (the `embedding_error` line, BR-13), and
      `Client::describeFailure()`. The dry-run printer scrubs as a second lock, and `maskedPayload()`
      now uses `mask()` instead of `***`. **A cause holding a key is dropped** (`causeWith()`): a
      failed queue job logs the whole exception chain, so the raw Typesense refusal kept as
      `previous` would print what the message hid; a cause without a key stays, for debugging.
      **Decided: Rules, Presets, Stopwords and Analytics `failure()` are not scrubbed.** Their
      endpoints are never sent a provider key, so their messages cannot echo one. TS-3 step 4 is
      proved now for the create path: integration `CollectionsTest` sends a wrong key on 30.0 through
      the stub, whose 401 quotes it, and finds it masked in the message and absent from the chain
      and the log, with nothing left behind. The trial (3.1) inherits this through `failure()`.
      Tests: unit `SecretsTest` (10), plus 2 in `CollectionsTest`, 2 in `SyncTest` and 1 in
      `ClientTest`; 1 integration. Mutations caught: an unscrubbed failure message, a kept cause,
      an unscrubbed rejected line, an unscrubbed connection message (1 failure each). composer check
      green on 8.2 + 8.4 (unit 369, integration 233), Commerce 7. The README's server-log sentence
      (BR-4) is phase 6's.
- [x] **3.1 The trial** - new `src/services/Semantic.php` (`trial()`), called from `apply()`, `recreate()`, `setup`
      Rules: BR-8 - Verify: TS-3, TN-6, TN-12, TN-15
      *As built (9 Nov 2026):* `Semantic` is now a plugin component (`semantic`). `trial($handle)`
      does nothing without `semantic`. Otherwise it creates `<collectionPrefix>semantic_trial_<12 hex>`
      (`TRIAL_NAME`; the prefix is used as configured, so `lll_` gives `lll_semantic_trial_…`). The
      trial collection holds only the `from` fields, made optional and stripped of `reference`
      (the trial does not test joins), then the meaning field exactly as declared. It imports the
      first source element's document, cut down to `id` plus the `from` fields; the new
      `Sync::firstDocument()` builds it through the reindex path, handlers included. The trial
      collection is deleted in `finally`. A refused create leaves nothing to delete; a failed delete
      is logged, never thrown. With no source element, the create alone is the trial: it makes one
      provider call or one model load. **Callers:** `apply()`'s create path, after the dry-run return
      and before `ensureSets()` (`setup` reaches it through `apply()`, and dry runs never trial).
      `recreatePlan()` trials every handle in the plan, dependants included, before the first
      `build()`, so a refusal leaves nothing to clean up. Alters never trial: BR-6 leaves none that
      adds the field. **Classifier:** `classify(message)` matches the recorded 30.0 texts in this
      order: key (`OpenAI API error:` + "api key"), model ("Model not found" / "Model file not found"
      / `OpenAI API error:` + model + "does not exist|not found"), memory, then unreachable (empty,
      or `{"message": "Bad request."}`). `classifyFailure(e)` returns "stopped" for anything that is
      not a `TypesenseClientError`, because no answer came back (TN-15). An unclassified provider
      error (the stub's 500, a missing `api_key`) is passed through after "Typesense refused the
      meaning field:". An import line's `error` + `embedding_error` is classified the same way. The
      message reads `<sentence>. Nothing was built for "<handle>". Typesense said: <scrubbed text>`,
      so the key shows as `••••` + its last four (TS-3 step 1). `firstDocument()` reads a
      `QueryAbortedException` as "no elements", as Craft's `all()` does, so a source naming a missing
      section does not break `apply()`. **TN-6 gap, for Sam:** the "orphans line (existing)" lists
      orphaned *rules rows*, not collections. A trial collection left by a killed run is never reused
      or touched (proved), but **nothing reports it**. Either a utility line for
      `*semantic_trial_*` collections, or TN-6 reworded. Tests: unit `SemanticTest` (19: every
      recorded text, a 404 "Model not found", a dropped connection, the shapes); integration
      `RecreateTest` +3 on 30.0 + stub: a wrong key → "The provider refused the key", masked, absent
      from the chain and the log, no version or trial left, alias and word search unchanged, posts
      untouched (TS-3 1-4); `ts/does-not-exist` → "The model is not known to the server" (TS-3 5); a
      passing trial = exactly 2 stub calls of 1 input, the leftover kept, nothing of its own left
      (TN-6). Two unit `CollectionsTest` create tests swap in a no-op trial (they test the create
      itself, with no database). Mutation caught: the trial call removed from `recreatePlan()` → the
      refusal reads "Could not create …". composer check green on 8.2 + 8.4 (unit 388, integration
      236), Commerce 7, leak grep empty. Not driven in a browser: the utility shows the same
      `SyncException` through its existing error path.
- [x] **3.2 Apply and recreate for meaning** - `src/services/Collections.php`, `src/services/Sync.php` (import batch and timeout)
      Rules: BR-6, BR-13, BR-14 - Verify: TS-1, TS-4 steps 1-3, TN-7, TN-9, TN-11
      *As built (9 Nov 2026):* BR-6's reasons came with 2.2 (`diff()`'s `meaningReason()`), and BR-14
      holds because switching on, changing and switching off all go through the existing `apply()` /
      `recreate()` paths. **`Collections.php`'s one change is `deleteQuietly($name, $handle)`**: a
      meaning collection's unfinished version is deleted through the import client. **New trap,
      found by TN-7:** when a batch times out, the server keeps embedding it, and a delete of that
      collection waits behind the import. On the main client the delete timed out, the version was
      left behind, and the message still said "was deleted". **BR-13** lives in two constants:
      `Semantic::IMPORT_BATCH` (50) and `Semantic::IMPORT_TIMEOUT` (120). The new
      `Client::getImportClient()` is memoised, forgotten by `setClient()`, and built by `createClient()`
      with a new `$timeout` argument. Its Guzzle `timeout` is `max(settings timeout, 120)`; the
      connect timeout is the settings' own. `Sync::import()` sends through it whenever the collection
      *declares* `semantic` (`hasMeaning()`). It reads the declaration, not the live schema, because a
      recreate that adds the field writes to a version that has it while the live version does not.
      The trial's import uses it too. The trial's create, and `build()`'s, keep the main client: BR-13
      covers imports. 6.1's real-model run will show whether a first built-in model load needs more
      time. `Sync::batchSize($handle)` is `min(batchSize, 50)` for a meaning collection, so a smaller
      configured size stands, and `reindex()` reads it. No `remote_embedding_*` parameter is sent.
      **Decided, for Sam: the import client never retries** (`numRetries` 0). A retried batch that
      timed out would send all 50 documents to the provider again, and pay for them again, and wait
      up to 120 s again. With the default three retries one batch could hold a queue worker for eight
      minutes, past the queue's 300 s TTR. A timed-out batch therefore fails at once: the queue
      retries a sync's job, and a recreate deletes its version. A 5xx on a meaning import is not
      retried by the client either. `Client::$importTimeout` (`@internal`) exists only so the test
      can shorten 120 s. Tests: unit `ClientTest` +1 (120 s, connect timeout kept, a longer request
      timeout kept, one attempt with `numRetries` 3, memo reset) and `SyncTest` +2 (a meaning import
      takes the 120 s client and sends no `remote_embedding`, a word-only one does not; batch 100 → 50,
      20 stays 20, word-only 100). Integration `RecreateTest` +4 on 30.0 + stub. *TS-1 1-3, 6 + TN-9 +
      TN-11:* `people` (referenced by `posts`, counter `popularity` = 5) gains `semantic`. `diff` gives
      "meaning field added", and `apply` (dry run and real) gives `needs-recreate` with nothing altered.
      The recreate rebuilds `people` and `posts`, the join still answers, `synonym_sets` are unchanged,
      `popularity` is 5, the document holds an `embedding` and the stub was called, and both
      collections are up to date with `apply` = none afterwards. *TS-4 1-3:* `from` reordered →
      exactly "meaning settings changed (from)"; `weight` 0.7 → up to date, none; removed → an alter on
      the same version, the field gone, word search answering. *TN-7, two tests:* (a) settings
      timeout 2 s, batch size 1, and a 3 s stub delay switched on after the first batch: all 3
      written. (b) Two entries, settings timeout 1 s, `importTimeout` 3 s, a 5 s delay: the build
      fails, `people_2 was deleted` and really is (the delete waited about 2 s), and the alias stays
      on `people_1` with 2 documents found. Mutations caught: `import()` always on the main client
      → (a) errors at the 2 s timeout; `deleteQuietly()` on the main client → (b) finds `people_2`
      left behind. TS-1 steps 4-5 are 4.1 and 5.1. composer check green on 8.2 + 8.4 (unit 391,
      integration 240), Commerce 7, leak grep empty, composer.json valid.
- [x] **3.3 Key rotation** - `src/console/controllers/CollectionsController.php` (`--semantic-key`), the single drop-and-add PATCH in `src/services/Collections.php`
      Rules: BR-7 - Verify: TS-4 steps 4-6
      *As built (9 Nov 2026):* `Collections::rotateKey($handle, $dryRun)`, action `ACTION_ROTATE`
      (`rotate-key`). No `semantic` or a built-in model → skip, nothing asked; nothing live →
      blocked ("`collections/apply` creates it"); the live `embedding` field compared with the
      declaration through `normalise()` + `meaningReason()` (BR-5's one comparison), any reason →
      blocked, "<name>: Meaning settings changed: rebuild instead (<reason>). Nothing was sent.";
      otherwise ONE PATCH `{fields: [{name: embedding, drop: true}, fieldDefinition()]}`, the result
      payload masked. A `TypesenseClientError` is classified by `Semantic::classify()` and worded by
      `Semantic::describeRotation()` ("<sentence>. <name> keeps its current key. Typesense said:
      <scrubbed>", or "Typesense refused the new key: …"), cause dropped when it holds a key; any
      other failure goes through `failure()` (no answer means the outcome is unknown, so it is not
      STOPPED's sentence). `apply --semantic-key` runs the rotation alone, for every handle or
      `--collection`'s (no stopwords, sets, presets or analytics); blocked exits 1; `--dry-run`
      prints the masked PATCH. **Step 4's "one validation call" is not a fixed number on 30.0**: the
      server checks the key by embedding its own text, `"typesense"`, 0 to 2 times (profile, "Provider calls on
      30.0 are not a fixed count"), so the test asserts every call is that text with the new
      key and no document's text is sent; the write and the searches use texts never embedded
      before. Tests: unit `CollectionsTest` +6 (the PATCH body, dry run, refused for `from` / model /
      url / queryPrefix / field absent with nothing sent, a refused key classified and scrubbed, an
      unclassified refusal, skips); integration `RecreateTest` +1 (TS-4 steps 4-6 on 30.0 + stub,
      green twice in a row without a restart) and `ConsoleTest` +1 (the option does only the
      rotation; blocked exits 1). Mutation caught: the plain PATCH of the declaration → the next
      meaning search fails "Text embedder was not found.", P1's bug.
- [x] **4.1 The blend in the key** - `src/services/Search.php` (`scopedKeyParams`, `RESERVED_PARAMS`)
      Rules: BR-9, BR-10, BR-11, BR-12 - Verify: TS-1 step 4, TS-4 step 2, TN-8, TN-13, TN-14, regression rows 3-4
      *As built (9 Nov 2026):* for a collection declaring `semantic`, `exclude_fields` always holds
      `embedding` (BR-10), and the new `Search::MEANING_PARAMS` (`query_by`, `query_by_weights`,
      `prefix`, `vector_query`) are reserved like `RESERVED_PARAMS`; a word-only collection still
      embeds a caller's value for them (regression row 3). **The key blends only when the LIVE
      collection has the meaning field**, as the state table needs ("Search is unchanged until the
      rebuild") and B3 guards: `Search::liveMeaning()` reads the live schema through
      `Collections::getLiveSchema()` (alias, then version: two requests), caches `{field, remote}`
      for 300 s under the tag `Search::LIVE_MEANING_TAG`, and a failed read is "no field" for 60 s,
      so the page still gets a word search. `Search::forgetLiveMeaning()` invalidates the tag after
      `apply`'s create and alter and after each alias swap in a recreate. **Remote or built-in comes
      from the live field's `model_name`**, not the declaration, since the live field is the one
      searched until a rebuild. `blend()`: the key's preset's `query_by` (else `search.preset`'s), its
      `query_by_weights` (1 each when absent or the wrong length) plus their lowest for `embedding`,
      `prefix` per field for a remote model (the preset's: one value repeated, or a list of the right
      length, else `true`; `false` for `embedding`), and `vector_query` `embedding:([], alpha: <w>[,
      distance_threshold: <t>])` (numbers without trailing zeros). No word field → no blend and a
      warning. **TN-13** is a problem in `Settings` (the `presetProblems()` loop): a semantic
      collection whose `search.preset` is unset, or declared without a non-empty `query_by`; an
      undeclared preset keeps its own TN-4 problem only. Tests: unit `SearchTest` +7 (built-in
      blend with the caller's values ignored and the read cached; remote prefixes; no blend before
      the field is live, then a re-read after forgetting; an unreadable state; a changed weight;
      word-only unchanged with no request made; no preset `query_by`), `SettingsTest` +1 (TN-13),
      4 fixtures given a preset; integration `RecreateTest` +1 (TS-1 step 4, TN-8, TN-14, regression
      rows 3-4, a multi-search) and TS-4 steps 1-3 now check the key (still blends while a rebuild is
      pending, alpha 0.7, nothing after switching off); `ConsoleTest` fixture given a preset.
      Mutations caught: no live check, blanket `prefix=false`, `vector_query` without `query_by`,
      `embedding` not excluded. Note: `Collections::apply()` does not push presets (the console's
      `apply` does through `Presets::apply()`), so a service-level test pushes them itself.
- [x] **5.1 Utility and status** - `src/utilities/Utility.php`, `src/templates/_utility.twig`, `CollectionsController::actionStatus`, translations
      Rules: BR-15 - Verify: TS-1 step 5, B5 #1
      *As built (9 Nov 2026):* the line is ONE builder, `SemanticConfig::describe()`, read from the
      declaration, which both surfaces call: status prints it indented under the collection's
      heading, the utility as `<p data-semantic="<handle>">` under the alias (the §7 test hook).
      Weight and threshold are written by `Search::number()` (now public, `@internal`), so 0.3 is
      "0.3"; the threshold is `getDistanceThreshold()` (the tuned default once 6.1 fills the
      table), else "none". The key is appended as ", key $NAME" only when `apiKey` is a `$VAR`
      reference (`keyReference()`): a literal key, already a BR-3 problem, is never shown, and
      nothing resolved ever is (BR-4). The BR-6 reason needed nothing new: 2.2's
      `recreateReasons` already reach status's `! <reason>` lines and the utility's Schema list.
      Two translation keys (with and without the key). Tests: unit `SemanticConfigTest` +1 (line,
      provider key by name with the value set in the environment, a literal never shown);
      integration TS-1 step 5 in `RecreateTest` (status and the rendered utility after the
      rebuild: the line once, posts shows nothing, the stub key's value nowhere). Mutations
      caught: hook attribute renamed, status line not printed.
- [x] **6.1 craft5 replay and thresholds** - `Semantic::THRESHOLDS`, `composer test:semantic`, `tests/integration/SemanticRealModelTest.php`, `tests/_data/semantic/replay.json`; craft5's `config/typesense-sync.php` gains `semantic` on `content` (`from` its text fields, `ts/all-MiniLM-L12-v2`)
      Rules: BR-12, BR-16 - Verify: TS-5, TS-2 (B5 #4)
      *As built (2 Dec 2026):* `THRESHOLDS` =
      L12 → **0.7**. 13 documents could not separate a match from nonsense, so
      `_store-screenshots/seed/replay-content.php` added 24 Harbour journal entries (37), worded
      clear of "candle" and of words a typo away from it. Tuned from one run with no threshold
      (`replay.php` records every hit's `text_match` and `vector_distance`): nonsense's nearest
      meaning hits sit at 0.714 ("tax return deadline" → Delivery and returns) to 0.89; the
      useful matches for failed searches at 0.45 to 0.69, and "directions" → Visiting the studio at
      0.704, the one useful match 0.7 loses (0.71 keeps it with 0.004 to spare). 0.8 (P1's value)
      let every nonsense search through. Result at 0.7: 14 of the 20 failed searches find
      something (candle, jug and newsletter, which the site lacks, and pillowcases, directions and
      sustainable still find nothing); every successful search keeps its first hit; all 7 nonsense
      find nothing. Side by side: `tests/_data/semantic/replay-review.md` (before/after JSON
      beside it). TS-2 on 30.0: `SemanticRealModelTest` (group `real-model`) on the new
      `typesense-semantic` service (profile `semantic`, 1 GB, model volume, skip-mem-check);
      `test:integration` skips the group, so `composer check` never runs it (B3). craft5:
      `semantic` on `content` (from title, summary, keywords; no threshold declared, so the
      plugin's applies), its Typesense gains `TYPESENSE_SKIP_MEM_CHECK=1` (the host-wide check
      refused the model: the plugin said "The server does not have enough memory for this model"
      and changed nothing), and `vendor/webdna/typesense-sync` points at this worktree.
      **Sam's verdict (AC-7), 2 Dec 2026:** approved at 0.7.
- [x] **6.2 Release** - `README.md` (semantic section: models, memory, cost sentence, provider outage, insights note, BR-9 note if the fallback applies), `examples/config/semantic.php`, `CHANGELOG.md` 1.3.0, `docs/store-listing.md`; the craft5 browser pass of the utility line; Sam approves copy
      Rules: BR-16, BR-17, non-functional - Verify: B5 #1-#3, ExamplesTest, ReadmeTest
      *As built (2 Dec 2026):* main merged
      (CHANGELOG: 1.3.0 above main's `1.2.0 - 2026-12-02`). README checked against every item
      (models and recommendation, memory with its date, speed, cost sentence, provider outage beside
      the model choice, server log, trial limits; BR-9 note under Search pages, BR-16 under
      insights) and given the tuned table. Example names 0.7; profile lists `test:semantic`.
      **The craft5 browser pass found three defects, fixed with Sam's go-ahead** (BR-8 and TN-6
      above say how): a trial outlasting the client left its collection behind and was misreported
      (cc7280c); the utility queued a refused rebuild instead of saying so; a leftover trial was
      listed nowhere (d848ba5). Re-pass on craft5: `content` shows its line (threshold 0.7); a
      provider declaration on `people` (dummy `$TYPESENSE_DEMO_EMBED_KEY`, `url` a closed port)
      shows `key $TYPESENSE_DEMO_EMBED_KEY`, never the value; its rebuild is refused on the page
      with "The provider could not be reached" and nothing queued; the leftover trial was listed,
      then deleted. Screenshot 10 taken (`content`'s row; the store listing says why not a provider
      row). B5 #1 green on 8.2 and 8.4 (unit 408, integration 246), Commerce 7, #2 no output, #3
      valid, #4 OK.
      **Sam's copy approval:** approved as written (Sam, 2 Dec 2026): README "Search by meaning", the CHANGELOG 1.3.0 entry,
      the store listing's meaning paragraph and keywords, and the new utility and trial wording.

---

# Appendix A - Open questions

| # | Question | Owner | State |
|---|---|---|---|
| 1 | St Monica's Typesense Cloud cluster: which RAM tier the chosen built-in model needs (P1(e) gives the floor), and the client agreeing the running cost; and their own top-20 failed and successful searches replayed on a copy of their collection, as TS-5 does on craft5. | Sam, with St Monica | Open - blocking St Monica's switch-on (not the build or the release) |
| 2 | A copy of one St Monica collection's documents and its Insights top-20 failed and successful searches, for TS-5. | Sam | Closed 2 Dec 2026: TS-5 replays on craft5 instead (Sam); St Monica's replay moves to row 1, before their switch-on |
| 3 | Which built-in model St Monica uses (`ts/all-MiniLM-L12-v2` recommended for English text). P1(e) separates neither: same floor (about 320 MB), same speed, same file size, and e5-small's first search after loading is slower (1 s against 0.1 s). | Sam | Closed 2 Dec 2026: `ts/all-MiniLM-L12-v2` (Sam) |
| 4 | The seven P1 questions. | Claude (task 1.1) | Closed 6 Nov 2026: answers in the profile's "Embedding fields" traps; BR-4 to BR-9, BR-12 and BR-13 revised in v1.1 |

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

- [x] Every AC in §7 passes (AC-7 by Sam's recorded judgement)
- [x] Every BR in §5 is enforced, not merely intended
- [x] TN-1 to TN-15 behave as specified
- [x] The regression checks pass
- [x] The test hooks in §7 exist
- [x] B5 runs clean on PHP 8.2 and 8.4, the Commerce leg included
- [x] Appendix A rows 2-3 closed (row 4 closed 6 Nov; row 1 may stay open: it blocks St Monica, not the release)

*Release check (8 Dec 2026), on `feature/1.3.0-semantic-search` from `f4f6cca`, before Sam
fast-forwards main, pushes and the 1.3.0 tag goes up:* each AC, BR, TN, regression row and hook
was traced to the test or recorded manual check that proves it. AC-1 to AC-3 and TS-2 are
`SemanticRealModelTest` (B5 #4); AC-4 to AC-6, TS-1, TS-3 and TS-4 are `RecreateTest`,
`UtilityTest`, `ConsoleTest` and the unit services; AC-7 and TS-5 are Sam's verdict in 6.1; BR-16
and BR-17's README sentences are 6.2's README check. BR-4's "event the plugin fires for display"
holds trivially: the plugin fires none. TN-1's refusal is the config-problem refusal every
`semantic` problem goes through (`SettingsTest::testSemanticProblemsAreConfigProblems`). The
trial's sentences are Craft translation keys whose key is the English text, so asserting the
wording asserts the key. **Closed in this check:**
**TN-10 had no test** (the stub's `down` switch was unused):
`RecreateTest::testAProviderDownAtSearchTimeFailsOnlyThatCollectionsSearch` now shows that a
blended search fails with Typesense's error while the provider is down and a word-only collection
still answers. **AC-4's rule:** TS-1 now also asserts that the rule (curation) set stays linked
through the rebuild, beside the synonym set. **Two intermittent RecreateTest failures** (PHP 8.2:
a timed-out batch swapped in; the passing trial saw 0 provider calls): both tests embedded fixed
titles, against the profile's "provider calls on 30.0 are not a fixed count" trap, so a warm
server cache could answer for the stub. They and `testASlowEmbedderIsWaitedFor` now use titles the
server has never embedded, and the trial counts its document's call by text rather than all calls
(3 consecutive runs green). This is likely the unidentified 8.2 failure of 2 Dec. **Commerce leg
PHPStan** failed with no code change: its unlocked install took PHPStan 2.4.0, which flags
`Analytics`'s `[$rule, $payload] = ... ?? [null, null]` null checks as always false. Rewritten to
check the looked-up pair once, same behaviour (profile note added).
**B5 #1** on PHP 8.2 and 8.4: ECS "No errors found", PHPStan "[OK] No errors", unit
`OK (408 tests, 1873 assertions)`, integration `OK (247 tests, 3662 assertions)`; Commerce leg on
both, PHPStan clean and `OK (7 tests, 77 assertions)`. **B5 #2** no output. **B5 #3**
"./composer.json is valid". **B5 #4** `OK (1 test, 10 assertions)`. **B5 #5** has no `craft`
executable in the test harness, so it ran on craft5: `collections/apply --dry-run` with `people`
declaring a provider and a dummy key printed the key 0 times, masked as `••••` and its last four.
The manual browser row is 6.2's craft5 pass (2 Dec); nothing it covers has changed since.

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
| 2026-11-06 | 0.1 | First draft from the scope note and Sam's answers: St Monica first on a built-in model; provider accounts are the client's; a `semantic` key; the blend in the key; tuned thresholds; replay as the proof | Sam Birch |
| 2026-11-06 | 1.0 | Approved by Sam. Appendix A rows 1-4 stay open: each blocks a named task or St Monica's switch-on, not the start of the build | Sam Birch |
| 2026-11-06 | 1.1 | Probe P1 on 30.0 (task 1.1). **BR-6:** adding `semantic` is always a rebuild, never an alter (a partly failed alter answers success, and a re-added field reuses stale vectors). **BR-7:** rotation is one drop-and-add PATCH, never Typesense's documented key PATCH (broken on 30.0), refused when anything but the key differs. **BR-8:** classified by the recorded 30.0 texts, plus a fifth sentence for a server that stops answering; the trial cannot see a container's memory limit. **BR-9:** the fallback applies (the key embeds `query_by` and weights), plus a per-field `prefix` for provider models. **BR-4:** refusals and `embedding_error` echo the key. **BR-5:** the filled-in values are named. **BR-12:** the threshold spares word matches. **BR-13:** 50 docs and 120 s confirmed. TS-4 steps 4-6, TN-12 reworded, TN-14 and TN-15 added; the real-model service needs `TYPESENSE_SKIP_MEM_CHECK`. Appendix A row 4 closed | Sam Birch |
| 2026-12-02 | 1.2 | Sam: the model is `ts/all-MiniLM-L12-v2` (Appendix A row 3 closed), and the thresholds are tuned on craft5, not St Monica (row 2 closed). TS-5 becomes the craft5 replay on craft5's local Typesense with `replay.json`; AC-7, BR-12, the fixtures, TS-2 step 1, phase 6 and task 6.1 follow; St Monica's own replay joins row 1, before their switch-on. 1.2.0 is tagged, so 1.3.0 is semantic search; the build branch takes main before 6.2 | Sam Birch |
