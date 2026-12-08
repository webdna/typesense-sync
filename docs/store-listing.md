# Plugin Store listing — draft

**Status:** drafted by Claude, 30 Sep 2026. Sam set the price and approved the text and the icon on
19 Oct 2026 (spec Appendix A, #1, #3 and #4); the screenshots are still Sam's. Nothing here is
published until Sam submits it. **1.1.0 (30 Oct 2026):** the *Rules and synonyms* paragraph, the
keywords and screenshots 6–7 are new, drafted by Claude and not yet reviewed (rules spec Appendix A
#2). **1.2.0 (6 Nov 2026):** the *Search insights* paragraph, the stopwords (rewritten for
server-owned sets, 5.2) and presets lines and the keywords are new, drafted by Claude and approved
by Sam as written (6 Nov); screenshots 8–9 are still to take. **1.3.0 (9 Nov 2026):** the *Search
in your visitors' own words* paragraph, the keywords and screenshot 10 are new, drafted by Claude
and approved by Sam as written (2 Dec; semantic search spec task 6.2).

## Fields

| Field | Draft |
|---|---|
| Name | Typesense Sync |
| Handle | `typesense-sync` |
| Package | `webdna/typesense-sync` |
| Short description | Keep your content in a Typesense search index, with safe, filtered search keys for your pages. |
| Categories | Search · Developer Tools |
| Keywords | typesense, search, index, instant search, search keys, analytics, curation, synonyms, pinned results, search insights, stopwords, no results, semantic search, hybrid search, vector search, embeddings |
| Edition | One edition: **$99**, renewal **$29** a year (Sam, 19 Oct 2026) |
| Licence | Craft License |
| Requires | Craft CMS 5.6+, PHP 8.2+, Typesense 30.0+ |
| Documentation URL | https://github.com/webdna/typesense-sync/blob/main/README.md |
| Changelog URL | https://raw.githubusercontent.com/webdna/typesense-sync/main/CHANGELOG.md |
| Repository | https://github.com/webdna/typesense-sync (**Sam — to create**) |
| Icon | `src/icon.svg`: a magnifier holding two sync arrows (approved by Sam, 19 Oct 2026) |

## Long description

Typesense Sync keeps your Craft content in a [Typesense](https://typesense.org) search index and
gives your search pages a safe, short-lived key. You declare what to index and what a result
looks like. The plugin does the rest.

### The index follows your content

When an editor publishes, disables, deletes or restores an entry, the change reaches search
within moments, through Craft's queue. User status changes are followed too, without anyone
saving the user. Nothing is indexed unless you declare it, and a save never fails because the
search server is down.

### Change the schema without taking search down

The utility shows how each collection differs from what your code declares. Apply the
difference in place, or recreate the collection: a new version is built beside the live one, and
search switches to it only when it is complete. Collections that join to one another are rebuilt
together, in the right order, so joins keep working.

### Search keys that can only read what the page may show

`craft.typesense.searchConfig('content')` hands your search page everything it needs, including
a key that can only search, expires within the hour, never returns pending or expired entries,
and never returns the fields you mark private. The admin key never reaches a template.

### Rules and synonyms your editors can manage

A **Typesense** section in the control panel lets editors decide what a search shows: pin entries
to the top for a search term, in their chosen order, hide others, and give a rule start and end
dates so a promotion runs on its own. Synonym groups make *care home* find *nursing home*. Every
change is live on save. Craft keeps the record, so rules survive every rebuild, move from staging
to production by export and import, and a change made in the Typesense dashboard is shown as out of
step and put back. A set someone already made by hand can be adopted in one command.

### See what visitors search for

Switch on insights for a collection and an **Insights** tab shows the most popular searches and the
searches that found nothing over the last 7, 30 or 90 days, with how each moved against the period
before. Beside a search that found nothing, *Add synonym* and *Add rule* open the form with the
search filled in, so a failed search is fixed in two clicks, and the list says once it has been. A
separate permission lets someone see insights without changing anything. Only totals per search
term are kept, never who searched, for 400 days.

Editors can also keep sets of **stopwords**, the words search ignores, and pick one set per
collection, with no change to the site's code. A common English set ships with the plugin.
Developers can name a collection's search settings once as **presets** in config, instead of
repeating them in the page's JavaScript.

### Search in your visitors' own words

Switch a collection to search by meaning and "somewhere quiet to read" finds the library garden
page, though it never uses those words, while a search for "library garden" still puts that page
first. Word search and meaning search are blended into one list inside the search key, so your
site's search code does not change. Use a model that runs on your own Typesense server, with no
outside service and no fee per page, or OpenAI or any OpenAI-compatible provider on your own
account. Switching on rebuilds the collection beside the live one, and the plugin tries the model
on one page first, so a refused key or a server short of memory is reported in plain words and
live search is never touched. A threshold keeps nonsense from finding anything, so the searches
that found nothing in Insights stay worth reading. The provider key stays in your environment and
is masked in everything the plugin prints.

### Built in, off until you need it

- Users, categories and Craft Commerce products as sources
- Popular searches, searches with no results, and view counters that survive every reindex
- Collections that reference each other, with joined searches
- Copy-in example configs, result classes and Alpine.js search components

### For developers

Configuration lives in `config/typesense-sync.php`, so it is versioned with your code, and every
key is validated: a typo is reported instead of silently ignored. Each kind of result is a small
PHP class. Events let you add fields, exclude elements, reroute content and narrow search keys.
Console commands cover setup, reindexing and rebuilds, with exit codes a deploy script can trust.

Requires Typesense 30.0 or later, self-hosted or Typesense Cloud.

## Screenshots to take (Sam)

1. Utilities → Typesense Sync with two collections: one up to date, one out of date with its field
   difference listed.
2. The recreate confirmation (typed handle), with its dependants named.
3. Plugin settings with environment variables and a successful *Test connection*.
4. The analytics pane, with its rules up to date.
5. A search page built from `examples/alpine/search.twig`.
6. The Typesense section's Rules tab: several rules, one Scheduled, drag handles showing.
7. A rule's edit screen with two pinned entries and one hidden.
8. The Insights tab over 7 days: popular searches with their change, and no-result searches with
   *Has a synonym* on one, *Has a rule* on another and one still to fix. (Over 30 days the demo's
   searches all read *New*.)
9. The Stopwords screen: the shared-server notice, `common_en` and one site set in the table, and
   the Collections picks below with one collection on `common_en`.
10. Utilities → Typesense Sync, the `content` row searching by meaning: its *Searches by meaning*
    line under the alias (`ts/all-MiniLM-L12-v2`, from title, summary, keywords, weight 0.3,
    threshold 0.7), 37 documents, up to date. A provider model's `key $NAME` is not shown: a provider
    row cannot be built on craft5 without a real account, so it would read out of date.

## Before submitting

- [x] Price and renewal: $99, renewal $29 (Appendix A #1)
- [ ] GitHub repo, Packagist and the developer account connected (Appendix A #2)
- [x] Text reviewed and approved (Appendix A #3)
- [x] Screenshots taken (Appendix A #3): 1–5 on 19 Oct, in `_store-screenshots/shots/out/typesense-sync/`
- [x] Icon approved (Appendix A #4)
- [ ] `1.0.0` tagged with a matching `CHANGELOG.md` heading
- [ ] 1.1.0: the rules paragraph and keywords reviewed (rules spec Appendix A #2)
- [x] 1.1.0: screenshots 6–7 taken (6 Nov; rules from `_store-screenshots/seed/ts-rules.php`)
- [ ] `1.1.0` tagged with a matching `CHANGELOG.md` heading
- [x] 1.2.0: the insights paragraph, stopwords and presets lines and keywords reviewed (Sam, 6 Nov)
- [x] 1.2.0: screenshots 8–9 taken (6 Nov, `_store-screenshots/shots/out/typesense-sync/08-insights.png`,
  `09-stopwords.png`; `node shots/shoot.mjs typesense-sync:08-insights` retakes one)
- [ ] `1.2.0` tagged with a matching `CHANGELOG.md` heading
- [x] 1.3.0: the meaning paragraph and keywords reviewed (Sam, 2 Dec; semantic search spec 6.2)
- [x] 1.3.0: screenshot 10 taken (2 Dec, `_store-screenshots/shots/out/typesense-sync/10-semantic-line.png`;
  `node shots/shoot.mjs typesense-sync:10-semantic-line` retakes it, with `TYPESENSE_DEMO_PROVIDER` unset)
- [x] `1.3.0` tagged, with the CHANGELOG's "Unreleased" replaced by the date (8 Dec 2026)
