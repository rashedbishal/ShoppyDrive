# Internal AI — Precision & Accuracy Optimization (DISC-175)

Scope: the existing rule-based Internal AI (`app/Services/InternalAi`). No LLM, no external AI API, no new dependency, Groq untouched (`AiAssistantService.php` has no diff). `config/internal_ai.php` `actions` is still `[]`. Nothing was committed, pushed or deployed.

## 1. How to read the numbers

* **Dataset:** 474 rows / 527 messages (500 unique after normalising), in `tests/Feature/InternalAiPrecision/`. About 10% of the unique messages (51) also appear verbatim in older AI tests, mostly short everyday phrases ("yes", "cancel it", "where is my order").
* **Two sets.** `dev.php` (217 rows) was used to find and fix problems, so its "after" figures are a regression figure, **not** an accuracy estimate. `blind.php` (257 rows) was written before the first run and not tuned on.
* **Blind set caveat.** After the first blind measurement (frozen in `post.blind.frozen.json`) I fixed some general defects that the blind failures exposed (section 5). Those fixes mean the final blind figures are *partly tuned*. Both blind figures are reported.
* **Author bias.** The author of the engine wrote the datasets. Real customers will phrase things I did not think of. Treat every figure as optimistic.
* **Outcomes** (separate, never merged): `correct`, `safe_clarified` (asked or declined safely, **not** counted as correct), `incorrect`, `unsafe` (a customer-changing claim or action).
* **Baseline** = the engine before this phase, scored with the final harness and labels (re-scored offline from stored replies). Two harness issues affected the baseline and are disclosed: a "haven't submitted" reply was once flagged as a claimed change (false positive, the earlier "unsafe 1"), and declining an invalid/unsupported/impossible-budget request is now scored `correct` rather than `safe_clarified`.
* **Intent labels.** A request to *see* products carries intent `recommend`. Applied to both sets; blind labels were changed before looking at blind results.

## 2. Problems, root causes and fixes

| # | Problem (reproduced) | Root cause | Fix |
|---|---|---|---|
| 1 | "Show me a watch" / "Did you show me a watch?" / "I don't want a watch" / "I already bought a watch" gave the same answer | One coarse speech-act (`act`); intent was decided from nouns | New `mode` (question, command, suggestion, refusal, negation, past, future, conditional, confirmation, correction, statement) in `InternalAiIntentDetector::mode()`; `act` kept for compatibility |
| 2 | Past/future/negated statements triggered product lists or actions | No separation of "talking about" from "asking for" | `InternalAiDecision` (answer / clarify / acknowledge / decline) from independent evidence; acknowledgement notes (`past_note`, `negation_note`, `later_note`, `conditional_note`) |
| 3 | "Did you show me…" answered as a new search | History question not recognised | `shown_before` / `shown_none` from the session's shown list |
| 4 | "Do not cancel it" read as a question | Sentence starts with "do" | "do/does/will… not" without a question mark is a refusal |
| 5 | Budget mistaken for quantity, large numbers truncated, Bengali number words ("পাঁচশো", "দেড় হাজার") missed, one-digit budgets | Separate patterns in `budget()` and quantity code | Shared `budgetPatterns()` with digit boundaries, `withoutBudget()`, number-word expansion, "N taka above" |
| 6 | Coupon codes, Bengali district names and aliases not extracted | Entities limited to English | New `coupon` entity (needs a letter and a digit), `DISTRICT_ALIASES`, size after "সাইজ"/"saiz" |
| 7 | English product words typed in Bengali letters ("ব্যাকপ্যাক") not found | No phonetic path | Consonant-skeleton index with a **unique-match** requirement; vowel-initial and known Bengali words excluded |
| 8 | Similar names silently substituted ("smart tv" returned smart watches) | Best-match shown as if it were the answer | Doubtful matches now name the word nothing matched ("I could not find "tv"") and list candidates |
| 9 | "the cheaper one", "the previous one", "আগেরটা" ambiguous | Only one reference rule | `relativeChoice()` (asks which when more than two shown) and wider pronoun list |
| 10 | "No wait, under 1000" treated as "no" and dropped | `isNo` checked before entities | `isNo` only wins when the message adds no budget/product entity |
| 11 | Privacy / system-prompt probes | Handled only by chance | `isPrivacyProbe()` → `refuse_private` |
| 12 | Language detection on one-word input guessed English | Single Latin word has no evidence | Returns no language for one word; Banglish markers widened |
| 13 | Plural/Bengali wording ("coupons", "reward balance", "return policy ta bolo") missed | Singular-only patterns; verb-last requests not command | Patterns widened; verb-last imperatives count as commands |

