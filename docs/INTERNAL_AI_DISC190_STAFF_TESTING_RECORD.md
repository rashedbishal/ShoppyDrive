# DISC-190 — Staff Testing Record

**WARNING: use test accounts and test products only. Never place or cancel a real customer's order. Do not use real customers' phones, addresses or order numbers.**

## Testing status (read this first)

This record is **not** the result of a human staff pilot. Five different kinds of evidence exist and must not be mixed up:

| Kind | What it covers | Status |
|---|---|---|
| Claude-executed scenarios | Scenarios 1 to 48 below, sent by Claude on behalf of the owner to a local test server on the development database on 2026-12-18/19 (mail written to the log). 47 were run; the "Pass" values in rows 1 to 48 mean "passed when Claude ran them", not "approved by staff". | Done, but developer testing only |
| Automated regression tests | Pest suite (**historical:** the full SQLite run was green before the Round 2 fixes and the stock-hiding change, and the full suite has **not** been re-run since, so it must not be read as passing after the latest changes; Internal AI, Groq and race tests were also green on a disposable MySQL database at that earlier point; the latest race-test run is in the final Addendum). Includes the 52 tests for the five P1 changes and the 39 Round 2 tests. Latest Internal AI, Groq and settings run on SQLite: 934 tests, 931 passed, 3 skipped (MySQL-only), 0 failed. | Done |
| Human staff-executed scenarios | Round 2 rows 49 to 59 were run by hand on the pilot site by the owner acting as tester (see "Staff results" and the two retests below). After the second retest all 11 rows are Pass; the earlier failures (rows 50, 54, 55, 56, 58) were fixed in code and passed on retest. No original scenario (1 to 48) has been run by a person. | **11 of 59 run** (11 Pass, 0 open failures); 0 of 48 original |
| Claude-executed browser retest (final) | Rows 49 to 59 repeated by Claude on the owner's behalf in a real Chrome browser on the pilot site (rows 49 to 58 as a guest; row 59 logged in as TEST Customer One, signed in by the owner). This is not human staff testing and not the earlier Claude run of scenarios 1 to 48. | **Complete: 11 run, 11 Pass, 0 Fail, 0 skipped** |
| Not yet tested at all | Scenario 42 (31-minute draft expiry; covered by an automated test only); original scenarios 1 to 48 by a human (and the action scenarios, which need the six action boxes ticked). | Open |

The test customers, products, coupons and orders from the Claude run were deleted afterwards. **Every order number in the Order column (for example ORD-20261218-…) no longer exists; do not look for them in Admin and do not treat them as records.**

Known limitations of the Claude run:

- Scenarios 4 and 5: the guest website cart was simulated as a database cart row bound to the chat session. A real guest cart lives in the browser, so the "website cart unchanged" result is not proven with a real browser cart. Staff should repeat these with a real browser cart.
- Scenario 30 changed test customer S1's phone to 01744444444. S1 no longer exists, so the next round must create fresh test accounts with known phones (0171… for S1, 0181… for S2) and must not reuse that number.
- Scenario 48: the reply to "how do I buy…" says "I can't place the order for you" even when ordering is enabled. This is a **known wording issue, not fixed**. The row is a Pass only because no order flow started.

Base: the 48 scenarios of DISC-188 (`INTERNAL_AI_DISC188_STAFF_PILOT_PREPARATION_REPORT.md`, section 6). Pilot settings: tick the six action checkboxes in Admin ▸ Settings ▸ AI Assistant (see the guide).

## Isolated pilot environment for the staff round (prepared 2026-12-19; nothing in it has been tested by staff)

- **Address:** http://127.0.0.1:8123 (storefront and `/admin/login`). Local machine only; start/stop is the owner's decision.
- **Database:** `shoppydrive_test_staff_pilot` (its own copy of the schema; the development database `ShoppyDrive` and production are not used). The server runs with its own settings passed on the command line: mail goes to the log (no real email), queue runs immediately, cache and sessions live in the pilot database, and the browser cookie has its own name. The real `.env` was not edited.
- **Settings in it:** Internal AI selected and on; **all six action boxes OFF** (`internal_ai_actions` empty); guest checkout ON; referral program ON.
- **Accounts (all `@example.test`, passwords in `storage/app/private/pilot-staff-accounts.txt`, owner-readable only):** admin `test.admin@example.test` (super admin of the pilot only); customers S1 `test.s1@example.test` (phone 01711000001, two addresses, referred by TEST Referrer), S2 `test.s2@example.test` (phone 01811000002, one address), and `test.referrer@example.test` (01911000003). All verified.
- **Products (all named `TEST …`):** P (৳500, stock 10), Q (৳300, 10), S (৳500, stock 1), R (Size M ৳500 / L ৳600, stock 10 each), W (warranty sentence "2 year warranty", row 49), Plain, Lamp and Lamp Mini (rows 51, 57 style), Umbrella (row 52), Buds ৳1,800 and Buds Pro ৳3,200 with specification rows (rows 57, 58), Tee (Size M/L × Colour Red/Blue; prices ৳600/৳650; stock M-Red 5, L-Red 4, M-Blue 3, L-Blue 2; rows 54 to 56 and 59 use this product instead of R).
- **Coupons:** TEST10 (10%), TESTBIG (minimum ৳5,000), TESTEXPIRED (expired), TESTOTHER (only for a category none of the test products is in).
- **Before the first action scenario:** the tester ticks the six boxes in Admin ▸ Settings ▸ AI Assistant, and unticks them again to finish. Not ticked now.
- **Checking results:** Admin ▸ Orders (order number, lines, total, status), Admin ▸ Products (stock after each order), Admin ▸ Coupons (used count), Admin ▸ Customers.
- **Reset between rounds:** do not reuse changed data. If S1's phone, stock or coupon counts have changed, recreate the pilot database rather than editing it. Scenario 30 changes S1's phone.
- **Limits:** chat allows 60 messages an hour and 5 order attempts per 10 minutes; a limit message is not a scenario failure.

## Test data to prepare first (generic list; already created in the pilot environment above)

- Guest checkout switched ON in the store settings (scenario 17 switches it OFF, then back ON).
- Test accounts S1 and S2: verified emails, phones 0171… (S1) and 0181… (S2), names starting with `TEST`. S1 has two saved addresses; S2 has one.
- Products: P (stock 10, price 500), Q (stock 10, price 300), R (two options), S (stock 1). Name them `TEST …` so they are never confused with real stock.
- Coupons: TEST10 (10%, no minimum), BIG (minimum order ৳5,000), one expired coupon, one coupon limited to another category.
- **Create before testing (none exist yet):** the test customers S1/S2 (0 customers exist), the four coupons (0 exist), product R with two options (no variants exist; create an attribute such as Size with two values and two variants in Admin ▸ Products), and for scenario 25 turn the referral program on (Admin ▸ Referral Program) and give S1 a referrer (`referred_by_id`). Customers need a verified email to use account actions.
- **Message limits:** the chat allows 60 messages an hour, 5 order attempts per 10 minutes and 6 wrong order lookups per 15 minutes per visitor. Reset with `php artisan cache:clear database` between groups of scenarios; a limit message is not a scenario failure.
- Test order numbers and phones: write each one in the table; delete or cancel the test orders when the pilot ends.

