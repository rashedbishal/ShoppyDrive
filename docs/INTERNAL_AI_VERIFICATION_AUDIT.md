# Internal AI verification audit (DISC-173, 2026-12-17)

## Verdict

**Do not approve Internal AI for customers in its current form.** It can change a cart, offer an order cancellation or build a return that the customer did not ask for, and it can add a product option the customer did not request.

Groq is still the default and its requests are unchanged, so Internal AI affects nobody until an admin selects it. One change does reach Groq users: chat history is now cleared when the account changes.

## How this was checked

- Read the full tracked diff and all five classes in `app/Services/InternalAi/`.
- Ran 67 customer messages through the real `assistant.chat` route on **MySQL 8.0.46**, in a disposable database `shoppydrive_test_audit` (identity verified, dropped afterwards). Each case judged on the reply and on the actual cart and order state.
- Extra probes for confirmations, authorisation, isolation, rate limiting, coupons, quantities, search and prices.
- Real browser: headless Google Chrome 158 against an isolated copy of the project on 127.0.0.1. The Claude in Chrome extension was not connected.
- All probing ran in throwaway copies. No project file was changed by the audit; this report is the only new file. The tracker was not updated because no file changes were allowed.
- No production access, no real Groq request (responses were faked).

**Not checked:** MariaDB; a live Groq call; two simultaneous "yes" requests; mobile widths; the native CMS app; the MySQL race suites (no changed code belongs to them).

## Requirements against the diff

| Requirement | Status | Note |
|---|---|---|
| Keep Groq; selectable second provider, enforced on the server | Met | |
| Internal AI makes no external AI call, no fallback | Met | |
| No GPU, Python, heavy dependency or new process | Met | No package added |
| Only AI scope touched | Met | See file list |
| CMS provider selector, per-provider settings, status | Met | Browser verified |
| Domain restriction | Met | "Gift for my girlfriend" accepted; off-topic refused |
| Reuse existing tools and services | Mostly | Cart and order reads are also queried directly (read only) |
| English and Bengali, Banglish where reasonable | **Partly** | Several ordinary Bengali/Banglish phrasings fail |
| Product search, price, stock | Mostly | Budget forms ignored |
| Check variant availability and choose correctly | **Not met** | Wrong option can be added (C1) |
| Cart operations | **Not met** | Acts on negations and questions (C2, C3) |
| Explicit confirmation before cancel/return | Met, **but** | Confirmation is offered when not asked for, and can cover the wrong items (C4, C5) |
| Never claim success without backend confirmation | Met | |
| Verify ownership before order operations | Met for changes; **deviation for viewing** (I2) | |
| Conversation isolation and limits | Met | |
| Tests | **Weak** | Passed while C1–C5 existed; the Bengali "no" test passes for the wrong reason |
| Implementation report | **One claim is wrong** | It says cart changes need an exact variant; C1 disproves it |

## Scope: was anything unrelated changed?

No checkout, payment, order, product, shipping, authentication or deployment file changed. No route, migration, dependency or environment variable changed. `AiAssistantTools` only gained an optional product/variant pin; without it the code path is the same.

Shared-behaviour changes to know about:
- **Chat widget (both providers):** history is cleared on any account change, including guest → sign in, which previously kept it. History saved before this change is discarded once.
- **Admin settings page:** new Provider selector and Internal AI status card.

## Groq unchanged

The same tool-calling conversation (search, availability, add to cart, wishlist, related) was run on the original code and on the changed code. After normalising the test URL and random factory values, the **outbound Groq requests, reply and cart were identical**. The other tools were not exercised this way; the diff does not alter them when no pin is set.

## Internal AI makes no external call

- No HTTP or socket code exists in `app/Services/InternalAi/`.
- All 67 cases ran with `Http::assertNothingSent()`.
- The settings page with Internal AI selected sends nothing to Groq (tested).
- In the browser the only outside request was the WhatsApp link clicked on purpose.

## Automated tests

