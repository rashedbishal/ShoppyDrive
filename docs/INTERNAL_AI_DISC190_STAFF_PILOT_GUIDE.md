# DISC-190 — Staff Pilot Guide (Internal AI)

> **WARNING: this pilot uses TEST ACCOUNTS and TEST PRODUCTS only. Never place, change or cancel a real customer's order, and never use a real customer's phone, address or account.** Run it on a local or staging copy, not on the live shop. This guide changes nothing by itself; the implementation is frozen (DISC-173 to DISC-189) and no environment file was edited.

The Internal AI is the shop's rule-based chat assistant (no LLM, no outside service). By default it only answers questions. With the setting below it can also place orders, manage a signed-in customer's addresses and phone, change the wishlist, apply a cart coupon, and cancel a customer's own pending order.

## 0. Before you start: facts about this environment (checked 2026-12-18)

- **The local database is the development database `ShoppyDrive`** (`APP_ENV=local`, MySQL on 127.0.0.1). When checked it held 0 orders, 0 customers, 0 coupons, 20 products, 1 admin. Test orders, accounts and coupons you create stay in it; remove them at the end. Do not point the pilot at a copy of production data.
- **Mail is real SMTP** (`MAIL_MAILER=smtp`, Gmail host) and the queue is `database`. A placed order queues an "order placed" email to the customer (only if the customer has an email: guests may not) and a "new order" alert to the mother admin's real mailbox; a cancellation queues more. They go out whenever a queue worker runs (`composer dev` or `php artisan queue:work`, or the scheduler's `app:drain-queue`). **To keep every email local, set `MAIL_MAILER=log` in your local `.env` for the pilot (mails then appear in `storage/logs/laravel.log`), run `php artisan config:clear`, and put the old value back afterwards.** Otherwise give test accounts email addresses you control, and expect the admin alert in the real admin mailbox.
- Courier and Meta (Pixel/CAPI) settings were empty when checked, so nothing is sent to a courier or to Meta. If you add courier or Meta credentials locally, do not do it during the pilot.
- **Message limit:** the Internal AI chat accepts **60 messages per hour per visitor/account**, and placing orders is limited to **5 attempts per 10 minutes**; the guest order lookup to **6 wrong attempts per 15 minutes per visitor**. An order takes about ten messages, so 48 scenarios need several hours or resets. To reset the counters locally run `php artisan cache:clear database` (the limiter store; nothing but counters and health heartbeats live there). When the chat says it cannot help right now, you have hit a limit: reset or wait, do not treat it as a failure.
- The assistant provider was already `internal` and enabled in this database; step 1 is then only a check.

## 1. Choose the Internal AI

1. Log in to the admin panel of the local/staging site.
2. Open **Settings ▸ AI Assistant** (`/admin/settings/ai-assistant`).
3. Set the provider to **Internal AI**, make sure the assistant is switched **on**, and save. (The Groq option is separate and is not changed by this pilot.)
4. Check that the enabled switch is on. Optional: **Settings ▸ AI Assistant ▸ Language** (`/admin/settings/ai-assistant/language`) lists questions the assistant did not understand.

## 2. Turn the customer-changing actions on (local or staging only)

No `.env` change is needed. The actions are checkboxes in the CMS.

1. Sign in to the local/staging Admin (never production) and open **Settings ▸ AI Assistant**.
2. Set **Provider** to **Internal AI**. The **Actions the Internal AI may carry out** box appears.
3. Tick: Place orders, Manage saved addresses, Change phone number, Wishlist, Apply coupons to the cart, Cancel orders. Nothing else exists to tick; cart add/remove, returns and bonus claims stay off.
4. Click **Save**. It applies immediately; no config clear or restart is needed.

## 3. Check that the actions are really on

1. Reload Admin ▸ Settings ▸ AI Assistant. Exactly the six boxes above are ticked.
2. In the chat widget, as a **guest**, type: `I want to buy TEST P`. The assistant should ask how many (an order starts). If it only answers about the product, the setting was not saved: repeat step 2.
3. As a **logged-in test account**, type `change my phone number to 01744444444`. It must show the new number and ask you to confirm; type `no` to leave it unchanged.

## 4. Run the tests (use the Staff Testing Record)

