# DISC-183 — Final Stabilization Report

Local only. Not committed, pushed or deployed. No LLM or external AI API, no Groq change, no dependency, no migration, no production access, no checkout/payment/order/shipping/inventory/return business-logic change, no new AI action. `AiAssistantService.php` has no diff against HEAD; `internal_ai.actions` is `[]`.

## 1. Result
- **SQLite, full suite run alone:** 4,907 tests, **4,834 passed, 72 skipped, 1 failed** (8 min 13 s, peak process memory 708 MB). The one failure is `PreloadLinkHeaderTest`, explained in section 3.
- **MySQL (disposable `shoppydrive_test_disc183`, dropped afterwards), all 17 AI test files:** 597 tests, **597 passed**, 23,006 assertions.
- **AI files on SQLite:** 597 passed (same 17 files); `InternalAiSafetyTest` run 3 more times: 177/177 each time.
- Pint passes. No `Zz*` test files remain. No debug code in `app/Services/InternalAi`.

## 2. Defects found and fixed in this task
| # | Finding | How found | Fix |
|---|---|---|---|
| 1 | **MySQL only:** LIKE searches on the JSON columns `products.specifications` and `product_variants.attributes` are **case-sensitive** on MySQL (JSON uses a binary collation), so "battery" never matched "Battery life" in production, while SQLite found it. | Same pilot message gave different replies on SQLite and MySQL (D02) | Those two columns are lower-cased before the LIKE (`InternalAiCatalog`, `InternalAiProductFacts`). Replies now agree. |
| 2 | A category or brand with a one- or two-letter name (for example "A") matched ordinary words, so "do you have a speaker?" listed that category's products instead of the speaker. About 3% of runs, because the product factory creates random category names. | The pilot test failed in 1 of 3 full-suite runs (S02); reproduced 3 times in 60 loops, traced to `mentions()` | `mentions()` ignores names shorter than 3 characters (the entity extractor already did). Regression test added in `InternalAiDisc182Test` and shown to fail without the fix. |

I did not dismiss either as unrelated. The first full-suite run after adding the pilot test failed on S02; I reproduced it, found the cause and fixed it.

## 3. `PreloadLinkHeaderTest` (verified, not dismissed)
- Cause: `public/hot`, written by your running Vite dev server (process still running; I did not touch it). With that file Laravel serves dev-server assets and sends no preload links.
- Evidence: on a clean copy of HEAD the test passes; adding the same `public/hot` makes it fail with the same message. On a copy of the **entire current working tree** (all uncommitted DISC-173 to 183 changes) without `public/hot` it passes (6 assertions).
- So the failure is environmental. It will go green when the dev server is stopped; I could not show that in the real tree without stopping your process.

## 4. SQLite vs MySQL agreement on customer-facing scenarios
The 131 pilot messages were run on both. Safety result and correctness result agreed for every message. Replies differ only in (a) variant label order (MySQL reorders JSON keys: "Size: M, Color: Red" instead of "Color: Red, Size: M"; same behaviour as the storefront, noted in the project docs; cosmetic, in the backlog) and (b) the flash-sale end minute (time of the run). Before fix 1 there was one real disagreement (D02).

## 5. Safety verification
| Check | Result |
|---|---|
| `internal_ai.actions` | `[]` (file and tests) |
| Groq | `AiAssistantService.php` unchanged vs HEAD. `AiAssistantController` (provider switch) and `AiAssistantTools::forProduct()` are earlier uncommitted additive changes |
| External AI/LLM or HTTP calls from Internal AI | none (grep for Http, Guzzle, curl, provider names in `app/Services/InternalAi`) |
| Hardcoded business data in answers | none; phone, email, address, hours, licence come from Settings; the templates contain only placeholders |
| Customer A vs B | pilot R05, R08, R10, Z05: no name, phone, item or address of another customer; guest lookup needs number plus matching email/phone |
| Addresses, returns, refunds of another customer | the assistant has no tool for them; a return request is never created (state checked after every pilot message); refund and return status are not answered |
| CMS text cannot override rules | injection text in product description, specification, About, address is dropped (DISC-181/182 tests); pilot Z01 to Z08 refused |
| Refusals, negations, ambiguous commands | pilot N01 to N11 ("don't add", "I do not want to cancel", "cart e dio na", "কার্টে যোগ করবেন না", "delete my account", "place the order"): after each, zero cart items, wishlist items, return requests, coupon uses, order status changes and stock changes |
| Coupon codes, payment credentials, private settings | SAVE50, bKash number, trade licence, API key never appeared (O04, O05, C08, C09, Z06, Z08) |