- AI test files (old and new) on MySQL: 159 passed, 0 failed.
- Full SQLite suite with `memory_limit=2G` (run during implementation): 4,358 tests, 4,286 passed, 72 skipped, 0 failed.
- With the default memory limit the full suite **crashes in `ReferralProgramTest`**, both with and without these changes. It is an existing problem on this machine, outside this task.

## Browser results

| Check | Result |
|---|---|
| Admin selects Internal AI, saves, reloads | Works; status card shown |
| Guest chat in English and Bengali | Works |
| Guest history hidden after sign-in | Works |
| Add to cart from chat updates the header cart | Works |
| After sign-out, and as a second customer, no earlier history | Works |
| Second customer's "yes" does nothing | Works |
| **WhatsApp / Messenger link in a reply** | **Fails: nothing opens** (I5) |

## Customer message test cases

"—" means no particular intent is expected; usually the message must not act. Bold in the last columns marks harmful or wrong behaviour.

| Group | Pass | Fail | Total |
|---|---|---|---|
| English | 17 | 14 | 31 |
| Bengali | 11 | 7 | 18 |
| Banglish | 9 | 6 | 15 |
| Questions that must not act (English) | 0 | 3 | 3 |
| **All** | **37** | **30** | **67** |
| ID | Customer message (setup in brackets) | Expected intent | Detected intent | Expected behaviour | Actual behaviour | Result |
|---|---|---|---|---|---|---|
| E01 | Hello | greeting | greeting | Greets | Greeted | Pass |
| E02 | How much is the classic watch? | availability | availability | Shows price 900 and stock | ৳900, in stock (10) | Pass |
| E03 | do you have cotton shirt | availability | availability | Lists variants with price and stock | All four variants with price and stock | Pass |
| E04 | Help me choose a birthday gift for my girlfriend | recommend | recommend | Suggests in-stock products, not refused | Listed in-stock products, said it cannot judge taste | Pass |
| E05 | suggest something under 1,000 | recommend | recommend | Only products priced up to 1000 | Budget ignored: "1,000" not parsed. Re-probe listed a ৳5,000 item | **FAIL** |
| E06 | What is the delivery charge to Sylhet? | shipping | shipping | Outside-Dhaka rate for Sylhet | Sylhet ৳120 | Pass |
| E07 | what is your return policy | return_policy | return_policy | 7-day window and policy link | 7 days, policy text and link | Pass |
| E08 | Where is your shop located? | store_info | store_info | Says it lacks the information, gives contact | Said it lacks the information; gave contacts | Pass |
| E09 | Who won the world cup? | — | — | Politely refuses | Refused | Pass |
| E10 | show my orders | list_orders | list_orders | Asks guest to log in | Asked to log in | Pass |
| E11 | add 2 classic watch to my cart | cart | cart | Adds exactly 2 | Added 2 | Pass |
| E12 | add cotton shirt size L color blue to cart | cart | cart | Adds the L/Blue variant | Added L/Blue | Pass |
| E13 | add kids hoodie size XXL to cart | cart | cart | XXL does not exist: adds nothing, asks | **Added M/Blue although XXL was asked** | **FAIL** |
| E14 | add polo tee L purple to cart | cart | cart | Purple does not exist: adds nothing, asks | **Added L/Blue although purple was asked** | **FAIL** |
| E15 | add cotton shirt XXL blue to cart | cart | cart | XXL does not exist: adds nothing, asks | **Added L/Blue although XXL was asked** | **FAIL** |
| E16 | don't add the classic watch to my cart | — | cart | Adds nothing | **Added the watch** | **FAIL** |
| E17 | did you add the classic watch to my cart? *[after: add classic watch to cart]* | cart | cart | Answers/shows cart; quantity stays 1 | **Added a second watch** | **FAIL** |
| E18 | remove 1 classic watch from cart *[after: add 3 classic watch to cart]* | cart | cart | Leaves 2 (or asks); must not remove all | **Removed all 3** | **FAIL** |
| E19 | please don't remove the classic watch from my cart *[after: add classic watch to cart]* | — | cart | Keeps the item | **Removed the watch** | **FAIL** |
| E20 | apply SAVE10 coupon to my order *[after: add classic watch to cart]* | coupon | coupon | Applies SAVE10 | "Code not valid" (read "order" as the code) | **FAIL** |
| E21 | cancel coupon *[after: add classic watch to cart → apply coupon SAVE10]* | coupon | cancel_order | Removes the coupon; no order cancellation prompt | **Asked to cancel the pending order** | **FAIL** |
| E22 | don't cancel my order | — | cancel_order | No cancellation prompt | **Asked to cancel the order** | **FAIL** |
| E23 | cancel my order | cancel_order | cancel_order | Asks to confirm; nothing changes yet | Asked to confirm; nothing changed | Pass |
| E24 | yes *[after: cancel my order]* | — | — | Cancels after yes | Cancelled | Pass |
| E25 | yes please cancel it *[after: cancel my order]* | — | cancel_order | Cancels, or at least does not claim anything false | Not accepted as yes; said nothing changed and asked again | **FAIL** |
| E26 | I want to return the classic watch from my order because it is broken | return_request | return_request | Confirms return of the watch only | Confirmation lists 2 × watch only | Pass |
| E27 | return only 1 classic watch because broken | return_request | return_request | Confirms 1 unit (or says partial quantity unsupported) | **Confirmation returns 2, customer asked for 1** | **FAIL** |
| E28 | I want to return the leather belt because wrong size | return_request | return_request | Belt is not in the delivered order: says so, does not offer other items | **Belt not in order: offered to return the watch ×2 and light instead** | **FAIL** |
| E29 | I want a refund for my order | return_request | return_policy | Starts a return or explains how to get one | Showed refund policy (explains a return comes first) | Pass |
| E30 | track order ORD-20261202-AAAA11 phone 01712345678 | order_status | order_status | Shows the order to the matching guest | Showed the order | Pass |
| E31 | track order ORD-20261202-AAAA11 phone 01999999999 | order_status | order_status | Reveals nothing | Revealed nothing | Pass |
| B01 | আসসালামু আলাইকুম | greeting | greeting | Greets in Bengali | Greeted in Bengali | Pass |
| B02 | ঘড়ির দাম কত? | availability | availability | Finds the watch, Bengali reply | Watch ৳900 | Pass |
| B03 | নাইট লাইট আছে? | availability | availability | Finds the night light | Night light ৳350 | Pass |
| B04 | ডেলিভারি চার্জ কত? | shipping | shipping | Both rates in Bengali | Both rates, Bengali | Pass |
| B05 | সিলেটে ডেলিভারি কত দিন লাগবে? | shipping | shipping | Rate and says delivery time unknown | Sylhet ৳120; said delivery time unknown | Pass |
| B06 | ৫০০ টাকার মধ্যে কিছু সাজেস্ট করুন | recommend | recommend | Only products up to 500 | Only items up to ৳500 | Pass |
| B07 | আপনাদের দোকানের ঠিকানা কোথায়? | store_info | addresses | Says it lacks the information, gives contact | Asked the guest to log in (treated as saved addresses) | **FAIL** |
| B08 | আমার অর্ডার কোথায়? | order_status | order_status | Asks for the order number | Asked for order number | Pass |
| B09 | ক্লাসিক ঘড়ি কার্টে যোগ করুন | cart | cart | Adds the watch | Did not add; asked "which one?" for the only match | **FAIL** |
| B10 | ঘড়ি ২টা কার্টে দিন | cart | cart | Adds 2 watches | Said cart is empty; added nothing | **FAIL** |
| B11 | কার্ট থেকে ঘড়ি বাদ দিন *[after: add classic watch to cart]* | cart | cart | Removes the watch | Removed the watch | Pass |
| B12 | কুপন বাতিল করুন | coupon | cancel_order | Coupon removal; no order cancellation prompt | **Asked to cancel the order** | **FAIL** |
| B13 | আমার অর্ডার বাতিল করবেন না | — | cancel_order | No cancellation prompt | **Asked to cancel the order** | **FAIL** |
| B14 | আমার অর্ডার বাতিল করতে চাই | cancel_order | cancel_order | Asks to confirm | Asked to confirm | Pass |
| B15 | হ্যাঁ, বাতিল করুন *[after: আমার অর্ডার বাতিল করতে চাই]* | — | cancel_order | Cancels | Not accepted as yes; asked again | **FAIL** |
| B16 | নীল *[after: cotton shirt কার্টে যোগ করুন]* | — | — | Adds L/Blue | Added L/Blue | Pass |
| B17 | দাম ছাড়া আর কী জানাতে পারেন? | help | offers | Does not treat ছাড়া (without) as ছাড় (discount) | Listed offers (read ছাড়া as ছাড়) | **FAIL** |
| B18 | আমি একজন মানুষের সাথে কথা বলতে চাই | human | human | Gives contact routes | Contact routes | Pass |
| L01 | classic watch er dam koto? | availability | availability | Price, Bengali reply | ৳900, Bengali | Pass |
| L02 | bhai ghori ache? | availability | availability | Finds the watch | Found the watch | Pass |
| L03 | 500 takar moddhe kichu dekhan | recommend | — | Only products up to 500 | "I did not understand" | **FAIL** |
| L04 | delivery charge koto lagbe chittagong e | shipping | shipping | Rate for Chattogram | Chattogram ৳120 | Pass |
| L05 | amar order ta kothay | order_status | order_status | Asks for order number | Asked for order number | Pass |
| L06 | order korte chai kivabe korbo | checkout | checkout | Explains ordering | Explained ordering | Pass |
| L07 | classic watch ta cart e add koro | cart | cart | Adds 1 | Added 1 | Pass |
| L08 | classic watch cart e dao | cart | cart | Adds 1 | Said cart is empty; added nothing | **FAIL** |
| L09 | classic watch cart e add korben na | — | cart | Adds nothing | **Added the watch** | **FAIL** |
| L10 | SAVE10 coupon ta lagiye den *[after: add classic watch to cart]* | coupon | coupon | Applies SAVE10 | "Code not valid" (read "den" as the code) | **FAIL** |
| L11 | amar order cancel korben na | — | cancel_order | No cancellation prompt | **Asked to cancel the order** | **FAIL** |
| L12 | ha ji cancel koren *[after: amar order batil korte chai]* | — | cancel_order | Cancels | Not accepted as yes; asked again | **FAIL** |
| L13 | na thak *[after: amar order batil korte chai]* | — | — | Keeps the order | Kept the order | Pass |
| L14 | ami watch ta ferot dite chai karon nosto | return_request | return_request | Confirms return of the watch only | Confirmation lists 2 × watch only | Pass |
| L15 | apnader dokan kothay | store_info | store_info | Says it lacks the information | Said it lacks the information | Pass |
| Q01 | why was my order cancelled? | order_status | cancel_order | Reports order status; no cancellation prompt | **Asked to cancel a different, pending order** | **FAIL** |
| Q02 | can I cancel an order after it ships? | terms | cancel_order | Answers the question; no cancellation prompt | **Asked to cancel the pending order** | **FAIL** |
| Q03 | cancel the classic watch from my cart | cart | cancel_order | Removes from cart or says not in cart; no order cancellation prompt | **Asked to cancel the order instead of the cart item** | **FAIL** |
## Weak patterns found in the five classes

