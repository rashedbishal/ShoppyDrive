# DISC-178 — Universal Language Understanding & Dynamic Product Intelligence

Status: implemented locally, uncommitted, not deployed. Customer-changing actions remain disabled (`config/internal_ai.php` `'actions' => []`). Groq (`AiAssistantService`) is untouched. No migration, no new dependency.

## 1. Architecture reviewed
Rule-based pipeline in `app/Services/InternalAi`: `InternalAiUnderstanding` (rewrite, spell/phonetic correction, library vocabulary) → intent/act detection → `HandlesInternalAiContext::answerFreely` → `InternalAiCatalog::search` → `InternalAiDecision`. Before this change, product matching looked only at name and `meta_keywords`; descriptions, specifications, variants and categories were invisible to search.

## 2. Implemented
**Two vocabulary layers**
- Universal (static, never edited when products are added): `InternalAiFeatureConcepts` — 14 shopping concepts (rechargeable, waterproof, portable, wireless, material, dimensions, weight, capacity, power, warranty, speed, compatibility, kids, office), each with customer words in English, Bengali and Banglish and the words a listing would use.
- Dynamic (generated from the database): the catalogue word list used for spelling and Bengali-letter matching is built from product names, keywords, categories, sub-categories and brands, cached under a version stamp (`InternalAiCatalogVersion`).

**Product fields used** (only fields that exist): name, slug, SKU, short description, description, specifications (key/value), category, sub-category, brand, `meta_keywords` (the tag substitute), variant attribute values (colour, size, set, …), price, stock, visibility (`is_active`, `published_at`, soft delete). There is no tags column, so none is claimed.

**Search tiers** (`InternalAiCatalog`): tier 1 name/keywords (unchanged); tier 2, only when tier 1 finds nothing, searches short description, description, specifications, category, brand and variant values live with SQL `LIKE` (limit 80, every meaningful term must match). `InternalAiProductFacts::productsWith()` answers "something rechargeable" by finding candidates in SQL and verifying in PHP that a listing sentence really says it.

**Fact questions**: `listingAnswer()` answers "is it rechargeable?", "how many speed settings?", "can I carry it while travelling?" and the Bengali/Banglish equivalents for the product named or in focus. It prints the live price/stock line plus quoted listing snippets. If the record does not say it: "The listing does not specify: …". Images are never inferred from.

**Unavailable products**: "gaming chairs", "drone", "projector" (and Bengali/Banglish forms) are treated as valid shopping requests for something not sold: a polite "could not find … I will not suggest something else in its place", not off-topic and not a substitute list. Ambiguous names still get a choice list.

**Bengali phonetics**: case endings are stripped before sound matching ("ফ্যানের"), and a single-vowel tiebreak separates "fan" from "phone"; the guard stays conservative (no match is better than a wrong product).

## 3. Freshness and cache invalidation
- `InternalAiCatalogVersion::watch()` (registered in `AppServiceProvider::boot()`) bumps a stamp when a Product is created or a relevant column changes, on delete/restore, and when a variant, category, sub-category, brand, attribute or attribute value is saved or deleted. The word list is keyed by that stamp.
- Bulk query-builder writes fire no events; the word list also expires after 10 minutes. Tier-2 search reads live tables, so it is never stale.
- Price and stock are never cached by this layer (verified by a test that changes stock with a raw query).
- No restart, deploy or manual cache clear is needed.

## 4. Safety and prompt injection
- Product text is data. `InternalAiProductFacts::clean()` strips tags, entities, URLs, markdown links and control characters and truncates; snippets that look like instructions ("ignore previous instructions", "system prompt", "you are now", …) are dropped. Tested with a hostile description: nothing is repeated, no cart/stock change, even with every action forced on in config.
- Facts are only quoted from the record; nothing is inferred or invented.
- The act (question/command/negation/refusal) still comes from the customer's own message; refusals skip the fact layer. Out-of-scope questions (football, recipes) remain refused even when a product description invites otherwise.
- DISC-173–177 rules intact; `actions` is `[]`.

## 5. Tests and results
- New `tests/Feature/InternalAiDynamicProductsTest.php` — 32 tests: products created in the test DB, none in any vocabulary file (asserted by scanning the engine sources); found in English, Banglish and Bengali; typos; ambiguous names; listing/spec questions in three languages; missing info (material, warranty, waterproof, dimensions) not fabricated; edit → new answer without cache clearing; rename; price/stock live (including raw writes); unpublish and delete; new category ("Pet Supplies"); variants/attributes; concept searches with no match; unavailable products; prompt injection; scope refusal.
- Existing AI suites: 482 tests pass. Total AI tests: 514.
- Vocabulary evaluation (unchanged tuning): dev recognition 96.5%, blind 90.2%.
- Full suite: see the closing note in the session (run last).

## 6. Performance (MySQL 8, disposable `shoppydrive_test_disc178`, dropped afterwards; 3,001 products, full HTTP request through the test kernel)
| Message | Median | Queries |
|---|---|---|
| name search (warm) | 136 ms | 25 |
| description-only search (tier 2) | 226 ms | 31 |
| "show me a rechargeable product" | 285 ms | 23 |
| feature nobody lists | 110 ms | 22 |
| unavailable product | 241 ms | 26 |
| spec value search | 136 ms | 32 |
| first message after an edit (word list rebuilt) | 136 ms | – |
Nothing is rebuilt per message; the index is the database plus one cached word list. Timing is from a development machine, not Hostinger.

## 7. Files
New: `InternalAiCatalogVersion.php`, `InternalAiFeatureConcepts.php`, `InternalAiProductFacts.php`, `tests/Feature/InternalAiDynamicProductsTest.php`, this report.
Modified: `InternalAiCatalog.php`, `InternalAiUnderstanding.php`, `InternalAiService.php`, `HandlesInternalAiContext.php`, `InternalAiBengali.php`, `InternalAiResponses.php`, `InternalAiBanglish.php`, `Vocabulary/categories.php` and `Vocabulary/contexts.php` (removed hard-coded "power bank" entries, restored the device-charging pattern), `AppServiceProvider.php` (one line), tracker.

## 8. Known limitations (honest)
- The 14 concept lists are universal but hand-written; a concept not in the list (e.g. "foldable") is not recognised as a feature, though a product named/described with that word is still found by tier-2 search.
- Tier-2 search is `LIKE`-based: no stemming beyond word-start matching, no relevance ranking, and it scans up to a few thousand rows per query. Fine for shared hosting at this scale; a very large catalogue would want a FULLTEXT index (needs a migration, not done).
- Bengali words for products are matched by phonetic similarity only when exactly one catalogue word fits.
- Stale window for bulk query-builder edits of names/descriptions: up to 10 minutes for the spelling word list (search itself stays live).
- One audit case ("500 takar moddhe kichu dekhan") failed once in a combined run and passed in ten isolated reruns; suspected random-factory-data dependence, not reproduced.

## 9. Planned, not implemented
FULLTEXT search, per-store concept additions from the admin panel, learning from the unknown-question log.
