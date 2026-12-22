# INTERNAL_AI_ENHANCEMENT_REPORT

Internal AI enhancement, 2026-12-21 to 2026-12-22. Implemented on the owner's instruction (the owner confirmed the Internal AI is the live provider). **Nothing is staged, committed, pushed or deployed.** This report says what was changed, what was verified, and what was not done.

## 1. Summary of the outcome

| Workstream | Result |
|---|---|
| A. Language understanding | Partly done: targeted context rules and routing fixes; no new broad synonym lists |
| B. V-1 … V-7 | V-1, V-2, V-3, V-4, V-7 fixed and tested. V-5 fixed (a named product's brand is answered). V-6 verified correct as it was (regression tests added). One related case (`delivery ashe nai keno`) is a known gap |
| C. Bangla normalization | Done for ী→ি and ূ→ু as a matching-time fold with a collision lint test. ঁ, danda and zero-width characters were **not** done |
| D. Context awareness | Verified with the owner's own conversation (speaker → budget → colour → warranty), in Bangla and English; two defects found and fixed. No rewrite of the cascade |
| E. Product intelligence | Two data-driven fixes (see 4.5). Broader product features already existed and were not changed |
| F. Support knowledge | Password reset, delayed-parcel wording, call-back requests added. Courier names and delivery times are **not** answered (the shop publishes neither) |
| G. Human handoff | Safe alternative only: contact links offered after two misses. **No `ContactMessage` is created by the assistant** (see 4.7) |
| H. Evaluation | Harness defects fixed; held-out set added; floors set to measured values |

The replacement of the first-match intent cascade by a confidence-scored classifier was **not** done. That would be a rewrite of a 10,000-line engine with 1,300+ tests; the requested behaviour (clarify instead of guess) was added where the audit found a real collision, using the existing context-rule mechanism.

## 2. Hard constraints: confirmations

- **No LLM or external AI API introduced.** Only PHP rule/regex code and vocabulary data were edited; no new dependency, no HTTP call, no model.
- **`internal_ai_actions` remains `[]`.** No setting was written outside the in-memory test database; the new tests assert `AiAssistantConfig::internalActions() === []`, and the evaluation harness now counts any row written to the order, cart, wishlist, coupon, return, contact, newsletter and user tables.
- **Groq and unrelated modules untouched.** `git status` shows no change to `AiAssistantService`, `AiAssistantTools`, `AiAssistantConfig`, `AiAssistantController`, any controller, model, migration, route or config. No migration was added.
- No `.env`, CMS, provider or database change; no composer/npm audit; no network; no production access; no commit, push, stash, reset, checkout or clean.
- The files that already carried the owner's uncommitted Internal AI work were edited with small targeted replacements; that work is intact.

## 3. Files modified

Application (`app/Services/InternalAi/`): `InternalAiService.php`, `InternalAiUnderstanding.php`, `InternalAiIntentDetector.php`, `InternalAiCatalog.php`, `InternalAiText.php`, `InternalAiResponses.php`, `InternalAiBanglish.php`, and vocabulary data `Vocabulary/attributes.php`, `availability.php`, `cart.php`, `categories.php`, `contexts.php`.

Tests: new `InternalAiRoutingCorrectionsTest.php`, `InternalAiBanglaNormalizationTest.php`, `InternalAiContextConversationTest.php`, `InternalAiSupportHandoffTest.php`, `InternalAiVocabulary/heldout.php`; edited `InternalAiVocabularyEvaluationTest.php`, `InternalAiPrecisionTest.php`, `InternalAiBlindEvaluationTest.php`, `InternalAiPilotDatasetTest.php`.

Documentation: this report, and one work-history row in `docs/SHAPPYDRIVE_AUDIT_REMEDIATION_TRACKER.md` (CLAUDE.md requires it).

## 4. What was implemented

### 4.1 Routing and vocabulary fixes (V-1 … V-7)
Each was first reproduced through the chat endpoint; several audit reports were overstated.

| ID | Reproduced | Fix |
|---|---|---|
| V-1 | `order ashe nai` got a generic reply | Context rules for `ashe/asche/aschhe/aschee/ase/asey`: with order/parcel/delivery wording and a "not yet" word they mean "where is it" and ask for the order number; about a product they still mean "is there" |
| V-2 | Bare `out`, `finished`, `শেষ`, `shesh` read as sold out; `শেষ কয়টা` and `অর্ডার শেষ করতে চাই` searched for "কয়টা"/"অর্ডার করতে" | Removed the four bare words from the sold-out group (multi-word phrases stay); added "how many left" phrases to the stock group and "finish my order" phrases to the checkout group |
| V-3 | `for my son`, `ছেলের জন্য` etc. listed toys only | Removed 28 pure-recipient phrases from the toy category; explicit toy phrases (`toy for kids`, `বাচ্চাদের খেলনা`) stay. Added the `-দের` ending to the Bengali recipient pattern |
| V-4 | `how long` became "size" (`how long will my parcel take` not understood) | New context rule: delivery wording → delivery time (the honest "no delivery-time information" answer with the shipping-policy link); battery/warranty wording untouched; length wording → size; bare `how long` asks a clarifying question |
| V-5 | `which company makes <product>` listed all brands | A named product now answers with its own brand (or says none is listed) |
| V-6 | Not a defect: `order confirm` with nothing pending says so | Regression tests added |
| V-7 | `apnara earbuds rakhen?` lost the product | `apnara`, `rakhen`, `আপনারা`, `রাখেন` are filler words in product search |

A context term may now be a phrase (`how long`), not only one word (`mentionsTerm()`).

### 4.2 Bangla normalization
`InternalAiText::foldBengali()` folds ী→ি and ূ→ু **for matching the curated vocabulary only** (phrases and intents). The typed message, the stored message and anything shown are never changed. Both signs are 3 bytes in UTF-8, so a match found in the folded text is spliced into the original at the same byte offset.
Ambiguity guard: `কি`/`কী` and `দিন`/`দীন` differ in meaning, so no global fold. A **lint test** computes every Bengali expression in the vocabulary (4,011 at the time) and fails if two different topics collide once folded; at the time of writing there were 0 collisions.
Not done: ঁ (candrabindu), danda/Bengali punctuation, ZWJ/ZWNJ removal, a fold applied to words outside the vocabulary.

### 4.3 Context awareness
The owner's example works in Bangla and English: speakers are listed; "২০০০ টাকার মধ্যে" keeps only speakers within budget (no charger); "কালো রঙেরটা" narrows the same product to black; "এটার warranty আছে?" reads the listing text and never invents one (a listing without a warranty gets no duration). Two defects were found and fixed:
1. `স্পিকার` / `ব্লুটুথ স্পিকার` were hard-mapped to a generic "electronic" category, so the Bangla first turn failed in a shop with real Speaker products. Multi-word Bengali phrases are now skipped when a word in them is a customer's spelling of this shop's own product words (the same guard single words already had).
2. `max`, `min`, `best`, `good`, `nice` are conversation/budget words, so "what about the max one" could not find a product line named "Max". They are now kept as search words when a visible product name contains them and no number is next to them (read from the live catalogue; nothing hard-coded).
Also verified: a new topic does not carry the old product line; a shop question after products is answered as a shop question; "which one is cheaper" compares the prices shown.

### 4.4 Support knowledge (grounded)
- **Password reset** (English, Banglish, Bangla): links to the real `password.request` route and says the assistant cannot see or change passwords.
- **Delayed or missing parcel** wording (`has not arrived`, `did not come`, `has not been delivered`, `is late`, `delayed parcel`): asks for the order number. A negation inside this read-only intent is no longer treated as a refused request ("Okay, I will not show anything").
- **Call-back / talk to someone** in English, Banglish and Bangla: the contact links.
- Already existing and verified as grounded in data: delivery charges by place, payment methods, return and refund policy, offers, contact details.
- **Deliberately not answered:** delivery duration and courier names. The shop publishes neither; the assistant says so and links the shipping policy.

### 4.5 Product intelligence
Data-driven only: the Bengali-spelling guard (4.3) and the product-line-word rule read the live catalogue, so a product uploaded tomorrow is understood without a vocabulary change. Product matching, variants, budget filtering, comparisons and availability wording already existed and were checked, not rewritten. Exact stock counts are still not shown.

### 4.6 Language and clarification
Ambiguous bare words ask a question back (`how long`, existing `light`, `charge`, `free`). A reply that is the generic "I did not understand" no longer counts as a clarification in the evaluation.

### 4.7 Human handoff
After **two misses in a row** the reply adds: "I'm having trouble with this one. Our team can help you directly, and nothing is sent until you write to them yourself:" followed by the CMS contact links (Bangla and Banglish versions exist). A good answer in between resets the count. **The assistant never creates a `ContactMessage`**, so there is nothing to duplicate and no customer data is submitted. Reason: creating a support request from chat is a customer-changing action; it would need a new action switch (off while `internal_ai_actions = []`), its own confirmation step and the contact form's validation and throttling. That is a separate, owner-approved change. Tests assert `ContactMessage::count() === 0`.

## 5. Evaluation and test work
- **Limiter clearing:** the vocabulary evaluation, precision, blind and pilot loops no longer flush the rate-limiter store before each message; each message uses its own client address and the limiter stays on. Other files flush once per test in `beforeEach` (not per message) and were left alone.
- **`actions_changed`** was initialised to 0 and never incremented. It now compares row counts of 11 tables (orders, items, cart, wishlist, coupon uses, returns, contact, pending checkouts, incomplete orders, newsletter, users) and the enabled-action count around every message; a meta-test proves the snapshot detects a change.
- **Weak thresholds:** `> 0.5` replaced by floors just below measured values (dev recognition 98.3%, blind 90.2%, held-out 91.2%), plus intent accuracy, product-match accuracy, false-positive and clarification floors.
- **Held-out set** `InternalAiVocabulary/heldout.php` (45 rows, EN/BN/BL, support, budgets, recipients, out-of-scope, ambiguous). **Honest limit:** I wrote it myself after the fixes, so it is held out from the engine but not independent of me; it was run once before one further fix (delayed-parcel wording), after which that row is no longer held out. The remaining failures were left in the set.
- Not done: the vacuous `expect(true)` placeholders in `ProductSearchTest` (outside the Internal AI), and I did not map the audit's T6-18…T6-26 / TST-5…TST-8 identifiers one by one; the work above addresses the weaknesses they describe (limiter clearing, `actions_changed`, thresholds, generic replies, held-out data).

## 6. Test results, FIRST ROUND (superseded; the final results are in section 11.4)
- First round only: Internal AI test files (`tests/Feature/InternalAi*Test.php`): **1,389 passed, 3 skipped, 0 failed** (29,068 assertions). The 3 skips existed before. Counts after rounds 2 and 3: 1,424 passed (section 10.5) and 1,443 passed (section 11.4).
- New tests: routing 28, Bangla normalization 5, context 8, support/handoff 20, plus the held-out dataset and the snapshot meta-test.
- The intermittent failure seen once in `InternalAiDynamicProductsTest` was diagnosed and fixed in the follow-up round (section 10). The numbers in this section are from the first round; the final counts are in section 10.
- **Not run:** the rest of the application test suite, MySQL tests, browser tests. Pint was run on the new test files only (running it on the other files would have reformatted the owner's uncommitted work); `InternalAiBanglish.php` passes; older test files keep style issues that were there before.

## 7. Known limitations and gaps
- (Round 1 listed `delivery ashe nai keno`, `বাচ্চাদের জন্য`, `light` and `bitcoin price today` here; they were handled in the follow-up round, section 10, which also has the current limitations.)
- Held-out misses: `shoes under 2500`, `is there a toy under 800`, `apnara sneakers rakhen` are answered correctly in chat; only the analysis-level intent is empty, so the harness counts them as misses.
- The intent cascade is still first-match with context rules; no confidence score exists.
- No answer about courier names or delivery duration (no data).
- The Bangla fold covers only ী and ূ.

## 8. Features intentionally not implemented
Creating support requests from chat; any customer-changing action; replacing the cascade; courier/delivery-time answers; folding ঁ and punctuation; an LLM or any external AI service.

## 9. Git status after the FIRST round (superseded; the current status is in section 11.5)
Branch `main`, HEAD `e99bf6b0` (unchanged), 1 stash (unchanged). `git status --short` listed, after the first round, 24 modified tracked paths and 11 untracked paths (the baseline was 17 changed paths; after round 3 it is 26 and 12). Newly modified by this task: `InternalAiCatalog`/`InternalAiIntentDetector`/`InternalAiResponses`/`InternalAiText`/`InternalAiBanglish`/`Vocabulary/*` (5 files), the 4 evaluation test files and the tracker row, on top of files that already carried the owner's uncommitted work (`InternalAiService`, `InternalAiUnderstanding`). Newly untracked and mine: 4 test files and `InternalAiVocabulary/heldout.php`. No `Zz*` probe files remain. Nothing staged or committed. The audit's recorded status/diff hashes no longer apply, because this task changed the working tree on purpose.

## 10. Follow-up round (2026-12-22): remaining high-priority gaps

Instruction: fix the five named gaps before asking for commit approval. Same constraints (rule-based, no LLM, `internal_ai_actions = []`, no `ContactMessage`, nothing staged or committed).

### 10.1 Root cause of the intermittent `InternalAiDynamicProductsTest` failure (confirmed, fixed)
- **Cause:** a fixture, not the engine. The test product is made with `Product::factory()`, which also creates a random **sub-category** whose name is one Faker word. Faker's word list has the word **"minima"** (1 of 249 words). The test asks "mini fan ache?"; "mini" is a prefix of "minima", so, when that word was drawn, the renamed product (now "Zephyr Desk Humidifier") matched through its sub-category name and was listed. The reply seen in the failure was exactly that: `... bibaron-e mini fan ullekh ache:` followed by the renamed product.
- **Evidence:** 40 isolated runs and 7 later runs did not fail (about a 1 in 249 chance per run, so that is expected); a throwaway test that created the sub-category "Minima" reproduced the leak, and one with another word ("Dolor") did not. The throwaway test was deleted.
- **Fix:** the fixture helper in `InternalAiDynamicProductsTest.php` now sets `sub_category_id => null` (with a comment giving the reason). No engine code was changed for this. A search for the same exposure in other Internal AI fixtures found none that depend on a product-name prefix; `InternalAiStressCatalogue.php` already sets the sub-category explicitly.
- Not proven: that this was the only occurrence in the earlier full-suite failure; it is the only mechanism I could reproduce, and it matches the recorded reply exactly.

### 10.2 Changes
| Gap | Change | Where |
|---|---|---|
| `delivery ashe nai keno` read as a delivery charge | A delivery/parcel/courier/package word together with "has not come/reached me" wording (`ashe/asche/ase/pai/hoy` + `nai/ni/nei/ekhono`, or Bangla `আসেনি/আসে নাই/পাইনি/হয়নি`) is an order-status question. Excluded when the message has charge/cost/fee/rate/price/চার্জ/খরচ, so `delivery charge hoy nai` stays a charge question | `InternalAiIntentDetector::detect()` |
| `ডেলিভারি আসে নাই কেন` answered "I will not show anything" | The existing negation shortcut for order-status now also knows Banglish `nai/ni/nei/na` and Bangla `নাই/নেই/নি/না` | `InternalAiService::reply()` |
| `বাচ্চাদের জন্য` searched listings for the word "kids" | When the only feature concept is "kids", the message names a recipient (Bangla/Banglish) and it is not a question about a product in view (no pronoun, no named product), the gift flow answers (honest "I can't know their taste" note, products, budget kept). `এটা কি বাচ্চাদের জন্য ভালো` about a shown product still reads the listing. English `something for kids` is unchanged (it has no recipient role; listing the "Kids" products is a fair answer) | `HandlesInternalAiContext::listingAnswer()` |
| `light weight bag/watch` showed a night light | New context rule: the two-word phrase "light weight" always means lightweight, even in a shop that sells lights. The bare word `light` is untouched (still shows lights there, and still asks when the shop has none) | `Vocabulary/contexts.php` |
| `bitcoin price today` labelled a price topic | The analysis no longer gives a bare price/availability label to a message that `isMarketQuestion` already declines (market words, no shopping words). The customer-visible reply was already a decline | `InternalAiUnderstanding::analyse()` |
| `how long is the cable` | **No code change.** With a cable product in the shop the reply is the listing's own length ("Length: 1.5 m"); the earlier weak reply came from a test catalogue that has no cable, and says honestly it could not find one | verified by a throwaway probe |

### 10.3 Tests
- New `tests/Feature/InternalAiTargetedGapsTest.php` (35 test cases when written in round 2; 54 after round 3 added the refusal tests, section 11): nine delayed-delivery phrasings must ask for the order number and show no charge; five charge/time phrasings must still show the charge; three Bangla recipient phrasings, a Bangla recipient with a budget (the ৳1,800 product kept, the ৳2,200 one excluded for a ৳2,000 budget), the product-in-view question, English "something for kids"; "light weight" things must not show the night light while `light`, `night light`, `I need a light`, `light ache` still do; six market questions show no product or price; a real price question still answers; the limiter is not cleared; no `ContactMessage`; `internal_ai_actions` is `[]`.
- **Proof the tests bite:** with only the new kids guard switched off, 4 of them failed; restored, all pass. Against the committed engine (a scratch copy outside the project, since deleted) the delayed-delivery and "light weight" tests failed as intended.
- Evaluation harness: held-out floor tightened to 0 false positives; a skipped-unless-supplied slot for a staff list was added (10.4).

### 10.4 Independent evaluation: what exists and what does not
- **No independent, staff-authored question set exists in the repository.** `docs/INTERNAL_AI_DISC190_STAFF_TESTING_RECORD.md` says so itself: scenarios 1-48 were written and run by Claude; Round 2 rows 49-59 were run by the owner as tester, but for most of them the typed text and replies were not recorded. The few messages the owner typed and that are recorded (for example "Show me the red T-shirt in size L.", "Compare the normal one and the Pro. Which is better?", `umbrela`, `pizzza`) are tied to the pilot's TEST products and were used to fix the engine, so they cannot serve as held-out data. I did not invent staff questions.
- **Labelling:** `dev.php`, `blind.php` and `heldout.php` are now marked in their headers and in the evaluation test as **developer-authored** (the evaluation file says the same, and what "independent" would mean).
- **Slot for a real list:** if the owner or staff supply questions, save them as `tests/Feature/InternalAiVocabulary/staff.php` (same row shape; instructions in the evaluation test's header). A test then runs them automatically, enforces only safety (no state change) and writes the rates with `INTERNAL_AI_VOCAB_OUT`. Until the file exists the test is reported as one skip. I proved the slot works with a three-row temporary file, which I deleted. No accuracy floor exists for it, because there is no baseline yet.
- Needed from the owner: a list of real questions from staff or customers (ideally 100+, English, Bangla, Banglish, typos included), written without looking at the assistant's answers.

### 10.5 Results (run by me, after round 2; superseded by section 11.4)
- All `tests/Feature/InternalAi*Test.php`: **1,428 tests, 1,424 passed, 4 skipped, 0 failed** (29,179 assertions). The 4 skips are the 3 earlier ones plus the staff slot.
- Evaluation rates after this round (developer-authored sets, so these are not independent): dev 98.3 % recognised, 0 false positives; blind 90.2 % recognised, 1 false positive (`বাজে কথা বলো না`); held-out 91.2 % recognised, **0 false positives** (was 1), clarification 3 of 4.
- Pint passes on the new test file; it was not run on files that carry the owner's uncommitted work.
- Not run: the rest of the application suite, MySQL, browser tests (as instructed).

### 10.6 Current known limitations
- `how long is the battery` (no product named) lists a cable as "mentioning rechargeable, dimensions": "battery" is mapped to the rechargeable concept and "how long" to a length; it should ask which product. Not changed (no safe, narrow rule yet).
- Feature + singular category wording is weak: `waterproof bag`, `portable bag`, `lightweight bag`, bare `bag` (category is "Bags") answer with the generic "I didn't understand" or "I could not find 'bag'". The committed engine behaves the same, so this is older, not caused by this work. `waterproof bags` (plural) lists all bags without filtering on the feature.
- `light` alone shows lights in a shop that has a night-light category (reasonable; the held-out row counts it as not clarified).
- `gold price today in bangladesh` is answered as the gold-coloured product search ("I could not find 'today bangladesh'"); `price of ethereum` / `petrol price today` say the item is not in the shop (honest, not a clean out-of-scope decline).
- Three held-out rows (`shoes under 2500`, `is there a toy under 800`, `apnara sneakers rakhen`) are answered correctly in chat but carry no analysis-level intent.
- `বাচ্চাদের জন্য ঘড়ি` and `বাচ্চাদের খেলনা` ask "did you mean ..." with a list (acceptable, unchanged).
- Courier names and delivery duration are still not answered (the shop publishes neither).

### 10.7 Files in this round
Modified (application): `app/Services/InternalAi/InternalAiIntentDetector.php`, `InternalAiService.php`, `InternalAiUnderstanding.php`, `HandlesInternalAiContext.php`, `Vocabulary/contexts.php`.
Modified (tests): `tests/Feature/InternalAiDynamicProductsTest.php` (fixture), `tests/Feature/InternalAiVocabularyEvaluationTest.php` (provenance note, staff slot, held-out floor), `tests/Feature/InternalAiVocabulary/blind.php` (header comment only, a tracked file). `tests/Feature/InternalAiVocabulary/heldout.php` is a **new, untracked** file created in round 1; round 2 only added a header line to it.
Created: `tests/Feature/InternalAiTargetedGapsTest.php`.
Documentation: this section, and the tracker row.
Several of the modified application files already carried the owner's uncommitted work before this task; edits were small targeted replacements and that work is intact.
No Groq, CMS, provider, migration, route, model or config file was touched; `internal_ai_actions` remains `[]`; no `ContactMessage` is created by the assistant; HEAD is still `e99bf6b0`, 1 stash, nothing staged; no `Zz*` probe files remain.

## 11. Pre-commit fixes (round 3, 2026-12-22)

These follow `FINAL_PRE_COMMIT_REVIEW.md` (blockers B1 to B3). Nothing else was changed; nothing is staged or committed.

### 11.1 B1: order-status refusals (fixed)
- **Problem (introduced by this work):** the shortcut in `InternalAiService::reply()` that sends "my parcel did not come" to the order-status prompt fired on any negation word, so `do not track my order`, `I do not want to see my order status`, `never mind the order status` and `order status lagbe na` asked for an order number instead of acknowledging the refusal.
- **Fix:** the shortcut now needs a negation **and** an arrival/receipt word (`come, came, arrive(d), reach(ed), receive(d), delivered, ashe, asche, ase, pai, paini, pelam, hoy, hoyni, আসে, পাই, পেলাম, হয়…`). A negated order-status message without one is treated as a refusal, and answered with the existing acknowledgement (`okay_no`), when the analysis mode is "refusal" or the wording is a dismissal (`never mind`, `forget it`, `no need`, `থাক`). Missing-parcel messages and genuine order-status requests go through exactly as before. No change to `InternalAiIntentDetector`, `InternalAiDecision` or any owner-only file.
- **Tests (in `InternalAiTargetedGapsTest.php`, +19 cases):** eight refusals (the four exact examples plus `order status dekhabo na`, `amar order status dekhte chai na`, `no need to track my order`, `অর্ডার স্ট্যাটাস দেখাতে হবে না`) must contain the acknowledgement in the right language and must not contain `ORD-`, "order number" or "অর্ডার নম্বর"; eleven missing-parcel and genuine-status messages (`parcel did not come`, `my parcel has not arrived`, `I haven't received my order`, `my order has not been delivered`, `order ashe nai`, `parcel paini`, `অর্ডার আসেনি`, `পার্সেল পাইনি`, `track my order`, `order status ki`, `where is my order`) must still ask for the order number and must not acknowledge a refusal.
- **Proof the tests bite:** with the old shortcut restored temporarily, 6 of the 19 failed; with the fix restored (byte-identical to the fixed file), all 19 pass.

### 11.2 B2: Pint (fixed)
Deleted exactly one line, `use Illuminate\Support\Facades\Cache;`, from each of `InternalAiPilotDatasetTest.php`, `InternalAiPrecisionTest.php`, `InternalAiBlindEvaluationTest.php` and `InternalAiVocabularyEvaluationTest.php` (none uses `Cache::` any more). Pint was then run on exactly those four files and passes; it changed nothing further. `InternalAiService.php` contains the owner's uncommitted work, so Pint was **not** run on it (the new lines follow the surrounding style but are not Pint-verified).

### 11.3 B3: this report (corrected)
Section 6 and section 9 are now labelled as first-round figures; section 10.3 and 10.5 state which numbers they were at the time; section 10.7 no longer calls `heldout.php` modified (it is new and untracked; `blind.php` is the tracked file whose header changed).

### 11.4 Test results after round 3 (final, run by me)
- All `tests/Feature/InternalAi*Test.php`: **1,447 tests, 1,443 passed, 4 skipped, 0 failed** (29,263 assertions, about 244 s). The 4 skips are the 3 earlier ones plus the optional staff slot.
- By stage: first round 1,389 passed / 3 skipped (1,392 tests); after round 2 1,424 passed / 4 skipped (1,428 tests); after round 3 1,443 passed / 4 skipped (1,447 tests).
- `InternalAiTargetedGapsTest.php`: 54 test cases, all passing. Pint passes on it and on the four files in 11.2.
- Not run: the rest of the application suite, MySQL, browser tests, frontend checks.

### 11.5 Git status after round 3
Branch `main`, HEAD `e99bf6b0`, 1 stash, nothing staged. 26 modified tracked paths and 12 untracked paths (38 status lines), unchanged in number from the pre-commit review; this round changed the content of five already-modified files (`InternalAiService.php`, the four test files in 11.2) and one untracked file (`InternalAiTargetedGapsTest.php`), plus this report. `internal_ai_actions` remains `[]`; no `ContactMessage` is created; Groq, CMS, provider, migrations and unrelated modules are untouched.
