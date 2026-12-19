# DISC-186 — Complete Internal AI Shopping, Checkout & Customer Account Management

Date: 2026-12-18. Rule-based; no LLM, no external AI or HTTP call (`Http::fake()` in every test); Groq and `AiAssistantService` untouched; no migration, dependency or hosting change; the user's Vite server (pid 26231) was not stopped; nothing committed, pushed or deployed.

## 1. What was built

The Internal AI can now take a complete order, as a guest or as a signed-in customer, and manage a signed-in customer's addresses and phone number. It does this by calling the application's own checkout and address code, not by re-implementing them.

**Default: off.** `config/internal_ai.php` `actions` is still `[]` by default, because several existing tests (DISC-173 to DISC-184) assert it, and the owner has not yet chosen to switch actions on. The list now comes from `INTERNAL_AI_ACTIONS` (comma separated); empty means read-only exactly as before. The recommended list for the pilot is:

`INTERNAL_AI_ACTIONS=place_order,address,phone_update,wishlist,coupon,cancel_order`

`cart_add`, `cart_remove`, `cart_update`, `return_request` and `claim_bonus` stay available as before but are not in that list.

## 2. Architecture inspected

- **Conversation state:** one session array per chat (`InternalAiService::respond()`), tagged with its `owner` (user id or guest). A different account, a logout or another guest session starts from nothing. Replies and state hold no transcript.
- **Existing action machinery:** `HandlesInternalAiActions` (cancel, return, cart, wishlist, coupon) with a "pending" confirmation held for 5 minutes and a one-time token; `InternalAiCommand` (every word of a command must be understood); `InternalAiIntentDetector::mode()` (question, refusal, past, future, condition, command…).
- **Checkout:** `CheckoutController::store()` / `PlaceOrderRequest` (validation, price-staleness refusal, stock and cart-issue checks, coupon eligibility, shipping, order token idempotency with a cache lock and a database lookup, transaction, stock and coupon accounting, order mails). `CartManager::resolvePrice()`, `ShippingCostCalculator`, `Coupon` eligibility methods.
- **Accounts:** `AddressController` (store, update, setDefault; validation, ownership), `ProfileUpdateRequest` (phone rule `BangladeshiPhone::PATTERN`; the application has no OTP or other verification for a phone change), `OrderCancellationService::cancelAsCustomer()`.
- **Guest tracking:** `OrderTrackingController` and `AiAssistantTools::lookupOrder()` (order number plus phone or email).
- **Database:** every field needed already exists (`orders.order_token`, `addresses`, `users.phone`). No migration was needed or written.

## 3. Existing services reused (nothing duplicated)

| Need | Reused |
|---|---|
| Place the order | `PlaceOrderRequest` validation and `CheckoutController::store()`, called directly with a request built from the confirmed summary; the order is considered placed only if `orders` holds a row with the checkout's own `order_token` |
| Prices, stale-price refusal | `CartManager::resolvePrice()`; prices shown in the summary are submitted as `items.*.price`, so the checkout itself refuses a changed price |
| Stock, cart issues, idempotency, locking | inside `CheckoutController` (unchanged) |
| Delivery charge | `ShippingCostCalculator::forItemsWithoutBundles()` |
| Coupon | `Coupon::eligibleLines()`, `eligibilityError()`, `discountFor()`; the checkout revalidates it |
| Address add, change, default | `AddressController::store/update/setDefault()` (its validation and ownership rules) |
| Phone | `BangladeshiPhone` (same normaliser and pattern as checkout, profile and addresses) |
| Cancel, wishlist, coupon-on-cart, history, tracking | the existing DISC-173 to DISC-182 handlers and `AiAssistantTools` |

## 4. Files

**Created**

- `app/Services/InternalAi/HandlesInternalAiOrdering.php`: the order conversation, the address and phone conversations, the profile read.
- `app/Services/InternalAi/InternalAiCheckoutBridge.php`: places the order through the real checkout and reports only what the database holds.
- `app/Services/InternalAi/InternalAiOrderingText.php`: the sentences, in English, Bengali and Banglish.
- `tests/Feature/InternalAiDisc186Test.php`: 42 tests.
- This report.

**Modified**