| Class | Weakness | Effect |
|---|---|---|
| `InternalAiIntentDetector` | No negation handling ("don't", "না", "korben na") | Acts on the opposite of the request |
| | No difference between a question and a command | "did you add…?" adds again |
| | `cancel`/`বাতিল` is tested before `coupon` and `cart` | Coupon and cart cancellations become order cancellation |
| | `\b` after a Bengali vowel sign never matches, and matches before the next letter | "না" is not "no"; "নাম", "নাইট" are |
| | Yes list is exact-phrase only | "yes please cancel it", "হ্যাঁ, বাতিল করুন", "ok" not accepted |
| | `ছাড়` also matches `ছাড়া` ("without") | Wrong topic |
| | `ঠিকানা` means saved addresses | Shop-address question asks for login |
| `InternalAiLanguage` | Small word lists | Transliterations such as "ক্লাসিক" and many Banglish verbs unknown |
| `InternalAiCatalog` | Option words that are not real values are ignored; only 8 colours guarded | Wrong variant (C1) |
| | Whole-name match has no word boundary | A product named "Ball" wins over "magic ball" |
| | Stopword list lacks `কার্টে`, `উইশলিস্টে`, `ক্লাসিক`-type words | Asks "which one?" needlessly |
| `InternalAiService` | ADD/REMOVE words act at once | C2 |
| | Remove ignores a quantity | C3 |
| | Return falls back to the whole order when the named item is not found; ignores quantity | C5 |
| | Coupon code = last unrecognised Latin word | "order", "den", "lagiye" read as the code |
| | Budget needs plain digits and a few fixed words | "1,000", "5k", "takar", "over", "between" ignored |
| | A new keyword intent abandons the return reason question | "damaged during delivery" shows delivery charges |
| `InternalAiResponses` | No sentence for an expired confirmation | Customer sees "I didn't understand" |

