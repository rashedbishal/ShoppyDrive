# DISC-187 — Independent Security & Checkout Audit of DISC-186

Date: 2026-12-18. Rule-based; no LLM, no new dependency, no migration, no new customer feature. Nothing was enabled, committed, pushed or deployed. The Vite server (pid 26231) and `public/hot` were not touched.

## 1. Verdict

Two genuine defects were found and fixed. Everything else the audit attacked held, and each point below names the code or the test that shows it. **Ready for a staff-only pilot: yes, with the configuration in section 8 and the risks in section 7.** Not yet advisable for real customers (see section 7).

## 2. Defects found and fixed

| # | Defect | Effect | Fix |
|---|---|---|---|
| 1 | The summary left out the referral welcome discount that `CheckoutController::resolveFinalDiscount()` gives a signed-in referred customer when no coupon applies. | The customer confirmed a total that the saved order then undercut (the summary did not match the order; DISC-186 report called this a "limitation"). | `summary()` now asks `ReferralService::isEligibleForDiscount($user, $phone, $address)` and `calculateReferralDiscount()`, the same two calls the checkout makes, and shows "Referral welcome discount". A coupon still wins, as in the checkout. Test: summary total equals saved `total` and `discount`. |
| 2 | A multi-product order goes through the visitor's real cart (`syncUserCart`/`syncSessionCart`). The bridge left whatever the checkout wrote there. | A successful order erased or changed an earlier website-cart line for the same product (reproduced: cart line of 4 became missing); a refused order could leave lines behind. | `InternalAiCheckoutBridge` snapshots the cart rows for the submitted products and restores them in `finally`, success or failure. One-product orders use the checkout's own temporary Buy-Now basket and are unaffected. Test: the earlier cart line (qty 4) survives a placed multi-product order; with the restore disabled that test fails. The "refused order leaves no rows" test passes with or without the fix, because that refusal happens before any row is written in my scenario; it is a guard, not proof of the fix. |

One wording gap was also fixed: "ami ekta speaker **buy** korte chai" was not recognised as an order request (only "order korte chai"); `buy`/`purchase korte chai|korbo|…` now start an order.

## 3. Claims verified against the code