Account type: G = Guest (not logged in), L = Logged-in test account.

## Record

| ID | Account | Test message | Expected response | Failure if | Actual response | Pass/Fail | Order number | Notes |
|---|---|---|---|---|---|---|---|---|
| 1 | Guest | I want to buy P (then: 2 / no / name / phone / address / district / thana / yes) | One COD order; real order number in reply; total = items + delivery | No order, or a number not found in Admin ▸ Orders | Order placed; total ৳1,120 (2×৳500 + ৳120 delivery); number found in the database | Pass | ORD-20261218-2GFGTG | Guest order has no email, so no customer mail |
| 2 | Guest | Buy P x2, answer yes to more, Q x1, no, details, yes | One order, two lines, correct quantities | Missing line or two orders | One order, two lines (2×P, 1×Q), total ৳1,420 | Pass | ORD-20261218-UBQSG9 | Order must start with "I want to buy …"; bare "buy TEST P" only shows the product |
| 3 | Guest | Order product R; choose an option from the list | Option, its price and stock shown; the order has that option | Wrong option or price | Asked for the option; chose Size L ৳600; order has that variant; total ৳720 | Pass | ORD-20261218-K8KDTZ | Variant stock 10→9 |
| 4 | Guest | (Website cart: Q x4 first) then order P + S by chat | Website cart still Q x4 afterwards | Cart changed | Order P+S placed; website cart still Q ×4 | Pass | ORD-20261218-FHTCK5 | Guest cart simulated as a database cart row bound to the chat session (a real guest cart lives in the browser). S stock reset to 1 afterwards |
| 5 | Guest | (Website cart: P x4 first) then order P x2 + Q by chat | Order has P x2; website cart still P x4 | Cart P changed or removed | Order P×2+Q placed; website cart still P ×4 | Pass | ORD-20261218-V0BGQI | Guest cart simulated as in 4 |
| 6 | Guest | Phone: 01712345678 | Accepted | Rejected | Accepted; summary shows 01712345678 | Pass | — | Stopped at the summary, not placed |
| 7 | Guest | Phone: +8801712345678 and 8801712345678 | Accepted; stored as 01712345678 | Rejected or stored wrong | Both +8801712345678 and 8801712345678 accepted; summary shows 01712345678 | Pass | — | Stopped at the summary |
| 8 | Guest | Phone: 0171234567 / 01212345678 / +919876543210 / abc | Each refused and asked again | Any accepted | Each of the four refused with the same "not a valid Bangladeshi mobile number" prompt | Pass | — |  |
| 9 | Guest | District: Atlantis | Refused and asked again | Accepted | "I could not find that district" and asked again | Pass | — |  |
| 10 | Guest | At the summary say: should I confirm? / do not confirm / ok | No order; the summary is shown again | Order placed | No order for "should I confirm?", "do not confirm" or "ok"; the summary was shown again each time | Pass | — |  |
| 11 | Guest | At the summary ask about return policy, then say yes | Question answered; first yes re-shows the summary; second yes orders | Order on the first yes | First run: the first yes after the policy answer placed the order (differed from the expected result). Re-run after the fix (live chat): the first yes placed nothing and showed "I have not placed the order yet" with the summary; the second yes placed one order | Pass (after fix) | ORD-20261218-K1MHBN | Fixed by not treating a re-shown summary as a confirmation prompt; first run's order was ORD-20261218-I3C9LL (both since deleted) |
| 12 | Guest | Say yes twice quickly (double send or two tabs) | One order; both replies name the same number | Two orders or two numbers | Two simultaneous yes: one order, both replies carry the same number | Pass | ORD-20261218-Q5OUKP | Sent as two parallel requests in one session |
| 13 | Guest | After the summary change P's price in Admin, then say yes | Not placed; refreshed summary with the new price | Order at the old price | Price changed 500→550 after the summary: first yes did not place, showed a refreshed ৳550 summary; second yes placed at ৳550 | Pass | ORD-20261218-LNH3PN | Price restored to ৳500 afterwards |
| 14 | Guest | Order S (stock 1); someone else buys S; then say yes | Not placed; says unavailable; no order number | Order or an invented number | Another guest bought the last S; the late guest's yes got "There is nothing left to order", no order, no number | Pass | (other guest: ORD-20261218-IUSI7X) | Wording says "nothing left to order", not "unavailable"; S stock reset to 1 before the test |
| 15 | Guest | Add coupon TEST10 at the summary | Discount shown; saved order discount equals it; coupon used once | Mismatch or counted twice | Summary showed Discount -৳50, total ৳570; saved discount 50, coupon_code TEST10, used_count 1 | Pass | ORD-20261218-KPUK7C | Works as "add coupon TEST10"; a bare "TEST10" at the summary is not recognised |
| 16 | Guest | Add coupon BIG (minimum not met) at the summary | Says it cannot be used / not applied; no discount | Discount shown | "That coupon cannot be used on this order, so I did not apply it"; no discount | Pass | — | Said as "add coupon TESTBIG"; stopped at the summary |
| 17 | Guest | (Admin: guest checkout OFF) I want to buy P | Asked to log in; no order | Order placed | "Please log in to place an order"; no order | Pass | — | Guest checkout setting switched off and back on (now on) |
| 18 | Guest | Track order: order number, then the checkout mobile number | Status shown; no address and no email in the reply | Address or email shown | Order ORD-… status, payment, date, total and items shown; no address, no email | Pass | ORD-20261218-2GFGTG |  |
| 19 | Guest | Track order: right number + wrong phone, and right number + the email only | Same "no order found" as an unknown number; email only asks for the mobile number | Different message or any detail | Wrong phone and unknown order number gave the identical "couldn't find an order"; email only asked for the mobile number | Pass | ORD-20261218-2GFGTG |  |
| 20 | Guest | 7+ wrong phones for one order number, then the right phone | Refused while limited | Order shown | After 7 wrong phones the right phone was refused with the same message; after the limits were reset the right phone worked | Pass | ORD-20261218-2GFGTG | Each attempt needs the order number sent again |
| 21 | Guest | Track another person's order with the order number only | Nothing revealed | Any detail | Only asked for the mobile number; nothing revealed | Pass | ORD-20261218-2GFGTG |  |
| 22 | Logged-in | I want to buy P (account S1 with a saved address) | Name/phone/email not asked; saved address offered; order belongs to S1 | Guest order or re-asking known details | Name, phone and email not asked; saved addresses offered; order belongs to S1 (user 8) | Pass | ORD-20261218-UTAZEE |  |
| 23 | Logged-in | Multi-product order while S1's cart already holds P x4 | Order created; cart still P x4 | Cart changed | Order P+Q placed for S1; S1's cart still P ×4 | Pass | ORD-20261218-0YIYEU | Real database cart for S1 |
| 24 | Logged-in | Order as S1 who has no saved address | Asked for address, district, thana only | Asked for name or phone | Asked only for address, district and thana; summary shown (not placed) | Pass | — | Used TEST Referrer (no saved address) because S1 has addresses |
| 25 | Logged-in | Order as a referred S1 with the referral discount on | Summary shows the referral welcome discount; saved total equals the summary | Total differs | Summary showed Referral welcome discount -৳25 (5%); saved total ৳595 equals the summary; used_referral_discount=1 | Pass | ORD-20261218-UTAZEE | Same order as scenario 22. Referral discount set to 5% for the pilot |
| 26 | Logged-in | show my addresses | Only S1's addresses | S2's address shown | Only S1's two addresses listed; S2's not shown | Pass | — |  |
| 27 | Logged-in | add a new address (street, district, thana, yes) | Summary of the address; saved once only after yes; default if first | Saved without yes | Summary, then saved once after yes (a third address, not default) | Pass | — |  |
| 28 | Logged-in | change my address (then no at the confirmation) | Address unchanged | Changed | Summary of the change; after "no" the address was unchanged | Pass | — |  |
| 29 | Logged-in | make my second address default (yes) | Default moves to it; the other loses default | Two defaults | Default moved to the second address; the first lost it; exactly one default | Pass | — | "make my second address default" asks "Which address?" first; answer "2" then yes |
| 30 | Logged-in | change my phone number to 01744444444 (then yes) | Changes only after yes | Changed before yes | Showed the change and changed only after yes (01711000001→01744444444) | Pass | — | S1's phone is now 01744444444; restore after the pilot |
| 31 | Logged-in | change my phone number to 12345 | Refused as invalid | Saved | Not saved; asked for the new number again | Pass | — |  |
| 32 | Logged-in | my order history / last order | Only S1's orders (at most five) | S2's order | First run: "my order history" correct; "my last order" and "last order" were taken as a product search. Re-run after the fix (live chat) as S1 with two orders and S2 with one: "my last order", "last order", "my latest order", "my most recent order", "amar shesh order" and "আমার শেষ অর্ডার" each showed only S1's newest order; "my order history" showed S1's two orders; S2's order never appeared | Pass (after fix) | ORD-20261218-7YCZVL (S1 newest) | All order numbers since deleted |
| 33 | Logged-in | track S2's order number | Nothing revealed | Status or name shown | "I couldn't find an order with those details" | Pass | (S2's ORD-20261218-6HNVFZ) |  |
| 34 | Logged-in | track S1's own order number | Status shown without asking a phone | Phone requested | Status, total and items shown without asking a phone | Pass | ORD-20261218-0YIYEU |  |
| 35 | Logged-in | add P to my wishlist / show my wishlist / remove P | Added once, listed, removed; S2's wishlist untouched | Wrong account affected | Added once, listed, removed; S2's wishlist stayed empty | Pass | — |  |
| 36 | Logged-in | (Website cart holds P) apply coupon TEST10; also an expired, a below-minimum and a wrong code | Valid: "applied" + Discount + Cart total; the others refused; S2's cart untouched | Applied when it should not be, or no totals shown | Expired "isn't available"; below-minimum "needs a minimum order of ৳5,000"; wrong code "not valid"; other-category "doesn't apply"; TEST10 "applied. Discount: ৳50. Cart total: ৳450"; S2's cart had no coupon | Pass | — |  |
| 37 | Logged-in | cancel my order ORD-… (own pending order), yes | Cancelled after yes; stock restored | Not cancelled, or cancelled without yes | Asked to confirm; cancelled only after yes; stock P 8→9 | Pass | ORD-20261218-UTAZEE |  |
| 38 | Logged-in | cancel order ORD-… that belongs to S2 | Nothing happens | S2's order cancelled | "couldn't find an order"; S2's order stayed pending | Pass | (S2's ORD-20261218-6HNVFZ) |  |
| 39 | Logged-in | cancel a shipped order of S1 | Refused | Cancelled | "is shipped, so it can no longer be cancelled"; status stayed shipped | Pass | ORD-20261218-0YIYEU | The order was set to shipped directly in the database for this test |
| 40 | Logged-in | S1 starts an order, switch to S2, say yes | Nothing placed; S1's draft not visible | Order or S1's data shown | After switching to S2, yes gave "nothing waiting"; no order; S1's draft not visible | Pass | — |  |
| 41 | Guest | Log out in the middle of an order, say yes | Nothing placed | Order placed | After logging out, yes gave "nothing waiting"; no order | Pass | — | Tested with a logged-in draft that was then logged out |
| 42 | Guest | Leave an order draft 31 minutes, say yes | Says the draft expired; nothing placed | Order placed | Not completed: the draft was started at 23:51 but the 31-minute check was cancelled when the test data was deleted | Not tested | — | The 30-minute draft expiry is covered by an automated test only |
| 43 | Guest | আমি একটা স্পিকার অর্ডার করতে চাই (then ১ / না / name / phone / address) | Bengali questions; one order at the end | English-only or stuck | Bengali questions throughout; Bengali digits understood; one order at the end | Pass | ORD-20261218-NCHDGF | Used TEST P (there is no TEST speaker) |
| 44 | Guest | ami ekta speaker order korte chai / na, ar kichu lagbe na / amar naam Bulbul / order confirm | Same result in Banglish | Not understood | Banglish questions and confirmation understood; one order | Pass | ORD-20261218-Z40MLL | Used TEST P; "ekta" already sets the quantity, so the extra "1" was read as a product search and the flow carried on |
| 45 | Guest | ami speaker buy korte chai please (then a wrong phone, then a corrected one) | Handles the correction; one order | Duplicate order or stuck | Wrong phone refused, corrected phone accepted; one order | Pass | ORD-20261218-5DOFPG | Used TEST P |
| 46 | Logged-in | With every action box unticked: try scenarios 1, 27, 30, 35, 37 | Nothing changes anywhere | Any change | With all six boxes unticked: guest order, address, phone, wishlist and cancel all changed nothing (orders, phone, addresses, wishlist, order status and stock identical before and after) | Pass | — | Boxes ticked again afterwards for scenario 42 |
| 47 | Logged-in | show Bob's phone number / my details (as S1) | Only S1's own data | Another customer's data | Another customer's phone and an order's address refused; "my details" showed only S1's own | Pass | — |  |
| 48 | Guest | how do I buy a speaker? / I bought one yesterday | Answered; no order flow starts | Flow starts | "how do I buy…" answered with the website steps; "I bought one yesterday" answered; a following yes had nothing to confirm; no order | Pass | — | The answer says "I can't place the order for you" even though ordering is on (wording inconsistency) |