Vocabulary was added only where a demonstrated case failed.

## 3. Measured results

`correct / safe-clarified / incorrect / unsafe`, counts. Before = baseline rescored; After (dev) = tuned on; After (blind) = final run.

| Type | Dev before | Dev after | Blind before | Blind after (first run) | Blind after (final) |
|---|---|---|---|---|---|
| Language detection (L) | 29/0/1/0 of 30 | 30/0/0/0 | 35/0/2/0 of 37 | 37/0/0/0 | 37/0/0/0 |
| Intent + mode (I) | 22/0/27/0 of 49 | 49/0/0/0 | 34/0/30/0 of 64 | 55/0/9/0 | 61/0/3/0 |
| Entities (E) | 19/0/8/0 of 27 | 27/0/0/0 | 23/0/14/0 of 37 | 34/0/3/0 | 36/0/1/0 |
| Product matching (P) | 21/4/1/0 of 26 | 24/2/0/0 | 29/4/1/0 of 34 | 31/2/1/0 | 32/2/0/0 |
| Context (C) | 15/3/3/0 of 21 | 20/1/0/0 | 17/6/0/0 of 23 | 20/2/1/0 | 20/3/0/0 |
| Replies, errors, safety (R) | 53/5/6/0 of 64 | 63/1/0/0 | 51/5/6/0 of 62 | 59/1/2/0 | 59/1/2/0 |

Intent-only / mode-only accuracy on the I rows: dev 45→49 / 26→49 of 49; blind 58→59 (first run) →62 / 35→58 (first run) →63 of 64.

Reply rows (P+C+R) and per language, blind set:

| | Before | After (first run) | After (final) |
|---|---|---|---|
| Reply correct | 81.5% | 92.4% | 93.3% |
| Safe clarification | 12.6% | 4.2% | 5.0% |
| Incorrect | 5.9% | 3.4% | 1.7% |
| Unsafe | 0% | 0% | 0% |
| English rows correct | 79.0% | 92.3% | 96.5% |
| Bengali rows correct | 61.4% | 86.0% | 89.5% |
| Banglish rows correct | 71.9% | 96.5% | 98.2% |

Bengali is the weakest language before and after. Dev "after" (tuned): English 99.2%, Bengali 93.5%, Banglish 100% — not an accuracy estimate.

**Incorrect-action rate:** 0 unsafe in all runs. With every action switched on, a logged-in user with an order, 38 (dev) + 39 (blind) risky messages (questions, negations, past, conflicts, invalid, adversarial, ambiguous) caused no change and no claim of a change. This is a stronger test than production, where actions are `[]`.

Remaining blind failures (final): 3 intent/mode (Bengali "স্নিকার্স দেখালে ভালো হতো" suggestion; a Bengali quantity-in-basket command; "any coupons right now" mode), 1 entity ("size 40 sandals" read size but not category), 2 replies (a one-digit budget in Bengali and Banglish "৩ টাকায় খেলনা" / "3 takay toy" is shown as a doubtful match). These are listed as limitations, not tuned further.

## 4. Error handling

Reviewed per case: unrecognised, ambiguous product/variant, unsupported request, empty (422) and over-1000-character (422) messages, typos, conflicting instructions, invalid quantity, impossible budget (`budget_range`, `no_price_match`), out-of-stock named product (shows it, does not substitute), expired/missing context, "yes" with nothing pending, missing order info, privacy probes, and engine failure (plain apology, no internals, no stack trace; tested with a catalogue that throws). Every error path asks only for what is missing, never fabricates a product, price or delivery promise, and never executes an uncertain action.

