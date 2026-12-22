# Internal AI — Complete Enhancement Report (2026-12-22)

Scope: deterministic, rule-based Internal AI only. No LLM, no network call, no Groq/CMS-provider change.

## 1. Problems discovered (probed against a deterministic shop, `completeShop()`)
- "battery backup koto?" mapped "battery" to the *rechargeable* concept and listed products instead of the "Battery backup" specification.
- "Which speaker has the best battery backup?" / "Which one has better battery backup?" listed products or asked "which product?"; nothing was compared.
- "waterproof watch" and "lightweight backpacks" listed the whole category; feature words did not narrow it.
- "do you have light?" matched "lightweight" (prefix match on short words). A brand name (Carryco) matched the feature prefix "carry".
- "light weight backpack" was read as light + a weight question.
- "how long is the cable?" / "waterproof bag" with no such product gave the generic "I didn't understand".
- The handoff offer was appended on every consecutive miss from the 2nd onward.
- Zero-width characters (ZWNJ/ZWJ/ZWSP/BOM) broke Bangla matching.

## 2. Problems fixed
All of the above, except the items in section 3.
- New `specificationAcrossProducts()` / `specificationWinner()` (context trait): answers a spec question across the category named, the products just shown, or the shop; shows "not specified in the listing" for listings without it; names a winner only when ranking wording is present, every value is numeric with the same unit and "better" has a clear direction (battery, capacity, hours, …). Reply keys in English, Bangla and Banglish.
- New `categoryWithFeature()`: a feature narrows a category only to listings whose own text states it; says so (with/without budget) when none do; falls through to the normal search when the feature does not discriminate (e.g. "bluetooth speaker"), which keeps budget/colour follow-up state.
- `InternalAiProductFacts::evidence()` ignores a snippet that is just the brand name.
- `InternalAiCatalog` matches words of 5 letters or fewer as whole words (light ≠ lightweight).
- Missing product kind answered with the customer's own noun ("I could not find "cable"…") instead of the generic reply.
- Handoff offer shown once per run of misses (at the 2nd); a useful answer re-arms it.
- Zero-width characters removed for matching only in `respond()`; stored/shown message unchanged.

## 3. Deliberately left unresolved
- Chandrabindu (ঁ), danda/Bengali punctuation folding: would merge different words; no collision-safe rule found, so not added.
- "What about the larger size?" repeats the sizes listed rather than interpreting "larger".
- "Compare these two products" with three shown compares all three rather than asking which two.
- "Show me the cheapest available smartwatch" lists the in-stock ones, cheapest first, not only one.
- Market questions beyond bitcoin/ethereum/petrol remain approximate; courier names and delivery duration are not published, so are honestly not answered.
- `how long is the battery` with no product still leans to the cable length reading.
- No independent staff-written question set exists; all datasets remain DEVELOPER-AUTHORED.

## 4. Files
Modified (mine, minimal hunks): `HandlesInternalAiContext.php`, `InternalAiService.php` (miss counter, zero-width strip), `InternalAiCatalog.php`, `InternalAiProductFacts.php`, `InternalAiResponses.php`, `InternalAiBanglish.php`.
Created: `tests/Feature/InternalAiCompleteShop.php` (catalogue helper), `tests/Feature/InternalAiCompleteEnhancementTest.php` (19 tests), this report. The temporary probe `ZzConvProbeTest.php` was deleted.

## 5–8. Improvements
Product: spec comparison, feature-narrowed categories, honest "none found", whole-word matching, brand not treated as evidence. Intent/context: follow-ups ("which one has better…") use the shown list; no stale filters (normal path preserved). Bangla/Banglish: zero-width fold; all new replies have bn and Banglish text. Support: password reset, call-back and human requests were already grounded in real routes (earlier rounds); handoff offer no longer repeats.

## 9–10. Tests
New: `InternalAiCompleteEnhancementTest` — 19 tests, 83 assertions, unique IP per message (limiter never cleared), DB/action counters checked (orders, ContactMessage, `internal_ai_actions` = []). Mutation checks: reverting the once-only handoff and disabling the winner naming each made the matching tests fail; both restored.
Final run, all `tests/Feature/InternalAi*Test.php` on in-memory SQLite: **1,466 tests, 1,462 passed, 4 skipped, 0 failed, 29,360 assertions (~252 s)**. Skips: 3 earlier skipped cases plus the optional staff dataset slot (absent by design).
Two regressions found by this run were fixed before the final result: my conversation tests (feature path hijacking "bluetooth speaker" searches) and an owner keyboard test (same cause).
Not run: MySQL, the full application suite, browser checks (not requested/approved). Pint run only on the two new test files (it reformatted imports in one).

## 11. Safety
`internal_ai_actions` stays `[]`; no cart, wishlist, coupon, cancel, return, checkout or order action enabled. No order, payment or ContactMessage created in tests. No exact stock shown. Ownership checks and the `ai-assistant` limiter untouched.

## 12. Known limitations
See section 3.

## 13. Owner files preserved
Owner-only files (`HandlesInternalAiOrdering`, `InternalAiBengali`, `InternalAiDecision`, `InternalAiLanguage`, `InternalAiLexicon`, `InternalAiOrderingText`, `InternalAiEnglishWords`, `InternalAiFlowExit`, `resources/data/`, keyboard and order-flow tests) were not touched; no owner hunk in mixed files was altered.

## 14–16. Confirmations
`internal_ai_actions` remains `[]`. Groq, `AiAssistantConfig`, routes, migrations, config and unrelated modules untouched. Nothing was staged, committed, pushed or deployed; HEAD `e99bf6b0`, 1 stash intact, 0 staged.