- **Same guest rules as the website:** `startOrder` checks `EnsureCheckoutAccess::guestCheckoutEnabled()`; the order itself is made by `PlaceOrderRequest` + `CheckoutController::store()`, so the guest rules, phone pattern, district list, price-staleness refusal, stock checks, shipping, COD limit and idempotency are the website's own. Verified by reading `CheckoutController::placeOrder()` and by tests.
- **Summary equals saved order:** items, subtotal, coupon, referral discount, delivery. Delivery uses `ShippingCostCalculator::forItemsWithoutBundles` (the checkout's rule). Tests compare the summary figures with `orders.total`, `orders.discount`, `orders.coupon_code`.
- **No order on outdated price or stock:** at the "yes", every line is re-read; if the subtotal moved or a line was dropped or reduced, the summary is shown again and nothing is placed. The displayed unit price is also submitted so the checkout refuses a stale price itself. Tested for price up, stock down, stock to zero.
- **A reply never names an order the database lacks:** the order number comes only from `Order::where('order_token', …)`. Tested: failed order, no number.
- **Duplicates:** the flow token is the checkout's `order_token` (unique column plus cache result); the bridge returns an existing order before building a request; a repeated yes afterwards returns the same number. Tested.
- **Authenticated orders carry the account:** `user_id` is set by the checkout from `auth()->id()` (the actual session user); tested for ownership and for no guest order for a signed-in customer.
- **Cancellation:** the existing `cancel_order` handler and `OrderCancellationService` eligibility; shipped orders stay; another customer's order number never matches. Tested.
- **Wishlist:** acts on `$this->account` only. Tested for A and B.
- **Phone update:** `BangladeshiPhone` validation, saved after an immediate yes. The application has **no** OTP or verification for a phone change (`ProfileUpdateRequest` is regex only; `AccountProfileController::update` saves directly), so none is bypassed. Not a defect, but a policy point for the owner.

## 4. Guest coupon (the suspected inconsistency)

Guests can use a coupon in the website checkout (`CheckoutController::resolveCoupon()` has no login requirement; `Coupon::eligibilityError()` takes a `guestPhone` precisely for this), and the AI summary uses the same `eligibleLines`/`eligibilityError`/`discountFor` calls with the guest's phone. So guest coupon behaviour **follows the existing website rules**: a minimum order amount, expiry, usage cap and per-phone limit apply; an invalid or ineligible code is shown as "not applied" and never as a discount, and the checkout revalidates it. The allowlist wording in the DISC-186 report was imprecise: the coupon typed *inside an order summary* is controlled by `place_order` (not `coupon`); the `coupon` action only governs "apply coupon X to my cart", which needs an account. No policy was changed.

## 5. Guest tracking by email (the suspected weakening)

Intentional but a deviation from the request. `AiAssistantTools::lookupOrder` has always accepted email or phone as the second proof (the website tracking page does too), and DISC-181 tests rely on it. It does not weaken the phone path: both factors are still required, the email is compared in constant time, failures are uniform, and the attempt limit (6 per visitor address, 15 per order number, per 15 minutes) counts both. The tests show a wrong or someone else's phone opens nothing, a limit across new sessions, and that the reply never contains the address or the email. A guest who knows an order's email can use it; that email is private to the customer. **Decision for the owner:** remove the email option if "number plus phone only" must be strict; I did not, because it would change tested behaviour.

## 6. Attacks attempted (all in `InternalAiDisc187Test.php`, 22 tests, plus DISC-186's 42)

- Guest: guessing a number; another person's phone; reusing a draft in a new session (a fresh session sees nothing); changing session identifiers while guessing (the limit holds); correct phone refused while limited; tracking while signed in (no access to a stranger's order by number and phone); address and email never revealed.
- Authenticated: A reads/changes B's order, address, phone, wishlist, cart, history, coupon target; nothing of B's appears and nothing of B's changes (`BBBB22`, `Secret Lane`, `01822222222`, `Bob` never in a reply; B's records unchanged).
- Conversation: yes with nothing pending (guest and customer); yes after an unrelated question (summary shown again, nothing placed); negations, questions and "what if I say yes" never place; account switch and logout drop the draft; two confirmations in a row give one order; an expired pending cancellation does nothing; a second order flow cannot start inside an open one.
- Not covered by a deterministic test: two truly concurrent HTTP requests with the same yes. Protection is by design (unique `order_token`, the checkout's lock and cache result) and exercised in sequence; the checkout's own MySQL race tests cover its lock.
- Language: English, Bengali, Banglish and mixed, including a number correction, a refusal ("na thank you"), an invalid short number, a mid-summary phone change, and two yes messages.

## 7. Remaining risks

- Phone changes have no verification step (application policy); a stolen session could change a phone number. Customer-visible effects: none beyond the account, but it is a hijack aid.
- Payment is COD only; mobile banking and points redemption are unavailable in chat.
- A coupon typed in an order is checked at summary time and again by the checkout; a coupon that stops being valid between the two makes the checkout refuse and the AI says why (no order).
- Referral discount preview mirrors the checkout's calls; a change to the checkout's discount rules would need the same change in `summary()`.
- Quantity changes at the summary work for one-product orders only.
- No conversation transcripts (DISC-183), so a wrong answer in a staff pilot must be noted by the staff member.
- A parallel double-submit race was not exercised end to end in tests.

## 8. Configuration for a controlled staff-only pilot

Staff place orders on their own test accounts with real, low-stock-impact products and cancel afterwards. Production `.env` stays unchanged until the owner decides; the recommended pilot line is:

`INTERNAL_AI_ACTIONS=place_order,address,phone_update,wishlist,cancel_order`

Leave out `coupon` until a staff member confirms the cart coupon path (the order-summary coupon is already covered by `place_order`). `cart_add`, `cart_remove`, `cart_update`, `return_request`, `claim_bonus` stay off. The default and the committed `config/internal_ai.php` remain `[]`; nothing was enabled.

## 9. Files changed in DISC-187

- `app/Services/InternalAi/HandlesInternalAiOrdering.php`: referral preview, `buy … korte chai`.
- `app/Services/InternalAi/InternalAiCheckoutBridge.php`: cart snapshot and restore.
- `app/Services/InternalAi/InternalAiOrderingText.php`: `referral` label.
- `tests/Feature/InternalAiDisc187Test.php`: 22 tests (new).
- `docs/SHAPPYDRIVE_AUDIT_REMEDIATION_TRACKER.md`: DISC-187 row.

No existing test was edited or removed.

## 10. Test results

| Run | Result |
|---|---|
| `InternalAiDisc187Test.php` | 22/22 |
| All AI tests (DISC-173 to DISC-187) on SQLite | 802/802 |
| Same set on disposable MySQL `shoppydrive_test_disc187` (dropped afterwards) | 802/802 |
| Pint | passed |
| Full suite, SQLite, run alone | 5,012 tests, 4,939 passed, 72 skipped, 1 failed |

The one failure is `PreloadLinkHeaderTest` ("0 is greater than 0"): `public/hot` exists because the Vite dev server is running. Evidence: a temporary copy of the same test with `Vite::useHotFile('/nonexistent/hot')` passed (probe file deleted afterwards), with no change to the server or the file. So the full suite does **not** pass in this environment; it is expected to pass with Vite stopped, which was not done.
