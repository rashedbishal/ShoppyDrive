# DISC-182 — Independent Verification, Regression & Production Readiness Audit

Local only: nothing committed, pushed or deployed. No LLM or external AI API, no dependency, no migration, no checkout/payment/order/shipping/inventory/return-eligibility change, no production access. `AiAssistantService.php` has no diff against HEAD.

## 1. Result in one paragraph
DISC-181 holds up on independent testing, but the cross-module tests found **three real defects** (fixed, with tests) and two more Banglish gaps (fixed). The one failing suite test (`PreloadLinkHeaderTest`) was previously called unrelated without proof; it is now **reproduced and explained**: it is caused by `public/hot`, the file written by your running Vite dev server, and it fails identically on an untouched copy of HEAD. Final full suite: **4,905 tests, 4,832 passed, 72 skipped, 1 failed** (that test).

## 2. Defects found by the new cross-module tests (all fixed)
| # | Finding | Evidence | Fix |
|---|---|---|---|
| D1 | A question about one product ("discount on leather belt?") was followed by the shop-wide offers list, which named **another product's flash price** (৳700 for Classic Watch). That mixes unrelated discounts. | d182 "a flash sale on one product never changes another product's answer" failed | A named-product discount question now returns only that product's facts (`offers()`). |
| D2 | A flash-sale row priced **above** the regular price (৳950 vs ৳900) was listed as "flash sale" in offers and in flash-end answers. | d182 "flash price above the listed price" failed | Such rows are ignored in the offers list, the flash-end list and the per-product flash-end answer (`flash_end_none`). The row itself and checkout are untouched. |
| D3 | A return page that said "7 days … or 14 days for defects" counted as **matching** (it contained 7). The page then promises a 14-day window the system does not apply. | d182 return test failed | Conflict unless the only day figure on the page is the enforced one. Trade-off: a page that also says "refund in 14 days" is reported as a conflict (safe failure: the customer is sent to confirm). |
| D4 | Banglish "classic watch er original dam / asol dam koto?" was answered "I don't have that information" (store-info intent took "original"; "er" blocked the product match). | probe, then d182 Banglish test | `original dam` excluded from store_info; `agey/original/asol/regular dam` and `আসল দাম` added to offers; `er` added to the catalogue filler words; `asol/আসল` added to the discount triggers. |
| D5 | Banglish "free delivery kon product e?" returned the generic delivery-charge reply, not the list. | probe, then d182 test | `kon` added to the list-question words in `productFreeDelivery()`. |

## 3. Independently verified (code read, then test run)
| Capability | Result |
|---|---|
| Contact info reads current Settings (edit, delete, unsaved, placeholder `XXX`) | PASS (d181; direct SQL edit also reflected in tests) |
| Public business-field allowlist (`public_business_fields`): trade licence withheld, an empty list withholds everything, licence shared only when listed; bKash/Nagad never | PASS (d181, d182) |
| About Us from saved fields only; sample copy never repeated; injection dropped; Bengali text; long text cut at 300 characters | PASS |
| Return policy: match, conflict (EN/BN/BL, Bengali digits), unstated, unpublished, deleted page; no eligibility promise; asking to start a return creates no `ReturnRequest` | PASS |
| `compare_price` discount (amount, %, none for null/equal/lower), price edits change the % at once | PASS |
| Flash price shown apart from `compare_price`; coupon never mentioned; ended/disabled sale removed | PASS |
| Free delivery: flag, `free_delivery_min_qty`, unflagged, hidden product, threshold from the announcement bar, list | PASS |
| Flash end time: Bangladesh time, edit, stock cap reached, disabled, not started, ended | PASS |
| English, Bengali, Banglish for each of the above | PASS (limits in section 7) |