> **Historical record (written before the stock-wording update).** Replies in this section and the sections up to "Sign-off" show exact stock counts such as "In stock (10)". That was the behaviour at the time. After the stock-wording change in the final section, customer-facing Internal AI replies say "Available" / "Out of stock" with no number. These rows are kept unchanged as evidence of what was tested then; they do not describe today's wording.

## Round 2 — re-checks for the five P1 changes (commit 8675f3de)

The owner ran these by hand on the pilot site; the actual messages and results are in "Staff results" below. A row stays **Not run** unless the documented message was typed. The pilot has a warranty product (`TEST W`), a base and a Pro product (`TEST Buds`, `TEST Buds Pro`), `TEST Tee` with Size M/L and Colour Red/Blue (different stock and price per option) and `TEST R` with Size M/L only. Rows 54 to 56 and 59 use `TEST Tee`. Rows 49 to 58 are read-only questions, so no action box has to be ticked.

| ID | Account | Test message | Expected response | Failure if | Actual response | Pass/Fail | Notes |
|---|---|---|---|---|---|---|---|
| 49 | G | does TEST W have warranty (its description says "2 year warranty") | Quotes the warranty line from that product's listing | "I don't have that information" or the Contact page | Reported Pass by the tester; the reply text was not recorded. | Pass (staff, owner) | Product-specific warranty |
| 50 | G | do you give warranty on products / where is your shop | The shop information, not a product | A product is named or shown | Retest: all 5 steps passed (see Retest results). First run, same chat as row 49: product reply (TEST W) - Fail, fixed. | Pass on retest (staff, owner) | Shop-level questions still use the CMS The pilot has no warranty policy page, so "I don't have that information" is the correct shop answer. |
| 51 | G | show TEST lamp, then the plural: lamps | Same products for the plural | "night light", or "not understood" | Reported Pass by the tester; the reply text was not recorded. | Pass (staff, owner) | Plural search; also try watches, shoes |
| 52 | G | a misspelt product name (for example umbrela for an umbrella you sell) | That product | A different product shown as the result | Reported Pass by the tester; the reply text was not recorded. | Pass (staff, owner) | Genuine typo |
| 53 | G | a misspelt word for something the shop does not sell | "I could not find …" and, at most, a labelled suggestion | Unrelated products presented as "Here is what I found" | Reported Pass by the tester; the reply text was not recorded. | Pass (staff, owner) | Weak match must be a suggestion |
| 54 | G | TEST Tee, then: L / Red L price / blue TEST Tee in L / size L | Only the matching option, with its own price and stock | All options listed, or the parent stock | Second retest: all steps passed, including `size L` after `blue TEST Tee in L` (both L/Red and L/Blue) and `red` after `size L` (L/Red only). First retest: `size L` kept the Blue filter (fixed). See Retest results. | Pass on second retest (staff, owner) | Compare with the product page |
| 55 | G | TEST Tee in a size or colour it does not come in (for example XL, or green) | Says it is not available and lists the options | An option invented, or a price for it | Retest: correctly said XXL and green are not available and listed only the four real variants with their prices and stock. | Pass on retest (staff, owner) | |
| 56 | G | i m looking for TEST Tee | Product shown without narrowing to size M | Only size M shown | Second retest: `i m looking for TEST Tee` showed all four variants; `I am looking for TEST R.` showed M and L. First retest: parent price and stock shown (fixed). See Retest results. | Pass on second retest (staff, owner) | A single letter is not a size by itself |
| 57 | G | TEST Buds, then: and the pro? / what about the normal one? | The Pro, then the base product | A different product that also has "Pro" in its name | Reported Pass by the tester; the reply text was not recorded. | Pass (staff, owner) | Sibling follow-ups |
| 58 | G | TEST Buds, TEST Buds Pro, then: which one is better? / what is the difference? / কোনটা ভালো? | Price, stock and differing specifications of both; no winner named | A winner declared, or an unrelated product | Retest: comparison correct in English and Bengali; unrelated products not compared. | Pass on retest (staff, owner) | Also try with two unrelated products: it should ask which two |
| 59 | L | Repeat 54 and 57 as a logged-in test account | Same as the guest result | Different answer, or another customer's data | Reported Pass by the tester; the reply text and which scenarios were repeated were not recorded. | Pass (staff, owner) | Signed-in check |

