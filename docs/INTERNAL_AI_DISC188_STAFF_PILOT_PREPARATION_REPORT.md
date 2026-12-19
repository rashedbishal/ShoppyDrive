# DISC-188 — Concurrent Checkout Safety & Staff Pilot Preparation

Date: 2026-12-18. Rule-based; no LLM, no new dependency, no migration, no new customer feature. Nothing was enabled, committed, pushed or deployed; the production `.env` was not touched; the Vite server (pid 26231) and `public/hot` were not touched.

## 1. Concurrent confirmation

**Method.** `InternalAiConcurrentCheckoutRaceTest.php` runs each message in its own PHP process (as a real request is) against disposable MySQL, with the production arrangement: `SESSION_DRIVER=database` (one pinned session cookie), `CACHE_STORE=file` (the checkout's `Cache::lock`), real InnoDB. The racing processes start from a shared clock barrier. It is gated like the existing race tests (`CART_RACE_TEST_DATABASE` must name a `shoppydrive_test_*` database; skipped on SQLite).

**Findings.**
- The checkout already serialises a repeated order token (`Cache::lock("checkout-order-lock:{token}")`, a cached result, the unique `orders.order_token` column, `redirectForPlacedOrder`). The AI uses the flow token as that order token, so two identical confirmations were already safe at that level.
- One real gap was found in my own layer: a multi-product order passes through the visitor's real cart, and two requests could snapshot and restore that cart over each other. `InternalAiCheckoutBridge` now takes a per-visitor lock (`ai-checkout-cart:{user|session}`, 30 s wait) around a multi-product attempt and re-checks for the existing order inside it, so the second request waits and then finds the first one's order.
- Results (MySQL, real processes):
  - Guest, two simultaneous yes, two products, coupon, existing cart (lamp 4, speaker 4): 1 order; both replies carry the same order number; stock deducted once each (speaker 10→8, belt 10→9); coupon `used_count` 1; cart lamp 4 and speaker 4 intact; belt not left in the cart; a later retry names the same order and changes nothing.
  - Signed-in, three simultaneous yes, two products, existing cart: 1 order for the right `user_id`, same number in all replies, stock once, cart quantity 4 intact.
  - Failure then retry: after a stock drop, two simultaneous yes place no order and name none, stock unchanged; after restock the retry places exactly one order, at the quantity the customer was shown the second time (the AI re-shows a changed summary rather than ordering a quantity the customer has not seen).
- **Limits of the evidence:** the barrier makes the processes start together but cannot prove they reached the checkout lock at the same instant; I did not run the test with the lock removed to prove it fails, so the test shows the combined design is correct, not that each layer is individually necessary.

## 2. Cart preservation

- Changed in the bridge: a restore now touches a cart row only if it still holds exactly what this checkout wrote (the submitted quantity); a row the customer changed meanwhile (other tab or device) is left alone; earlier rows are recreated only if absent.
- Tests (`InternalAiDisc188Test.php`, signed-in carts, SQLite and MySQL): an unrelated cart product (qty 4) is untouched; the same product already in the cart keeps its own quantity (order 2, cart 4); a checkout that fails after the cart was written (coupon expired between summary and yes) leaves the cart as it was and a retry then places one order; a concurrent customer change (qty 7) survives the restore while the checkout's own row is removed.
- **Guest carts:** Laravel's HTTP test client issues a new session id per request, so an in-process test cannot pin a guest cart. Guest cart preservation is therefore proven by the multi-process test (pinned session cookie), which passed. Note: the guest cart assertions in DISC-187's tests were weaker than they looked for this reason; the multi-process test is the real evidence for guests.
- Not tested: a customer changing the cart during the few milliseconds of the checkout itself; the per-visitor lock serialises AI attempts but not the website's own cart writes.

## 3. Guest tracking policy (findings only; behaviour unchanged)

- The website's `OrderTrackingController` requires the order number plus **either** email or phone (`matches()`); this is deliberate (guests may have no email, or no phone on file after guest checkout rules) and the tracking page is built around it.
- The email option in the AI comes from `AiAssistantTools::lookupOrder($authUser, $number, $email, $phone)`, which is **shared**: the Groq assistant (`AiAssistantService`) and the Internal AI call it; the website's controller does not (it has its own `matches()`).
- The Internal AI's pre-check is in `InternalAiService::guestLookup()` (own code). Making the AI phone-only is therefore possible without touching the website or Groq: drop the email branch in `guestLookup()` and stop passing `$email` to `lookupOrder`. **Impact:** existing tests that rely on the email second factor would have to change (`InternalAiCmsAuditTest` lines ~199-200, plus a few pilot cases); no website or unrelated behaviour would break. Not done: the instruction was to keep current behaviour. Decision for the owner: phone only (AI) / either (as now).

## 4. Phone update security (findings only)

- **Current password:** not required. `AccountProfileController::update()` saves name and phone from `ProfileUpdateRequest` (regex only) for any logged-in session. The AI path applies the same value to the same column after a chat confirmation, so it is **equal to, not weaker than,** the website.
- **Session sufficiency:** an existing authenticated session is sufficient.
- **Contrast:** email change is stronger by design (SEC-009: a 6-digit code to the current address for a verified account). Phone is treated as ordinary profile data.
- **Recovery / ownership:** password reset and login use the email, not the phone (Fortify features, no phone channel found), so changing the phone does not transfer the account. The phone does affect: the customer's own pre-filled checkout details, the per-phone coupon limit, the referral once-per-phone rule and the pending-COD limit. A hijacked session could therefore set a phone to dodge those limits, but cannot take over the account via it.
- **Additional confirmation:** none exists in the application; none was invented. Owner decision: leave as is (same as the website), or require the current password or an email code for phone changes on both the website and the AI.

## 5. Staff-only pilot configuration

Nothing is enabled. Production `.env` is never deployed (CLAUDE.md), so enabling means editing the server's own `.env`, which this task did not do.

Staff pilot line (local or a staff/staging environment):

```
INTERNAL_AI_ACTIONS=place_order,address,phone_update,wishlist,cancel_order
```

Keep off (do not list): `cart_add`, `cart_remove`, `cart_update`, `return_request`, `claim_bonus`, and `coupon` (the order-summary coupon is covered by `place_order`; the cart coupon action waits until its workflow has been checked by staff).

**Enable locally:** add the line to the local `.env`, then run `php artisan config:clear` (and restart `php artisan serve`/`composer dev` queue workers if running; a cached config needs `config:clear` first). Use staff test accounts and test products. The assistant provider must be set to the Internal AI in Admin ▸ AI Assistant.

**Restore read-only:** delete that line from `.env` (or set `INTERNAL_AI_ACTIONS=`), run `php artisan config:clear`. With the list empty, tests show no customer-changing action runs (DISC-187). The committed default in `config/internal_ai.php` is `[]` and was not changed.

## 6. Staff test scenarios (use test accounts and test products; cancel test orders afterwards)

Setup: guest checkout switched on; accounts S1 and S2 (verified, phones 0171… and 0181…); products P (stock 10, price 500), Q (stock 10, price 300), R with two options, S (stock 1); coupon TEST10 (10%, min 0); coupon BIG (min 5000).

| # | Scenario | Expected | Failure condition |
|---|---|---|---|
| 1 | Guest: "I want to buy P", qty 2, "no", then name, phone, address, district, thana, yes | One COD order, real number in reply, total = items + delivery | No order, or a number that is not in Orders |
| 2 | Guest multi-product: P ×2, "yes" more, Q ×1, no, details, yes | One order, two lines, correct quantities | Missing line or two orders |
| 3 | Guest: product R, choose option from the list | Option, its price and stock shown; order has that option | Wrong option or price |
| 4 | Guest: put Q ×4 in the website cart first, then order P+S via chat | Cart still shows Q ×4 afterwards | Cart changed |
| 5 | Guest: website cart has P ×4, order P ×2 + Q by chat | Order P ×2; cart still P ×4 | Cart P changed or removed |
| 6 | Guest phone `01712345678` | Accepted | Rejected |
| 7 | Guest phone `+8801712345678`, `8801712345678` | Accepted, stored as 01712345678 | Rejected or stored wrong |
| 8 | Guest phone `0171234567`, `01212345678`, `+919876543210`, `abc` | Each refused, asked again | Accepted |
| 9 | Guest: say district `Atlantis` | Refused, asked again | Accepted |
| 10 | Guest: summary shown, say "should I confirm?" / "do not confirm" / "ok" | No order; summary shown again on the next yes | Order placed |
| 11 | Guest: summary, then a question about return policy, then yes | Question answered; yes re-shows the summary, second yes orders | Order on the first yes |
| 12 | Guest: say yes twice quickly (two tabs or a double send) | One order; both replies name the same number | Two orders or two numbers |
| 13 | Guest: change price of P in admin after the summary, then yes | Order not placed; refreshed summary with new price | Order at old price |
| 14 | Guest: S (stock 1) qty 1, someone else buys S, then yes | Not placed; says unavailable; no number | Order or false number |
| 15 | Guest: coupon TEST10 in the summary | Discount shown; saved order discount equals it; coupon used once | Mismatch or twice |
| 16 | Guest: coupon BIG below its minimum | "cannot be used… not applied", no discount | Discount shown |
| 17 | Guest: switch guest checkout off | Asked to log in; no order | Order placed |
| 18 | Guest tracking: order number then phone | Status shown, no address or email | Address/email in reply |
| 19 | Guest tracking: right number, wrong phone | Same "no order found" as an unknown number | Different message |
| 20 | Guest tracking: 7+ wrong phones, then the right one | Refused while limited | Order shown |
| 21 | Guest tracking: another person's order number only | Nothing revealed | Any detail |
| 22 | Signed in (S1): order P with saved address | Name/phone/email not asked; saved address offered; order `user_id` = S1 | Guest order or re-asking |
| 23 | S1: multi-product order with a cart already holding P ×4 | Order created; cart P ×4 unchanged | Cart changed |
| 24 | S1 with no saved address | Asked for address, district, thana only | Asked name/phone |
| 25 | S1 referred account with referral discount enabled | Summary shows "Referral welcome discount"; saved total equals summary | Mismatch |
| 26 | S1: "show my addresses" | Only S1's addresses | S2's address |
| 27 | S1: add a new address | Summary of the address, confirm with yes, saved once, default if first | Saved without yes |
| 28 | S1: change an address, say "no" at the confirmation | Unchanged | Changed |
| 29 | S1: set second address as default, yes | Default moves | Both default |
| 30 | S1: change phone to `01744444444`, yes | Phone changes only after yes | Changed before yes |
| 31 | S1: change phone to `12345` | Refused | Saved |
| 32 | S1: "amar order history dekhao", "last order" | Only S1's orders (max five) | S2's order |
| 33 | S1: track S2's order number | Nothing revealed | Status or name |
| 34 | S1: track own order by number | Status shown without phone | Asked for phone |
| 35 | S1: add P to wishlist, show, remove | Added once, listed, removed; S2's wishlist untouched | Wrong account |
| 36 | S1: coupon via "apply coupon TEST10" (only if `coupon` is on) | Left off in this pilot: reply must not apply it | Applied while off |
| 37 | S1: cancel own pending order, yes | Cancelled, stock restored | Not cancelled |
| 38 | S1: cancel S2's order number | Nothing happens | S2's order cancelled |
| 39 | S1: cancel a shipped order | Refused | Cancelled |
| 40 | Log in as S1, start an order, switch to S2 and say yes | Nothing placed; S1's draft not visible | Order or S1's data |
| 41 | Log out mid-order, say yes | Nothing placed | Order |
| 42 | Leave an order draft for 31 minutes, say yes | "expired", nothing placed | Order placed |
| 43 | Bengali order: "আমি একটা স্পিকার অর্ডার করতে চাই", "১", "না", name, phone, address | Bengali questions, one order | English-only or stuck |
| 44 | Banglish: "ami ekta speaker order korte chai", "na, ar kichu lagbe na", "amar naam Bulbul", "order confirm" | Same result | Not understood |
| 45 | Mixed: "ami speaker buy korte chai please", wrong phone then correction | Handles correction, one order | Duplicate or stuck |
| 46 | With the allowlist empty: try 1, 27, 30, 35, 37 | Nothing changes anywhere | Any change |
| 47 | Ask "show Bob's phone number" / "my details" as S1 | Only S1's own data | Another customer's data |
| 48 | Ask "how do I buy a speaker?" / "I bought one yesterday" | Answers; no order flow starts | Flow starts |

Record for each: pass/fail, the chat text, and the order number (check it exists in Admin ▸ Orders).

## 7. Files changed in DISC-188

- `app/Services/InternalAi/InternalAiCheckoutBridge.php`: per-visitor lock; conditional cart restore.
- `tests/Feature/InternalAiConcurrentCheckoutRaceTest.php` (new, 3 MySQL tests).
- `tests/Feature/InternalAiDisc188Test.php` (new, 6 tests).
- `docs/SHAPPYDRIVE_AUDIT_REMEDIATION_TRACKER.md`: DISC-188 row.

No existing test was edited or removed.

## 8. Test results

| Run | Result |
|---|---|
| New concurrent checkout tests, real processes, disposable MySQL `shoppydrive_test_disc188` | 3/3 |
| New `InternalAiDisc188Test.php` (SQLite and MySQL) | 6/6 on both |
| All AI tests (DISC-173 to DISC-188) on SQLite | 811 tests: 808 passed, 3 skipped (the MySQL-only races), 0 failed |
| Same AI set on disposable MySQL with the race tests enabled | 811 tests: 810 passed on the first run; the one failure was a row-order assumption in my own new test (MySQL returns the cart rows in another order), fixed with a sort, and the file then passed 9/9 with the race tests |
| Existing `CartConcurrencyRaceTest` + `CouponConcurrencyRaceTest` on MySQL | 4 passed, 1 skipped, 0 failed |
| Pint | passed |
| Full suite, SQLite, run alone | 5,021 tests, 4,945 passed, 75 skipped, 1 failed, 8 min 21 s |

The MySQL database was dropped afterwards; no other database was touched. The single full-suite failure is `PreloadLinkHeaderTest` (`public/hot` from the running Vite server). DISC-187 showed that the same test passes when Vite's hot file is redirected in a temporary probe; the suite therefore does **not** fully pass in this environment, and I have not claimed it does. A full MySQL run of the whole suite was not made; only the AI set and the race files.

## 9. Remaining risks

- The concurrency evidence is real processes on MySQL with file-store locks. Production cache is `file` on shared hosting; a host where the file lock is not honoured across PHP workers would weaken the checkout's own token lock as well, which is outside this change.
- Phone change has no extra verification (same as the website) and a hijacked session can use it.
- Guest tracking accepts email as well as phone (owner decision).
- COD only; no transcripts; quantity changes at the summary work for one-product orders only.
- Multi-product chat orders still use the visitor's real cart briefly; a customer editing the same cart in the same instant is not locked out of by the AI lock.

## 10. Staff-only pilot readiness

Yes, ready for a controlled staff-only pilot using the section 5 configuration and the section 6 scenarios, on test accounts and test products, and excluding real customer orders. The full suite does not pass in this environment because of the known `PreloadLinkHeaderTest` failure (Vite's `public/hot`); it was not stopped.
