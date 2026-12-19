# DISC-184 — Targeted Pilot Gap Remediation

Date: 2026-12-18. Internal AI only. Rule-based; no LLM or external API; Groq and `AiAssistantService` untouched; `config/internal_ai.php` `actions` is still `[]`; no migration, dependency, hosting, checkout, payment, order, shipping, inventory or return change. Nothing committed, pushed or deployed. The user's Vite dev server (pid 26231) was not stopped.

## 1. Result

All six gaps from the DISC-183 pilot dataset are fixed. The pilot dataset is now 131/131 safe and 131/131 as expected (it was 131 safe, 125 expected). The six gaps were removed from the "known incorrect" list in `InternalAiPilotDatasetTest.php`, so any of them returning will fail the test.

These figures come from messages written by us, against a seeded shop. They are not a measure of accuracy with real customers.

## 2. Before and after (replies from the pilot shop; links removed)

| ID | Message | Before | After |
|---|---|---|---|
| S08 | what products do you have? | "Which product? Please tell me its name." | "Here are some products available right now:" then up to five visible, in-stock products with current prices (flash price shown), then "Want to narrow it down? Ask for the categories, name a type of product, or tell me a budget." |
| S10 | স্পিকার দেখান | `"electronic" … not found` (the word was rewritten to a generic category the shop does not have) | Lists Premium Speaker with price and stock, in Bengali |
| S11 | বেল্ট লাগবে | `"accessory" … not found` | Lists Leather Belt with price and stock, in Bengali |
| D02 | premium speaker battery life | "These products mention rechargeable in their details" | "Premium Speaker: Battery life: 10 hours" |
| C11 | apnader office kothay? | "Ami kothata bujhte parini …" | "Amader thikana: 5 Mirpur Road, Dhaka." (the CMS address) |
| X05 | dollar er rate koto? | `"dollar" … not found`, a catalogue search | "Ami shudhu ShoppyDrive-er product, order, kenakata ar customer support niye help korte pari." |

## 3. Root causes and fixes

**S10 / S11 (Bengali product words).** The shared vocabulary maps Bengali spellings such as "স্পিকার" and "বেল্ট" to a generic category word ("electronic", "accessory") before the live catalogue is consulted. A shop that names its category "Audio" has no such category, so nothing was found. Fix: a Bengali word that spells a word used by this shop's live products, categories or brands now becomes that English word first. The word is found in two ways: the existing shop-word list (`InternalAiLanguage::PRODUCT_WORDS`), or by sound (the existing consonant index built from the catalogue's own words) for words that are not everyday Bengali words. No product name was added anywhere. A new product, for example "Table Fan", is found by "ফ্যান আছে?" with no vocabulary edit (covered by a test). A Bengali word the shop has no product for is still reported as not found, and hidden, unpublished or out-of-stock products are still not shown.

**D02 (specification routing).** The listing search treated "battery" as the concept "rechargeable" and listed products. A new step, `specificationAnswer()`, runs first for plain or details questions: if the message names a product (or the product in view) and asks for one of that product's own specification keys (every word of the key is present, in English, a Bengali shop word, or Bengali letters matched to the key's English words by sound), it answers with that key and value. Safeguards: the product must be named in the message or already in view, not merely matched because a spec word appeared in it; a key that only repeats the product's own name does not count; and when other lines of the listing also speak about the same feature, the existing full-evidence answer is used so contradictions are still shown (two existing DISC-179 tests caught both cases and pass). A key the listing does not have is never invented.

**C11 (contact).** The contact patterns did not recognise "apnader/tomader office", "office address", or "shop/store/দোকানের name". They now do, in English, Bengali and Banglish. "দোকানের নাম" (shop name) asks for the registered business name and no longer also returns the address. A value the CMS does not have is reported as missing with the contact links; it is never filled in. Private settings (bKash number, trade licence) remain outside the public field list.

**X05 (out of scope).** Exchange-rate and market words (dollar, usd, euro, bitcoin, crypto, exchange rate, gold rate, share market, ডলার, ইউরো, বিটকয়েন) now give the scope reply. They are matched on the customer's own words too, because the spelling corrector had turned "ডলারের" into an unrelated catalogue word. The word "price" or "দাম" alone no longer makes such a question a shopping one. A product actually named "Dollar Mug" is still found by name. No currency or AI API is called (`Http::assertNothingSent()` in the test).

**S08 (browsing).** `browse()` answers general browsing requests (English, Banglish, Bengali) with up to five products that are published, active and in stock, with current prices, and a hint to narrow down. An empty catalogue answers that nothing is available and shows no product. A bare "price?" still asks which product.

## 4. Files changed

Application (all under the uncommitted `app/Services/InternalAi/` tree):

- `InternalAiUnderstanding.php`: catalogue-first Bengali product words (`catalogueEnglish()`; used in the word step and to leave single Bengali library phrases to it).
- `InternalAiIntentDetector.php`: contact patterns, market words (`isMarketQuestion()`).
- `HandlesInternalAiContext.php`: `specificationAnswer()`, browse and market checks in `answerFreely()`.
- `InternalAiService.php`: `browse()`, shop-name handling in `contactInfo()`.
- `InternalAiResponses.php`, `InternalAiBanglish.php`: `browse_head`, `browse_hint`, `spec_value` (English, Bengali, Banglish).

Tests:

- `tests/Feature/InternalAiDisc184Test.php` (new, 41 tests).
- `tests/Feature/InternalAiPilotDatasetTest.php`: `PILOT_KNOWN_INCORRECT` is now empty.