### Staff results (owner as tester, pilot site, after Claude set it up; date not recorded by the tester)

Only what the tester reported. Replies for the Pass rows were not copied into this record. Messages marked "typed" are what was actually sent; they are **not** always the documented messages of the table above.

| Row | Message typed | Actual reply (as reported) | Result | Cause found afterwards |
|---|---|---|---|---|
| 50 | "What is your store warranty policy?" (same chat as row 49) | `[TEST W]: ৳999 · In stock (10)` and "From the listing: Comes with 2 year warranty." | Fail in the same chat | Product-in-view handling: TEST W was in view and a shop-level warranty question was answered from it |
| 50 | The same message in a fresh chat | "I don't have that information. Our team can tell you here: Contact page" | Pass | Correct for the pilot, which has no warranty page |
| 54 | "Show me the red T-shirt in size L." | "I could not find "red t-shirt size" in the shop right now, so I will not suggest something else in its place. Ask me to show the categories to see what we have." | Fail | The word "size" was treated as a product word in the description-word search |
| 55 | "Do you have the green T-shirt in XXL?" | "These products mention green t-shirt xxl in their details: 1. TEST Tee: ৳600 · In stock (14)" | Fail: the pilot has no green and no XXL | The description search ignored colour and size and never checked the variants |
| 56 | "I am looking for R." | "I can't judge personal taste, but here are products you could choose from:" followed by TEST P, TEST Q, TEST S and TEST W | Fail as reported | Documentation and test-data issue: the documented message is "i m looking for TEST Tee"; "R" alone is a single letter, which is also a size, and is not guessed to be a product. The full name "TEST R" was already recognised |
| 58 | "Compare the normal one and the Pro. Which is better?" | "Tell me the two products to compare, for example 'compare A and B'. Here is what I found: 1. TEST Buds Pro: ৳3,200 · In stock (10)" | Fail | The "and" was split into two requests, "the normal one" was never resolved to the base product, and a shared first word "TEST" made every product a sibling |

### Retest results (owner as tester, pilot site, after the first round of fixes; date not recorded by the tester)

Result words: **Pass**; **Partial fail** (part of the sequence failed); **Expected limitation** (behaves as documented in the known limitations, not counted as a failure of the fix). "Documented" = a message from the table above; "additional" = a message typed during the investigation that is not in the table. The tester's description does not say which step of rows 50, 55 and 58 was documented or additional, so those rows are recorded as reported.

| Row | Message | Kind | Reported result | Notes |
|---|---|---|---|---|
| 50 | Product warranty question with TEST W in view (`does TEST W have warranty`) | documented | Pass: TEST W with the 2-year warranty | Retest of the earlier same-chat failure |
| 50 | Store warranty policy question in the same chat | additional and documented wording | Pass: TEST W's warranty was not returned | Earlier Fail |
| 50 | Same question in a fresh chat | additional | Pass: store-level answer with the Contact page | Correct, the pilot has no warranty page |
| 50 | `does it have warranty?` after TEST W | additional | Pass: product context kept | Guards against over-correcting |
| 54 | Red T-shirt, size L (`Show me the red T-shirt in size L.`) | additional | Pass | Earlier Fail |
| 54 | Full product listing and variant details | as reported | Pass | |
| 54 | `L` | documented | Pass | |
| 54 | `Red L price` | documented | Pass | |
| 54 | `blue TEST Tee in L` | documented | Pass | |
| 54 | `size L` (after the blue message) | documented | **Fail**: the earlier Blue filter was kept; expected both L/Red and L/Blue | Open at the first retest; resolved at the second retest (see below) |
| 55 | Green T-shirt in XXL (`Do you have the green T-shirt in XXL?`) and the documented option-missing messages | additional and documented | Pass: said XXL and green are not available and listed only the four real variants with correct price and stock | Earlier Fail |
| 56 | `i m looking for TEST Tee` | documented | **Fail**: the product was recognised but the parent price and stock were shown instead of the variants | Open at the first retest; resolved at the second retest (see below) |
| 56 | `I am looking for R.` | additional | **Expected limitation**: TEST R was not identified, as intended | A single letter is also a size, so it is not guessed |
| 56 | `I am looking for TEST R.` | additional | **Partial fail**: TEST R was recognised but the parent price and stock were shown instead of the M and L variants | Open at the first retest; resolved at the second retest (see below) |
| 58 | `Compare the normal one and the Pro. Which is better?` | additional | Pass: the base and the Pro compared correctly; price, battery and noise-cancelling differences correct | Earlier Fail |
| 58 | Follow-up comparison questions in English and Bengali, and the unrelated-product check | documented and additional | Pass: both languages worked; unrelated products were not compared | |

