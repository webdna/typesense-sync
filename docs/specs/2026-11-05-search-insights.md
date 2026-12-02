---
spec: Stopwords, presets and search insights
slug: search-insights
status: approved
version: 1.1.3
date: 2026-11-06
author: Sam Birch
client: webdna (Plugin Store product); first site St Monica Trust
approver: Sam Birch
profile: _PROFILE.typesense-sync.md
related: [2026-09-30-typesense-sync.md, 2026-10-29-typesense-rules.md, _scope/semantic-search.md]
---

# Stopwords, presets and search insights

> **Status:** approved (1.1 revision, Sam, 6 Nov 2026) - **Version:** 1.1.2 - **Profile:** `_PROFILE.typesense-sync.md` - **Release:** 1.2.0
> Editors can see what people search for and what finds nothing, fix a failed search in two clicks,
> and tell search which words to ignore; developers can set how search behaves in one place.

---

## 1. How it works

The **Typesense** section in the control panel gains an **Insights** tab on each collection's page,
and a **Stopwords** screen beside the collections. **Insights** shows what visitors searched for over the last 7, 30 or 90 days: the most popular
searches, how each moved against the period before, and the searches that found nothing. Beside each
search that found nothing are two buttons, **Add synonym** and **Add rule**. Each opens the form
editors already use, with the search filled in, so "nursing hom" finding nothing becomes a synonym of
"nursing home" in two clicks. Once a failed search has a synonym or a rule, the list says so.

**Stopwords** are words search ignores, such as *the*, *please* or *near me*'s *near*. A search for
"the garden room" then searches "garden room". Typesense keeps stopwords in named **sets** on the
server, and a search names one set. The Stopwords screen lists every set on the server, whoever made
it, and creates, edits and deletes them. The plugin ships one, **`common_en`**: the 54 common English
words of Typesense Cloud's own set, added to the server when it is missing. **Each collection uses one
set or none, and none until an editor picks one.** Saving a set or a pick puts it live straight away,
on every search the site makes through the plugin, with nothing to change in the site's own code.

**A set belongs to the Typesense server, not to the site.** Every site and environment using that
server shares it, so editing `common_en` on staging changes it for production too when the two share
a cluster. The screen says so. That is why the plugin keeps no copy of the words: the server is the
one place they live, and Craft stores only which set each collection uses.

For developers, **presets** name a collection's search settings (which fields are searched and how
heavily each counts, the sort, results per page) once in the plugin's config file. The site's search
picks them up without those settings being repeated in its JavaScript. They are shown, read only, in
the utility. Presets stay in config because a wrong setting breaks search for everyone, and that is
a developer's change to make and test.

The one idea under insights: **Typesense keeps only a running all-time count for each search, with no
dates.** So once a day the plugin copies the counts into Craft and keeps the difference since the day
before. That difference is what makes "the last 7 days" and "up or down on last month" possible.
Typesense remembers only the most popular searches (the top thousand by default), so a rare search
can drop off its list and come back. Figures for the long tail are therefore approximate. The most
popular searches, the ones worth acting on, are exact. Showing only Typesense's all-time totals was
rejected: a search that was popular two years ago would top the list for ever.

**Vocabulary**

| Term | Means |
|---|---|
| Insights | The tab showing what was searched for in a period, and what found nothing |
| No-results search | A search that showed the visitor nothing at all |
| Stopword | A single word search ignores |
| Stopword set | A named list of stopwords held on the Typesense server and shared by everything using it |
| Pick | The one stopword set a collection uses, or none |
| Preset | A named set of search settings declared by a developer, applied to the site's searches |
| Daily update | The once-a-day copy of Typesense's counts that insights are built from |

---

## 2. Scope

**In scope**

- One Stopwords screen for the whole server. Editors list, create, edit and delete stopword sets
  (name, locale, single words), including sets made outside the plugin, live on save.
- The shipped `common_en` set, added to the server by setup when it is missing.
- Each collection picks one set or none (none by default), applied to every search made with the
  plugin's search keys.
- Presets declared in config, pushed with the rest of the setup, applied to the site's searches,
  and shown with their state in the utility.
- Insights switched on per collection by the developer, with one setting.
- The daily update, run by a scheduled command and also started when someone opens Insights after
  a day without one.
- The Insights tab: popular searches and no-result searches for 7, 30 or 90 days, with the change on
  the period before.
- Add synonym and Add rule from a no-result search, and a note once one exists.
- A separate permission to view insights.
- One setup command for every environment, which the guide tells sites to add to their deploy steps.
- A collection's pick, with its set, travels in the existing export and import.

**Out of scope**

| Not doing | Why |
|---|---|
| Semantic ("search by meaning") search | Its own scope note: model, memory and cost questions to settle first |
| Searches broken down by filter ("within Care homes") | Each search and filter pair would count separately, splitting the figures. Terms only |
| Who searched for what | The plugin records searches as totals, never per visitor. Nothing personal is kept |
| Click-through and conversion rates | They need the site's front end to report clicks. That is site work, not the plugin's |
| Editing presets in the control panel | A wrong setting breaks every search. Presets stay a developer change |
| Phrases as stopwords | Typesense ignores single words only. A two-word entry is refused, not split |
| Searches across several collections at once in one preset | No site needs it yet |
| Different words per environment under one set name | A set is the server's, shared by every environment using it. An environment that needs its own words uses its own set, under another name |
| A copy of the words in Craft | Sets are editable from anywhere (the Typesense dashboard, another site), so a copy would drift. The server is the one store |
| Adopting a hand-made set into the plugin | No longer needed: every set on the server is listed, editable and pickable as it is |

**Later**

- Dismissing a no-results search from the list (a typo, or one nobody will act on).
- CSV download of a period's figures.
- Charts of a search over time.
- A weekly email of the top no-results searches.
- Shipped sets for other languages beside `common_en`.

---

## 3. User journeys

**Who this is for**

| Group | What they get |
|---|---|
| Editors who manage search | Stopwords, and a quick fix from a failed search |
| Managers | A view of what visitors look for, without being able to change search |
| Developers | Presets in one place, insights with one setting, a daily command to schedule |
| Site visitors | Fewer searches that find nothing |
| Whoever runs the server | Analytics must be switched on for insights to have anything to show |

**1. Fix a search that found nothing**
   1. A manager opens Typesense, then the collection, then Insights. The last 7 days show first.
   2. Under *Searches with no results* they see "nursing hom", searched 41 times.
   3. An editor with the rules permission clicks **Add synonym**. The synonym form opens with
      "nursing hom" filled in. They add "nursing home" and save.
   4. Back on Insights, "nursing hom" now reads *Has a synonym*. Its count falls in the days that
      follow as the search starts finding things.

**2. See what people look for**
   1. On Insights, the manager switches to the last 30 days.
   2. *Popular searches* lists the top searches with their counts and how each moved against the 30
      days before: up, down, or *New*.
   3. The page says when figures were last updated.

**3. Tell search to ignore a word**
   1. An editor opens Typesense, then Stopwords. `common_en` is listed with its 54 words, used by no
      collection. The page says sets are shared by every site using this Typesense server.
   2. They open `common_en`, add *please* and save. The page confirms the set is live.
   3. Under *Collections* on the same screen they pick `common_en` for their collection and save.
   4. A visitor searching "please the garden room" gets the results for "garden room".

**3a. A set of their own**
   1. On Stopwords, an editor clicks **New set**, names it `care_words`, sets locale `en` and enters
      *the*, *near* and *please*, one per line.
   2. They save, then pick `care_words` for the collection instead of `common_en`.
   3. Trying to delete `care_words` while a collection uses it is refused, naming the collection.

**4. Developer sets up**
   1. The developer turns insights on for the collection and declares a preset in the config file.
   2. They run the setup command, or let the deploy run it: the guide shows adding it to the site's
      deploy steps. It creates the analytics behind insights, pushes the preset and adds `common_en`
      when the server has no set of that name.
   3. They schedule the daily command beside the site's other scheduled tasks.

**First run - the empty state.**

- **Insights not switched on:** the tab explains that insights are off for this collection and that a
  developer turns them on.
- **Nothing being recorded:** after two days of daily updates with no searches at all, the tab says the
  server may not be recording searches and names the setting to check. Typesense cannot be asked
  directly whether it records them (BR-23).
- **Switched on, no update yet:** "Insights are on. Figures appear after two daily updates: the
  first only takes a starting point."
- **Switched on, no figures yet:** "Insights started on 5 Nov. Figures appear after the next daily
  update." The first update only takes a starting point (BR-15), so the first figures appear the day
  after.
- **Stopwords, no sets on the server yet** (before the first setup): the screen explains what a
  stopword and a set are, gives an example, says one word per entry, says `common_en` arrives with
  the next `collections/apply`, and offers **New set**.
- **Stopwords, nothing picked:** each collection reads *None* under *Collections*, and the help line
  says search ignores no words until a set is picked.

---

## 4. Data model

**`typesensesync_stopwordpicks`**: one row per collection that uses a stopword set.

| Field | Type | Notes |
|---|---|---|
| id, dateCreated, dateUpdated, uid | Craft standard | |
| collection | string(64) | Collection config handle, as on the rules tables. Unique |
| stopwordSet | string(64) | The set's name on the Typesense server, as typed (BR-2) |

No row means the collection uses no set (BR-3). The words themselves are never stored in Craft: a
set lives on the Typesense server, and the screen reads and writes it there (BR-1).

**`typesensesync_searchcounts`**: one row per collection, kind, search and day.

| Field | Type | Notes |
|---|---|---|
| id | int | |
| collection | string(64) | Collection config handle |
| kind | enum `popular` / `nohits` | Which list the count came from |
| query | string(255) | As Typesense stores it: lower case and trimmed |
| day | date | UTC day of the update |
| total | int | Typesense's all-time count as read that day |
| added | int | Searches since the previous update (BR-14) |

Unique key on (collection, kind, query, day), with indexes on (collection, kind, day).

**`typesensesync_insightsupdates`**: one row per collection and day the daily update ran.

| Field | Type | Notes |
|---|---|---|
| id, dateCreated, dateUpdated, uid | Craft standard | `dateUpdated` is the day's latest run |
| collection | string(64) | Collection config handle |
| day | date | UTC day of the update |

Unique key on (collection, day). An update that finds no searches writes no counts, so only this
table says a collection has been updated before (BR-14, BR-15), which day the next update compares
against, when figures were last updated (BR-13) and since when nothing has been found (BR-23).

**Why this shape.** A period's figure is `SUM(added)` over its days, so a 90-day screen is one grouped
query and never a replay of history. `total` is kept only so the next update can work out its
`added`. Stopwords keep only the pick in Craft: a set is a server-wide object that the Typesense
dashboard or another site can change, so a second copy here would drift, and two environments
sharing a cluster would overwrite each other's copy on every push. Presets have no table, because
they live in config.

**On deletion.** A collection removed from config leaves its pick and counts in place. They are
listed as orphaned and deleted by `rules/prune` (BR-6), which deletes its update record with them
(not counted: on its own it holds nothing worth listing). Pruning never deletes a stopword set:
the set is the server's and may be picked elsewhere. Counts and update records older than 400
days are deleted by the daily update (BR-17). Uninstall drops all three tables (BR-7).

---

## 5. Rules

| # | Rule |
|---|---|
| BR-1 | **Stopword sets live on the Typesense server and belong to it.** The plugin stores no words. The Stopwords screen lists every set on the server (`GET /stopwords`), made by the plugin or not, and creates, edits and deletes any of them. A save PUTs the whole set at once, and the screen then shows the set as the server reads it back: lower case and folded (`café` reads `cafe`, profile Traps). When Typesense is unreachable or refuses the set, nothing is saved, the page says so ("Typesense could not be reached. Nothing was saved."), and the form keeps what the editor typed. Nothing is queued: with no copy in Craft there is nothing to retry from. The screen says, above the sets, that every site and environment using this server shares them. |
| BR-2 | **A set** has a name of 1 to 64 characters from `A-Z a-z 0-9 _ -`, an optional locale (as Typesense takes it, e.g. `en`, up to 16 characters), and **1 to 1,000 words**: Typesense refuses an empty set, so "A set needs at least one word." **A word** is 1 to 64 characters after trimming, letters, marks and digits only (`Stopword::WORD_PATTERN`); anything else is refused with "One word per entry". Words compare as the server will keep them: with no locale or `en` it folds them to ASCII (`Stopword::fold()`), so *café* and *cafe* are one word; in any other locale it keeps the accents and they are two (probed 6 Nov 2026). Repeats collapse. Creating a set under a name the server already holds is refused ("A set named x already exists."). A set's name cannot be changed: a new name is a new set. A refusal saves nothing and lists every reason. |
| BR-3 | **Each collection uses one set or none, and none until an editor picks one** (Sam, 6 Nov 2026). The pick is a row in `typesensesync_stopwordpicks`, made on the Stopwords screen, and may name any set on the server. **A scoped key for a collection with a pick embeds `stopwords`** = the set's name, so stopwords apply with no front-end change and the browser cannot switch the set off or swap it. **A key for a collection with no pick embeds no `stopwords` at all**: 30.0 reads an embedded `''` as a set named `` and fails every search ("Could not find the stopword set named ``", probed in task 1.6), so *none* cannot be locked in. Such a request may name a set for its own search alone, which changes only what that visitor sees and what the editor has already made public. `stopwords` stays a reserved parameter a caller or a `DefineScopedKeyEvent` handler cannot set. Stopwords are not a collection link: Typesense 30.0 has none, and refuses a PATCH naming one. A pick takes effect on the next key signed; no push is needed. |
| BR-4 | **The plugin ships `common_en`**: locale `en`, the 54 words in Appendix A #4. `collections/apply` and `setup` create it when the server has no set of that name, and never change it when one exists, whatever its words, so an editor's edits stand. It is otherwise an ordinary set: listed, edited, picked and deleted like any other. Deleted, it comes back with the shipped words at the next apply. Nothing picks it by default (BR-3). |
| BR-5 | **A picked set missing from the server fails every search on that collection** (30.0: "Could not find the stopword set named x", profile Traps). So: deleting a set that a collection on this site picks is refused, naming the collections; the delete confirmation for any set says other sites using this server may pick it; and `collections/status`, `collections/apply`, `setup`, the utility and the collection's section banner report a missing pick as "missing: every search on <collection> fails until it is recreated or another set is picked". `collections/apply` and `setup` exit 1 for a missing pick, after creating `common_en`, so a missing `common_en` pick heals itself and a deploy fails loudly on any other. |
| BR-6 | Export adds `stopwords`: `null` when the collection picks none, else `{set, locale, words}` (words alphabetical), keeping `version: 1`. Import changes the pick **only when the file has the key**, so a 1.1 file leaves it untouched; `null` picks none. When the set is missing on the target server, import creates it from the file (BR-2 applies; a refused word refuses the import); when it exists, its words are left as they are, and import says so if they differ from the file's. `rules/prune` deletes an undeclared collection's pick and search counts with its rules, and never a set. The adopt option `--stopword-set` is gone: any set on the server is picked directly. |
| BR-7 | Uninstall drops the three new tables. It leaves every Typesense stopword set (`common_en` included, since other sites on the server may pick it), presets and insights rules in place. The README says how to remove them. |
| BR-8 | A collection's `presets` config is a map of handle to search parameters. Each is pushed as `<live alias>_<handle>` by apply and setup (`PUT /presets/<name>`), compared after normalising, and reported per collection by status and the utility (in step, differs, missing). A preset on the server under the collection's prefix but not declared is listed as unmanaged and never deleted. |
| BR-9 | A preset may not set `collection`, `q`, `filter_by`, `exclude_fields`, `expires_at`, `stopwords` or `preset`, which the plugin or the request owns, or `searches` (multi-search presets, §2). `Settings::getProblems()` names any of these, and any non-scalar value, so a bad preset is reported before it is pushed. |
| BR-10 | A collection's `search.preset` names the preset every scoped key for it embeds. A caller can name another declared preset (`searchConfig(handle, {preset: 'x'})`). An undeclared one returns null, logged with a warning, like an invalid key. A parameter the browser sends explicitly overrides the preset's value. That is Typesense's own precedence, probed on 30.0 for a request and re-probed for a key in task 2.1. |
| BR-11 | `insights: true` on a collection makes the plugin declare two analytics rules for it, `insights_popular` (popular queries) and `insights_nohits` (no-hits queries). Each has its own destination collection, with `limit` taken from `analytics.insightsLimit` (default 1000). They appear, are applied and are removed exactly like declared analytics rules. A declared rule using either handle is reported as a problem. Insights need `analytics.enabled`; without it the setting is reported. |
| BR-12 | The daily update reads each insights collection's two destinations whole (up to `limit` rows), with the admin key, server side, leaving out `analytics.ignoreQueries`. It writes one row per search into the counts table for today's UTC day. |
| BR-13 | The update is `typesense-sync/insights/update`, for cron or a scheduler, run daily. Opening Insights when a collection's latest update is older than 24 hours queues one update job, and only one: a cache lock held for the job's TTR. A queued update never blocks the page. |
| BR-14 | `added` = today's `total` − the previous update's `total` for that search. If there is no previous row for the search, but the collection has been updated before, `added` = `total`: the search is new or has come back onto Typesense's list. If `total` fell, Typesense has dropped and restarted the search, and `added` = `total`. `added` is never negative. |
| BR-15 | A collection's first ever update is a starting point: every row gets `added = 0`, so all-time history never lands in a single day. |
| BR-16 | Running the update twice on one day rewrites that day's rows against the previous day. Its result is the same however often it runs, and the job and the cron can race safely, on the unique key with upsert. |
| BR-17 | Each update deletes count rows older than 400 days. |
| BR-18 | Insights shows a period of 7 (default), 30 or 90 days ending today. Both tables list up to 50 searches by period count, highest first, with ties alphabetical. *Change* compares the period with the one before it, as a percentage, or *New* when the earlier period had none. *No-results searches* has no change column. |
| BR-19 | A no-results search reads *Has a synonym* when any of the collection's enabled synonym groups contains it as a word or main term, and *Has a rule* when an enabled rule's query equals it (case-insensitive, any match type). Add synonym opens the new-group form with the search as its first word. Add rule opens the new-rule form with it as the query, match *Exact*. Nothing is saved until the editor saves. |
| BR-20 | New permission `typesense-sync:viewInsights`, label *View search insights*. The Typesense nav item and the collections page show for either permission. Insights needs either permission: `manageRules` includes it, because the editors who fix searches need to see them (Sam, 5 Nov). The Stopwords screen (sets and picks), rules and synonyms need `manageRules`, and so do the Add buttons; a viewer sees no Stopwords link. `viewInsights` alone gives Insights and nothing else. Every action checks its own permission and answers 403 otherwise. |
| BR-21 | Search terms are visitors' own text: every one is escaped where it is shown, and used only as a prefill value, never as markup. |
| BR-23 | **Typesense cannot be asked whether it records searches.** Without the server flags, 30.0 accepts analytics rules and events and records nothing, and `POST /config` answers success to any key (probed 5 Nov 2026). So when a collection's updates span two or more UTC days and none has found a search, Insights says "No searches have been recorded since <date>. The Typesense server may not have search analytics switched on." It never says analytics are off, and setup never reports them off. |
| BR-24 | **Nothing runs on `craft up`.** Setup is only ever `typesense-sync/collections/apply` (or `setup`), which already applies analytics rules (declared and insights), presets, and the sets and their links. The README shows adding it as a deploy step after `craft up`, and says an unreachable Typesense makes it exit 1, so a site chooses whether that fails its deploy. A hook on `up` was rejected (0.4): it would also run on every local and CI `up`, writing to a cluster that may be shared, and split apply into two paths. |
| BR-25 | Before it reads counts, the daily update creates any missing insights rule or destination for that collection. It never changes or deletes a rule that exists, and it is skipped when `analytics.enabled` is off. |
| BR-26 | The Stopwords screen lives at `admin/typesense/stopwords`, a path a collection's address could otherwise take, so its URL rules come before the collection rule, and `Settings::getProblems()` reports a collection whose handle is `stopwords`. |
| BR-22 | Every new user-facing string goes through `Craft::t('typesense-sync', …)` and into the translations file. Log lines stay English. README and CHANGELOG `1.2.0` document every new config key (`ReadmeTest` enforces it). |