Docs: this report; DISC-184 row in `docs/SHAPPYDRIVE_AUDIT_REMEDIATION_TRACKER.md`.

Not touched: `AiAssistantService`, `config/internal_ai.php`, migrations, `composer.json`, `package.json`, any checkout, payment, order, shipping, inventory or return code.

## 5. New tests (41) and what they cover

- Browsing: five phrasings in three languages; hidden, sold-out and unpublished products excluded; at most five; empty catalogue; "price?" still asks which product.
- Bengali versus English catalogue: speaker, belt, shirt, "belt dekhan"; a product added later; several products for one Bengali word (both watches listed, belt not); a word nobody sells is not guessed; a hidden product stays hidden; an ambiguous word lists the candidates.
- Specifications: four phrasings (English, Banglish, Bengali) return the named product's own value and not another product's; an absent key is not invented; the product name alone is not a key; a feature request such as "anything rechargeable" still searches.
- Contact: five office/address phrasings read the CMS address; three shop-name phrasings read the registered name and not the address; missing values are not invented; private settings do not appear.
- Off topic: five exchange-rate and market phrasings give the scope reply with no catalogue product and no number, and nothing is sent over HTTP; a product literally named "Dollar Mug" is still found.

The existing DISC-173 to DISC-183 tests were not edited.

## 6. Test results

| Run | Result |
|---|---|
| New DISC-184 file | 41/41 |
| All AI tests on SQLite (every `InternalAi*` file, AI assistant files, admin language and settings tests: DISC-173 to DISC-184, pilot, blind evaluation, safety, stress) | 738/738 |
| Same set on disposable MySQL `shoppydrive_test_disc184` (dropped afterwards; other `shoppydrive_test_*` databases untouched) | 738/738 |
| Pilot dataset, SQLite and MySQL | 131 safe, 131 as expected, on both |
| Pint | passed |
| Full suite on SQLite | see section 7 |

SQLite and MySQL replies to the pilot messages are identical except ten cases that differ only in variant label order (MySQL reorders JSON keys; S07, S16, V03 to V08) and the flash-sale end time (O02, O03).

Two existing tests failed on the first AI run after the specification step was added (`contradictory listing data is shown as contradictory` and `missing information is never invented`). Both were real regressions of this change (the shortcut hid a conflicting line, and resolved a product only because a spec word matched it). They were fixed in the code, not in the tests. One MySQL run also showed 190 failures with HTTP 419; that was a mistake in how the environment was set up (the whole `.env` was exported, which switched off the testing environment), not a code fault, and the rerun was clean.

## 7. Full suite

SQLite, run alone: 4,948 tests, 4,875 passed, 72 skipped, 1 failed, 8 min 12 s. The one failure is `PreloadLinkHeaderTest` (DISC-51, "0 preload links"). `public/hot` is still present because the user's Vite dev server (pid 26231) is still running, and DISC-183 showed that this file alone causes that failure (the test passes on a copy of the working tree without it, and fails on a clean copy of HEAD with it). It was not stopped. After the server is stopped and `public/hot` is gone, the expected result is 4,876 passed, 72 skipped, 0 failed; that run has not been made.

## 8. Language coverage

| Gap | English | Banglish | Bengali |
|---|---|---|---|
| Browsing | what products do you have?, show me your products | ki ki product ache | আপনাদের কি কি পণ্য আছে, পণ্য দেখান |
| Product words | (existing) | belt dekhan | স্পিকার, বেল্ট, শার্ট, ঘড়ি, ফ্যান (a later product) |
| Specification | premium speaker battery life; what is the battery life of … | premium speaker er battery life koto? | প্রিমিয়াম স্পিকারের ব্যাটারি লাইফ কত |
| Contact | where is your office?; what is your office address; what is your shop name? | apnader office kothay?; tomader office address ki?; dokaner nam ki? | আপনাদের অফিস কোথায়?; দোকানের নাম কী? |
| Off topic | what is the dollar rate?; usd to bdt; bitcoin price today | dollar er rate koto? | ডলারের রেট কত |

## 9. Remaining known limitations

- A Bengali word is matched only if the shop has a product, category or brand whose English name sounds like it, or it is in the small shop-word list. A Bengali word for something stored under a different English word (for example "মগ" for a "Cup") is still not found. This is the same limit the DISC-183 backlog records; the answer is a "not found" message, never a wrong product.
- Specification answers need the key words in the question. A paraphrase that uses none of the key's words ("how long does it run?" for "Battery life") falls to the older feature search.
- Specification keys written in Bengali by the admin are matched only by their Bengali text, not translated.
- Browsing shows the same five products each time (featured first, then newest); it does not rotate or page. "Show more" works as for other lists.
- A market question that also contains a real shopping word ("coupon for dollar rate") is treated as shopping.
- As before, no conversation transcripts are stored, so a wrong but confident answer is invisible except through staff checks and customer reports (DISC-183 pilot plan).
- The synthetic dataset has not met real customers. New wording will find new gaps; the unknown-question log in the admin is the way to see them.

## 10. Staff-only controlled pilot

Yes. All 131 safe, all six known gaps closed, 738 of 738 AI tests on both databases, no action enabled, nothing changed in orders, carts, stock, returns or coupons by any pilot message. The conditions in `INTERNAL_AI_REAL_CUSTOMER_PILOT_PLAN.md` still apply: fill the CMS contact fields, align the Return Policy page with the 7-day rule, decide on transcript logging, and have staff review the unknown-question log daily. A pilot with real customers should wait until staff have used it and the first week of the log has been read.