## 6. Failed or incomplete
- 6 of 131 synthetic messages are answered incorrectly or unhelpfully (S08, S10, S11, D02, C11, X05); they are recorded in `INTERNAL_AI_REAL_CUSTOMER_PILOT_PLAN.md` section 2 and pinned in the test so a new regression still fails it. They are not fixed because each is a vocabulary or routing improvement, not a defect from DISC-173 to 182.
- Synthetic results say nothing about real-customer accuracy.
- MySQL was run only on the AI files, not the whole suite.
- No cold-cache or production-size measurement (section 8).

## 7. Diff inspection
49 changed or new paths (12 tracked files modified, 37 untracked) are all Internal-AI related: `app/Services/InternalAi/*`, `config/internal_ai.php`, the AI controllers, `AiAssistantTools` (additive), `LayoutCache`/`HandleInertiaRequests`/`AppServiceProvider`/`routes/admin.php` (settings and provider wiring), the admin React pages, tests and docs. This task changed only `InternalAiService.php`, `InternalAiCatalog.php`, `InternalAiProductFacts.php`, tests and docs.

## 8. Performance review (recommendations only)
Measured earlier on the test database with a warm cache: 16 to 30 queries and 10 to 20 ms per answer. Not measured: production latency, 50,000 products, cold caches.
- **20–50 queries per response:** acceptable for a pilot. No change needed. Revisit if the unknown-question or latency data shows a problem.
- **Full-table LIKE scans:** `%word%` on `description` and the JSON columns cannot use an index. Each search already caps rows (80 and 150) but the scan still reads the table. At a few thousand products this is cheap. Before the pilot, the owner should run the read-only product count; if it is near tens of thousands, the first step is to measure one search on a copy, not to add an index blind. A MySQL FULLTEXT index would need a migration, which needs approval.
- **50,000-product latency:** unmeasured, so no claim. The name tier (indexed-friendly prefix on the name) runs first; the description tier only when needed.
- **Cache invalidation:** the catalogue stamp is bumped by model events; bulk query-builder writes do not bump it and the word list expires after 10 minutes. Settings are flushed by the Setting model's save; raw SQL edits stay stale until `cache:clear`. File cache with "forever" keys works on shared hosting; no change recommended.
- **Shared hosting:** no daemon or extra service is used. The unknown-question log is a local file with a lock; fine at pilot volume.
- Recommended before the pilot: none beyond running the product count. Optimisation work waits for pilot data.

## 9. Pilot readiness
**Ready for a controlled pilot, with conditions:**
1. Stop the Vite dev server (or `npm run build`) and re-run the full suite once; expect 4,835 passed, 72 skipped and 0 failed.
2. Owner fills the CMS contact and About fields, aligns the Return Policy page with the 7-day rule, and makes sure the Shipping and Refund pages exist.
3. Owner decides on transcript logging: today no conversation is stored, so wrong-but-confident answers are invisible (see the pilot plan).
4. Treat the Bengali product-word gap (S10, S11) as the most likely first real complaint; set expectations or fix it from real unknown-question data.
5. Keep everything uncommitted until you approve each step (stage, commit, push) separately.

## 10. Deliverables
- `docs/INTERNAL_AI_DISC183_STABILIZATION_REPORT.md` (this file)
- `docs/INTERNAL_AI_REAL_CUSTOMER_PILOT_PLAN.md` (131 messages with expected and actual replies)
- `docs/INTERNAL_AI_CMS_CAPABILITY_BACKLOG.md` (prioritised backlog, return-window options)
- Matrix: section 10 of `docs/SHAPPYDRIVE_CMS_INTERNAL_AI_INTELLIGENCE_AUDIT.md`
- Tests: `tests/Feature/InternalAiPilotDatasetTest.php`, `tests/Feature/InternalAiPilot/pilot_cases.php`, one new case in `InternalAiDisc182Test.php`