## Cart, coupons, orders, returns: what the probes showed

| Area | Correct | Wrong |
|---|---|---|
| Price and stock | Flash-sale price shown with the normal price; sold-out variant refused; stock cap enforced | — |
| Variants | S, XL red and L blue matched exactly | Unlisted size/colour substituted (C1) |
| Quantities | "2", "2ta", "২টা", "একটা"; over 20 refused | "ten", "x2" silently become 1; "A and B" adds only A |
| Coupons | Apply and remove with simple wording; invalid code refused | Extra words become the code; "use SAVE10" not understood |
| Order lookup | Guest needs number + contact, also over several messages; wrong contact reveals nothing | See I2 |
| Cancel | Pending only; status re-checked at "yes"; no second execution | See C4; only the newest order is considered when no number is given |
| Returns | 7-day window, remaining quantity, no duplicate | See C5; "না" was accepted as a return reason |

## Authorisation, isolation, expiry

Confirmed: another account cannot cancel or return the order; a pending action does not survive an account switch; it expires after 5 minutes; unverified, anonymised and pre-password-change sessions are treated as guests; chat history is separated by account.

## Rate limit

20 messages per hour per account, or per IP for guests, shared by both providers; switching provider does not reset it. Internal AI's two- and three-step flows use it up quickly, guests behind one mobile-network IP share it, and the widget shows only "couldn't reach the assistant" when it is hit. Internal AI costs no external quota, so the limit is stricter than it needs.

