# Release Notes for Typesense Sync

## 1.3.0 - Unreleased

### Added
- Search by meaning: a `semantic` key on a collection names the text fields its meaning is read from and a model, either built in to the Typesense server (`ts/<name>`) or a provider's (`openai/<name>`, OpenAI or any OpenAI-compatible address). Typesense works out each page's meaning as it is indexed, into a field named `embedding` that is never returned to the browser. A collection without `semantic` is unchanged.
- Every key the plugin signs for a collection searched by meaning blends the word search its preset describes with a search by meaning, with no change to the site's search code. `weight` (default 0.3) sets how much meaning counts, and `distanceThreshold` drops weak matches by meaning, never a page that matches the words, so an exact title still comes first. A collection with no threshold is warned that its searches will always find something.
- Before any build that adds or changes a meaning field, the plugin tries the model on one page in a throwaway collection. A refused key, an unknown model, a server short of memory, an unreachable provider, a server that stops answering or a model still loading is reported in plain words, nothing is built, and live search carries on. A rebuild started from the utility is tried before it is queued, so the answer is on the page, and the utility lists any trial collection a stopped run left on the server.
- `collections/apply --semantic-key` sends a rotated provider key in one request the server checks, without indexing anything again. It refuses when anything but the key has changed.
- `collections/status` and the utility show each collection searched by meaning: its model, fields, weight, threshold and the environment variable holding its key.
- `examples/config/semantic.php`, a complete config with a built-in model and a provider commented out.
- The `semantic` service on the plugin.

### Changed
- Adding `semantic` to a collection, or changing its fields, model, address or prefixes, makes `collections/apply` report that the collection needs a rebuild, saying why. Search keeps its current version until the rebuild. Removing `semantic` drops the field in place, with no rebuild.
- On a collection searched by meaning, the key fixes `query_by`, `query_by_weights`, `vector_query` and, for a provider model, `prefix`, so the page's own values for them are ignored. Its `search.preset` must set `query_by`.
- Imports into a collection searched by meaning go in batches of at most 50, each allowed 120 seconds and never retried by the client, since a provider would be paid twice.
- A provider key is read only from an environment variable, and is masked (`••••` and its last four characters) in every message, log line and dry run the plugin prints, including the provider's own errors.

## 1.2.0 - 2026-12-02

### Added
- An **Insights** tab on each collection, switched on with `insights => true`: the popular searches and the searches that found nothing over the last 7, 30 or 90 days, with how each popular search moved against the period before. *Add synonym* and *Add rule* open the usual forms with the search filled in, and the list says once a search has an enabled synonym or rule. Every empty state says why it is empty, including when the server may not be recording searches.
- `insights => true` declares two analytics rules per collection, `insights_popular` and `insights_nohits`, each with its own destination keeping up to `analytics.insightsLimit` searches (default 1000). They are applied, reported and removed like declared rules; switched back off, apply deletes them and keeps their destinations. A declared rule may not use either handle.
- `typesense-sync/insights/update [<collection>]`, the daily update: it copies each insights list into Craft and keeps what each search gained since the update before. The first update is a starting point; running it twice in a day changes nothing; it creates a missing insights rule or destination before reading, and never changes one that exists. Opening Insights when the last update is over a day old queues one update. Counts older than 400 days are deleted.
- A **View search insights** permission (`typesense-sync:viewInsights`), which gives the Insights tab and nothing else. *Manage Typesense rules* includes it.
- A **Stopwords** screen (**Typesense → Stopwords**) for the Typesense server's stopword sets. Sets belong to the server and are shared by every site and environment using it, so the screen lists every set, whoever made it, and creates, edits and deletes any of them; the plugin keeps no words in Craft. A set holds 1 to 1,000 single words with an optional locale; a phrase is refused, not split.
- Each collection picks one stopword set or none, on the same screen; none until an editor picks one. Every key the plugin signs for a collection with a pick names that set, so stopwords apply with no change to the site's code and the browser cannot switch them off. A key for a collection with no pick names no set, so upgrading changes no search.
- The plugin ships `common_en`, 54 common English words: `collections/apply` and setup create it when the server has no set of that name, and never change one that exists.
- A picked set missing from the server fails every search on that collection, so deleting a set a collection here picks is refused; `collections/status`, the utility and the section report a missing pick; and `collections/apply` and setup exit 1 for one.
- `rules/export` writes the collection's stopword pick with its set's locale and words, and `rules/import` picks the same set (creating it when the server lacks it, never overwriting one that exists, and saying when the words differ). A file without the key, such as one from 1.1, leaves the pick alone. `rules/prune` deletes the pick, never a set.
- Presets: `presets` on a collection names its search settings in config, pushed as `<live name>_<handle>` by `collections/apply` and setup and shown in `collections/status` and the utility. `search.preset` is the preset every key names, and `searchConfig(handle, {preset: 'x'})` picks another declared one. A preset may not set what the plugin or the request owns. A preset on the server that config does not declare is listed, never deleted.
- The `insights` service on the plugin.

### Changed
- `collections/apply` also applies the analytics rules, declared and insights, after the collections, so it is the one deploy step. With `--collection` it applies only that collection's rules.
- The Alpine search example (`examples/alpine/search.js`) sends `query_by` and `per_page` only when given its `queryBy` and `perPage` options, so with a preset `typesenseSearch()` lets the preset decide; its page count follows the `per_page` Typesense applied. `search.twig` passes `queryBy` itself. A copy made from 1.1 that always sends `query_by` fails every search on a collection whose preset sets `query_by_weights`, unless the field counts match.
- `stopwords` and `preset` are reserved key parameters: a caller or a `Search::EVENT_DEFINE_SCOPED_KEY` handler cannot set them.
- Uninstalling also drops the stopword-pick, search-count and insights-update tables. Every stopword set (`common_en` included), the presets and the insights rules stay in Typesense; the README says how to remove them.