**Non-functional**

- Privacy: only aggregate counts per search term are stored, with no visitor, IP or session. A term
  can still contain a name a visitor typed. The README says so, for the site's privacy notice, and
  names the 400-day retention.
- The daily update reads at most `limit` rows per destination per collection, in pages of 250. It
  runs in the queue or the console, never in a CP request.
- The Stopwords screen makes one `GET /stopwords` per view (every set and its words), and a set's
  page one `GET /stopwords/<name>`. Signing a key reads only the pick from Craft, never the server,
  so a missing set is caught by status and apply (BR-5), not on every page view.
- The Insights page runs two grouped queries on the counts table. Nothing on it calls Typesense
  except the "last updated" state, which comes from Craft.
- Accessibility: Craft's own admin tables, select and buttons. No new widgets.
- Server: Typesense 30.0 or later, unchanged. `typesense-php` 6 has `stopwords` and `presets`
  (confirmed in task 1.2: `$client->stopwords->get/getAll/put/delete`).

---

## 6. Interfaces

| Method | Path | Purpose | Auth | Returns |
|---|---|---|---|---|
| GET | `admin/typesense/stopwords` | Stopwords screen: every set on the server, and each collection's pick | manageRules | page |
| GET | `admin/typesense/stopwords/new` | New set form | manageRules | page |
| GET | `admin/typesense/stopwords/edit/<name>` | Edit a set (name fixed) | manageRules | page; 404 when the server has no such set |
| POST | `typesense-sync/stopwords/save` | Create or replace a set (name, locale, words one per line) | manageRules | redirect + flash, or the form with errors |
| POST | `typesense-sync/stopwords/delete` | Delete a set (refused while a collection here picks it) | manageRules | JSON (admin table) |
| POST | `typesense-sync/stopwords/save-picks` | Each collection's set, or none | manageRules | redirect + flash |
| GET | `admin/typesense/<collection>/insights?days=7\|30\|90` | Insights tab | viewInsights | page |
| GET | `admin/typesense/<collection>/synonyms/new?word=<term>` | Prefilled group (existing screen) | manageRules | page |
| GET | `admin/typesense/<collection>/rules/new?query=<term>` | Prefilled rule (existing screen) | manageRules | page |
| CLI | `typesense-sync/insights/update [<handle>]` | The daily update | console | exit 0 / 1 |
| Twig | `craft.typesense.searchConfig(handle, {preset})` | Existing; now embeds the picked stopword set (none when nothing is picked) + preset | n/a | config or null |

**Screens**

| Surface | New or reuse | Notes |
|---|---|---|
| Collection tabs | Reuse `_section/layout.twig` | Tabs Rules, Synonyms, Insights, each shown only to someone holding its permission. No Stopwords tab |
| Section subnav | Reuse the nav item | *Collections* and *Stopwords* (Stopwords for `manageRules` only) |
| Stopwords screen | New | The shared-server notice. *Sets*: an admin table (Name, Locale, Words, Used by, delete) with **New set**. *Collections*: one select per declared collection (None + every set on the server) and Save. Unreachable server: the notice in place of both tables |
| Stopword set form | New | Name (new set only), Locale, a textarea of words one per line, the "n of 1000" line, Save. Help: one word per entry, a search made only of stopwords finds nothing (TN-1), the words read back folded |
| Insights tab | New | Period select. *Popular searches* (Search, Searches, Change). *Searches with no results* (Search, Searches, Status, actions). "Last updated" line |
| Collections page | Reuse | A Stopwords column: the picked set's name, *None*, or *missing* (BR-5) |
| Collection banner | Reuse | A missing pick shows as the BR-5 problem |
| Utility | Reuse | Per collection: the stopwords pick (set, none, missing) and preset rows; `common_en` present or missing. The insights rules sit in the analytics pane |

**Design source.** No design. The screens extend the 1.1 section's patterns, with CP font sizes, no
in-body headings and Craft's admin tables, as settled in the rules spec's 3.2 browser pass.

**Copy ownership.** Claude drafts every label, empty state and message. Sam reviews them in the
browser pass (task 5.1).

---

## 7. Test plan

### Client-verified criteria

| # | Given / When / Then | Proved by |
|---|---|---|
| AC-1 | Given a collection picks a set holding *the*, when a visitor searches "the garden" on the site, then they get the results for "garden", and no site code changed. Given it picks none, *the* is searched | TS-1 |
| AC-2 | When an editor saves a set with "care home" in it, then it is refused with "One word per entry" and nothing is saved | TS-2 |
| AC-3 | When Typesense is unreachable and an editor saves a set, then the page says nothing was saved and the form keeps what they typed | TS-3 |
| AC-4 | Given a declared preset of 5 results per page, when setup runs, then the site's search shows 5 per page with no JavaScript change, and the utility shows the preset in step | TS-4 |
| AC-5 | Given a week of searches, when a manager opens Insights, then the popular searches for the last 7 days show with their counts and change, and "last updated" | TS-5 |
| AC-6 | When a manager switches to 30 or 90 days, then the figures and change are for that period | TS-5 |
| AC-7 | Given a search that found nothing, when an editor clicks Add synonym and saves the group, then Insights shows the search as *Has a synonym*. The same for Add rule and *Has a rule* | TS-6 |
| AC-8 | Given a user with only *View search insights*, when they open Typesense, then they see Insights only, no Add buttons, and cannot open Stopwords, Rules or Synonyms | TS-7 |
| AC-9 | Before insights are on, or before the first figures, the tab says why and what happens next | TS-8 |
| AC-10 | Exporting a collection and importing it on another server carries its pick and creates the set there if missing. A file exported by 1.1 imports without touching the pick | TS-9 |
| AC-11 | After setup on a server with no sets, `common_en` is listed with its 54 words and no collection uses it; an editor's edit to it survives the next setup | TS-11 |
| AC-12 | A set a collection uses cannot be deleted from the screen; if it goes missing anyway, status and apply say every search on that collection fails | TS-11 |

### Test data and preconditions

- The test container's Typesense 30.0 with analytics flags and the raised event limit (exists). Tests
  force `POST /analytics/flush`, as the 1.0 analytics tests do.
- Counts-table fixtures written directly for the period maths (TS-5, TN-7 to TN-9), so no test waits
  for real days. The update takes an injectable "today" (test hook below).
- craft5: the `content` collection with `insights => true`, a preset, a stopwords pick, and a user
  holding only `viewInsights` (made in task 4.2). craft5's local Typesense holds the three
  per-collection `<alias>_stopwords` sets the superseded build pushed; task 1.9 deletes them.
- Integration tests name their sets under the test prefix, and `TestCollections::deleteAll()`
  deletes those. The test container's server is the suite's own, so a test may delete and recreate
  `common_en`; it must leave it present when it ends.

### Scenarios

**TS-1 - Stopwords apply through the key** - *covers AC-1, BR-1, BR-3* - integration