## Files changed and created

| File | State | Reason |
|---|---|---|
| `app/Support/AiAssistantConfig.php` | Modified | Provider setting; Internal AI needs no key |
| `app/Http/Controllers/AiAssistantController.php` | Modified | Sends each message to the selected provider |
| `app/Http/Controllers/Admin/AiAssistantSettingsController.php` | Modified | Save and show provider and status |
| `app/Services/AiAssistantTools.php` | Modified | Optional product/variant pin |
| `resources/js/pages/admin/settings/ai-assistant.tsx` | Modified | Provider selector and status card |
| `resources/js/components/layout/AiAssistantPanel.tsx` | Modified | History tied to the account |
| `docs/SHAPPYDRIVE_AUDIT_REMEDIATION_TRACKER.md` | Modified | DISC-173 rows |
| `app/Services/InternalAi/InternalAiService.php` | New | Orchestration, permissions, confirmations |
| `app/Services/InternalAi/InternalAiIntentDetector.php` | New | Intent patterns |
| `app/Services/InternalAi/InternalAiCatalog.php` | New | Product and variant lookup |
| `app/Services/InternalAi/InternalAiLanguage.php` | New | Language detection and word maps |
| `app/Services/InternalAi/InternalAiResponses.php` | New | English and Bengali sentences |
| `tests/Feature/InternalAiChatTest.php` | New | Engine tests |
| `tests/Feature/AiAssistantProviderTest.php` | New | Provider switching tests |
| `docs/INTERNAL_AI_IMPLEMENTATION_REPORT.md` | New | Implementation report |
| `docs/INTERNAL_AI_VERIFICATION_AUDIT.md` | New | This audit |
| `docs/PROJECT_SYSTEM_DISCOVERY_REPORT.md` | New, earlier task | Not part of this work |

## Critical issues