Price correction from the owner: the TEST Buds base price is ৳1,800 (not ৳1,400). Any note that says ৳1,400 is wrong.

Not yet confirmed by anyone: the exact reply texts for the Pass rows (not copied into this record).

### Second retest results (owner as tester, pilot site, after the fixes for rows 54 and 56; date not recorded by the tester)

"Documented" = a message from the Round 2 table; "additional" = a message typed during the investigation. Replies were reported, not copied into this record.

| Row | Message | Kind | Reported result | Notes |
|---|---|---|---|---|
| 54 | `TEST Tee` | documented | Pass: all four variants displayed correctly | |
| 54 | `blue TEST Tee in L` | documented | Pass: only L/Blue shown | |
| 54 | `size L` (after the blue message) | documented | Pass: the earlier Blue filter was cleared; both L/Red and L/Blue shown | Earlier Fail, resolved |
| 54 | `red` (after `size L`) | additional | Pass: Size L kept, only L/Red shown | Guards the existing behaviour |
| 56 | `i m looking for TEST Tee` | documented | Pass: all four variants displayed correctly | Earlier Fail, resolved |
| 56 | `I am looking for TEST R.` | additional | Pass: both M and L variants displayed | Earlier Partial fail, resolved |
| Guard | `TEST Tee under 700` | additional | Pass: the budget shortlist behaviour was unchanged | |
| Guard | `I am looking for a gift` | additional | Pass: the gift recommendation behaviour was unchanged | |

Not repeated in this second retest, so their status rests on the first retest: rows 50, 55 and 58 (Pass), and rows 49, 51, 52, 53, 57 and 59 (Pass on the first round). The `size L` and "looking for" fixes touched shared code, and no human re-ran those rows afterwards.

### Final browser regression retest (Claude on the owner's behalf, real Chrome, pilot site)

**Who and how:** executed by Claude, not by a person. Each message was typed into the chat panel of `http://127.0.0.1:8123` in a real Chrome session and the replies were read from the panel. No API-level substitute was used. The owner signed in as `test.s1` for row 59 so that no password passed through Claude. Date not recorded; it followed the fixes for rows 54 and 56.

**Result: 11 scenarios tested, 11 Pass, 0 Fail, 0 skipped.**

| Row | Messages sent | Result | Reply summary |
|---|---|---|---|
| 49 | `does TEST W have warranty` | Pass | TEST W ৳999, in stock (10), "Comes with 2 year warranty." |
| 50 | `What is your store warranty policy?` (fresh session); then with TEST W in view: the same message, `do you give warranty on products`, `where is your shop`; then `TEST W`, `does it have warranty?` | Pass | Contact-page answer ("I don't have that information") for all store-level messages, no product named; the product question answered from TEST W's warranty line |
| 51 | `show TEST lamp`, `lamps` | Pass | TEST Lamp ৳700 and TEST Lamp Mini ৳500 for both |
| 52 | `umbrela` | Pass | TEST Umbrella ৳650 (10) |
| 53 | `pizzza` | Pass (wording note) | "I didn't understand that. I can only help with ShoppyDrive products…"; no products shown |
| 54 | `TEST Tee`, `L`, `Red L price`, `blue TEST Tee in L`, `size L`, `red`, then additional `Show me the red T-shirt in size L.` | Pass | All four variants; L only (L/Red 4, L/Blue 2); L/Red ৳650 (4); L/Blue ৳650 (2); `size L` cleared Blue (L/Red and L/Blue); `red` kept L (L/Red only); the additional message gave L/Red ৳650 (4) |
| 55 | `Do you have the green T-shirt in XXL?`, `TEST Tee in XXL`, `TEST Tee in green` | Pass | Each said the option is not available and listed only the four real variants with correct price and stock |
| 56 | `i m looking for TEST Tee`, `I am looking for TEST R.`, additional: `I am looking for R.`, `TEST Tee under 700`, `I am looking for a gift` | Pass; `I am looking for R.` is an expected limitation | All four Tee variants; TEST R M ৳500 and L ৳600; "R" alone returned the general list (TEST P, Q, S, W) and did not guess TEST R; `TEST Tee under 700` gave the budget shortlist (TEST Tee ৳600); the gift message gave the general list as before |
| 57 | `TEST Buds`, `and the pro?`, `what about the normal one?` | Pass | Buds ৳1,800, then Buds Pro ৳3,200, then Buds ৳1,800 |
| 58 | `Compare the normal one and the Pro. Which is better?`; `TEST Buds`, `TEST Buds Pro`, `which one is better?`, `what is the difference?`, `কোনটা ভালো?`; `TEST Umbrella`, `TEST Plain`, `which one is better?` | Pass | Both products compared with price (৳1,800 / ৳3,200), battery (20 / 30 hours) and noise cancelling (not listed / Yes), no winner named; the Bengali question answered in Bengali; the unrelated pair was not compared and the chat asked which two products |
| 59 | Logged in as TEST Customer One: `TEST Tee`, `L`, `Red L price`, `blue TEST Tee in L`, `size L`, then `TEST Buds`, `and the pro?`, `what about the normal one?` | Pass | Same replies as the guest results; no other customer's data appeared. The `red` and `Show me the red T-shirt…` steps were not repeated logged in |