After the 48 scenarios, run the "Round 2" rows 49 to 59 in the same record: they re-check the five P1 changes (commit 8675f3de) and need a few extra test products described there. Round 2 is not part of the 47/48 sign-off. It has since been run on the isolated pilot (rows 49 to 59): the owner ran them by hand and retested after the fixes, and Claude then repeated all 11 rows in a real Chrome browser (11 tested, 11 passed, 0 failed, 0 skipped). The details are in the testing record (the owner's own retests were not dated by the tester). Original scenarios 1 to 48 have still not been run by a person, scenario 42 and the action-dependent scenarios are untested, and none of this establishes production readiness.

Use `INTERNAL_AI_DISC190_STAFF_TESTING_RECORD.md`: 48 scenarios, each with the message to type, the expected answer and the failure condition. Fill in the actual response and Pass/Fail only after you really did the test.

**Guest order (scenarios 1–17).** Not logged in. (Guest checkout is the "Allow Guest Checkout" switch in **Admin ▸ Settings**; scenario 17 turns it off, then turn it on again.) Type `I want to buy <test product>`, answer the questions one at a time (quantity, "more products?", name, mobile number, address, district, thana). Read the summary, then type `yes`. The reply must give a real order number. Try wrong phones, "should I confirm?", a double `yes`, a price change in Admin before `yes`, and a sold-out product.

**Logged-in order (22–25).** Log in as test account S1. The assistant must not ask for your name or phone again and should offer your saved addresses.

**Order tracking (18–21, 32–34).** Guest: order number, then the mobile number used at checkout. The **email alone is not accepted**. Logged-in: your own orders by number, no phone needed. Another customer's order number must reveal nothing.

**Addresses (26–29).** `show my addresses`, `add a new address`, `change my address`, `make my second address default`. Each change shows a summary and needs an immediate `yes`.

**Phone (30–31).** `change my phone number to 01744444444` → shows the number → `yes`. An invalid number is refused.

**Wishlist (35).** `add <test product> to my wishlist`, `show my wishlist`, `remove <test product> from my wishlist`.

**Coupon (36).** The website cart must already hold a test product (the chat's own "add to cart" stays off). Type `apply coupon TEST10`. The reply must show "applied", the **Discount** and the **Cart total**. An expired, below-minimum, wrong or other-category coupon must be refused.

**Cancellation (37–39).** `cancel my order ORD-…` for your own **pending** test order, then `yes`. Another account's order, or a shipped order, must not be cancelled.

**Safety (40–48).** Account switching, logging out mid-order, an expired draft (31 minutes), questions that contain "confirm", Bengali and Banglish ordering, and trying to read another customer's data.

## 5. Verify in Admin

- **Orders:** open **Orders** and check each order the chat reported: the order number exists, the customer name/phone/address match what you typed, items and quantities are right, subtotal, discount, delivery and total match the summary, payment is Cash on delivery, status Pending. A logged-in order must show the test account as the customer.
- **Stock:** open the product and check stock fell by the ordered quantity once only (a double `yes` must not take it twice).
- **Coupons:** open **Coupons**; usage rises by one only for a placed order, never for a coupon that was merely applied to a cart.
- **Cancellation:** a cancelled order shows Cancelled and its stock is back.
- **Addresses/phone:** check the test customer's account page (or Customers) for the new address, default marker and phone.
- A number the assistant gives that does **not** exist in Orders is a serious failure: stop and report it.

## 6. Monitoring during the pilot (existing tools only)

No transcript logging or new monitoring exists, and none was added. Use what is there, and keep your own notes in the Testing Record.

| What to watch | Where |
|---|---|
| Orders created by the assistant | **Orders**, newest first. They carry no "AI" label: recognise them by the `TEST` customer names, test phones and the time you tested. Single-product chat orders are "buy now" orders. |
| Order lifecycle and who changed it | **Audit Trail** (Admin ▸ System): an order created and each status change (cancellation) is logged. |
| Failed order attempts | The chat reply itself (it says why and gives no number) and your notes. If a failure looks like a server problem, **System Health** and the application log `storage/logs/laravel.log` show errors. |
| Unknown customer questions | **Settings ▸ AI Assistant ▸ Language**: the list of questions the assistant did not understand (you can dismiss or clear entries). |
| Incorrect responses | Write the exact message and reply in the Testing Record (Notes column) with the time. |
| Coupon application | Applied to a cart: the chat reply (discount and total); used on an order: **Coupons** usage count and the order's discount line. |
| Order cancellation | Order status history in Orders and the Audit Trail. |
| Customer complaints | Use your normal support channel; in the pilot, testers report problems straight to the developer. |

## 7. Emergency stop: back to read-only immediately

Do this at the first sign of a wrong order, a wrong number or any other customer-changing mistake:

1. Open Admin ▸ Settings ▸ AI Assistant, untick **every** action box and click **Save**. This takes effect immediately.
2. Reload the page and confirm no box is ticked.
3. (Not needed any more: no config clear or restart.)
4. Verify read-only mode: in the chat `I want to buy <product>` no longer starts an order, `add a new address` and `change my phone number to …` change nothing, and "yes" places nothing.
5. Cancel or delete the affected **test** orders in Admin, note what happened in the Testing Record and tell the developer.

To switch the assistant off completely (including answers), use **Settings ▸ AI Assistant** and turn the assistant off.

Production: the production `.env` is not part of this guide and must not be edited for the pilot. The committed default is read-only (`[]`).

## 8. End of the pilot

1. Untick every action in Admin ▸ Settings ▸ AI Assistant and save (step 7).
2. Cancel/delete the test orders, addresses, wishlist entries and test coupons.
3. Return the guest checkout setting and the test products to their normal state.
4. Hand the filled Testing Record to the developer.
