# DISC-189 — Final Requirement Alignment Before Staff Pilot

Date: 2026-12-18. Rule-based; no LLM, no dependency, no migration. Nothing was enabled, committed, pushed or deployed; production configuration and `.env` untouched; the Vite server and `public/hot` untouched.

## 1. Exact changes

**Guest tracking is now order number + mobile number only (Internal AI path only).**
- `InternalAiService::orderStatus()` no longer reads an email; with no phone it asks for the mobile number. `guestLookup(string $number, string $phone)` compares the normalised last 10 digits in constant time (`BangladeshiPhone::normalize`, `hash_equals`), keeps both rate limits (6 failures per visitor address, 15 per order number, per 15 minutes) and the single uniform "no order found" reply, and calls the shared `AiAssistantTools::lookupOrder(null, $number, null, $phone)`.
- Prompts say "mobile number" in English, Bengali and Banglish (`InternalAiResponses`, `InternalAiBanglish`).
- **Not changed (verified by diff):** `OrderTrackingController` (the website page, still email or phone), `AiAssistantService` (Groq), and `AiAssistantTools::lookupOrder()` (its uncommitted changes predate this task; it still accepts email for Groq and the website's own needs).
- An email alone, or an email sent in a second message, is not treated as proof: the reply asks for the mobile number and reveals nothing, including whether the order exists.
- Signed-in customers are unchanged: own orders only, no phone.

**Cart coupon reply now shows the real discount and cart total (gap found).** The existing apply reply said only "Coupon X applied", but the requirement is to show the discount and the new cart total. `HandlesInternalAiActions::applyCoupon()` now appends "Discount: ৳… Cart total: ৳… (delivery is added at checkout)", computed with the coupon's own `eligibleLines()`/`discountFor()` (selected-product and selected-category coupons are measured on their own lines only). English, Bengali and Banglish texts added. No coupon rule was changed or invented.

**Existing tests updated because the requirement reversed an earlier rule** (no test deleted):
- `InternalAiCmsAuditTest`: "a guest needs the order's own email" → needs the own mobile number; email is refused.
- `InternalAiChatTest`: prompt wording "email or phone" → "mobile number".
- `InternalAiPilot/pilot_cases.php` R06/R07: R07 ("track … rahim@example.com") used to expect the order status; it now expects the mobile-number prompt and no status/contact leak.

## 2. Coupon workflow verification (authenticated)

Read `AiAssistantTools::applyCouponToCart()` and the checkout's `resolveCoupon()`: the AI applies the coupon to the customer's own cart row only (`getOrCreateUserCart($user)`), with `Coupon::eligibilityError()` and `eligibleLines()`; it does not consume the coupon (consumption happens in `CouponService::consume()` at order creation). The code is safe; no defect beyond the missing totals. Tests (`InternalAiDisc189Test.php`):
- valid 10% coupon on a ৳2,000 cart: "SAVE10 applied", Discount ৳200, Cart total ৳1,800, cart coupon set;
- selected-category coupon: discount measured on the eligible line only (৳200 of ৳1,500, total ৳1,300);
- expired, below-minimum, unknown, and ineligible (other category) coupons are each refused with its own message and nothing is applied;
- customer B's cart and the coupon's `used_count` are unaffected by A's apply;
- the website checkout re-validates: a coupon that expires after it was applied gives no order and no usage;
- with the `coupon` action off nothing is applied.
Per-user limits use the existing `eligibilityError($subtotal, $userId)`.

## 3. Final staff-only allowlist

```
INTERNAL_AI_ACTIONS=place_order,address,phone_update,wishlist,coupon,cancel_order
```

Keep disabled (do not list): `cart_add`, `cart_remove`, `cart_update`, `return_request`, `claim_bonus`. Note: `coupon` (apply a coupon to the signed-in cart) works on a cart, and the cart can be filled on the website since `cart_add` stays off. The coupon typed inside an order summary is governed by `place_order` and follows the website's guest rules.

## 4. Verified customer capabilities

- **Guest:** search products; order one or several products with options and quantities; one-question-at-a-time details; Bangladeshi phone validation (01…, +8801…, 8801…, Bengali digits); summary with coupon, delivery, total; explicit confirmation; real order number; duplicate protection; track an order with order number + mobile number only.
- **Signed in:** the same ordering with account details and saved addresses (referral discount shown); own profile (name, phone, email); own order history and tracking without a phone; add, change, default addresses; change phone (after confirmation); wishlist add/remove; apply or remove a cart coupon with the discount and new cart total shown; cancel own pending order; nothing of another customer is reachable.
- **Languages:** English, Bengali, Banglish, mixed.

## 5. Test results

| Run | Result |
|---|---|
| New `InternalAiDisc189Test.php` | 14/14 (phone-only tracking in four phone formats; wrong phone; email only; email in a second message; another guest's order; rate limit; signed-in tracking; coupon valid, fixed/selected, refused, cross-customer, checkout revalidation, action off) |
| All AI tests (DISC-173 to DISC-189) on SQLite | 825 tests: 821 passed, 3 skipped (MySQL-only races), 1 failed before the pilot-dataset expectations were updated; `InternalAiPilotDatasetTest` then passed 1/1 and nothing else failed |
| Same set + website order tracking tests on disposable MySQL `shoppydrive_test_disc189` (dropped afterwards), race tests enabled | 837/837 |
| Concurrent checkout (real processes) and duplicate-order tests | inside the 837; passed |
| Groq / provider tests (`AiAssistant*`) | passed; Groq files unchanged |
| Pint | passed |
| Full suite, SQLite, alone | 5,035 tests, 4,959 passed, 75 skipped, 1 failed, 8 min 27 s |

The single full-suite failure is the known `PreloadLinkHeaderTest` (`public/hot` from the running Vite server; DISC-187 showed it passes with the hot file redirected). I have not claimed the full suite passes. A full-suite MySQL run was not made; the AI set, the race tests and the website tracking tests were.

## 6. Remaining risks

- Phone change has no password or code (same as the website; email change does need a code). A hijacked session can change a phone number; it cannot take over the account through it.
- COD only in chat; no mobile banking, points redemption.
- No conversation transcripts, so a wrong answer during the pilot depends on staff notes.
- Guest tracking relies on the phone stored in the order; a guest who gave a different phone at checkout than they remember will be refused (by design).
- Quantity edits at the summary work for one-product orders only.
- Concurrency evidence is real processes on MySQL with file-store locks; it does not prove behaviour on a host with no cross-worker file locking.
- The cart coupon is measured before delivery; delivery is added at checkout.

## 7. Enable the staff pilot locally

1. Use a local or staging copy, a staff test account and test products. In Admin ▸ AI Assistant choose the Internal AI.
2. In the local `.env` add: `INTERNAL_AI_ACTIONS=place_order,address,phone_update,wishlist,coupon,cancel_order`
3. Run `php artisan config:clear` (restart `composer dev` if it runs a queue worker).
4. Work through the DISC-188 scenario table (plus: guest tracking with the email only must be refused; "apply coupon X" shows discount and cart total).

## 8. Disable and return to read-only

1. Delete that line from `.env` (or set `INTERNAL_AI_ACTIONS=`).
2. Run `php artisan config:clear`.
3. Check: "I want to buy a speaker" no longer starts an order, and "add a new address" changes nothing. The committed default in `config/internal_ai.php` is `[]` and was not changed. Production `.env` is never deployed; enabling there is a separate, deliberate edit by the owner.

## 9. Pilot readiness

Ready for the controlled staff-only pilot with the section 3 configuration, on test accounts and products only.