### Fixed
- A synonym word containing markup could break out of the synonym group form, which wrote each word into its text box unescaped. Every word is now escaped.

## 1.1.0 - 2026-11-05

### Added
- A **Typesense** section in the control panel, with a page per declared collection, where editors manage rules and synonyms. It needs the new *Manage Typesense rules* permission and appears only while the connection is configured.
- Rules: for a search term, matched exactly or contained, pin up to 20 entries in order and hide up to 100, with optional start and end dates. *Also match synonyms* makes a rule fire for its term's synonyms too. Drag to set which rule wins, and switch a rule off without deleting it. Pinned entries still obey the search key's publication window and filters.
- Synonym groups: all equal, or one way from a main term.
- Craft holds the rules and Typesense holds a copy. The plugin owns one curation set and one synonym set per collection, pushes them on every save, links them to every collection version it builds, and keeps any set someone linked by hand. An edit saved while Typesense is unreachable is kept and pushed again from the queue.
- Each collection shows whether Typesense matches Craft (not live yet, or out of step after a dashboard edit), in the section, the utility and `collections/status`. `collections/apply` and `setup` put Craft's version back.
- `rules/export` and `rules/import` move a collection's rules and synonyms between environments, matching entries by uid, then by section and slug, and listing anything they cannot find.
- `rules/adopt` brings a curation or synonym set made by hand in Typesense under the plugin, listing any item that uses an option the section does not offer, and unlinks the original without deleting it.
- The utility lists rows left by a collection no longer declared, and `rules/prune` deletes them.

### Changed
- Uninstalling drops the plugin's rules and synonyms tables. The sets stay in Typesense, linked, so search is unchanged; the README says how to remove them.

## 1.0.1 - 2026-10-23

### Changed
- New plugin icon: a white glyph on a black circle, with a white icon mask for the control panel nav.

## 1.0.0 - 2026-10-19

### Fixed
- Saving the plugin settings no longer fails with an error when a connection setting names an environment variable that is set but empty; the empty value is saved like any other.
- *Test connection* and `setup` no longer refuse a correct search-only API key because another key on the server starts with the same four characters. A key that genuinely allows more than search is still refused.

## 1.0.0-beta.2 - 2026-10-01

### Added
- A collection can name the field its documents carry their type in with `typeField` (default `type`), so documents that use `type` for a field of their own keep it. `BaseFormatter`'s schema and documents both follow it, `SchemaContext::getTypeField()` gives it to a formatter's schema, and a value that is not a field name or that names another base field is reported as a problem.
- `Search::EVENT_DEFINE_SCOPED_KEY` is cancellable: a handler that sets `$event->isValid = false` refuses the key, and `scopedKey()`, `searchConfig()` and `scopedKeyParams()` return null, so a page fails closed when a filter its key must carry cannot be built.

## 1.0.0-beta.1 - 2026-09-30

### Added
- Connection settings in the control panel, environment-variable aware, with a *Test connection* button that checks the server version (30.0 or later) and refuses a search-only key that can do more than search.
- Collections, sources and analytics declared in `config/typesense-sync.php`, validated in full: unknown keys, undeclared collections, missing formatters, conflicting fields, clashing names and reference cycles are all reported.
- Sources for sections (with per-entry-type overrides), category groups, users and Craft Commerce product types. The Commerce source is optional and warns rather than fails when Commerce is absent.
- The index follows content: saves, disables, deletes and restores queue a deduplicated sync, as do user status and group changes. Drafts, revisions, bulk resaves and nested entries are skipped, and a save never fails because of Typesense.
- `BaseFormatter`, `FormatterInterface` and `SchemaContext` for turning elements into documents, with root-relative URLs and a publication window that needs no cron.
- Reindex with optional prune (skipped when a run builds nothing), and counter fields kept through every reindex.
- Apply (create, or alter in place) and recreate (rebuild beside the live version behind an alias, then swap), with collections that reference each other rebuilt together in dependency order.
- Short-lived scoped search keys with the publication window, a caller's filter and excluded fields embedded, and `craft.typesense` for templates, which returns null instead of throwing.
- Search analytics: popular searches, searches with no results, and view counters, applied as a diff; an events-only key command; and a report.
- Utilities → Typesense Sync: connection, problems, each collection's version, document count and schema difference, analytics rule states, and Apply, Reindex and Recreate actions.
- A "Sync to Typesense" element action and edit-screen menu item.
- Console commands: `setup`, `sync`, `sync/element`, `sync/flush`, `collections/status|apply|recreate` and `analytics/status|apply|report|create-events-key|remove`, each exiting non-zero on failure.
- Events: `Sync::EVENT_BEFORE_INDEX_DOCUMENT`, `Sync::EVENT_AFTER_SYNC`, `Sync::EVENT_AFTER_DELETE_DOCUMENT`, `Targets::EVENT_RESOLVE_TARGET`, `Targets::EVENT_REGISTER_ELEMENT_TYPES` and `Search::EVENT_DEFINE_SCOPED_KEY`, plus `sync->queueElement()`.
- Copy-in examples: configs, formatters and Alpine.js search and view-counter components.