- `app/Services/InternalAi/InternalAiService.php`: uses the new trait; per-message turn counter; guest lookup hardened (see section 7); profile intent.
- `app/Services/InternalAi/InternalAiIntentDetector.php`: `profile` intent (before the shop's own contact details), "yes" verbs for an order or change confirmation.
- `config/internal_ai.php`: actions from `INTERNAL_AI_ACTIONS`, documented.
- `docs/SHAPPYDRIVE_AUDIT_REMEDIATION_TRACKER.md`: DISC-186 row.

## 5. Guest workflow

1. "I want to buy a speaker" / "ami ekta speaker order korte chai" / "আমি একটা স্পিকার অর্ডার করতে চাই" starts an order (only when `place_order` is allowed and the message is a request: questions, negations, past, future and conditional sentences never start it).
2. The live catalogue is searched; several matches are listed with prices to choose by number; a product with options lists them with prices and stock; the quantity is asked unless given; stock is checked.
3. "Would you like to order any more products?" Yes returns to step 2 (several products, options and quantities are kept); no moves on. "aro ekta mug nibo" is yes plus the product.
4. One question at a time: name, mobile number, delivery address, district, upazila or thana. Details already given are not asked again. Guest checkout must be switched on in the store settings, otherwise the guest is sent to log in.
5. Mobile number: accepts 01XXXXXXXXX, +8801XXXXXXXXX, 8801XXXXXXXXX and Bengali digits, normalised to 01XXXXXXXXX; rejects anything else (wrong length, wrong operator, other countries, letters).
6. Summary: each product with option, quantity, unit price and line total, subtotal, coupon discount, delivery charge, total, name, phone, full address, payment (cash on delivery). The customer can change the phone, name, address, district, thana, quantity (one-product orders) or add a coupon, and the summary is shown again.
7. Only a clear "yes" or "confirm" in the message right after a summary places the order. A question, a negation, "ok", or a "yes" after any other message places nothing (the summary is shown again). At that moment every item is re-read from the database; if a price or stock moved the summary is refreshed and nothing is placed on a figure the customer has not seen.
8. The real checkout runs. The reply names the order number and total from the saved order. If the checkout refuses, the reply says why, no number is given, and the conversation is kept. A repeated "yes" returns the same order number and creates nothing.
9. Payment is cash on delivery only in chat; mobile banking is not offered.

## 6. Signed-in workflow

- Same conversation, using the account: name and email from the account, phone from the account if valid, then the saved addresses (choose one by number, or "new"). Orders are always created for the account (`user_id`), never as guest orders.
- **Profile:** "my phone number", "amar email", "amar naam", "my details" return only the signed-in customer's own name, phone and email. Another customer's details are never returned.
- **Addresses:** list (existing), add, change, set default. Each shows the proposed change and waits for the immediate "yes". The address is chosen from the signed-in customer's own addresses only.
- **Phone:** shows the current and the new number, validates the format, saves only after "yes". The application has no OTP for phone changes, so none is applied; nothing was bypassed.
- **Order history, last order, tracking:** only the customer's own orders, limited to the latest five; no phone needed; another customer's order number reveals nothing.
- **Wishlist, coupon, cancellation:** the existing handlers (own wishlist only, once per product; coupon through the existing cart rules; cancellation through `OrderCancellationService` after confirmation, pending orders only).

## 7. Security

- **Authorization is in the backend calls**, not only in chat: orders by `user_id`, addresses through `$account->addresses()`, wishlist and cart through the account, cancellation through the existing service.
- **Confirmation:** each change has a stored confirmation turn; a yes only counts in the very next message. Expiry is 30 minutes for a conversation.
- **Isolation:** the state is dropped when the account changes, on logout, and is separate per guest session (tests for each).
- **Guest tracking:** both number and phone (or email, the existing rule the tracking page also accepts) must match; compared in constant time; every failure reads identically, whether the order exists or not; limited to 6 failures per 15 minutes per visitor address and 15 per order number, so a new session does not reset it. A signed-in customer cannot use it as a side door (an unverified signed-in visitor is asked to verify instead).
- **Order placement limit:** 5 attempts per 10 minutes per account or address.
- **No private data in replies:** no internal ids, private settings or payment credentials; replies contain the customer's own details only.
- **No external call** of any kind.

## 8. Action allowlist

| Category | Names | Needs |
|---|---|---|
| Read only (always on) | product search, details, availability, profile, own order history, own and guest order tracking, address list, wishlist list | nothing; own-data reads need a verified account |
| Customer-changing (allowlist) | `place_order` | guest checkout on, or a verified account; summary and immediate yes |
| | `address` (add, change, default) | verified account; summary and immediate yes |
| | `phone_update` | verified account; shown number and immediate yes |
| | `wishlist`, `coupon`, `cancel_order` | existing; verified account; confirmation for cancellation |
| Existing, off by default | `cart_add`, `cart_remove`, `cart_update`, `return_request`, `claim_bonus` | unchanged |

Not enabled automatically: `INTERNAL_AI_ACTIONS` is empty until the owner sets it.

## 9. Language

All conversation sentences exist in English, Bengali and Banglish (`InternalAiOrderingText.php`), following the language the customer writes in. Tested: "I want to buy a speaker", "ami ekta speaker order korte chai", "na, ar kichu lagbe na", "amar naam Bulbul", "amar mobile number 01712345678", "order confirm", "আমি একটা স্পিকার অর্ডার করতে চাই", "১", "না"; signed in: "amar order history dekhao", "amar last order er status ki?", "amar wishlist e … add koro", "amar phone number change koro", "ha", "notun address add koro", plus the English equivalents.

## 10. Test results

| Run | Result |
|---|---|
| New `InternalAiDisc186Test.php` (guest and multi-product orders, phone formats, confirmation, duplicates, price and stock change, guest tracking and rate limit, signed-in order, profile, history, tracking, cross-account isolation, cancellation, addresses, phone, wishlist, coupon, session isolation, expiry, Banglish and Bengali) | 42/42 |
| All AI tests on SQLite (DISC-173 to DISC-186, pilot dataset, blind evaluation, safety, stress, assistant provider) | 780/780 on the rerun; the first run had 1 failure (see section 11), 779/780 |
| Same set on disposable MySQL `shoppydrive_test_disc186` (dropped afterwards; no other database touched), including real checkouts | 780/780 |
| Pint | passed |
| Full suite, SQLite, run alone | 4,990 tests, 4,917 passed, 72 skipped, 1 failed, 8 min 17 s |

The one full-suite failure is `PreloadLinkHeaderTest` ("0 preload links"). It is environmental: `public/hot` exists because the user's Vite dev server (pid 26231) is running, and DISC-183 showed that this file alone produces exactly that failure (the test passes on a copy of the working tree without it). The server was not stopped. With it stopped the expected result is 4,918 passed, 72 skipped, 0 failed; that run was not made.

The DISC-173 to DISC-184 tests were not edited. Two things were deliberately left as they were because existing tests assert them: the default `actions` value (`[]`) and the guest lookup accepting an email as well as a phone.

## 11. Remaining limitations

- The order is **cash on delivery only** in chat. Mobile banking, points redemption and referral discounts are not offered; a referral discount that the checkout would apply to a first order is not shown in the chat summary (the saved order total is what the reply states, and it can only be lower).
- Quantity change at the summary works for one-product orders; for several products the customer is asked to cancel and restart or fix it on the cart page.
- A multi-product order is built through the checkout's session or account cart (a single product goes through the checkout's temporary "Buy Now" basket). If the checkout refuses a multi-product order, the items remain in that visitor's website cart, as they would after a refused web checkout.
- Guest tracking also accepts the email given at checkout, as the website's tracking page does, although the request named the phone only; changing that would break the existing DISC-181 behaviour test.
- Address changes edit the street address, district and thana; label, phone and postal code of the address are kept. Deleting an address is not offered.
- Name extraction accepts up to five words and refuses digits; unusual names may be asked for again.
- No OTP exists in the application for a phone change, so none was added.
- Order conversations expire after 30 minutes without a message; there is no reminder.
- Conversation transcripts are still not stored (DISC-183): an order placed or refused is visible in the orders table, but a wrong chat answer is not.
- One intermittent failure was seen once in an AI regression run (`InternalAiDynamicProductsTest` "a renamed product is found under its new name…", a stale catalogue-words cache across tests in one process). It passed 40 of 40 times alone and 780 of 780 on the rerun, and was not reproduced; it is unrelated to ordering, but it is not proven unrelated to the earlier code.

## 12. Customer capabilities after this change

A guest can: search and compare products; buy one or several products with options and quantities; give name, phone and address step by step; review a full summary; use a coupon; change details before confirming; place a cash-on-delivery order and get its real number; check an order with its number and phone.

A signed-in customer can additionally: order with saved details and a saved address; read their own name, phone and email; see their order history and last order; track their own orders without a phone; add, change and default addresses; change their phone number; add or remove wishlist items; apply a coupon to their cart; cancel their own pending order.

Unresolved blockers: none. Decisions for the owner: set `INTERNAL_AI_ACTIONS` to enable the features; decide whether guests may also track by email; decide on transcript logging before a real-customer pilot.