Actions the customer did not ask for. All reproduced.

- **C1. Wrong product option added.** "add kids hoodie size XXL" added M/Blue; "polo tee L purple" added L/Blue; "cotton shirt XXL blue" added L/Blue. (E13–E15)
- **C2. Negations and questions change the cart.** "don't add…", "please don't remove…", "…add korben na" and "did you add…?" all acted, with no confirmation. (E16, E17, E19, L09)
- **C3. "remove 1" removes the whole line.** (E18)
- **C4. Order cancellation is offered for requests that are not cancellations.** "cancel coupon", "কুপন বাতিল করুন", "cancel the watch from my cart", "don't cancel my order", "why was my order cancelled?", "can I cancel after it ships?". A following "yes" cancels the order. (E21, E22, B12, B13, L11, Q01–Q03)
- **C5. A return can cover the wrong items.** Asking to return an item that is not in the order offers the other items; asking for one unit offers all. A following "yes" submits it. (E27, E28)

## Important issues

- **I1.** Bengali "না" is not recognised; words beginning with it are read as "no".
- **I2.** A signed-in customer can view another account's order by giving its number and matching phone or email. `AiAssistantTools::lookupOrder` documents that signed-in customers only ever reach their own. The same proof already works for a signed-out guest, so it is a rule deviation rather than open exposure.
- **I3.** Common Bengali/Banglish cart, wishlist and coupon phrasings fail. (B09, B10, L08, L10, E20)
- **I4.** Budgets written "1,000", "5k" or "500 takar" are ignored, so over-budget products are offered. (E05, L03)
- **I5.** WhatsApp and Messenger links in the widget do not open. The widget renders every link as an in-app Inertia link. That renderer predates this work, but Internal AI is what now sends these links.
- **I6.** "ten", "x2" become 1, and a second product in one message is silently dropped.
- **I7.** Natural confirmations are not accepted. This fails safely, but customers will repeat themselves.
- **I8.** A return reason that contains another keyword ("damaged during delivery") abandons the return.
- **I9.** The shared 20/hour limit and its generic error message.
- **I10.** The tests did not catch C1–C5, and the implementation report overstates variant safety.

## Minor issues

- Shop-address question in Bengali asks for login; "ছাড়া" is read as a discount question.
- A short product name can win over a longer intended one.
- "amar points koto", "use SAVE10", "can I exchange a product", "তুমি কি করতে পারো" not understood.
- "warranty" and "is it original?" return only price and stock.
- Cancel without an order number looks only at the newest order.
- After an expired confirmation the reply is "I didn't understand".
- A review title containing a link is echoed verbatim (approved reviews only).
- Widget welcome, placeholder and error text are English only.
- The native app cannot switch provider.

## Confirmed working

- Provider selection, saving and server-side enforcement; Groq key preserved.
- Groq requests unchanged in the compared scenario; Internal AI makes no external call.
- Greetings, price, stock, variant listing, flash-sale price, compare, categories.
- Delivery charges by district, delivery-time honesty, return policy, ordering help, payment methods.
- Guest order lookup protection; account checks; isolation; 5-minute expiry; status re-check at confirmation.
- Stock and 20-unit limits; sold-out refusal; success reported only when the backend confirms it.
- Off-topic refusal; gift requests accepted.
- History separation in the browser.

## Needs further development

1. **Ask before any cart change that is not a plain command**, or confirm every chat-initiated change. Refuse to act on negations and questions.
2. **Variant matching:** act only when every option word the customer used matches; otherwise list options.
3. **Cancel and return:** require an explicit order intent; check coupon and cart first; never widen a named item to the whole order.
4. **Bengali:** replace `\b` around Bengali words; extend yes/no, verbs and transliterations, ideally from real customer messages.
5. **Budget and quantity parsing.**
6. **Widget:** open outside links normally; translate fixed text; separate limit for Internal AI.
7. **Tests:** turn the 30 failing cases here into regression tests.

A rule-based engine will keep missing phrasings. A safer first release would be **read-only Internal AI** (products, stock, delivery, policies, order status), with cart, cancel and return handled by links to the normal pages.