| # | Step | Expected |
|---|---|---|
| 1 | Index "the garden room", "the theatre" and "garden shed" (1.3's fixture: "garden shed" matches "the garden" only when *the* is dropped); no pick | No key embeds `stopwords` |
| 2 | Search "the garden" with a `searchConfig()` key, and again with `stopwords=<a set holding the>` in the request | 1 hit, then 2: no set applies, and a request naming one changes its own search alone (BR-3) |
| 3 | Save set `<prefix>_words` holding *the*; pick it; sign a new key; search "the garden" | "the garden room" and "garden shed" |
| 4 | Same key, with `stopwords=` empty and `stopwords=other` in the request | Still both (the embedded value wins) |
| 5 | Pick none; sign a new key; search "the garden" | 1 hit again |

*Success criterion: a search through a plugin key ignores exactly the picked set's words, none by default, and the request cannot remove or swap a picked set.*

**TS-2 - Stopword validation** - *covers AC-2, BR-2* - unit + integration
| # | Step | Expected |
|---|---|---|
| 1 | Save a set with "care home", "care-home", "  The ", "the" | Refused, listing the first two "One word per entry"; nothing sent to the server |
| 2 | Save "  The ", "the", "café", "cafe" | Saved as *the*, *cafe* (repeats and folds collapse) |
| 3 | Save 1,001 words; save no words | "…1000…" refused; "A set needs at least one word." |
| 4 | New set named `care words`, then `common_en` | "Name" refused (characters); "A set named common_en already exists." |
*Success criterion: only valid single words reach the server, once each, under a valid new name.*

**TS-3 - Unreachable server** - *covers AC-3, BR-1* - integration (mocked client)
| # | Step | Expected |
|---|---|---|
| 1 | Make the server unreachable; save a set | "Typesense could not be reached. Nothing was saved."; the form shows the typed name, locale and words; no job queued, no row written |
| 2 | Open the Stopwords screen | The notice in place of the tables; no PHP error |
| 3 | Save picks while unreachable | Saved (picks are Craft's); the flash says the sets could not be checked |
*Success criterion: an outage never half-saves a set, and what the editor typed is still on the page.*

**TS-4 - Presets** - *covers AC-4, BR-8, BR-9, BR-10* - integration
| # | Step | Expected |
|---|---|---|
| 1 | Declare `presets.default = {per_page: 5, query_by: title}`, `search.preset = default`; run apply | `PUT /presets/<alias>_default`; status "in step" |
| 2 | Search `q=*` with a `searchConfig()` key and no other parameter | `per_page` 5 |
| 3 | Same with `per_page=10` in the request | `per_page` 10 (BR-10) |
| 4 | Change the preset in config; run status | "differs"; apply pushes it |
| 5 | Declare a preset with `filter_by` | `getProblems()` names it; apply refuses that preset |
*Success criterion: a declared preset governs the site's search and is reported like every other declared thing.*

**TS-5 - Period figures** - *covers AC-5, AC-6, BR-11, BR-12, BR-14, BR-15, BR-18* - integration
| # | Step | Expected |
|---|---|---|
| 1 | Enable insights; run setup | Two analytics rules + destinations exist |
| 2 | Run 6 searches; flush; run the update for day D (first ever) | Rows written, all `added = 0` (BR-15) |
| 3 | Run more searches; flush; update for D+1, D+3, D+8 | `added` = each day's growth |
| 4 | Read the 7-day view at D+8 | Sums D+2 to D+8; change against D-5 to D+1 |
| 5 | Switch to 30 days | Sums D-21 to D+8 |
*Success criterion: a period's count is exactly the searches made in it, by the update's record.*

**TS-6 - From a no-results search to a fix** - *covers AC-7, BR-19* - integration (web controller)
| # | Step | Expected |
|---|---|---|
| 1 | Counts fixture: "nursing hom" no-results, 41 | Listed, no status |
| 2 | GET synonyms/new?word=nursing%20hom | Form, first word "nursing hom" |
| 3 | Save the group with "nursing home"; reload Insights | *Has a synonym* |
| 4 | Same via rules/new?query=… and a saved rule | *Has a rule* |
*Success criterion: the fix is two clicks and the list reflects it at once.*

**TS-7 - View-only user** - *covers AC-8, BR-20* - integration (web controller)
| # | Step | Expected |
|---|---|---|
| 1 | As a viewInsights-only user, GET the collection page | Tabs: Insights only; no Add buttons |
| 2 | GET the Stopwords screen, a set's form, rules and synonyms tabs; POST stopwords/save, delete and save-picks | 403 each; no Stopwords subnav item |
| 3 | As a manageRules-only user, GET insights | Insights shown, with the Add buttons |
*Success criterion: each permission opens exactly its own screens.*

**TS-8 - Empty states** - *covers AC-9, BR-23* - integration
| # | Step | Expected |
|---|---|---|
| 1 | Insights off; open the tab | "Insights are off for this collection…" |
| 2 | On, analytics disabled in config | Names `analytics.enabled` |
| 3 | On, before any update; then after the first | "Figures appear after two daily updates…"; then "Insights started on … Figures appear after the next daily update." |
| 4 | A server with no sets; then sets but no pick | The explanation, example and `common_en` line; then *None* per collection and the help line |
| 5 | On, updates on D and D+2 that found no searches | The BR-23 message, naming the start date |
*Success criterion: no tab is ever blank or broken.*

**TS-9 - Transfer** - *covers AC-10, BR-6* - integration (console)
| # | Step | Expected |
|---|---|---|
| 1 | Export a collection picking `<prefix>_words`; export one picking none | `stopwords: {set, locale, words}`, words alphabetical; `stopwords: null` |
| 2 | Delete the set on the server; import the first file into a collection picking none | Set created from the file; picked |
| 3 | Change the set's words on the server; import the file again | Words left as the server has them; a line says they differ from the file's; picked |
| 4 | Import a 1.1 file (no key) into a collection with a pick; then a file with `stopwords: null` | Pick unchanged; then none |
| 5 | Import a file whose set has "care home" and is missing on the server | Refused whole; nothing created, pick unchanged |
| 6 | Undeclare the collection; `rules/prune <h> --confirm=<h>` | Its pick and counts deleted with its rules; the set still on the server (BR-6) |
| 7 | `rules/adopt <h> --stopword-set=x` | Unknown option (the option is gone) |
*Success criterion: a pick moves between environments with its set, never overwrites a shared set, and old files keep working.*

**TS-10 - Insights rules repair themselves** - *covers BR-24, BR-25* - integration (console)

| # | Step | Expected |
|---|---|---|
| 1 | Declare insights on a collection with no rules on the server; run `up` | No analytics rule created |
| 2 | Run the daily update | Both insights rules and destinations exist before the counts are read |
| 3 | Change one rule's limit in the dashboard; run the update | Left as it is |

*Success criterion: only commands write to Typesense, and a missing insights rule never stops the figures.*

**TS-11 - The shipped set and missing picks** - *covers AC-11, AC-12, BR-4, BR-5* - integration (console + web controller)

| # | Step | Expected |
|---|---|---|
| 1 | Delete `common_en`; run `collections/apply` | `common_en` created, locale `en`, the 54 words; no collection picks it |
| 2 | Add *please* to it on the screen; run apply again | 55 words; apply did not touch it |
| 3 | Pick `<prefix>_words` for a collection; delete it from the screen | Refused, naming the collection; the set still there |
| 4 | Delete `<prefix>_words` on the server by hand; run `collections/status`, `collections/apply`; open the utility and the collection's tab | Each says "missing: every search on <c> fails…"; apply exits 1 |
| 5 | Pick `common_en`; delete it by hand; run apply | Recreated first; exit 0 |

*Success criterion: the shipped set is always there unless deliberately deleted, never overwritten, and a pick that would break search is refused or shouted about.*

### Negative and edge cases

| # | Condition | Expected behaviour |
|---|---|---|
| TN-1 | A search made only of stopwords ("the") | No results. This is Typesense's behaviour, probed on 30.0, and the set form's help text says so |
| TN-2 | A `DefineScopedKeyEvent` handler or caller sets `stopwords` | Ignored with a warning, like `filter_by` (BR-3) |
| TN-3 | A picked set was deleted outside the plugin (dashboard, another site) | Every search on the collection fails (probed 30.0). Status, apply, setup, utility and banner report it; apply exits 1; `common_en` is recreated (BR-4, BR-5, TS-11) |
| TN-4 | `search.preset` names an undeclared preset | Reported by `getProblems()`. `searchConfig()` returns null with a warning |
| TN-5 | Analytics off at the server (no flags) | Rules and events are accepted and nothing is recorded (probed 30.0). After updates on two days with no rows, Insights shows the BR-23 message |
| TN-6 | Insights on for a collection, then off | Its rules are removed at apply. Its counts stay until pruned or aged out, and the tab shows "off" |
| TN-7 | A search falls off Typesense's list and returns with a lower total | `added` = the new total, never negative (BR-14) |
| TN-8 | The update runs twice the same day, or races the queued job | One row per search per day, same values (BR-16) |
| TN-9 | No update for 10 days, then one | All 10 days' growth lands on that day. The period total is right and the daily spread is lost |
| TN-10 | A search term containing `<script>` or quotes | Escaped in both tables and in the prefilled forms (BR-21) |
| TN-11 | A view-only user POSTs to the synonym or rule save actions | 403 (BR-20) |
| TN-12 | A search in `analytics.ignoreQueries` (default `*` and empty) | Never written to the counts table |
| TN-13 | A declared analytics rule named `insights_popular` | Reported as a problem (BR-11) |
| TN-14 | Typesense unreachable during the update | Exit 1 or job retry. No rows written for that collection. The previous day's figures still show |
| TN-15 | Two editors save the same set at once, or create the same new name | Typesense has no create-only call, so the later save wins whole. A create checks the name first (BR-2), so only a true race slips through; the screen then shows the set as saved last |
| TN-22 | An editor edits a set another environment on the same server picks | Live there too, by design; the screen's notice says sets are shared (BR-1) |
| TN-23 | A collection handled `stopwords` | Reported by `getProblems()`; the Stopwords screen keeps its address (BR-26) |
| TN-24 | A pick names a set made outside the plugin, then the set's words change in the dashboard | The screen and searches use the server's words at once; nothing in Craft goes out of step |
| TN-16 | Insights opened twice when the last update is 25 hours old | One update job queued, not two. The page renders from Craft at once (BR-13) |
| TN-17 | Count rows 401 days old when the update runs | Deleted. Rows 399 days old are kept (BR-17) |
| TN-19 | `craft up` with insights declared and no rules on the server | Nothing is written to Typesense; the rules appear at the next `collections/apply` or daily update (BR-24, BR-25) |
| TN-21 | An insights rule deleted in the Typesense dashboard | The next daily update recreates it; an existing rule with other settings is left alone (BR-25) |
| TN-18 | Uninstall | The three new tables dropped. Typesense sets, presets and insights rules untouched (BR-7) |

### Automated checks

All of TS-1 to TS-11, TN-1 to TN-19 and TN-21 to TN-24 run in `composer check` (unit + integration), except TN-1's
help text and the visual checks, which are the craft5 browser pass (B5 #4). BR-22 is enforced by the
existing `TranslationsTest` and `ReadmeTest`. Test hooks the build adds:

- `Insights::update(?string $handle, ?DateTimeInterface $today)`: an injectable day, so the period
  tests write D, D+1, D+8 without waiting.
- `Insights::periodCounts(handle, kind, days, ?today)`: what the screen renders, asserted directly.
- `TestCollections::deleteAll()` also deletes stopword sets, presets and insights destinations
  under the test prefix, and recreates `common_en` if a test deleted it.
- `data-ts-stopword-set="<name>"` on each set row and `data-ts-pick="<collection>"` on each
  pick select.
- `data-ts-insights-row` on each Insights row and `data-ts-action="add-synonym|add-rule"` on the
  buttons, for the browser pass and any later e2e suite.

### Regression checks

| Journey | Why at risk |
|---|---|
| Scoped keys for existing sites | BR-3 and BR-10 add embedded parameters to every key. A key that grows parameters must still sign, and must still carry the filter and exclusions |
| Rules and synonyms push, links and state | Stopwords leave `Rules::KINDS` again (1.7), with `EMPTY_STOPWORD` and the stopwords branches. Rules and synonyms must push, link, report state and prune exactly as in 1.1, and nothing may invent `stopword_sets` in a schema |
| 1.1 export files | BR-6 adds a key. A 1.1 file must import unchanged |
| Upgrade from 1.1.0 with no pick | No key embeds `stopwords`, so search works before the first `collections/apply` (the superseded build's upgrade trap is gone; task 1.8 proves it) |
| Sites that ran the superseded 1.2 migrations (craft5) | The new migration drops `typesensesync_stopwords` and creates the picks table; schemaVersion moves on |
| Declared analytics rules and counters | Insights add generated rules to the same diff and apply. Existing rules must not read as unmanaged or be removed |
| The existing permission | `manageRules` holders must keep every screen they had, and the nav item must not disappear for them |
| Upgrade from 1.1.0 | The new migration on a site with rules rows; schemaVersion 1.2.0 |

---

## 8. Build order

| Phase | What it delivers | Depends on |
|---|---|---|
| 1 | Stopwords: storage, a third kind in the rules service, the key embedding, CP tab, transfer (tasks 1.1-1.5, **superseded**) | - |
| 1R | Stopwords rework (spec 1.1): the picks table, sets held on the server, `common_en`, the key embedding the pick, the Stopwords screen, transfer | 1-5 built |
| 2 | Presets: config, push and state, the key embedding | 1 (the same scoped-key code) |
| 3 | Insights data: the config switch, generated rules, counts table, the update | - |
| 4 | Insights screen, permission, prefilled forms | 1 (tab layout), 3 |
| 5 | README, CHANGELOG 1.2.0, translations, store listing, craft5 browser pass (5.1); the stopwords parts redone (5.2) | 1-4; 5.2 after 1R |

Phase 1 goes first because it changes the scoped key, which is where every site's search can break,
and phase 2 changes the same code straight after. Phase 3 can run in parallel with phases 1 and 2,
but is built after them so a single session never has two changes to the key and the rules service
in flight at once.

**Phase 1R (spec 1.1, 6 Nov 2026).** Sam changed the stopwords model after the 5.1 browser pass
(Appendix A #4): sets are the server's, global, and each collection picks one or none. Tasks 1.1-1.5
built one set per collection, owned and stored by the plugin. Their ticks and as-built notes stay as
history; **their probes and traps still hold** (an empty set is refused, a missing set fails every
search, words read back folded, typesense-php 6's stopwords API, the TN-10 escaping), while their
machinery (the words table, `KIND_STOPWORDS`, `EMPTY_STOPWORD`, the per-collection tab, adopt) is
removed by 1.6-1.10. Build 1R in order: 1.6 storage, 1.7 the service, 1.8 the key (the risky one),
1.9 the screen, 1.10 transfer, then 5.2. 1.2.0 is not tagged until 5.2 is done.

### Tasks

- [x] **1.1 Stopwords storage** *(superseded by 1.6-1.10, spec 1.1)* - `src/migrations/Install.php` (third table + the counts table),
      `src/migrations/m261105_000000_insights.php`, `src/records/StopwordRecord.php`,
      `src/records/SearchCountRecord.php`, `src/models/Stopword.php`, schemaVersion 1.2.0
      Rules: BR-2, BR-7 · Verify: B5 #1 (model validation, MigrationsTest upgrade from 1.1.0)
      *As built (5 Nov 2026):* `Install::createTables()` makes whichever of the four tables is missing
      and is again the whole body of the upgrade migration (`m261105::safeDown()` refuses, like m261029);
      `safeDown()` drops all four. Table names are `StopwordRecord::TABLE` / `SearchCountRecord::TABLE`;
      the kinds are `SearchCountRecord::KIND_POPULAR` / `KIND_NOHITS` / `KINDS` (the enum's values).
      Stopwords: unique key (collection, word). Counts: no dateCreated/uid (§4 lists none), `total` and
      `added` unsigned ints, unique (collection, kind, query, day) plus index (collection, kind, day).
      **BR-2's "punctuation Typesense splits on" is read conservatively:** `Stopword::WORD_PATTERN`
      allows letters, combining marks and digits only (`/^[\p{L}\p{M}\p{N}]+$/u`), so a hyphen,
      apostrophe, dot or slash is refused with "One word per entry." too - Typesense would split or
      strip it, and the word would not match what the editor typed. `Stopword::normalise()` (trim +
      `mb_strtolower`) is the one form for storing and comparing; 1.2's push and 1.5's import/adopt
      should call it. Duplicate ("“the” is already a stopword.") and the 1,000 cap are model validators
      querying the table; the cap never refuses an existing row. TN-15's race falls to the unique key
      (an `IntegrityException`), which 1.4's controller must turn into the same message. Tests:
      `tests/unit/models/StopwordTest.php` (7, TS-2 steps 1-2 + the TN-15 key), `MigrationsTest`
      (install, uninstall drops four, upgrade from 1.1.0 with a rule kept + both unique keys, no revert).
      B5 #1 green on 8.2 + 8.4: 285 unit + 162 integration; #2 no output; #3 valid.
- [x] **1.2 Stopwords in the rules service** *(superseded by 1.6-1.10, spec 1.1)* - `src/services/Rules.php` (`KIND_STOPWORDS`, kept out
      of `LINK_KEYS`; desiredSet, push, liveSet, deleteSet, state, orphans, prune), `jobs/PushRules.php`.
      First probe on 30.0: an empty stopwords PUT, a key naming the set after it was deleted, the
      `typesense-php` 6 `stopwords` API. Record the results in the profile's Traps
      Rules: BR-1, BR-4, BR-6 · Verify: B5 #1, TS-3, TN-3
      *As built (5 Nov 2026):* **probed on 30.0 first** (profile Traps, B3): an empty stopwords PUT
      is refused ("Parameter `stopwords` is empty"); a search or scoped key naming a missing set fails
      every search ("Could not find the stopword set named `…`."); a read wraps the set as
      `{stopwords: {id, stopwords}}`, lower case, deduped, unordered, a phrase split; the key's
      embedded `stopwords` beats a request's `stopwords=` and `stopwords=other` (TS-1 step 3 holds);
      typesense-php 6 is `$client->stopwords->get/getAll/put(['name' => …] + …)/delete`, a missing
      set `ObjectNotFound`. **So BR-1's "even when empty" is met with a placeholder:** an empty list
      is pushed as `Rules::EMPTY_STOPWORD` (`typesensesyncnostopwords`), and the state compares with
      it removed (`Rules::countDifferingWords()`: case, order, repeats ignored; `differs` counts
      words). 1.5's export and adopt must leave it out. `KIND_STOPWORDS` is in `KINDS`, so
      `push()` / `ensureSets()` / `state()` / `apply()` cover it with no new caller: setup, apply,
      `collections/status`, the utility and the section banner (its "Stopwords" label) all show
      its row already; 1.5 only words it. A stopwords row's `linked` is true whenever the set exists
      (there is no link); `deleteSet()` for it just deletes. Rows: `getStopwords()` (alphabetical),
      `getStopwordById()`, `saveStopword()` (no push; TN-15's IntegrityException is the caller's),
      `deleteRow()` takes the kind, `reorder()` refuses stopwords. `orphans()` / `prune()` now count
      and delete four tables, keys `rules`, `synonyms`, `stopwords`, `searchCounts` (BR-6; the console
      still prints only the first two until 1.5). `TestCollections::deleteAll()` deletes the prefix's
      stopwords sets. Tests: integration `RulesTest` +5 (set made at apply with the placeholder, no
      schema link, pushed whole down to empty; dashboard edit out of step → apply; deleted by hand →
      missing, a search naming it fails, apply restores; TS-3 failed push → row kept, job → in step;
      `deleteSet`; BR-6 orphans + prune), unit `RulesTest` +2 (word comparison, no order); the
      orphan-shape assertions in `RulesConsoleTest` / `UtilityTest` gained the two keys, and unit
      `CollectionsTest`'s scripted requests the stopwords set's GET (and PUT when missing). 3 new strings.
      **Mutation-checked:** pushing `[]` for an empty list fails the suite at the first apply.
      B5 #1 green on 8.2 + 8.4: 287 unit + 167 integration; #2 no output; #3 valid.
- [x] **1.3 Stopwords in every key** *(superseded by 1.6-1.10, spec 1.1)* - `src/services/Search.php` (`RESERVED_PARAMS`, `scopedKeyParams()`),
      `src/services/Collections.php` (ensureSets before create)
      Rules: BR-3 · Verify: B5 #1, TS-1, TN-2, regression rows 1-2
      *As built (5 Nov 2026):* `scopedKeyParams()` embeds `stopwords` = `Rules::setName($handle,
      KIND_STOPWORDS)` (the one name builder, `<live alias>_stopwords`) on every key, never left out
      even with no words, since leaving it out would let a request's `stopwords=` pick a set. It is
      written after the caller's parameters, and `stopwords` joins `RESERVED_PARAMS`, so a caller's
      value is ignored with the `filter_by` warning (TN-2). A `DefineScopedKeyEvent` handler cannot
      reach it at all: the event carries only `filters` / `excludeFields` back, and `$event->params`
      is a copy. A collection whose name resolves to nothing now gets no key from `scopedKey()` either
      (no set can be named); `searchConfig()` already returned null. **`Collections.php` unchanged:**
      `ensureSets()` (all `Rules::KINDS`) already runs before create (:373), before a link (:447) and
      before a rebuild (:702), verified, not rebuilt. Regression row 2: `LINK_KEYS` still holds only
      curation and synonym sets and `src/` never names `stopword_sets`. **TS-1's fixture is
      strengthened:** with `drop_tokens_threshold: 0`, "the garden" finds only "the garden room" with
      or without stopwords, so steps 2-3 could not fail; a third document, "garden shed", matches
      only when *the* is dropped (steps 2-3 expect garden + shed, step 3 also with `stopwords=other`;
      step 4 also checks "the garden" is back to one). **Upgrade trap (profile Traps):** a 1.1.0 site
      has no set until its first `collections/apply`, and every key now names it, so search fails
      in between - 5.x's README deploy step must say so. Tests: unit `SearchTest` +1 (BR-3/TN-2:
      caller `''` and another set, a handler writing `params`, an explicit name) and the exact-shape
      test gains the key; integration `SearchTest` +1 (TS-1). **Mutation-checked (BR-3):** dropping
      the embed fails both unit tests and TS-1. B5 #1 green on 8.2 + 8.4: 288 unit + 168 integration
      (one 8.2 run had a `UtilityTest` timeout error that passed alone and on a full re-run); #2 no
      output; #3 valid.
- [x] **1.4 Stopwords tab** *(superseded by 1.6-1.10, spec 1.1)* - `src/controllers/StopwordsController.php`, `src/templates/stopwords/_index.twig`,
      `_section/layout.twig` + `_section/index.twig` (tab, count column), URL rule in `TypesenseSync.php`
      Rules: BR-1, BR-2 · Verify: B5 #1, TS-2, TN-15
      *As built (5 Nov 2026):* `StopwordsController` extends `SectionController` (kind
      `KIND_STOPWORDS`); its `requireRow()` and delete message now match on all three kinds, and
      the controller's inherited `reorder` / `toggle` answer 404 (stopwords have no order and no
      switch). One screen, `admin/typesense/<collection>/stopwords` - no `new` / `<id>` routes.
      **Save is all or nothing:** `words` (one per line, `\R`, or a list) is normalised, blanks
      dropped, repeats collapsed, and every word saved in turn inside one transaction, so the
      1,000 cap's validator counts the words before it; any refusal rolls the lot back and lists
      every reason (`“care home”: One word per entry.`; the duplicate and the cap are said
      unprefixed, the cap once). **TN-15:** the `IntegrityException` from the unique key is
      caught per word and becomes "“the” is already a stopword." (400, nothing saved).
      Mutation-checked: without the catch the race is a raw 500. A refused page post comes back
      to the tab with `words` and `errors` route params (escaped in the textarea). Success goes
      through `goLive()` ("Stopword added." / "Stopwords added.", or "Saved, not live yet" and
      a queued `PushRules`), redirecting to the tab. The tab: empty-state explanation with the
      *the garden room* example and "one word per entry"; the textarea's instructions carry
      TN-1 ("a search made only of stopwords finds nothing"); an admin table (Word, delete) under
      an "n of 1000" line. The collections page gains a Stopwords count column, and its state
      cell now labels the stopwords row "Stopwords" (it fell through to "Synonyms"). Push now's
      messages (section and utility) now say "rules, synonyms and stopwords". 12 new strings.
      Tests: `RulesControllerTest` +7 (TS-2 via the controller; all-or-nothing, blank lines,
      repeats and `\r\n`; the cap counting the batch; TN-15; delete down to the placeholder,
      404s for reorder/toggle/a foreign id; TS-3 on the page post; render with a refusal, the
      count line, the collections column and state label), and stopwords joined the 403, route,
      and every-screen-renders tests. **TN-15's race is staged on the same connection** (profile
      Traps, Tooling: a committed cross-connection race cannot run under the suite's
      transaction); the one-row half is the unique key, `StopwordTest` (1.1).
      B5 #1 green on 8.2 + 8.4: 288 unit + 175 integration; #2 no output; #3 valid.
- [x] **1.5 Stopwords transfer and console** *(superseded by 1.6-1.10, spec 1.1)* - `src/services/RulesTransfer.php` (export, read, import,
      adopt), `src/console/controllers/RulesController.php` (`--stopword-set`, prune counts),
      `CollectionsController` / `SetupController` state lines, utility rows
      Rules: BR-4, BR-5, BR-6 · Verify: B5 #1, TS-9, regression row 3
      *As built (5 Nov 2026):* **probed 30.0 first** (profile Traps): a stopwords set reads back
      split, stripped of punctuation and folded - "a b" → *a*, *b*; "don't" → *dont*; "care-home" →
      *carehome*; café → *cafe*, straße → *strasse*, æble → *aeble*, ² → *2*; other scripts kept.
      Two consequences. **(1) A BR-4 defect from 1.2, fixed here:** a stored "café" read as out of
      step forever. `Stopword::fold()` (normalise, NFKC, ICU `Latin-ASCII`; matches every probed
      pair) is now how `Rules::countDifferingWords()` compares, and adopt's "already here" check
      too; the stored form is still `normalise()`, never folded. **(2) TS-9 step 4 cannot happen
      on 30.0** - a phrase never comes back as a phrase - so it is reworded (1.0.2): against the
      real server, adopt takes *a*, *b*, *dont* and lists *the* / *cafe* as already there; the
      BR-2 refusal ("“a b” was not adopted: One word per entry.") is tested with a `Rules`
      subclass whose `liveSet()` returns the words as written, the push real. **Export** adds
      `stopwords` (the rows' order, alphabetical, the placeholder never in it), still
      `version: 1`. **Read** accepts a file without the key; with it, it must be a list of
      strings ("The file’s stopwords must be a list of words."). **Import** replaces stopwords
      only when the key is there (`stopwords` in the result is null otherwise, and the console
      says "The file has no stopwords; those on <c> are unchanged."); `[]` is a key, so it empties
      them. Words are normalised and deduped, the placeholder dropped, and a refused word refuses
      the whole import (all or nothing, like rules). The confirm question names stopwords only
      when the file replaces them. **Adopt** `--stopword-set=<name>`: exactly one of the three
      options; its own set refused; words alphabetical, each refused or already-present one
      listed (per word, not all or nothing - BR-5 says list); nothing unlinked (a stopwords set
      has no link), so the closing line is "Live. The set <name> is kept in Typesense." and a
      failed push says a retry is queued. **Prune** names all four counts (confirm and result).
      **Wording:** `Rules::describeState($row, ?$kind)` says "n words differ" for stopwords;
      apply's in-step message and setup's heading say "Rules, synonyms and stopwords"; the
      utility labels the row "Stopwords" and its orphans line lists stopwords and search counts.
      `Utility::variables()` builds `sets` in a loop to keep the kind keys. The test helper's
      stubbed `prompt()` now writes the question to `out`, so confirm wording is asserted.
      Tests: integration `RulesConsoleTest` +4 (TS-9 steps 1-3 with the placeholder, café in
      step and `[]`; a refused word changes nothing and repeats collapse; step 4 on 30.0 and
      again adopting nothing; step 4's refusal via the subclass), prune with stopwords + counts
      (step 5), three adopt refusals; `UtilityTest` stopwords row label + four-count orphans line;
      `ConsoleTest` new wording. Unit: `StopwordTest` +1 (every probed fold), `RulesTest` +1
      (words differ) + fold cases, `RulesTransferTest` +1 and four bad files. 21 new strings, 9
      retired. **Mutation-checked:** treating a missing key as `[]` fails step 3; comparing
      without the fold fails "café … still in step". B5 #1 green on 8.2 + 8.4: 295 unit + 179
      integration; #2 no output; #3 valid.
- [x] **2.1 Presets** - `src/models/CollectionConfig.php` (`presets`, `search.preset` in `KEYS` /
      `SEARCH_KEYS`), `Settings::getProblems()`, new `src/services/Presets.php` (desired, live, diff,
      apply, unmanaged), `Search::scopedKeyParams()` (embed `preset`), apply/setup/status/utility.
      First probe a scoped key with an embedded preset and an explicit override in the request
      Rules: BR-8, BR-9, BR-10 · Verify: B5 #1, TS-4, TN-4
      *As built (5 Nov 2026):* **probed 30.0 first** (profile Traps): a request's `per_page` /
      `sort_by` / `query_by` overrides the embedded preset's value (BR-10 holds for a key); a
      parameter embedded in the key beats the request; the key's `preset` beats a request's
      `preset=`, named or empty; **a missing preset is silent** (200 with defaults), and **a key
      with no `preset` lets the request pick one** - so every key embeds `preset`, `''` when the
      collection has none (BR-3's pattern; B3's "around the plugin" guardrail). 30.0 stores any
      value (`q`, `filter_by`, `searches`, `[]`), so BR-9 is the plugin's alone; values read back
      as sent, keys sorted. **Config:** `CollectionConfig::$presets` (raw, checked by
      `presetProblems()`: handle `[A-Za-z0-9_-]+`, a map not a list, no `PRESET_RESERVED` key,
      scalars only) and `$preset` (`search.preset`); `getValidPresets()` is what is pushed or
      embedded; `getPresetName()` = `<live name>_<handle>`. `Settings::getProblems()` adds those,
      TN-4's undeclared `search.preset`, and a non-map `presets` / non-string `search.preset`.
      **`Presets`** (`presets` component): `state()` (in-step / differs / missing / refused, with
      `problems`; `unmanaged` = names under `<alias>_` not declared, leaving a longer declared
      alias's names to it), `apply(handle, dryRun)` (PUT only what is missing or differs; a refused
      one is never sent), `matches()` / `normalise()` (keys sorted, values as text), `describeState()`.
      Nothing is ever deleted. **Search:** the caller's `preset` is a handle (`OWN_PARAMS`), null =
      the collection's, `''` = none; an undeclared or refused one gives no key, with a warning; a
      handler cannot reach it. **Wiring:** `collections/apply` pushes after the sets (dry run says
      "Would replace … {payload}"; a refused one is a red line and a failed run), `collections/status`
      prints a line per preset and "presets not in config: …", setup has a *Presets* section for
      searchable collections declaring any, the utility shows a *Preset <handle>* row each
      (`data-ts-preset` / `-state`) and *Presets not in config* (`data-ts-unmanaged-presets`),
      with Apply offered and pushing them ("Presets pushed."). README: the two keys, the `preset`
      param, and the embedded list (ReadmeTest needs them now; 5.1 writes the section).
      `TestCollections::deleteAll()` deletes presets. 21 new strings. Tests: unit `PresetsTest` (4:
      comparison, state + unmanaged ownership, apply sends only what differs and never a refused
      one, no presets asks nothing), `SettingsTest` +3 (valid; BR-9 each reserved key, nested, list,
      handle; TN-4), `SearchTest` +1 (default / declared / `''` / null, handler, undeclared,
      another collection's, refused) and the exact-shape test gains `preset`; integration
      `SearchTest` +1 (TS-4 steps 1-3 against real keys: preset's `query_by`, per_page and sort;
      browser override; request `preset=` ignored; caller's preset; `''` shuts the request out),
      `ConsoleTest` +1 (TS-4 steps 1, 4, 5; unmanaged listed and never touched; setup),
      `UtilityTest` +1. **Mutation-checked (BR-10):** dropping the embed fails both search tests;
      embedding only a named preset fails "an empty embedded preset still shuts the request out".
      B5 #1 green on 8.2 + 8.4: 303 unit + 182 integration; #2 no output; #3 valid.
- [x] **3.1 Insights rules** - `CollectionConfig` (`insights`), `Settings` (`analytics.insightsLimit`),
      `src/services/Analytics.php` (generated rules beside the declared ones; reserved handles)
      Rules: BR-11 · Verify: B5 #1, TS-5 steps 1-2, TN-5, TN-6, TN-13, regression row 4
      *As built (5 Nov 2026):* `CollectionConfig::$insights` (only `true` turns it on) and
      `analytics.insightsLimit` (`Settings::getInsightsLimit()`, `DEFAULT_INSIGHTS_LIMIT` 1000, a
      bad value falls back). **The generated rules are ordinary `AnalyticsRule`s**
      (`AnalyticsRule::forInsights()`, handles `INSIGHTS_POPULAR` / `INSIGHTS_NO_HITS`, map
      `INSIGHTS_RULES`, `isInsights()`), so the server name and destination derive as for a declared
      rule: `<live name>_insights_popular` / `_insights_nohits`. **They are keyed
      `<collection>.insights_popular`** (`AnalyticsRule::insightsKey()`) in
      `Settings::getAnalyticsRules()`, after the declared ones: every insights collection has the same
      two handles, and a dot cannot appear in a declared handle. That key is the `handle` in
      `diff()`, apply's lines, `report()` and the utility's `data-analytics-rule`.
      `Settings::getInsightsRules(?collection)` returns just the two, which is what 3.2 reads;
      `isAnalyticsSwitchedOn()` is `analytics.enabled` alone. Insights alone turn analytics on
      (`isAnalyticsEnabled()`), with no `rules` key needed. **Problems:** `insights` not a bool;
      insights on with `analytics.enabled` false (BR-11, nothing generated); `insightsLimit` not an
      int ≥ 1; **TN-13** a declared rule using either handle (left out of `getAnalyticsRules()`, so
      never applied, never retired); a generated destination equal to a declared collection's live
      name or to another rule's destination. **TN-6 "removed at apply":** the plugin owns
      `<live name>_insights_*` on every declared collection (TN-13 reserves the handles), so
      `apply()` deletes those of a declared collection with insights off (`ACTION_RETIRE`, "Deleted
      … insights are off for this collection.", a dry run "Would delete …") and keeps the
      destinations, as `remove` does. `diff()` lists them as `retired` (server names, not in
      `unmanaged`); `analytics/status` prints them, the utility shows `data-ts-retired-insights` and
      the apply hint. `Analytics::hasRetired()` (asks the server only when a declared collection has
      insights off; unreachable reads as nothing) lets `analytics/apply`, `analytics/status`, setup
      and the utility run when insights were the only analytics. A collection taken out of config
      altogether leaves its rules unmanaged, never deleted (B3). **TN-5:** nothing here claims
      analytics on or off - apply and setup succeed against a server without the flags (profile
      Traps); the BR-23 message is 4.2's, and the test container cannot run without the flags.
      **TS-5 step 2** is shown up to the destinations (`report()` on each key); the counts table is
      3.2's. **For 3.3 - BR-24's premise is false today:** `collections/apply` applies presets but
      not analytics rules; only `setup` and `analytics/apply` do. 3.3 must wire `applyRules()` into
      `collections/apply` (after presets, so a counter's field exists) or reword BR-24 and TS-10.
      README: `insights`, `insightsLimit` and the reserved handles (ReadmeTest; 5.1 writes the
      section). 8 new strings. Tests: unit `AnalyticsTest` +6 (two rules and their payloads, the
      limit, insights alone, two collections, switched off, TN-13, malformed values, destination
      collisions); integration `AnalyticsTest` +4 (TS-5 step 1 + recording through setup with
      `insightsLimit` 50; regression row 4 - declared rules byte-identical, none unmanaged, utility,
      `remove` takes both kinds; TN-6 with insights the only analytics - status, utility, dry run,
      only the insights rules deleted and never a hand-made one, destinations kept; setup retires).
      B5 #1 green on 8.2 + 8.4: 309 unit + 186 integration; #2 no output; #3 valid.
- [x] **3.2 The daily update** - new `src/services/Insights.php` (update, periodCounts, lastUpdated),
      `src/jobs/UpdateInsights.php`, `src/console/controllers/InsightsController.php`
      Rules: BR-12 to BR-17 · Verify: B5 #1, TS-5, TN-7, TN-8, TN-9, TN-12, TN-14
      *As built (5 Nov 2026):* component `insights` (`Insights`): `getCollections()` (handles with
      insights on, from `Settings::getInsightsRules()`), `update(?handle, ?today)` returning one
      `{collection, day, first, popular, nohits, error}` per collection, `periodCounts(handle, kind,
      days, ?today, limit = 50)` returning `{query, searches, previous, change}` (`change` null =
      *New*; a search with 0 in the period is not listed), `lastUpdated(handle)`, static
      `added(total, previous)` (BR-14, the one place the arithmetic lives), constants `PERIODS`,
      `LIST_LIMIT`, `RETENTION_DAYS`. **§4 departure, now in §4: a third table,
      `typesensesync_insightsupdates`** (collection, day, unique together), because an update that
      finds no searches writes no counts, yet BR-14 needs "has been updated before", BR-13 a time
      and BR-23 a first day. The previous update is `max(day) < today` in that table, never the last
      day that had counts; the record is written in the same transaction as the counts, after them,
      so a half-written day is never compared against. Added to `Install::createTables()` and a new
      `m261105_000001_insights_updates` for sites that already ran `m261105_000000` (craft5);
      `schemaVersion` 1.2.0.1. `rules/prune` deletes it uncounted (orphans() shape unchanged); the
      update ages it out with the counts. **Reading:** each list `q=*` sorted `count:desc`, pages of
      250 up to the rule's limit, ignored queries out (raw and trimmed), a query cut to the column's
      255 characters keeping its highest count; both lists are read before anything is written, so
      TN-14 leaves the collection untouched and no update is recorded for the day; a list not made
      yet reads as empty (3.3 makes it first). **Writing:** in one transaction per collection,
      today's rows not in the list deleted (a search gone since an earlier run today), the rest
      `Db::upsert` on the unique key (BR-16); a deadlock in a true race rolls one run back, which
      then exits 1 or retries, and the other's rows stand. Expired counts and update records go on
      every run, for every collection (`day < today - 400`). **Command** `insights/update [<handle>]`:
      nothing on → exit 0 with a line; a handle not declared or with insights off → 64; unreachable
      → 1; one line per collection ("first update, a starting point…" / "updated for <day>…").
      **Job** `UpdateInsights` (`collection` or null), retryable, 3 attempts, TTR 600, throws
      `SyncException` naming each failed collection; the BR-13 lock is 4.2's. **For 4.2:** BR-23's
      start date is `min(day)` in the updates table and "nothing found" is no counts rows for the
      collection; neither has a method yet. **Known limit:** MySQL 8's default collation is accent-
      and case-insensitive, so "café" and "cafe" share a unique key and the later (lower-count) one
      overwrites the day's row; Typesense lower-cases, so case is not an issue. Tests: unit
      `services/InsightsTest` (5 `added` cases, the retry policy); integration `InsightsTest` (13:
      TS-5 steps 2-5 from fixture lists - **Typesense merges one client's repeated searches, so the
      period maths writes `{q, count}` into the lists directly** - plus TS-5 1-2 end to end through
      setup and real searches, TN-7, TN-8, TN-9, TN-12, paging and the limit, a missing list, TN-14
      for the service, command and job, TN-17, BR-18's top 50 and ties, the command's refusals);
      `MigrationsTest` +1 and five tables; `RulesTest` prune clears the update record. **BR-14
      mutation-checked:** no "total fell" rule (unit failure; integration error on the unsigned
      column), first update not a starting point (3 failures), previous day taken as `<=` today
      (1 failure). 7 new strings. B5 #1 green on 8.2 + 8.4: 315 unit + 200 integration; #2 no
      output; #3 valid.
- [x] **3.3 Self-repair and the deploy step** - `Insights::update()` (create missing insights rules
      before reading; never change one), README deploy-step section
      Rules: BR-24, BR-25 · Verify: B5 #1, TS-10, TN-19, TN-21
      *As built (5 Nov 2026):* **BR-24 is now true, not reworded:** `collections/apply` ends with an
      "Analytics" step, after every collection's apply, sets and presets (so a counter's field is
      live), whenever `isEnabled() || hasRetired()`, through the shared `Controller::applyRules()`
      (new `$collection` and `$heading` arguments; the heading prints only over a line). With
      `--collection` it applies only that collection's rules and retirements
      (`Analytics::apply(dryRun, ?collection)`); `--dry-run` reaches it. A blocked counter or a
      server error fails the run (exit 1) as in setup. **BR-25:** `Analytics::ensureInsights(handle)`
      creates each missing destination, then each missing rule, and never touches one that exists
      (`ObjectAlreadyExists` on a racing destination is the outcome wanted). **Probed 30.0 (profile
      Traps): a rule is refused when its searched collection or its destination does not exist**, so
      while the collection is not live the lists are made and the rules wait - nothing can be
      searched yet. `Insights::update()` calls it first inside the per-collection try, so a repair
      that fails is that collection's `error` and nothing is written (TN-14 as before); analytics
      switched off means no insights rules, so nothing is repaired. Each result gains `repaired`
      (server names created, each list before its rule); the command prints "created the missing
      …" before the outcome line. The 3.2 note's "a list not made yet reads as empty" now holds
      only until the first update makes it. **TS-10 step 1 / TN-19:** the test app is a web app, so
      the `up` route cannot run in-process; the test runs what `up` runs for this plugin - the 1.2
      migrations from a 1.1.0 state and `applyExternalChanges()` - asserts no handler on
      `UpController`'s actions, and finds no rule and no new collection; then `collections/apply
      --dry-run` sends nothing and `collections/apply` creates both rules. README: "On every deploy"
      under Set up (the `up` line, why nothing hooks it, exit 1 and `|| true`, the self-repair), the
      console table row; `analytics/apply`'s help says collections/apply does it too. 1 new string.
      Tests: integration `InsightsTest` +4 (TS-10 step 1 + TN-19 + BR-24; TS-10 steps 2-3 + TN-21 via
      the command; BR-25 skipped with analytics off; the `--collection` filter) and the missing-list
      test now asserts the lists are made and no rule; `AnalyticsTest` gains
      `applyCollectionsOnly()` for the three tests that need a live collection with no rules yet.
      **Mutation-checked:** without the "exists, leave it" guard TS-10 step 3 fails; without the
      apply step TS-10 step 1 fails. B5 #1 green on 8.2 + 8.4: 315 unit + 204 integration; #2 no
      output; #3 valid.
- [x] **4.1 Permission** - `TypesenseSync.php` (`PERMISSION_INSIGHTS`, nav for either permission),
      `src/web/SectionController.php` (per-controller permission, not one for all)
      Rules: BR-20 · Verify: B5 #1, TS-7, TN-11, regression row 5
      *As built (5 Nov 2026):* `PERMISSION_INSIGHTS = 'typesense-sync:viewInsights'` (*View search
      insights*) is registered beside `manageRules` under the one heading, not nested in it.
      `TypesenseSync::SECTION_PERMISSIONS` (both) opens the nav item, through the new static
      `TypesenseSync::canAny(WebUser, list)`. **Per action, not per controller:** the base's
      `beforeAction()` calls `requireAnyPermission($this->permissions($action->id))` (403, Yii's
      translated "not allowed" message); `permissions()` defaults to `[manageRules]`, and only `RulesController`
      widens `collections` and `collection` to both. 4.2's `InsightsController` overrides it to
      both for its screen. `SectionController::TAB_INSIGHTS = 'insights'` is the tab key beside
      `Rules::KINDS`; `landingTab()` is Rules for a manager (unchanged from 1.1) and Insights
      otherwise, used by the single-collection redirect, the collection address and each row of
      the collections page. `tabVariables()` gains `canManageRules`, and the layout shows Rules,
      Synonyms and Stopwords only when it is true; 4.2 adds the Insights tab for either. **Until
      4.2 lands, a view-only user's landing URL `typesense/<c>/insights` has no route (404)** -
      the gap closes with 4.2's URL rule. The collections page shows a viewer the same counts and
      set states as a manager. TS-7 step 1's "Insights only" tab strip and step 3 (a manager opens
      Insights with the Add buttons) need the tab, so they are 4.2's; here the layout's half is
      tested by rendering it with `canManageRules: false`. 1 new string. Tests: `RulesControllerTest`
      registration test now asserts both permissions; +3 (TS-7 steps 1-2 + TN-11: nav, both
      redirects to Insights, every rules/synonyms/stopwords screen and all eleven POST actions 403
      with nothing written, pushed or queued, the multi-collection page linking to Insights only;
      regression row 5: a manager's redirects land on Rules and the three tabs render; the layout
      without `canManageRules`). **Mutation-checked:** the base default widened to both, the nav
      back on `manageRules` alone, the landing always Rules, and the layout unfiltered each fail a
      test. B5 #1 green on 8.2 + 8.4: 315 unit + 207 integration; #2 no output; #3 valid.
- [x] **4.2 Insights tab** - `src/controllers/InsightsController.php` (web), `src/templates/insights/_index.twig`,
      prefill handling in `RulesController::actionEdit` and `SynonymsController::actionEdit`, the
      queue-on-visit lock; craft5 view-only user
      Rules: BR-13, BR-18, BR-19, BR-21, BR-23 · Verify: B5 #1, TS-5, TS-6, TS-8, TN-5, TN-10
      *As built (6 Nov 2026):* `InsightsController` extends `SectionController` with `kind()` =
      `TAB_INSIGHTS` (the base's contract now says "or TAB_INSIGHTS"); `permissions()` opens `index`
      to `SECTION_PERMISSIONS`, and the inherited delete / reorder / toggle answer 404 (403 first
      for a viewer, since they keep `manageRules`). URL rule `typesense/<c>/insights`, which closes
      4.1's landing gap. **Nothing on the page asks Typesense:** `tabVariables($c, false)` skips
      the set state, so Insights has no banner (proved with an unreachable port). `?days=` not in
      `Insights::PERIODS` is 7. **States** (`insightsState`, constants on the controller), in
      order: `off` (collection's `insights` not true), `analytics-off` (names
      `analytics.enabled`), then, with insights live: `waiting` (no update record), `started`
      (updates on one day only: the starting point), `unrecorded` (updates on 2+ days and no
      counts row ever, BR-23/TN-5 - never says analytics are off), `figures`. **§3 / TS-8 step 3
      reworded (1.0.4):** the spec's one "started" text covered two states; before any update the
      tab cannot name a start date, so it says "Figures appear after two daily updates…", and after
      the starting point "Insights started on <day>. Figures appear after the next daily update."
      New service methods: `Insights::history(handle)` ({first = min(day), days, searches}) and
      `queueIfStale(handle, ?now)` - **BR-13's lock is `Cache::add()` on `Insights::lockKey()` for
      `UpdateInsights::TTR`**, taken only when the latest update is older than `STALE_AFTER` (24
      hours) or there is none; `off` / `analytics-off` never queue. **Tables** are plain
      `table.data` (server-rendered, so every term is Twig-escaped), each with a caption, *Popular
      searches* (Search, Searches, Change: "Up n%", "Down n%", "No change", "New") and *Searches
      with no results* (Search, Searches, Status, and for `manageRules` Add synonym / Add rule as
      links); each table's empty row names the period. **BR-19 status:** enabled synonym groups'
      words and one-way root, enabled rules' query, compared trimmed and lower-cased; both can
      show ("Has a synonym, Has a rule"). **Prefills:** `SectionController::prefill(name)` (query
      string, text only, trimmed, cut to 255, else null); `rules/new?query=` → a new Exact rule,
      `synonyms/new?word=` → a new group whose first word it is, with a blank second row to type
      in. Nothing is saved; the save still lands on its own tab (journey 1 step 4 is a click back
      to Insights). **TN-10 found a real defect:** Craft's editable table writes a text cell into
      its textarea unescaped, so a visitor's `</textarea>…` would break out of the prefilled
      synonym form (and an editor's own word always could, since 1.1) - fixed by
      `SynonymsController::wordRows()` (each word `Template::raw(Html::encode())`), profile Traps.
      **TS-7 step 1:** Craft draws no tab strip for one tab (`cp.twig:84`), so a viewer sees
      Insights with no tabs at all; the test asserts no other tab and no Add button. **craft5:**
      user `insights-viewer` (password `Insights-viewer-1`, `accessCp` + `viewInsights`, Pro), and
      the two pending 1.2 migrations applied there. Test hooks: `data-ts-insights="<state>"`,
      `data-ts-insights-table`, `data-ts-insights-row` (+ `data-change`, `data-ts-status`),
      `data-ts-action="add-synonym|add-rule"`, `data-ts-period`, `data-ts-last-updated`,
      `data-ts-queued`. 26 new strings. Tests: `RulesControllerTest` +6 (TS-5 through the page:
      7/30/90, change up/down/New, ties, bad periods, empty tables, no Typesense call; TS-6 +
      BR-19 incl. a switched-off group and capitals; TS-7 steps 1 + 3 and the 404/403 row
      actions; TS-8 steps 1-3 + 5 / TN-5; BR-13 / TN-16 lock incl. a 25-hour-old and an
      hour-old update; TN-10 in both tables and both forms), insights joined `screens()` (403
      for no permission) and the route test; `dispatch()` takes query params. **Mutation-checked:**
      no lock fails TN-16; no permission override fails 4 tests; reading the state fails the
      no-Typesense test; TN-10 failed on the unencoded table before the fix. B5 #1 green on 8.2 +
      8.4: 315 unit + 213 integration; #2 no output; #3 valid.
- [x] **5.1 Release** - README (stopwords, presets, insights, the daily command, privacy note),
      CHANGELOG `1.2.0`, translations, `docs/store-listing.md`, craft5 browser pass (B5 #4)
      Rules: BR-7, BR-22 · Verify: B5 #1-#4
      *As built (6 Nov 2026):* **README:** intro bullet; contents; *On every deploy* names the
      1.1 → 1.2 upgrade trap (search through the plugin's keys fails until the first
      `collections/apply`); **Presets** under Search pages (example, push, the key, override
      order, reserved keys, state, config-only); **Stopwords** and **Search insights** sections
      (the tab, the rules and destinations, *The daily update* with its five behaviours,
      approximate long tail, recording caveat BR-23, **Privacy**: counts per term per day, no
      visitor, 400 days, destinations hold all-time totals); the section now has four tabs and a
      two-permission table; console table (`insights/update`, `--stopword-set`, export/import/prune
      wording); environments; services gain `insights`; **Uninstalling (BR-7)** names the three
      tables and the `curl` deletes for stopwords sets and presets (`analytics/remove` already
      takes the insights rules: `getAnalyticsRules()` includes them). **CHANGELOG `1.2.0`**
      (dated 6 Nov; Sam re-dates at tagging as for 1.1.0) opens with an IMPORTANT note on the
      upgrade trap; Added / Changed / Fixed, Fixed = the editable-table escaping (TN-10, a 1.1
      bug for an editor's own words); the café fold is not listed (never released).
      **Translations:** no new strings in 5.1; `TranslationsTest` green. **Store listing:** a
      *See what visitors search for* paragraph, keywords, screenshots 8–9, two checklist lines,
      all unreviewed. **Browser pass found two things.** (1) **Fixed:** the Stopwords tab's
      "n of 1000" line was half covered by the table, since Craft's `.tablepane` has
      `margin-top: -22px`; the line now sits under the table. (2) **Documented:** a page sending
      its own `query_by` keeps the preset's `query_by_weights`, and Typesense refuses every
      search whose counts differ ("Number of weights in `query_by_weights` does not match");
      `examples/alpine/search.js` always sends `query_by` and `per_page`, so the README says to
      override both or neither and to change the example when adopting a preset. The example is
      unchanged (told Sam). **craft5 setup:** `content` gained `insights => true`, preset
      `default` (`title,summary,keywords` / `4,2,1` / 12) and `search.preset`; it was in exactly
      the upgrade-trap state (three stopwords sets missing), and `collections/apply` pushed them,
      the preset and both insights rules with destinations, exit 0. Fixture counts were written
      to `typesensesync_searchcounts` (11 rows, 1 Sep to 5 Nov) and one backdated update row.
      Signed in with `users/impersonate`, no password typed.
      **B5 #4, per item:**
      Stopwords empty state (explanation, *the garden room*, one word per entry) - PASS ·
      add refused ("the" + "care home": "“care home”: One word per entry.", nothing saved, the
      words kept in the box) - PASS · add ("the", "near" → "2 of 1000 stopwords.") - PASS ·
      delete ("Delete the stopword “near”?" → "Stopword deleted.", *the* left; the count line
      stays 2 until reload, server-rendered) - PASS · front-end search through `/search`'s key:
      *the* finds 0 (12 with the admin key and no stopwords), *the story* = *story* (7),
      `stopwords=` from the browser still 0, `per_page` 12 from the preset and `per_page=2`
      overrides it - PASS · Insights 7 days (garden room 30 Up 50%, harbour 10 Down 50%, boat
      hire 5 New), 30 (+ sea view 15) and 90 (sea view 55) and the period select going to
      `?days=30` - PASS · `</textarea><b>x</b>` shown as text in the table, the synonym form's
      textarea and the rule's query - PASS · Add synonym prefill (*nursing hom* + a blank row;
      saved with *nursing home*, "Synonym group saved.") → *Has a synonym* - PASS · Add rule
      prefill (*lighthouse tour*, Exact; saved with one pin) → *Has a rule* - PASS (the entry
      picker's Select hangs in a driven tab, rAF, so the pin went in as `pins[0][]` on the real
      form) · view-only user (`insights-viewer`): nav item shown, `/admin/typesense/content`
      lands on Insights, no tab strip, no Add buttons, statuses shown, rules / stopwords /
      synonyms/new 403 - PASS · empty states: *off* (people), *waiting* ("Figures appear after
      two daily updates…" + "An update has been queued."), *started* ("Insights started on 6 Nov
      2026. Figures appear after the next daily update.", after the queued job ran), and
      *unrecorded* ("No searches have been recorded since 4 Nov 2026. The Typesense server may
      not have search analytics switched on.") - PASS. *analytics-off* not driven (tested).
      **Copy notes for Sam:** "Down 50%" wraps in the narrow Change column; the "last updated"
      line uses Craft's short date ("06/11/2026, 09:43") beside the states' "6 Nov 2026". *Both resolved
      with Sam on 6 Nov after 5.2:* the restyle (10553e4) had already made Change `nowrap`, so it
      cannot wrap; the line now reads the long date and short time, "6 Nov 2026, 09:43".
      B5 #1 green on 8.2 + 8.4: 315 unit + 213 integration; #2 no output; #3 valid.

**Phase 1R - stopwords rework (spec 1.1)**

- [x] **1.6 Probes and storage** - first probe 30.0 and record each result in the profile's Traps:
      (a) a scoped key embedding `stopwords: ''` - does it search normally, ignore no words, and
      shut out a request's `stopwords=<set>`? (b) does `locale` round-trip on PUT and GET, and what
      does `getAll()` return per set (words included)? (c) does a PUT to an existing name replace it
      whole (TN-15)? **If (a) fails** (refused, or the request still picks), embed nothing for
      *none*, reword BR-3 to say a request may then pick a set for its own search alone, and tell
      Sam before 1.8. Then: `src/migrations/Install.php` (`createTables()` makes the picks table
      instead of the words table; `safeDown()` drops three), new
      `src/migrations/m261106_000000_stopword_picks.php` (drops `typesensesync_stopwords` when
      present, creates `typesensesync_stopwordpicks`), `src/records/StopwordPickRecord.php` replacing
      `StopwordRecord.php`, new `src/models/StopwordSet.php` (name, locale, words; BR-2's validation,
      the "already exists" check injectable), `src/models/Stopword.php` kept for `WORD_PATTERN`,
      `normalise()` and `fold()`; schemaVersion 1.2.0.2
      Rules: BR-2, BR-3 (the pick's storage), BR-7 · Verify: B5 #1, TS-2 at the model, `MigrationsTest`
      (install; uninstall drops three; upgrade from 1.1.0; upgrade from the superseded 1.2.0.1 state
      with word rows - table gone, picks table there)
      *As built (6 Nov 2026):* **Probe (a) FAILED, so the fallback is in:** 30.0 reads an embedded
      `stopwords: ''` as a set named `` and fails every search ("Could not find the stopword set
      named ``"), whatever the request sends; a request's own `stopwords=` empty fails the same way.
      So a key for a collection with no pick embeds nothing, and the request may name a set for its
      own search (control: a key with no `stopwords` + `stopwords=<set>` applied the set). A key
      embedding a real set beats the request's empty or other value, single and multi-search. BR-3,
      TS-1 steps 1-2, the upgrade regression row, §6, 1.8 and 5.2 reworded (spec 1.1.1); told Sam.
      **(b)** `GET /stopwords` is `{stopwords: [{id, locale?, stopwords}]}`, words included, so the
      screen needs one call; `locale` round-trips, any string accepted, left out of the read when
      empty. **(c)** a PUT to an existing name replaces the whole set, **locale too** (a PUT without
      one drops it), so `StopwordSet::toServer()` always sends the locale it has. Missing set: 404
      on GET and DELETE. All in the profile's Traps. **Storage:** `StopwordPickRecord`
      (`typesensesync_stopwordpicks`: collection unique, stopwordSet), made by `Install::createTables()`
      and the new `m261106_000000_stopword_picks` (same pattern as m261105: runs `createTables()`,
      refuses to revert); `safeDown()` drops it. `StopwordSet` model: `name` / `locale` / `words` /
      `isNew` / `nameTaken` (a `Closure(string): bool` the saver injects; asked only for a new set),
      `normaliseWords()` (a textarea string or a list; trim, lower case, blanks dropped, repeats
      collapsed on `Stopword::fold()`, first form kept), `fromServer()` (both read shapes) and
      `toServer()` (the PUT body). Refusals name each word ("“care home”: One word per entry.").
      schemaVersion 1.2.0.2. **Departure: the words table and `StopwordRecord` are NOT removed
      here** - ~140 references in the superseded code and its tests still read them, and removing
      them is 1.7's job, so dropping the table now would leave `composer check` red for a task.
      1.7 adds the drop to m261106 (unreleased, run nowhere yet; craft5 runs it in 1.9) and
      `Install`, and the MigrationsTest superseded-state upgrade moves with it. `Stopword.php`'s
      record-bound validators go in 1.7 too. 8 new strings. Tests: unit `StopwordSetTest` (13:
      TS-2 at the model, fold collapse, 0/1000/1001 words, name and locale rules, taken name for
      new only, every reason at once, both server shapes, the PUT body), `MigrationsTest` +2
      (m261106 makes the picks table and keeps rules, unique key on collection; a pick row and its
      duplicate refused). B5 #1 green on 8.2 + 8.4: 328 unit + 215 integration; #2 no output; #3 valid.
- [x] **1.7 The stopwords service** - new `src/services/Stopwords.php` (component `stopwords`: the
      server's sets, one set, save, delete refusing a picked set, the picks, `ensureShipped()`,
      a collection's state none / set / missing, `COMMON_EN` with Appendix A #4's 54 words);
      `src/services/Rules.php` loses `KIND_STOPWORDS` from `KINDS`, `EMPTY_STOPWORD` and every
      stopwords branch (desiredSet, push, liveSet, deleteSet, state, word comparison, the row
      methods), and `orphans()` / `prune()` report and delete the pick (never a set);
      `src/jobs/PushRules.php`; **from 1.6:** the words table and `StopwordRecord` go (m261106 and
      `Install` drop `typesensesync_stopwords` when present; `Stopword.php` keeps only `WORD_PATTERN`,
      `MAX_LENGTH`, `normalise()` and `fold()`; `MigrationsTest` upgrade from the superseded 1.2.0.1
      state with word rows - table gone, picks table there); `collections/apply` and `setup` call `ensureShipped()` first and exit 1
      on a missing pick after it; `collections/status`, the utility and the section banner show the
      pick and BR-5's message; `Settings::getProblems()` reports a collection handled `stopwords`
      Rules: BR-1, BR-4, BR-5, BR-6 (prune), BR-26 · Verify: B5 #1, TS-11 steps 1, 2 (through the
      service), 4, 5, TN-3, TN-23, regression row 2. Mutation-check BR-4: an apply that rewrites an
      existing `common_en` must fail TS-11 step 2
      *As built (6 Nov 2026):* **`src/services/Stopwords.php`** (component `stopwords`):
      `getSets()` (one `GET /stopwords`, by name, alphabetical), `getSet()` (null on 404),
      `saveSet()` (BR-2 validation, the taken-name check asks the server unless injected, PUT whole,
      then loads what the server read back into the model; throws `SyncException` when unreachable or
      refused, nothing queued), `deleteSet()` (refused with `InvalidArgumentException` naming each
      **declared** collection that picks it; a pick kept for an undeclared one does not hold it; gone
      is fine), `ensureShipped(dryRun)`, static `shippedSet()`, `COMMON_EN` / `COMMON_EN_LOCALE` /
      `COMMON_EN_WORDS` (54), `getPicks()`, `getPick()` (Craft only, never the server: what 1.8
      reads), `savePicks(array)` (declared collections and sets on the server only, all or nothing,
      `''`/null = none = no row), `pickedBy()`, `states(?sets)` / `state(c, ?sets)` (none / set /
      missing), static `missingMessage()` and `describeState()`. **Console:** `console\Controller::applyStopwords(dryRun, ?handles, ?heading)`
      is the one BR-4/BR-5 step, run FIRST by `collections/apply` and `setup` (creates `common_en`,
      then each missing pick to stderr and exit 1; a dry run counts a `common_en` it would create as
      there, so a missing `common_en` pick heals). `collections/status` prints `stopwords: <pick>`
      per collection and exits 1 on a missing one. **Utility:** `stopwords.shipped` (common_en
      present / missing / unknown, `data-ts-shipped-stopwords`) and each collection's `pick` row
      (`data-ts-pick-state`). **Banner:** `SectionController::banner($state, $pick)` adds a
      `stopwords` / `missing` line, never offering Push now; `tabVariables()` returns `pick`, which
      the collections page's Stopwords column now shows (name, None, missing: §6's column, done
      here, not in 1.9). **BR-26:** `Settings::RESERVED_HANDLES = ['stopwords']` in `getProblems()`.
      **Removed (everything that read the dropped table):** `KIND_STOPWORDS`, `EMPTY_STOPWORD`, every
      stopwords branch and row method in `Rules` (back to 1.1's two kinds; `orphans()`/`prune()`
      count the pick under `stopwords`, set never touched), `StopwordRecord`, the words table
      (`Install::RETIRED_STOPWORDS_TABLE`, dropped by m261106 and by uninstall), `Stopword`'s model
      half (now a final class: `WORD_PATTERN`, `MAX_LENGTH`, `normalise()`, `fold()`). **Departure,
      pulled forward from 1.8-1.10 because each read the dropped table or the removed kind:** the old
      per-collection `StopwordsController`, `stopwords/_index.twig`, its URL rule and tab (1.9
      writes the new screen); `RulesTransfer.php` and the console `RulesController.php` restored to
      1.1.0 (no stopwords export/import/adopt, `--stopword-set` gone; prune keeps the pick and
      search-count counts; 1.10 adds BR-6's transfer); **`Search::scopedKeyParams()` embeds no
      `stopwords` at all until 1.8** (keys are 1.1's plus `preset`), and 1.3's integration TS-1 test
      went with it; 1.8 rebuilds TS-1 on picks (the old test's fixture: two docs sharing "the" plus a
      "garden shed" doc without it, `drop_tokens_threshold: 0`, so step 2 cannot pass without the
      stopword dropped). 41 superseded strings dropped from the translations file, 23 added.
      **Probed 30.0 (profile Traps):** the ASCII fold happens only with no locale or `en`; `fr`/`de`
      keep accents (`ß` still reads `ss`), so `StopwordSet::normaliseWords($words, $locale)` collapses
      on the fold only then (BR-2 reworded, spec 1.1.2). **Found (profile Traps): a textarea string
      assigned to `StopwordSet::$words` is typecast by Craft to a list of one** - 1.9's save action
      must pass `StopwordSet::normaliseWords($text, $locale)`. **Tests:** new integration
      `StopwordsTest` (11: sets listed whoever made them, read back folded per locale, taken
      name/phrase refused with nothing sent, `common_en` created/never changed, picks declared+on the
      server only, delete refused while picked, none/set/missing, TS-11 steps 1-2, 4 (status, apply,
      setup, utility, banner) and 5); `RulesControllerTest` +1 (the banner line and the collections
      column rendered); `SettingsTest` +1 (TN-23); `StopwordSetTest` +1 (locale collapse);
      `MigrationsTest` superseded-state upgrade (words table with a word → dropped, picks there);
      `RulesTest`/`RulesConsoleTest`/`UtilityTest` prune and orphan counts on picks; unit `RulesTest`,
      `RulesTransferTest`, `CollectionsTest` and integration `RulesConsoleTest` restored to 1.1.0 (their
      1.2 changes were all stopwords; regression row 2); `TestCollections::deleteAll()` puts
      `common_en` back as shipped. Mutation-checked: an `ensureShipped()` that rewrites an existing
      `common_en` fails TS-11 step 2 (2 tests); an apply that does not fail on a missing pick fails
      TS-11 step 4. B5 #1 green on 8.2 + 8.4: 317 unit + 212 integration; #2 no output; #3 valid.
- [x] **1.8 The pick in every key** - `src/services/Search.php` (`scopedKeyParams()` embeds the pick's
      name only when one is picked, nothing for none (1.6's probe), read from Craft only; `stopwords` stays in `RESERVED_PARAMS`). Decide on its own
      merits whether 1.3's "a collection whose name resolves to nothing gets no key" still holds,
      now that no per-collection set is named, and note it
      Rules: BR-3 · Verify: B5 #1, TS-1, TN-2, regression rows 1 and 4 (a 1.1.0-state site with no
      pick searches before any apply). Mutation-check BR-3: dropping the embed for a pick, or
      embedding `''` for none, must fail TS-1
      *As built (6 Nov 2026):* `scopedKeyParams()` embeds `stopwords` = `Stopwords::getPick($handle)`
      (Craft's picks table, never the server: a key is signed on every page view) after the caller's
      parameters, and nothing when it is null; `stopwords` stays reserved (TN-2's warning). **The
      no-key rule holds, and was never 1.3's:** 1.1.0's private `collection()` already refused a
      collection whose name resolves to nothing, so `scopedKey()` and `searchConfig()` returned null
      for it then too; 1.3 had only added a second, redundant `liveName()` check to
      `scopedKeyParams()`, now removed. On its merits: the key's filter and exclusions are signed for
      one collection, and a page with no collection name has nothing to search, so a key would only
      be a credential with no use. **Found (full run): a pick that cannot be read is read as none.**
      Integration `RulesTest`'s uninstall test signs a key after `safeDown()` has dropped the tables,
      and the pick read threw "table doesn't exist"; the same would happen to a site running 1.2 code
      before its migration. `Search` catches the read, logs a warning and embeds nothing, the state
      a site with no pick is in (BR-3 already accepts it), rather than leaving the page with no
      search. `Stopwords::getPick()` itself still throws, for status and apply. Tests: unit
      `SearchTest::testNeitherCallerNorHandlerCanSetStopwords` extended (no pick: absent for caller
      `''` / another set and a handler's `params`; another collection's pick does not leak; a pick
      `Shared Words` embedded as typed whatever the caller asks); integration `SearchTest` +1, TS-1
      steps 1-5 rebuilt on a saved set and `savePicks()` (1.3's fixture: "the garden room", "the
      theatre", "garden shed", `drop_tokens_threshold: 0`), step 1 asserting no key names a set
      (regression row 4: no pick, no apply of stopwords, search works) and step 2 that a request
      naming a set changes its own search alone. Regression row 1: the exact-shape unit test is
      unchanged (no pick, no new key). **Mutation-checked (BR-3):** dropping the embed fails the unit
      test and TS-1; embedding `''` for none fails TS-1 and every other integration search ("Could
      not find the stopword set named ``") plus 2 unit tests. B5 #1 green on 8.2 + 8.4: 317 unit +
      213 integration; #2 no output; #3 valid.
- [x] **1.9 The Stopwords screen** - `src/controllers/StopwordsController.php` rewritten as a section
      screen with no collection (index, edit, save, delete, save-picks; `manageRules` on every
      action), `src/templates/stopwords/_index.twig` (notice, Sets, Collections) and new
      `stopwords/_edit.twig`; URL rules in `TypesenseSync.php` registered before the collection rule
      (BR-26) and the per-collection `stopwords` rule removed; a *Collections* / *Stopwords* subnav on
      `sectionNavItem()`; `_section/layout.twig` loses the tab; `_section/index.twig`'s Stopwords
      column shows the pick; words in the textarea encoded as 4.2's TN-10 fix does; translations.
      craft5: delete the three `<alias>_stopwords` sets the superseded build pushed, run the migration
      Rules: BR-1, BR-2, BR-5, BR-20, BR-21, BR-26 · Verify: B5 #1, TS-2, TS-3, TS-7, TS-8 step 4,
      TS-11 steps 2-3, TN-15, TN-22, TN-24
      *As built (6 Nov 2026):* **`StopwordsController`** (new file; 1.7 had deleted the old one) extends
      `SectionController` for its CP / permission / POST checks (`manageRules` on every action, the
      default), kind `stopwords`; the inherited `reorder` / `toggle` answer 404. `index` reads the
      server once (`getSets()`, then `states($sets)`), and on a `SyncException` renders the same
      template with `unreachable` (TS-3 step 2). `edit` (new, or `<name>`; 404 for a name the server
      lacks) takes back a refused save's `set` and `wordsText` route params. **`save`** splits the
      textarea with `StopwordSet::normaliseWords($text, $locale)` (the 1.7 trap), `existing` = an
      edit's name (hidden; the name field shows only for a new set); a refusal or failure comes back
      with what was typed, the flash saying "Typesense could not be reached. Nothing was saved." or,
      for a `RequestMalformed` / `ObjectUnprocessable`, "Typesense refused the set…"; success
      redirects to the screen. `delete` takes the admin table's `id` or the form's `name`; a picked
      set's refusal is the service's message naming the collections. **`save-picks` saves only the
      picks that changed**, so a pick whose set has gone missing, offered in its select as
      "<set> (missing)" with BR-5's line beneath, survives a save of the others; while the server
      cannot be reached the picks are saved unchecked and the flash says so (TS-3 step 3) -
      `Stopwords::savePicks()` gained `$checkSets = true` for it. **URL rules** `typesense/stopwords`,
      `/new` and `/edit/<name:[^\/]+>` go first in the CP rules (BR-26; the per-collection rule went in
      1.7); `editUrl()` encodes the name only where Craft writes the path as a path (profile Traps).
      **Subnav** *Collections* / *Stopwords* only for `manageRules` (a viewer's nav item has none,
      BR-20); `_section/layout.twig` and `index.twig` select *Collections*. (The tab and the
      collections column were 1.7's.) **Templates:** `stopwords/_index.twig` (the shared-server
      notice; *Sets* h2 + admin table Name / Locale / Words (count) / Used by, delete confirmation
      warning other sites (BR-5); the empty state with the example, one word per entry and the
      `common_en` line; *Collections* h2 + help line + one select per declared collection + Save
      picks), `stopwords/_edit.twig` (full-page form; Name for a new set, Locale, Words textarea with
      TN-1's help, "n of 1000 words.", *Used by…*, Delete set). The textarea is Twig-escaped, which
      is all TN-10 needs here (4.2's fix was for Craft's editable table, not a plain textarea).
      **Two departures from the letter of BR-2, both readings of it:** a set's name is judged by
      BR-2's characters and length only when new (`'when' => isNew`), since an existing name is the
      server's and an outside set may have chosen otherwise, and must stay editable (TN-24); and the
      form lists words **alphabetically**, since the server reads them back in no stable order
      (profile Traps). `StopwordSet::fields()` leaves out the `nameTaken` Closure (a JSON failure
      returns the model). 27 new strings. Tests: new integration `StopwordsControllerTest` (13:
      BR-26 address + edit link both URL modes; TS-7 step 2 viewer and no-permission 403s on every
      screen and action, subnav per permission, 404s; TS-2 steps 1-4 through the controller; the
      refused page post keeping and escaping `</textarea><script>`; TN-15 later save wins whole, `fr`
      keeps accents; TN-22/TN-24 an outside set listed, read live, edited; TS-11 steps 2-3; picks
      none / set / missing kept / refused; TS-3 steps 1-3; TS-8 step 4), `RulesControllerTest`'s
      manager nav item with its subnav, unit `StopwordSetTest` +1 (+ edit-name cases). Mutation-
      checked: stopwords rules after the collection rule fails the address test; the textarea
      assigned unsplit fails 7; saving every posted pick fails the missing-pick test. craft5: m261106
      applied, `harbour_{content,people,products}_stopwords` deleted, `collections/apply` created
      `common_en` (en, 54), exit 0. The browser pass is 5.2's (B5 #4). B5 #1 green on 8.2 + 8.4:
      318 unit + 226 integration; #2 no output; #3 valid.
- [x] **1.10 Transfer and console** - `src/services/RulesTransfer.php` (export `stopwords` as
      `null` or `{set, locale, words}`; read and import per BR-6; adopt's stopwords option and its
      strings removed), `src/console/controllers/RulesController.php` (`--stopword-set` gone; import
      and prune wording), the utility's orphans line
      Rules: BR-6 · Verify: B5 #1, TS-9, regression row 3
      *As built (6 Nov 2026):* 1.7 had already done adopt's option (gone), prune's wording and counts,
      and the utility's orphans line ("…stopword picks and search counts…"); prune never deletes a
      set (TS-9 step 6, `testPruneDeletes…`). **Export** reads the pick from Craft and asks the server
      only when there is one: `stopwords` is `null` for none, else `{set, locale, words}` with words
      sorted `SORT_STRING`. **One case BR-6 does not name:** a pick whose set is missing on the server
      (TN-3) leaves the key **out** and lists a left-out line, since `null` would make an import
      clear the target's pick; an import of that file keeps the pick it finds. A `SyncException`
      (pick present, server unreachable) is "Nothing was exported: …", exit 1. **Read:** `stopwords`
      optional within version 1; when present and not null it needs a non-empty `set`, a string
      `locale` and a list of strings, else "The file’s stopwords are malformed…". **Import** decides
      the pick before writing anything (`plannedPick()`): no key → pick untouched; `null` → none; a
      set the server has → picked and left alone, `differs` when its words, normalised and folded as
      the server keeps them in its locale and sorted, are not the file's; a missing set →
      `StopwordSet` from the file (`normaliseWords($words, $locale)`) validated by BR-2 up front, so a
      refused word refuses the whole import ("Stopword set X in the file was refused: …"). The set is
      written and the pick saved **last inside the rows' transaction**, so a refused rule creates no
      set; `saveSet()` asks the server again there, so a set made in the meantime is refused, not
      overwritten. `import()` returns `stopwords: null | {set, created, differs}`. **Console:** the
      confirmation adds "…, and the stopword set it uses." only when the file has the key; after
      import one line says what became of the pick ("The file has no stopwords, so X keeps the set
      it uses." / "X now uses no stopword set." / "Created stopword set S from the file; X now uses
      it." / "X now uses stopword set S."), and a yellow line when an existing set's words differ,
      pointing to the Stopwords screen and saying the set is shared; a `SyncException` is "Nothing
      was imported: …", exit 1. Help text names stopwords. 10 new strings. Tests: integration
      `RulesConsoleTest` +4 (TS-9 steps 1-4 incl. the same words reordered and upper-cased not a
      difference, and regression row 3; step 5 with "care home" plus a good set in a file whose
      rule is refused - nothing created, pick and rows unchanged; the missing-pick export; step 7
      through `options('adopt')`), unit `RulesTransferTest` +1 and 5 bad-file cases. Mutation-checked:
      overwriting an existing set and reading a missing key as none each fail the steps 1-4 test;
      writing the set before the rows fails the step 5 test. B5 #1 green on 8.2 + 8.4: 324 unit + 230
      integration; #2 no output; #3 valid.
- [x] **5.2 Release, stopwords redone** - README *Stopwords* rewritten (sets are the server's and
      shared, `common_en`, the pick and its *none* default, the missing-pick failure and apply's exit
      1, the screen's address); *On every deploy* loses the 1.1 → 1.2 upgrade trap (with no pick no key names a set); *Uninstalling* says the sets, `common_en` included, stay and how to delete one; the
      console table loses `--stopword-set`. CHANGELOG `1.2.0` loses its IMPORTANT trap note and
      describes the global sets. Store listing's stopwords text and screenshot. craft5 browser pass,
      the B5 #4 stopwords items, recorded per item here
      Rules: BR-7, BR-22 · Verify: B5 #1-#4
      *As built (6 Nov 2026):* **README:** *On every deploy* loses the upgrade trap and says apply
      creates `common_en` first and exits 1 for a missing pick; *Stopwords* rewritten (sets are the
      server's and shared, the screen's address and permission, a set's rules and the locale fold,
      `common_en`, the pick and its *none* default, a request with no pick, the missing-pick failure
      and apply's exit 1, export/import/prune of the pick); the key paragraph embeds `stopwords` only
      with a pick; the section has three tabs plus the Stopwords screen; console table loses
      `--stopword-set` and names the pick; *Several environments* gains a shared-sets line (try a
      change on a new set); *Uninstalling* names the picks table, says every set stays, `common_en`
      included, and its curl deletes `common_en` only when nothing else on the server picks it.
      **CHANGELOG `1.2.0`** loses the IMPORTANT note; the two Stopwords lines become five (screen,
      pick with *none* default so upgrading changes no search, `common_en`, missing pick, transfer),
      and the Changed line about unresolvable names went (1.8 found that rule was 1.1.0's own).
      **Store listing:** stopwords sentence and screenshot 9 rewritten (still unreviewed, Sam's to
      shoot). **Browser pass found two things, both fixed:** (1) the *Sets* h2 was half covered by
      the admin table (`.tablepane` margin-top -22px, 5.1's trap again); a wrapper div pays it back,
      since Vue replaces the container element, attributes and all; (2) a refused table delete said
      only Craft's "Couldn’t delete “x”." because the admin table never shows the server's message, so
      the table now passes `deleteFailMessage` naming both causes (+1 string). **craft5, B5 #4
      stopwords items:** screen with the shared-server notice, `common_en` (en, 54) listed, three
      collections on None - PASS · new set refused ("care home" and `</textarea><b>x</b>` each "One
      word per entry.", nothing saved, words kept, markup as text) - PASS · new set `harbour_words`
      (the / Café / near / cafe / THE → 3 words, "…saved. It is live wherever it is picked.") - PASS ·
      edit (no name field, words alphabetical as the server keeps them; near dropped → 2) - PASS ·
      picks saved (content → harbour_words, "Used by: content") - PASS · front end through `/search`'s
      key: embeds `harbour_words`, *the* and *cafe* 0, `stopwords=` / `stopwords=common_en` from the
      browser still 0; with None the key embeds nothing and *the* finds 12 - PASS (*the harbour* 3 vs
      *harbour* 4: the fourth is a loose match with no highlight that Typesense drops for a two-token
      query, not a stopword fault) · delete refused for a picked set, from the table (new message)
      and from the edit form ("harbour_words is used by content. Pick another set for them first.")
      - PASS · missing pick (set deleted by curl): status line, apply exit 1, the select's "(missing)"
      option with BR-5's line, the section banner once; picking `common_en` heals it (key embeds it,
      *the*/*with* 0, *harbour* 4) - PASS · delete (content back to None; `common_en` deleted, "Stopword
      set common_en deleted.") and the empty state with its `common_en` line - PASS · apply recreates
      `common_en` ("Created common_en with its 54 shipped words.", exit 0, nothing on a second run) -
      PASS · `insights-viewer`: nav Dashboard + Typesense with no subnav; stopwords index, edit and new
      403 - PASS. craft5 left as found (every pick None, `common_en` present). **Copy note, resolved
      with Sam the same day:** the refusal and the edit form's *Used by* line said "them" / "they"
      for one collection; both now count: "Pick another set for it (each) on the Stopwords screen
      first." and "It cannot be deleted until another set is picked for it (each)." B5 #1 green on 8.2 +
      8.4: 324 unit + 230 integration; #2 no output; #3 valid.

---

# Appendix A - Open questions

| # | Question | Owner | State |
|---|---|---|---|
| 3 | Is 1,000 the right default for `analytics.insightsLimit`? A higher limit means more exact long-tail figures and a larger destination | Sam | Open - not blocking (configurable) |
| 4 | **Stopwords are global sets, not one per collection (Sam, 6 Nov 2026, after the 5.1 browser pass). 1.2.0 is NOT tagged until §1-§8 are revised and phase 1 rebuilt.** Typesense's model: a set is a cluster-level object (id, words, locale) and a search names one. Decided: (a) one global **Stopwords** screen under Typesense lists, creates, edits and deletes sets (id, words, locale), replacing the per-collection tab; (b) **each collection picks one set** for its keys (every scoped key still embeds exactly one, BR-3 kept); (c) **the plugin ships `common_en`** - locale `en`, the words of the Typesense Cloud dashboard's set: than, a, this, had, have, there, from, of, so, then, which, they, can, i, were, has, with, do, you, that, the, as, an, was, who, be, what, by, in, we, is, your, been, will, where, are, on, these, if, but, and, into, at, our, or, to, them, it, when, its, for, out, their, how - and creates it when the server has none (lll's Cloud cluster, 30.2, had no sets at all on 6 Nov, so Cloud does not provide it everywhere). **Confirmed by Sam on 6 Nov, overturning both assumptions:** (d) a collection uses **no set until one is picked** (not `common_en`); (e) sets made outside the plugin are listed, **editable and deletable** as well as pickable. (e) makes the server the one store for words, so Craft keeps only the pick (§4, BR-1). | Sam | Closed - revised in 1.1 (BR-1 to BR-6, BR-26, phase 1R); phase 1R built (1.6-1.10) and released in 5.2, so 1.2.0 is taggable |

**Assumptions**

- None of dismiss, CSV, charts or the weekly email is wanted in 1.2. None was ticked in the interview,
  so all four are under *Later*.
- Periods are UTC days. A site far from UTC sees a day boundary that is not local midnight.
- Insights count searches made through the plugin's scoped keys and any other search key on the
  collection alike. Typesense does not tell them apart.
- 400 days' retention suits a year-on-year look and is short enough for a privacy notice.
- A set's locale is Typesense's own field, typed by the editor and passed through; the plugin ships
  only the English `common_en`.
- `common_en` is recreated whenever the server has no set of that name, so deleting it holds only
  until the next apply. A site that never wants it simply never picks it.
- A missing pick fails the deploy's `collections/apply` (BR-5): a broken search is worse than a red
  deploy.
- Typesense counts a search once the visitor pauses typing (about four seconds), and merges repeats
  from one visitor. Probed on 30.0: six searches, some repeated, from one address gave one count per
  term. Counts are therefore visits that searched, not keystrokes.

---

# Appendix B - build scaffolding

## B1. Before writing anything

Read `_PROFILE.typesense-sync.md` whole. **For phase 1R, read §8's Phase 1R paragraph and the
as-built notes under 1.1-1.5 first:** their machinery is being removed, but their probes and traps
are why BR-1 to BR-5 read as they do. Read the rules spec's as-built notes under tasks 1.1, 1.2,
2.1, 2.2, 3.1, 4.1 and 4.2 (`2026-10-29-typesense-rules.md` §8). Stopwords are built as a third kind
of the machinery those notes describe, and the notes hold its traps.

## B2. Context to load

1. `src/services/Rules.php` - `KINDS` :57 and `LINK_KEYS` :87 (the split stopwords must respect),
   the per-kind branches in `deleteRow` :202, `reorder` :215, `setName` :365, `desiredSet` :378,
   `push` :391, `pushOrQueue` :418, `apply` :443, `ensureSets` :612, `state` :647, `liveSet` :694,
   `deleteSet` :793, `orphans` :234, `prune` :266.
2. `src/services/Collections.php` - `buildSchema()` :147 and `diff()` :226. Its loop at :301 runs
   over `LINK_KEYS`, which is why stopwords stay out of it.
3. `src/services/Search.php` - `RESERVED_PARAMS` :43, `OWN_PARAMS` :48, `searchConfig()` :102,
   `scopedKeyParams()` :156.
4. `src/services/Analytics.php` - fixed destination schema :60, `diff` :89, `apply` :127, `report`
   :239 (the destination read the update generalises), `clientConfig` :355. `src/models/AnalyticsRule.php`.
5. `src/web/SectionController.php` - `beforeAction` :54 (one permission for all today), `SCREENS`
   :36, `tabVariables`, `banner`. `src/controllers/RulesController.php` `actionCollections` :33 and
   `tabUrl` :179.
6. `src/templates/_section/layout.twig` :16-25 (tabs), `_section/index.twig`.
7. `src/services/RulesTransfer.php` - `VERSION` :45, export :72-125, `read` :136-164, `import`
   :178, `adopt` :280, `SIMPLE_KEYS` :60.
8. `src/models/CollectionConfig.php` (`KEYS`, `SEARCH_KEYS`) and `src/models/Settings.php`
   (`ANALYTICS_KEYS` :35, `getProblems()` ~:652).
9. `src/TypesenseSync.php` - permission :71/:136, URL rules :151-162, `sectionNavItem()` :175.
10. `vendor/typesense/typesense-php/src/` - the stopwords and presets classes (confirm the names in 1.2).
11. **Phase 1R:** the superseded stopwords code, every piece of which 1.6-1.10 removes or rewrites -
    `src/models/Stopword.php`, `src/records/StopwordRecord.php`, `src/controllers/StopwordsController.php`,
    `src/templates/stopwords/_index.twig`; `Rules.php` (22 stopwords references), `RulesTransfer.php`
    (9), the console `RulesController.php` (8), `Install.php` (5), `Search.php` (1); `_section/layout.twig`,
    `_section/index.twig`, `_utility.twig`, `SectionController.php`, the console `CollectionsController.php`
    and `SetupController.php`; the CP URL rules at `TypesenseSync.php` :175-190 (the collection
    rule `$base` that BR-26's rules must precede).
12. Tests: `tests/integration/RulesTest.php`, `RulesConsoleTest.php`, `UtilityTest.php` (web-controller
    pattern), the analytics tests (the flush pattern), `tests/Support/TestCollections.php`.

## B3. Guardrails

- **Do not add `stopword_sets` (or any stopwords key) to a collection schema or PATCH** - 30.0 has
  no such link and refuses the PATCH ("Only `fields`, `metadata` and `synonym_sets` can be
  updated"), so every apply would fail (probed 5 Nov 2026).
- **Do not accept a phrase as a stopword** - Typesense splits "Care Home" into *care* and *home*
  and drops both from every search, which is not what the editor meant (probed 5 Nov 2026).
- **Do not let a picked set go missing quietly, or push a set empty** - a search or key naming a
  stopwords set that does not exist fails outright ("Could not find the stopword set named `<name>`."),
  every search on the collection, not only ones with a stopword; and 30.0 refuses `stopwords: []`
  ("Parameter `stopwords` is empty"). Refuse deleting a picked set, refuse an empty set, report a
  missing pick and fail apply on it (BR-5; probed 5 Nov 2026, TN-3). No placeholder word any more.
- **Do not keep a copy of a set's words in Craft, or push a set from Craft on apply** - the server
  is the one store (BR-1); a copy would overwrite edits made in the dashboard or by another
  environment on the same cluster. The one exception is creating a missing `common_en`.
- **Do not overwrite an existing `common_en`** - an editor may have changed it, for every site on
  the server (BR-4).
- **Do not prefix or rename a set per environment** - a set's name is what the editor typed, and it
  is the same set everywhere the server is used.
- **Do not let a caller or event handler set `stopwords` or `preset` around the plugin** - the
  browser could then switch stopwords off, or name another collection's preset.
- **Do not compute a period from `total`** - Typesense restarts a search's count when it drops off
  the list, so total-based maths goes negative or double counts. Sum `added` only.
- **Do not read the destination collections with the search key or from the browser** - they hold
  every visitor's search terms. Admin key, server side.
- **Do not run the update inside a CP request** - a large destination read would hang the page.
  The page queues the job and renders from Craft.
- **Do not delete a preset or analytics rule the plugin does not own** - only the `<alias>_…` names
  it declares. Anything else under the prefix is listed, never removed. **Stopword sets are deleted
  only by an editor on the Stopwords screen**, never by apply, prune or uninstall.
- **Do not hook `craft up`** - it runs on every developer's machine and in CI too, so it would write to
  a cluster other environments share; setup stays an explicit command (BR-24).
- **Do not name St Monica or any site in `src/`** - B5 #2 fails.

## B4. Definition of done

Re-opened by the 1.1 revision (6 Nov 2026); the insights and presets halves were met in 1.0.

- [x] Every AC in §7 passes; TS-1 to TS-11, TN-1 to TN-19 and TN-21 to TN-24 automated where §7 says so
- [x] Every BR in §5 is enforced; BR-3, BR-4, BR-14 and BR-20 are mutation-checked
- [x] The test hooks in §7 exist
- [x] The regression checks in §7 pass, including the upgrade from 1.1.0 and from the superseded 1.2 state
- [x] B5 runs clean on PHP 8.2 and 8.4
- [x] The craft5 browser pass (B5 #4) is recorded in task 5.1's line, and its stopwords items again in 5.2's

*Release check (2 Dec 2026), on `main` at `fbe6fec`, before Sam pushes and tags 1.2.0:*
**B5 #1** on PHP 8.2 and 8.4: ECS "No errors found", PHPStan "[OK] No errors", unit
`OK (324 tests, 1543 assertions)`, integration `OK (230 tests, 3351 assertions)` (MigrationsTest's
upgrades from 1.1.0 and the superseded 1.2 state included); Commerce leg on both, PHPStan clean and
`OK (7 tests, 77 assertions)`. **B5 #2** no output. **B5 #3** "./composer.json is valid".
**BR-20 mutation-checked** (the one of the four with no record): `SectionController::permissions()`
also accepting *View search insights* fails 3 integration tests (RulesControllerTest's two view-only
tests, StopwordsControllerTest's manager-only test); reverted. **Test hooks:** `Insights::update()`
with `$today`, `periodCounts()`, `TestCollections::deleteAll()` (stopword sets, presets, `common_en`
put back), `data-ts-insights`. **B5 #4 re-run on craft5** (its Typesense had restarted empty;
`_store-screenshots/seed/after-restart.sh` rebuilt it, `harbour_shop` recreated from the CP as
the cafe / for / the): Stopwords screen, shared-server notice, `common_en` (en, 54, content),
missing pick "(missing)" with BR-5's line - PASS · new set refused ("gift card" and
`</textarea><b>x</b>` each "One word per entry.", words kept, markup as text) - PASS · new set
(the / THE / Café / cafe / for / with → 4, saved toast, missing pick healed) - PASS · edit (no name
field, alphabetical, *with* dropped → 3 on the server) - PASS · delete refused from the table
(`deleteFailMessage`) and the edit form ("harbour_shop is used by products. Pick another set for it
on the Stopwords screen first.") - PASS · key embeds `common_en`: *the* / *with* 0, `stopwords=`
and `stopwords=harbour_shop` in the request still 0, *harbour* 3; content on None: key embeds
nothing, *the* 12 - PASS · Insights 7 (empty states) / 30 / 90 with the fixture counts, Add
synonym prefill (*linen thorw*) → saved → *Has a synonym*, Add rule prefill (*candle*), the queued
daily update ran ("Figures last updated 2 Dec 2026, 15:32.") - PASS · *off* on people and
products - PASS · `insights-viewer`: Dashboard + Typesense only, lands on Insights, no tabs, no Add
buttons, statuses shown, rules / synonyms/new / stopwords index, new and edit 403 - PASS.
*waiting* / *started* / *unrecorded* not re-driven (need a first-ever update; PASS on 6 Nov).
**Trap:** craft5 runs `CRAFT_DEV_MODE=false`, so Twig never recompiles: the edit form showed
6ec7ddd's old *Used by* copy until `ddev craft clear-caches/compiled-templates`. The source was
right; clear compiled templates after pulling plugin changes into craft5.

## B5. Verification

```bash
# 1. Everything, both PHP legs
docker compose run --rm php composer check
PHP_VERSION=8.4 docker compose run --rm php composer check
# expect: ECS "No errors found", PHPStan "[OK] No errors", two Codeception "OK (N tests, M assertions)"

# 2. No site names leaked
grep -rniE 'members|marketplace|lll|legacy|goodStanding|companies|Features::|monica' src/
# expect: no output

# 3. Store-valid metadata
docker compose run --rm php composer validate --strict --no-plugins
# expect: "./composer.json is valid"

# 4. CP browser pass in craft5 (manual) - the Stopwords screen: the shared-server notice, common_en
#    listed, new set / edit / refuse / delete, delete refused for a picked set, picks saved; a
#    front-end search ignoring the picked set's words, and not with none picked; Insights 7/30/90
#    with fixture counts, Add synonym + Add rule prefills and the status after save; the view-only
#    user's tabs and no Stopwords link; all three Insights empty states.
#    Record pass/fail per item in task 5.1 (insights) and 5.2 (stopwords).
```

| AC | Verified by |
|---|---|
| AC-1, 2, 3, 4, 10, 11, 12 | B5 #1 |
| AC-5, 6, 7, 8, 9 | B5 #1 and #4 |

## B6. Out of bounds

- `~/Projects/lll` and `~/Projects/st-monica-trust` - St Monica's move onto the plugin is its own spec.
- Semantic search and anything with `embed` - `_scope/semantic-search.md`.
- The 1.0 and 1.1 rules other than where this spec extends them, and existing config keys' meanings.

---

## Change log

| Date | Version | Change | By |
|---|---|---|---|
| 2026-12-02 | 1.1.3 | Release check before tagging 1.2.0: B5 #1-#4 re-run on PHP 8.2 and 8.4 (main and Commerce legs) and craft5, BR-20 mutation-checked, B4 ticked. Author line corrected | Sam Birch |
| 2026-11-06 | 1.1.2 | Task 1.7 probe: 30.0 folds a set's words to ASCII only with no locale or `en`; `fr` and `de` keep the accents (`café`, `école`). BR-2 reworded: words collapse as the set's own locale keeps them | Claude |
| 2026-11-06 | 1.1.1 | Task 1.6 probe: 30.0 reads a key's embedded `stopwords: ''` as a set named `` and fails every search, so a collection with no pick embeds nothing (the task's planned fallback). BR-3, TS-1 steps 1-2 and its criterion, the upgrade regression row, §6's Twig row, 1.8's mutation check and 5.2's deploy note reworded. A request may name a set for its own search when nothing is picked | Claude |
| 2026-11-06 | 1.1 | Appendix A #4 revised in: stopword sets are the Typesense server's, global and shared; one Stopwords screen lists, creates, edits and deletes every set, including ones made outside the plugin (Sam: editable, not read-only); each collection picks one set **or none, none by default** (Sam: not `common_en`); the plugin ships `common_en` and creates it when missing. Craft keeps only the pick (§4 picks table replaces the words table). §1-§3, BR-1 to BR-7, BR-20, BR-26 new, §6, AC-1-3, AC-10-12, TS-1-3, TS-7-9, TS-11 new, TN-3, TN-15, TN-22-24 new, regression rows; phase 1R tasks 1.6-1.10 and 5.2; 1.1-1.5 superseded; B1-B5. Status back to draft for approval | Claude, with Sam Birch |
| 2026-11-06 | 1.0.4 | Task 4.2: §3 and TS-8 step 3 split "no figures yet" into before any update ("after two daily updates") and after the starting point ("after the next daily update"), since before an update there is no start date to name | Claude |
| 2026-11-05 | 1.0.3 | Task 3.2: §4 gains `typesensesync_insightsupdates` (an update that finds nothing leaves no counts, yet BR-13, BR-14 and BR-23 need to know it ran); BR-7 and TN-18 say three tables | Claude |
| 2026-11-05 | 1.0.2 | Task 1.5 probe: 30.0 reads a stopwords set back split, stripped of punctuation and folded to ASCII, so TS-9 step 4's phrase arrives as two words; step 4 reworded, stopwords compared as Typesense folds them (BR-4) | Claude |
| 2026-11-05 | 1.0.1 | Task 1.2 probes: BR-1 an empty stopwords set is pushed as one placeholder word (30.0 refuses an empty list, and a missing set fails every search); B3 guardrail added | Claude |
| 2026-11-05 | 1.0 | Approved by Sam | Sam Birch |
| 2026-11-05 | 0.5 | Appendix A row 2 closed: *Manage Typesense rules* also shows Insights (Sam, 5 Nov) - BR-20, TS-7 step 3 | Sam Birch |
| 2026-11-05 | 0.4 | Sam: setup stays the `collections/apply` command, no `up` hook. BR-24 rewritten (README deploy step); BR-25 self-repair kept; TS-10 rewritten, TN-20 and the `up` regression row removed, task 3.3, B2, B3 | Claude, with Sam Birch |
| 2026-11-05 | 0.3 | Automatic setup on deploy (Sam): BR-24 safe apply after `craft up`, on by default; BR-25 daily update recreates missing insights rules; §2, journey 4, TS-10, TN-19 to TN-21, task 3.3, B2, B3, regression row | Claude, with Sam Birch |
| 2026-11-05 | 0.2 | Appendix A row 1 closed: Sam confirmed analytics is on for St Monica's `prod_CONTENT` (5 Nov) | Sam Birch |
| 2026-11-05 | 0.2 | BR-23: a server without analytics accepts rules and records nothing, so Insights infers "may not be recording" after two days; §3 empty state, TN-5, TS-8 step 5, task 4.2 | Claude |
| 2026-11-05 | 0.1 | First draft | Claude, with Sam Birch |