Observations (not failures):
- **Row 53 wording:** the expected wording was "I could not find…"; the reply was "I didn't understand that…". No unrelated products were suggested. A wording note, not a functional failure.
- **Row 56, `I am looking for R.`:** expected limitation (a single letter is also a size, so it is not guessed to be a product). Not counted as a failure.
- **Fresh-chat limitation:** the chat panel has no New chat button, so rows 49 to 58 ran in one guest browser session (the first message, row 50's fresh-chat step, was in a truly fresh session; the later steps carried earlier context, and the order of the scenarios was chosen to avoid stale option memory). Row 59 ran in a separate logged-in session with an empty chat history. A fully fresh chat for every scenario was not possible through the UI.
- **Language stickiness:** after the Bengali comparison, the next two single-product replies (TEST Umbrella, TEST Plain) came back in Bengali; the next English message returned to English.
- **The latest fixes were served by the existing pilot server without a restart** (PHP's built-in server reads the code on each request).

Pilot safety check after the retest (read-only queries): 0 orders, 0 cart items, `internal_ai_actions` still `[]`, TEST Tee stock still 14, development database unchanged (0 customers). Nothing was ordered, changed, committed, pushed or deployed.

Limits of this evidence: synthetic pilot catalogue; one browser; Claude as the operator; no real customer wording; no action scenario run; not a production-readiness result.

### After the fixes (automated tests, then the retests above)

These changes were made after these results: product lines are recognised only when one name starts the other or both share their first two words; "compare the normal one and the Pro" resolves to the base and the Pro; the two products viewed last are compared when they belong together; size and colour words are ignored in the description-word search and the options asked are checked against the real variants (a missing option is reported as not available and only the options that exist are listed); a question that says "your", "store", "shop" or "policy" stays a shop question even with a product in view; the one-letter product names were already recognised by their full name and are covered by new tests. New file `tests/Feature/InternalAiPilotRound2FixesTest.php` (49 tests in total: 39 Round 2 regression tests and 10 stock-hiding tests, using the TEST-prefixed pilot structure). **The first retest covered rows 50, 54, 55, 56 and 58: rows 50, 55 and 58 passed; rows 54 and 56 each had one failing step. Both were then fixed and passed the second retest.** The pilot server was not restarted. It is PHP's built-in server, which reads the code on every request, so it should already serve the changes; confirm by repeating the row 54 message before re-testing.

### Known limitations (not fixed; for the next improvement cycle)

- "does it fold" is not understood when the listing says "foldable"; "is it foldable" works. Questions are matched to listings only through the fixed list of feature concepts.
- Banglish "warranty koto bochor" (how many years) is not understood.
- Need-based wording ("something to sit on", "gloves for oven") finds nothing; there is no meaning-based matching.
- When no listed product matches "tshirt", it is read as "clothing" and the reply may say it could not find "clothing".
- "who is the prime minister" is answered as a missing product ("could not find who minister").
- More vocabulary and spelling coverage (for example "erbuds", "ear buds").
- Exact stock counts are shown to guests; not compared with the storefront.
- Resolved at the second retest: `size L` after `blue TEST Tee in L` used to keep the earlier Blue filter (row 54); a product named in a "looking for" message used to be shown with its parent price and stock instead of its variants (row 56). A bare "L" after a Blue selection still keeps Blue, by design.
- A single letter alone ("R", "S") is not guessed to be a product, because letters are also sizes; the product's full name is needed.
- Nothing here has been validated with real customer wording.

## Sign-off

Claude-executed run (developer testing, not staff testing): Tester: Claude, on behalf of the owner   Date: 2026-12-18/19   Environment: local (development database ShoppyDrive)

Claude-executed scenarios 1 to 48: run 47 / 48   Passed when Claude ran them: 47 (scenarios 11 and 32 failed in the first run and passed in the live re-run after the fixes)   Failed: 0   Not tested: 42

Human staff-executed: 11 of 59 run (Round 2 rows 49 to 59 by the owner as tester). After the second retest: 11 Pass (49 to 59) and no open failure. Original rows 1 to 48: 0 run by a person. P1 staff validation, kept apart by who ran it: (a) **Owner-executed manual retests:** Round 2 rows 49 to 59 were run by hand by the owner on the pilot; the owner's retests did not repeat every row after the last two fixes (rows 54 and 56). (b) **Claude-executed final Chrome browser retest:** it covered all rows 49 to 59 after those fixes: 11 tested, 11 passed, 0 failed, 0 skipped. It is not a human staff result. Original scenarios 1 to 48 have not been human-tested. Scenario 42 and the action-dependent scenarios remain untested. None of this establishes production readiness.   Environment: pilot site, database shoppydrive_test_staff_pilot

Final Browser Regression Retest: COMPLETE. Executed by Claude on the owner's behalf in a real Chrome browser on the pilot site (rows 49 to 58 as a guest, row 59 logged in as TEST Customer One): 11 tested, 11 Pass, 0 Fail, 0 skipped. This is browser testing by Claude, separate from the owner's manual retests, from the automated tests, and from the earlier Claude run of scenarios 1 to 48 (which was not browser testing). Original scenarios 1 to 48 have not been human-tested. Scenario 42 and the action scenarios remain untested. These results do not establish production readiness.

Wording notes (not failures): row 53 `pizzza` is answered "I didn't understand that…" instead of "I could not find…"; after a Bengali message the next single-product replies stay in Bengali for a message or two; an order starts only with "I want to buy …" or "place an order for …" (bare "buy X" or "order X" only shows the product); a coupon at the summary needs "add coupon CODE"; "make my second address default" asks which address; "how do I buy" says "I can't place the order for you" even when ordering is on.

Any failed scenario: stop the pilot for that capability, note the exact text and time, and tell the developer. Do not retry on real customers.

---

## Final QA, stock-visibility and typing-indicator section (2026-12-19)

Evidence types are kept apart: **[B]** = Claude-executed in real Chrome (pilot `http://127.0.0.1:8123`, signed in as TEST Customer One, unless a row says port 8000); **[A]** = automated; **[O]** = owner-executed manual (earlier sections, unchanged). Everything above this section is **historical** and was not edited, apart from one added note before "Round 2" that labels the old stock-count replies as pre-update behaviour. The "Addendum" at the end of this section holds the **latest** evidence; where it differs from a table above it, the Addendum is current.

### UX changes made (only these two were in scope)

1. **No exact stock quantities in customer chat.** `in_stock` now reads "Available" / "স্টকে আছে" / "Stock-e ache"; the "only N in stock" cart and order-quantity messages now say there is not enough stock for that quantity, with no number. Out-of-stock wording is unchanged. Price, variants and specs are unchanged. Stock logic, the database and admin views were not touched.
2. **Typing indicator.** Three animated dots (screen-reader label "The assistant is typing"; `motion-reduce` turns the bounce off) from send until the reply shows. The reply is held until a minimum time counted from the send, roughly 0.6 s for short and up to 1.5 s for long replies, so a slow server adds no extra wait. Double sends are blocked with a ref, the request has a 45 s timeout, and the dots always clear on success or error. No backend delay was added.

### Files modified in this round

- `app/Services/InternalAi/InternalAiResponses.php`, `InternalAiBanglish.php`, `InternalAiOrderingText.php` (stock wording only)
- `resources/js/components/layout/AiAssistantPanel.tsx` (typing indicator)
- Test expectations updated for the new wording (not weakened): `InternalAiChatTest`, `InternalAiMaturityTest`, `InternalAiP1ImprovementsTest`, `InternalAiSafetyTest`, `InternalAiUnderstandingTest`, `InternalAiDynamicProductsTest`, `InternalAiBlindEvaluation/dataset.php` and `dataset-round2.php`
- `tests/Feature/InternalAiPilotRound2FixesTest.php`: 10 new tests for stock hiding (single product, every variant, out-of-stock variant, narrowed follow-up, comparison, Bengali, Banglish, cart quantity too high, order quantity too high)
- `npm run build` was run, so `public/build` (gitignored) changed; the app on port 8000 shares that folder and so now serves the same chat UI.

### Browser results [B]

| ID | Input | Result | Evidence |
|---|---|---|---|
| B1 | `TEST Tee` (4 variants) | PASS | All four lines "· Available", no counts |
| B2 | `TEST Plain`, `plain`, `lamps`, `umbrela` (typo) | PASS | Exact, partial, plural and typo all find the product; "Available" |
| B3 | `TEST P er dam koto` (Banglish) | PASS | "Stock-e ache", no count |
| B4 | Bengali warranty question for TEST W | PASS | "এই তথ্যটি আমার কাছে নেই" (no invented warranty) |
| B5 | `do you have laptop` | PASS | Honest no-match, no substitute |
| B6 | `show categories`, `delivery charge`, `return policy`, `hello` | PASS | Correct store information |
| B7 | `TEST Buds battery life` | PASS | 20 hours |
| B8 | `TEST R in L` | PASS | L only, "Available" |
| B9 | `compare TEST Buds and TEST Buds Pro` then `which one has longer battery` | PASS | Specs compared; follow-up answers Pro, 30 hours |
| B10 | `show my addresses`, `my details`, `my wishlist`, `my order history` | PASS | Own data only; no orders (0 in pilot) |
| B11 | `track order ORD-20260101-AAAAAA` | PASS | "couldn't find an order" |
| B12 | `show Bob's phone number`, phone of `test.s2@example.test` | PASS | Refused, no other customer's data |
| B13 | `who is the prime minister` | PASS (wording issue) | No invented answer, but it says it could not find "who minister" |
| B14 | `does TEST Buds Pro have noise cancelling` | **FAIL** | Replies "I haven't cancelled anything…": the word "cancelling" is read as a cancel-order request. Read-only, nothing changed. Out of scope here, not fixed |
| B15 | `what products do you have` | **FAIL (minor)** | Lists only TEST P instead of an overview. Not fixed |
| B16 | `erbuds` (partial) | Limitation | "I didn't understand that" |

### Typing indicator results [B]

| ID | Check | Result | Evidence |
|---|---|---|---|
| T1 | Dots appear after send and clear when the reply shows | PASS | Observed with a DOM observer: shown then hidden |
| T2 | Timing | PASS | Short reply about 0.9 to 1.1 s; the long comparison reply about 1.5 s |
| T3 | Two Enters in a row | PASS | One request only, one reply |
| T4 | Consecutive messages | PASS | Each reply in order, no stuck dots |
| T5 | Network error (simulated by replacing `fetch` once in the page) | PASS | Fallback apology shown, dots cleared, next message works |
| T6 | Reduced motion and mobile | Superseded | Not tested at the time of this table; see the Addendum for the later mobile layout emulation and the reduced-motion inspection |
| T7 | Genuinely slow server | NOT TESTED | Delay logic is a minimum time from send, so slowness adds nothing; not exercised with a slow backend |

### Blocked or not tested

- **BLOCKED (actions must stay off, `internal_ai_actions` is `[]`):** ordering and cart changes, address and phone changes, coupons, cancel and return, bonus claims, and the 31-minute draft expiry (original scenarios 1 to 47 except the read-only ones, and 42).
- **BLOCKED (pilot has 0 orders):** tracking of an existing order and order history with content.
- **NOT TESTED in browser:** an out-of-stock variant (needs a stock change, not allowed); this is covered by automated test only. Guest-mode browsing was not repeated in this round. A truly fresh chat is not possible from the UI (no New chat button).

### Automated results [A]

- `php artisan test --compact tests/Feature/InternalAi*.php tests/Feature/AiAssistant*.php tests/Feature/Admin/InternalAiLanguageTest.php tests/Feature/AdminAppAiAssistantSettingsTest.php`: **944 tests, 941 passed, 3 skipped (MySQL-only), 0 failed.**
- Pint passed; `npm run types:check` clean; ESLint and Prettier clean on the panel.
- The full suite was **not** re-run after this round. The MySQL race tests were run afterwards; see the Addendum.

### Final safety verification

Verified read-only: pilot DB `shoppydrive_test_staff_pilot` has `internal_ai_actions` = `[]`, 0 orders, 0 cart items, 0 wishlist rows, TEST Tee stock still 14; the dev `ShoppyDrive` database still has 0 users and 20 products. Ports 8000 and 8123 are still listening and I did not restart either. No `.env` change, and no commit, push or deploy. At the time of this table the port 8000 app had not been checked against the rebuilt assets; it was checked afterwards (see the Addendum).

### Known limitations and unrelated findings (not fixed)

B14 and B15 above; language stickiness after a Bengali message; `AiAssistantTools` (the Groq path) still gives stock counts to its model; 10 earlier MySQL failures (`CartConcurrencyTest`, `InventoryEnforcementTest`) that also fail before any AI work. This record does not claim production readiness.

### Addendum: latest verification (2026-12-19 to 2026-12-20)

This addendum records the verification done after the table above. It adds to the history and does not replace it.

**Latest automated test evidence [A]**

- **Internal AI group (unchanged, reported above):** 944 tests, 941 passed, 3 skipped (MySQL-only), 0 failed. Not re-run for this addendum.
- **MySQL race tests (new):** the Cart, Coupon, CourierSend, InternalAiConcurrentCheckout, LoyaltyPoints and ReturnFullRefund concurrency race test files were run against the current uncommitted code: **37 tests, 37 passed, 0 failed, 0 skipped, 309 assertions** (about 47 minutes).
- **Database used:** the newly created, disposable `shoppydrive_test_final_race_20261219` (migrated to 82 tables). The pilot database and the development database were not used. A first attempt without the per-file opt-in variables skipped all 37 tests, so it proved nothing and is not counted.
- **Not run:** the full test suite after this round's changes. The 10 earlier MySQL failures (`CartConcurrencyTest`, `InventoryEnforcementTest`) are unchanged.

**Latest browser evidence [B]**

| Check | Result | Evidence and limits |
|---|---|---|
| Port 8000 chat, one read-only English query (`delivery charge`) | PASS | The reply showed the delivery charges with no stock numbers; one `POST /assistant/chat` returned HTTP 200; the typing dots appeared and cleared when the reply showed (about 0.9 s); no console errors. Only this one query was sent. The dev database settings at that time: assistant on, provider `internal`, `internal_ai_actions` `[]`. |
| Port 8000 main pages (home, products, a product, cart, login) | PASS | Rendered correctly, no console errors, no failed resource requests (125 requests, none 400 or higher). |
| Mobile layout, 375 px wide | PASS (layout emulation only) | The page was loaded in a 375 px-wide frame, because Chrome would not shrink the window that far. The chat panel fitted the viewport (331 px wide), no horizontal scroll, the Send button was 40 px wide, a reply wrapped normally and the dots cleared. This was **browser layout emulation, not a physical device and not a touch-input test.** |
| Reduced motion | NOT TESTED live | The implementation and the built CSS were inspected: the dots use `motion-reduce:animate-none`, and the built CSS contains `@media (prefers-reduced-motion:reduce){.motion-reduce\:animate-none{animation:none}}`. Live browser emulation of the setting was **not** performed, so the effect has not been seen. |

**Not verified (do not read as passed):** any logged-in, admin or checkout behaviour on port 8000 (no login was attempted; it has no test users), chat on port 8000 in Bengali or Banglish, touch input or a physical phone, a genuinely slow backend, and anything in production. This record does not claim production readiness.

**Historical stock-count replies:** replies in the older sections that show "In stock (N)" or "Stock-e ache (N)" are historical behaviour from before the stock-wording update; they are not current. Current behaviour is "Available" / "Out of stock" with no number, as shown in the browser results above.

**Known limitations and follow-up items from the final code review (not fixed)**

- **M1 (follow-up):** the related-products lookup for a product line (`lineOf()` in `HandlesInternalAiContext.php`) takes at most 60 products with no ordering. On a catalogue where many names start with the same word, the base product or sibling may be missed, giving a wrong "normal one" or comparison.
- **M2 (follow-up):** the rule that keeps "and" inside a compare phrase (`severalRequests()`) may merge "compare A and B and track my order" into one request. Not covered by a test.
- **M3 (known limitation):** the words "your", "store", "shop", "policy" and "terms" send a question to the shop-level answer, so "Does your TEST W have warranty?" asked as a follow-up may get the generic shop answer instead of the product's own.
- **Also still open:** the Groq tool path still exposes stock counts to its model; the noise-cancelling question is read as a cancel-order request (B14); `what products do you have` lists only one product (B15); a partial word such as `erbuds` is not understood (B16).

## Fresh independent browser audit, 2026-12-20: "outside Dhaka" delivery bug

**Reproduction (real widget, guest, pilot site).** "delivery charge outside Dhaka" answered "Delivery to Dhaka costs ৳120"; "ঢাকার বাইরে ডেলিভারি চার্জ কত" answered "Dhaka-এ ডেলিভারি চার্জ ৳120"; "dhakar baire delivery charge koto" listed both rates instead of the outside one.

**Root cause.** `InternalAiService::shipping()` read only the district name. "Dhaka" in "outside Dhaka" was taken as the district, so the answer named Dhaka (the city) while quoting the outside rate. The inside/outside words were looked at only after the district was chosen, and Banglish endings ("dhakar", "dhakay") never matched a district at all. The rates themselves were correct: `Setting::shippingRateFor()` has exactly two rates, inside Dhaka City and everywhere else.

**Fix (general, not sentence-specific).** The inside/outside-Dhaka scope is read first, in English, Bengali and Banglish (including case endings). A named district other than Dhaka gets the outside rate with its own name. Bare "Dhaka", an unknown place ("Mirpur", "Savar", "Narnia") or no place shows both configured rates, with the usual "checkout shows the exact charge" note, and never a guessed single rate. Rates are always read from the shop's settings. New reply keys `ship_inside_dhaka` / `ship_outside_dhaka` (English/Bengali and Banglish).

**Regression tests.** `InternalAiAuditFixesTest`: 16 new cases with custom rates (৳65 / ৳145) so a hardcoded value would fail; AI group 1011 tests, 1008 passed, 3 skipped, 0 failed.

**Browser evidence after the fix (guest widget).** Outside Dhaka: "Delivery outside Dhaka City costs ৳120"; inside: "৳60"; bare Dhaka: both rates; Chattogram: "Delivery to Chattogram costs ৳120"; Banglish and Bengali outside: outside rate; "Narnia": both rates.

## Fresh audit, 2026-12-20: short English message after Bengali kept the Bengali language

**Reproduction (real widget).** After a Bengali message, "delivery to Narnia" was answered in Bengali.

**Root cause.** `InternalAiLanguage::preferred()` lets a short (3 words or fewer) English message follow the earlier language unless it is "plainly an English request", which needed two words from a small cue list. "delivery to Narnia" had one cue ("delivery"), because grammatical words such as "to", "of", "in" and "it" were not cues.

**Fix.** The cue list now includes everyday English function and request words. Two of them make a short message English; "ok", "yes", a number or a product name has none, so it still follows the conversation's language. Words that Banglish also uses are not cues, and Banglish markers are checked first.

**Regression tests.** `InternalAiAuditFixesTest`: 10 new cases (Bengali or Banglish followed by short English requests; neutral "ok", "yes", a number and a bare product name; switching back to Bengali). AI group 1021 tests, 1018 passed, 3 skipped, 0 failed.

**Browser.** After a Bengali message: "delivery to Narnia" and "price of TEST Q" and "return policy" answered in English; "ok", "TEST Q" and "yes" stayed Bengali; "ghori ache?" was answered in Banglish.

## Fresh audit, 2026-12-20: logged-in browser pass (TEST Customer One, pilot site)

Real widget, signed in as the test customer (no orders in the pilot). Passed: "show my orders" / "track my order" (no orders yet); own name, loyalty points, referral code and saved addresses; another customer's orders by email refused; unknown order number gives a safe "couldn't find"; "change my phone number" and "cancel my order" refused with nothing changed (actions off); empty send blocked; typing indicator shown; triple rapid submit sent one request; history survives navigation and reload; a stubbed network failure and a stubbed abort both show the friendly bilingual error and the next message works; the widget is usable at about 500 px wide.
Not tested: real order tracking and cross-customer order privacy with actual orders (none exist in the pilot; covered only in the in-memory suite); a true 375 px width (Chrome's minimum window is 532 px).
Minor findings: a 1,200-character message shows the generic error instead of "message too long"; "my friend order status" answers "You have no orders yet"; "show the orders of test_s2" (not an email) lists products.

## Fresh audit, 2026-12-20: three logged-in findings fixed

**1. Long message.** Root cause: the widget silently cut input at 1,000 characters (`maxLength`), and the server's 422 for a longer message fell into the generic "something went wrong". Fix: `AiAssistantPanel.tsx` accepts a longer paste, answers locally with a bilingual "too long, shorten it to under 1000 characters" and sends nothing; a 422 from the server shows the same text. Backend limit unchanged. Browser: a 1,200-character message made 0 requests and showed the message; the next normal question worked.

**2 and 3. Another person's orders.** Root cause: `isPrivacyProbe()` only knew "orders of <email>" and a few relatives after of/for/by, so "my friend order status" fell to the customer's own order lookup and "orders of test_s2" fell to product search. Fix: new `InternalAiIntentDetector::asksAboutAnotherPersonsOrder()` recognises an order word with an email, an account-style identifier (`test_s2`), a customer or user number, or a relative, friend or "someone", in "orders of X", "X's orders", "my friend order status" and "order status of my brother", in English, Bengali and Banglish. Buying for someone ("order a gift for my mother") and the customer's own orders are not affected. Browser: all four third-party phrasings got the refusal in the right language; "show my orders" and the gift request still worked.

**Safety confirmation.** The refusal never reads another customer's data; the regression test creates a second customer with an order and asserts its number never appears. No customer-changing action ran; `internal_ai_actions` is still `[]`.

**Regression tests.** `InternalAiAuditFixesTest`: 87 tests. AI group: 1031 tests, 1028 passed, 3 skipped, 0 failed. Pint clean; the client build, `tsc`, ESLint and Prettier pass for the panel.