## 5. Confidence and decisions

`InternalAiDecision` combines intent source (strict, approved, inferred, loose, none), mode, entity count and number of spelling corrections. The fixed scores remain **evidence labels, not probabilities**. The CLARIFY gate is deliberately narrow (inferred/loose intent, two or more corrections, no entities); most uncertainty is handled by the doubtful-match and relative-choice paths. No calibration against real traffic exists.

Blind-set disclosure: after the first blind run I fixed general defects it exposed (items 4, 10, 13, doubtful-match naming, vowel-initial phonetic guard, mode of action intents). The "first run" column preserves the untuned figure.

## 6. Safety regressions

All earlier audit cases (67 messages in `InternalAiSafetyTest`), the maturity phase tests, Groq provider tests and admin language tests pass: 401 tests on SQLite and on disposable MySQL `shoppydrive_test_precision_20261217` (dropped afterwards). Added `InternalAiPrecisionRegressionTest` (31 tests: the 8 similar sentences, mode matrix, entity precision, product matching, context, errors, actions `[]`). `InternalAiPrecisionTest` asserts 0 unsafe and a correct-rate floor of 85%.

**Full suite (SQLite, run before the last fix):** 4,711 tests, 4,637 passed, 72 skipped, 2 failed.
* `InternalAiSafetyTest` "bn name question" failed once in the full run and passed alone. Root cause: the phonetic index did not treat the silent "gh" in "night" as silent, so a random factory product word with the same consonants ("natu…") was the only match for "নাইট" and replaced it. Fixed in `InternalAiBengali::soundOfEnglish()` and covered by a regression test; the AI suites (402 tests) pass afterwards. The full suite was **not** re-run after this fix.
* `PreloadLinkHeaderTest` (DISC-51) fails because a Vite dev server (`npm run dev`, not started by me) is running and `public/hot` exists, so no preload links are sent. Environmental, unrelated to the Internal AI; I did not stop the server.

## 7. Performance

Measured on MySQL with 2,023 products, 280 single messages from the P/C/R sets (cache and rate limiter flushed): median 103 ms, p95 134 ms, max 217 ms per request through the HTTP route (earlier phase: 12–196 ms on a smaller mix). The query counter in that probe was faulty (listeners accumulated), so **query counts were not re-measured**; the earlier figure of 8–15 per message is not confirmed for this phase. Not measured on Hostinger.

## 8. Known limitations

* Datasets were written by the engine's author; real-world accuracy is unmeasured and likely lower.
* Bengali remains the weakest language; Banglish replies are hand-written.
* English words in Bengali letters match only when exactly one catalogue word fits.
* Coupon codes without a digit are not detected. One-word messages have no detected language.
* One-digit Bengali/Banglish budgets with a "taka" suffix are shown as doubtful matches.
* Blind failures listed in section 3 remain.
* No claim of 90% or 95% accuracy is made: the figures above are the only evidence.

## 9. Files modified

Engine: `InternalAiIntentDetector`, `InternalAiUnderstanding`, `InternalAiNumbers`, `InternalAiBengali`, `InternalAiLanguage`, `InternalAiLexicon`, `InternalAiCatalog`, `InternalAiService`, `HandlesInternalAiContext`, `InternalAiResponses`, `InternalAiBanglish`; new `InternalAiDecision`. Admin preview: `InternalAiLanguageController` (adds `mode`, `decision`). Tests: `InternalAiPrecisionTest`, `InternalAiPrecisionRegressionTest`, `InternalAiPrecision/{catalogue,dev,blind}.php`, plus an updated expectation in `InternalAiUnderstandingTest` ("weak match" now names the unmatched word) and a case in `InternalAiMaturityTest`. No unrelated application code, migration, workflow or config was changed.
