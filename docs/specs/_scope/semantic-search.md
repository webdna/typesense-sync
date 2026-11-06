# Semantic search - scope note

**Status:** for sign-off · **Date:** 2026-11-05 · **Full spec:** `../2026-11-06-semantic-search.md` (draft) · **Follows:**
`2026-11-05-search-insights.md` (1.2.0)

## What it is

Search that understands what a visitor means, not only the words they typed. A search for "somewhere
quiet to read" can find a page about the library garden even though it shares no words with it. It
blends with today's keyword search rather than replacing it, so exact matches still come first. A
developer switches it on per collection, and the site's search uses it with no change to its code.

## Who it is for

- **Site visitors**: fewer searches that find nothing when they use their own words.
- **Developers**: one setting per collection, with the setup and rebuilds handled by the plugin.
- **Whoever pays for the server or the AI service**: either the server needs more memory, or each
  indexed page costs a small fee to a provider such as OpenAI.
- **Editors**: nothing to do, though insights (1.2) will show whether failed searches fall.

## In scope

- Declaring which fields a collection's meaning is built from, and which model builds it: one of
  Typesense's built-in models, or OpenAI or a compatible service, with the key kept in the
  environment.
- Blended keyword and meaning search through the plugin's search keys and presets. How much weight
  meaning gets is a preset setting.
- Spotting a change of model or source fields, and rebuilding the collection safely: the existing
  versioned rebuild, with joins and rule links kept.
- Clear errors before anything is built: a rejected key, or a server without enough memory.
- The utility showing which collections search by meaning, and with which model.
- An example config and README guidance on cost and memory.

## Out of scope

- **Image search and voice search**: the same machinery, but no site needs them.
- **Asking questions and getting written answers ("conversational search")**: it needs an AI
  service per answer, which is a much larger cost and accuracy commitment. It is a later scope note
  if wanted.
- **Turning a visitor's sentence into filters ("natural-language search")**: same reason.
- **Choosing or tuning a model per site**: the plugin supports the models. Picking one is the site's
  decision.
- **Hosting a model service**: Typesense's built-in models or a provider only.

## What we need from you

- **Which first site, and its server.** St Monica's cluster size decides between a built-in model
  (memory) and OpenAI (a cost per page). The 5 Nov probe found the test server refused the smallest
  built-in model for lack of memory. Blocking.
- **Who holds the OpenAI (or other) account and pays for it**, if a provider is used. Blocking for
  that route.
- **One real collection's content to test against**, to judge whether results actually improve.
  Not blocking pricing.

## Open questions affecting price

- **Can a meaning field be added to an existing collection without a full rebuild?** The docs
  don't say. The probe could not finish (memory), so it is the full spec's first task. If not,
  switching on means a full reindex per collection, which the plugin already does safely.
- **Does Typesense hide the provider's key when the schema is read back?** If not, the plugin must
  keep it out of everything it prints or compares. That adds work but not risk to the price.
- **Built-in models on Typesense Cloud**: do they need a larger (GPU or high-memory) cluster tier?
  That is a running cost for the client, not build work, but it can decide whether they want it.