## 4. Cross-module integration (`tests/Feature/InternalAiDisc182Test.php`, 17 tests, all pass)
Discount+flash+coupon; two products with different prices (no cross-talk); flash on one product vs another; product with variants (reports the product's compare price, no invented variant discount); free-delivery flag vs order threshold; hidden product never named; return page vs the 7-day constant (match / conflict / multi-figure / unpublished / deleted); contact vs About (no leakage either way, licence and bKash absent from every reply); allowlist emptied; renamed product, new category, new product, deleted product, price edit (all reflected on the next question, so the cached catalogue vocabulary does not go stale); instruction-like product text in discount/free-delivery/flash answers; customer A's order asked by customer B (no name, email, phone or items; A sees it); change requests (cart, wishlist, coupon, cancel, return) change nothing (`CartItem`, `Wishlist`, `ReturnRequest` counts, stock); query/time budget.

## 5. Regression suites DISC-173 to DISC-181
All pass in the final full run (and in a sequential run of the 16 AI files: **594 passed, 0 failed**, run before the last two Banglish edits; the final full run covers them): Precision, PrecisionRegression, Safety (177), Understanding, Chat, Maturity, AiAssistantProvider, Admin/InternalAiLanguage, BlindEvaluation, Vocabulary, VocabularyEvaluation, DynamicProducts (DISC-178), Disc179Stress, CmsAudit (DISC-180), Disc181, Disc182. Confirmed inside them: dynamic product discovery, new categories/attributes recognised, edits and deletions reflected, no cross-account data, catalogue text cannot override rules, refusal/negation/question handling, no customer-changing action runs.

## 6. Production configuration findings
- `config/internal_ai.php`: `'actions' => []` (verified by file and by test); `public_business_fields` lists five public keys; trade licence absent.
- No hardcoded phone, address, email or company name in `app/Services/InternalAi` or the config (grep for phone patterns, `+880`, `@shoppydrive`, `support@`, street names: no hits). Test values exist only under `tests/`.
- No logging or debug calls in `app/Services/InternalAi`. The only cache writes are the vocabulary, catalogue-word/name caches keyed by `InternalAiCatalogVersion` (flushed on catalogue changes), the unknown-question log lock and a confirmation lock used only by the disabled actions.
- No disposable DB or test config reaches production code; the AI reads whatever DB it is connected to. The temporary debug lines from DISC-181 are gone (grep clean). No `Zz*` test files remain.
- Groq: `AiAssistantService.php` has no diff. `AiAssistantController` (provider switch) and `AiAssistantTools::forProduct()` (an additive product-pinning helper for the Internal AI) are uncommitted changes from earlier DISC tasks, not DISC-181/182; the Groq path is unchanged when the provider is not "internal".
- **Caching note:** `LayoutCache::settings()` is cached forever and flushed by the Setting model's save. Admin saves are reflected at once; raw SQL edits would stay stale until `cache:clear` (by code reading; tests use the array store and cannot show this).

## 7. Security findings
- No private-data leak found: no bKash/Nagad number, licence, API key, SMS token, private coupon code or other customer's order appeared in any answer (d181/d182 security tests).
- No customer-changing action can run (actions disabled; counts unchanged after change requests).
- Residual risk (low): Bengali/Banglish questions about private fields use the same withheld reply; nothing was found to bypass it.

## 8. Test reliability, performance and the one failing test
| Item | Result |
|---|---|
| Final full suite (run alone, in-memory SQLite) | 4,905 tests, **4,832 passed, 72 skipped, 1 failed**; 8 min 08 s; peak memory 706 MB (process) |
| AI files run sequentially | 594 passed, 0 failed (before the last two edits) |
| Safety suite repeated | 3 further runs: 177/177 each. Earlier it failed about 1 run in 8 (random factory data); after pinning `is_featured`, `compare_price`, `published_at` in its catalogue it passed 15 and then 3 consecutive runs |
| Intermittent failures seen | (a) the Safety flake above, now fixed in the test data (the test assertions were not changed); (b) image tests failed once when I ran other test files at the same time (shared test disk); they pass when run alone |
| Query count / time per answer (warm cache, test DB) | phone 16 queries / 10 ms; about us 17 / 10 ms; discount 30 / 20 ms; free delivery 21 / 13 ms; flash end 22 / 14 ms; return policy 17 / 10 ms. Peak memory of the test process 97 MB |
| `PreloadLinkHeaderTest` | **Fails because of `public/hot`.** In the working tree the dashboard sends 0 preload links (header 0 bytes, 0 `modulepreload`); on a clean copy of HEAD with the identical `public/build` it passes (header 2,859 bytes, 106 modulepreload). Adding the same `public/hot` file to the clean HEAD copy makes it fail with the same message. `public/hot` is created by your running Vite dev server (`pgrep` shows it) and is git-ignored. It will pass when the dev server is stopped (I did not stop it). This was not caused by any Internal AI change. |

## 9. Failed or incomplete
- Query counts come from the test database with a warm cache, not production data or a cold cache. Production latency was not measured (no production access).
- MySQL was not exercised; nothing here is MySQL-sensitive.
- The `public/hot` explanation was demonstrated on a copy of HEAD; the full suite was not re-run with the dev server stopped.

## 10. Remaining capability matrix
See section 9 of `docs/SHAPPYDRIVE_CMS_INTERNAL_AI_INTELLIGENCE_AUDIT.md`. Open: coupon public/private, payment method availability, return-request and refund status, loyalty rules, tax/VAT, long About text, Bengali/Banglish limits ("apnader office kothay?", "দোকানের নাম কী?", "refund koto din e pabo?"), and the return-window single-source-of-truth decision. None implemented.

## 11. Files changed in DISC-182
`app/Services/InternalAi/InternalAiService.php` (offers/flash-end/free-delivery list), `InternalAiBusinessInfo.php` (return window rule), `InternalAiIntentDetector.php`, `InternalAiCatalog.php` (filler word), `HandlesInternalAiContext.php` (trigger words); new `tests/Feature/InternalAiDisc182Test.php`; matrix update in `docs/SHAPPYDRIVE_CMS_INTERNAL_AI_INTELLIGENCE_AUDIT.md`; tracker row.

## 12. Readiness recommendation
**Ready for owner review of the DISC-173–182 set, with conditions.**
1. Stop the Vite dev server (or run `npm run build`) and re-run the full suite to see the preload test go green before any push; I could not do that without stopping your server.
2. Keep `public_business_fields` as is; add `trade_licence_number` only on an explicit owner decision.
3. Decide the return-window single source of truth before relying on the AI's return answers (it currently reports conflicts, nothing more).
4. Expect "I don't have that information" for coupons, tax, refund/return status and loyalty rules until those are built.
5. Everything is still uncommitted; review the diff and approve each step (stage, commit, push) separately.
