# Internal AI remediation (DISC-173, 2026-12-17)

## Result

- All **67 audit messages pass**, including the 30 that failed. They are now automated tests.
- **Internal AI ships read-only.** Cart, wishlist, coupon, cancellation, return and bonus actions are built and tested but switched off (`config/internal_ai.php`, `'actions' => []`).
- Nothing is committed, pushed or deployed.

A keyword engine cannot be proven safe by its own tests: the first version passed its tests with all five critical faults in it. The tests here were written by the same author as the code. That is why actions stay off until you choose to enable them.

### Enabling an action

Add its name to `actions` in `config/internal_ai.php`: `cart_add`, `cart_remove`, `cart_update`, `wishlist`, `coupon`, `cancel_order`, `return_request`, `claim_bonus`. Each is independent. Try it on a test copy first.

## The rule now

1. A refusal changes nothing.
2. A question changes nothing.
3. A command acts only when **every word** is understood: the action's vocabulary, filler words, the product's name, its real options, or a quantity.
4. Anything else gets a question back.

## Audit findings

| Finding | Status | What changed |
|---|---|---|
| C1 wrong option added | Fixed | An option the product lacks is named back and the real options listed |
| C2 negations and questions act | Fixed | Both are checked before any change |
| C3 "remove 1" removes all | Fixed | Exact quantity; more than in the cart is refused |
| C4 cancel offered unasked | Fixed | Needs a cancel verb plus "order" or an order number; coupon and cart are checked first |
| C5 wrong items or quantity returned | Fixed | Unknown item is refused; only confirmed item IDs and quantities are submitted |
| I1 Bengali "না" | Fixed | Words are compared whole, without `\b` |
| I2 viewing another account's order | Fixed | A signed-in customer only reaches their own orders |
| I3 Bengali/Banglish phrasings | Fixed for the tested ones | Larger vocabulary; unseen phrasings will still be refused |
| I4 budgets | Fixed | "1,000", "5k", "takar moddhe", "টাকার মধ্যে", over, between |
| I5 WhatsApp/Messenger links | Fixed | Outside links open in a new tab (both providers) |
| I6 silent quantity 1 / second product dropped | Fixed | Asks instead |
| I7 natural confirmations | Fixed | "yes please cancel it", "হ্যাঁ, বাতিল করুন", "ha ji cancel koren"; "ok" asks again |
| I8 return reason abandoned | Fixed | Any answer that is not another request is the reason |
| I9 rate limit | Changed | Internal AI: 60 an hour, counted separately. Groq: 20 an hour, unchanged |
| I10 weak tests | Addressed | New safety test file |

Minor items fixed: shop-address question, "ছাড়া", short product names winning, several pending orders (now asks which), expired-confirmation message, Bengali widget texts, "use SAVE10".

Minor items **not** fixed: "can I exchange a product" style phrasing beyond the policy match, review titles echoed verbatim, native app cannot switch provider.

## Behaviour you might not expect

- A return of an item with several units asks "how many?" even for "the classic watch".
- With several pending orders, cancellation asks for the number.
- A leftover word stops a command. Seen in a probe: "I received a damaged night light, please return it" and "…, it is broken" (without "because") are refused; "add classic watch for my dad" asks again; "I don't want the watch, remove it" does nothing.
- "add to cart and apply SAVE10" in one message does neither.
- "দাম ছাড়া আর কী জানাতে পারেন?" no longer lists offers, but answers "no matching product" instead of explaining what the assistant can do.
- A budget question shows at most four products.

## Tests

| Run | Result |
|---|---|
| New `InternalAiSafetyTest.php` | 67 audit messages, more than 60 new ones, default read-only mode, per-action switches, isolation, expiry, replayed confirmation, rechecks at confirmation |
| Internal AI and provider tests (SQLite, final code) | 226 passed |
| All AI and layout-cache tests on MySQL 8.0.46 | 348 passed, 0 failed, disposable database `shoppydrive_test_disc173`, then dropped. Run before the last change (a few polite words and three tests) |
| Full SQLite suite, `memory_limit=2G` | 4,536 tests: 4,464 passed, 72 skipped, 0 failed. An earlier run had 10 image-test failures while other test runs were going at the same time; those files passed alone (58/58) and this run, done on its own, is clean |
| Pint, Prettier, ESLint, TypeScript | Clean on changed files |

Changed expectations in existing tests (all stricter or equal in safety): a partly matching name is now refused rather than offered as a choice; an unsold colour is named as unavailable; the internal rate-limit test uses 60. The older action tests switch actions on explicitly. No test was removed.

## Browser check (headless Chrome, isolated copy, own SQLite database)

- Bilingual welcome and placeholder shown for Internal AI.
- WhatsApp link renders as a new-tab link (`target="_blank"`, `rel="noopener noreferrer"`); the site's own links still navigate inside the app.
- "add classic watch to cart" answers that chat cannot change it, with a cart link. No console errors.

Not checked in the browser: opening wa.me itself, the Bengali rate-limit message, mobile widths, the admin settings card after its wording change.

## Groq

Groq's prompt, model, tools and request code were not touched in this remediation (`AiAssistantService.php` has no diff; `AiAssistantTools.php` has not changed since the audit, where outbound requests were identical to the original). Shared changes that Groq users see: outside links now open in a new tab; chat history clears on account change (from the first implementation). Its 20-an-hour limit is unchanged and tested. No live Groq call was made.

## Files

New in this remediation:
- `app/Services/InternalAi/HandlesInternalAiActions.php` (all changes to customer data)
- `app/Services/InternalAi/InternalAiCommand.php`, `InternalAiNumbers.php`, `InternalAiText.php`
- `config/internal_ai.php`
- `tests/Feature/InternalAiSafetyTest.php`
- `docs/INTERNAL_AI_REMEDIATION_REPORT.md`

Modified:
- `app/Services/InternalAi/` `InternalAiService.php`, `InternalAiIntentDetector.php`, `InternalAiLanguage.php`, `InternalAiCatalog.php`, `InternalAiResponses.php`
- `app/Providers/AppServiceProvider.php` (the `ai-assistant` limiter only)
- `app/Http/Middleware/HandleInertiaRequests.php`, `app/Support/LayoutCache.php`, `resources/js/types/index.ts` (one flag telling the widget which texts to show)
- `resources/js/components/layout/AiAssistantPanel.tsx`, `resources/js/pages/admin/settings/ai-assistant.tsx`
- `tests/Feature/InternalAiChatTest.php`, `tests/Feature/AiAssistantProviderTest.php`
- `docs/SHAPPYDRIVE_AUDIT_REMEDIATION_TRACKER.md`

The last three shared files and `AppServiceProvider.php` are outside the AI folder; each change is limited to the assistant. No route, migration, dependency or environment change. No checkout, payment, order, product or deployment code changed. Returns are submitted through the existing `ReturnRequestService`, cancellations through the existing tool.

## Cannot be solved in this design

Free-form wording. A rule engine refuses what it does not recognise, so customers will sometimes have to rephrase. Widening the word lists from real messages helps; it does not remove the limit.

## Also

`INTERNAL_AI_IMPLEMENTATION_REPORT.md` describes the first version and its claim about exact variants was wrong. This report and the audit supersede it.
