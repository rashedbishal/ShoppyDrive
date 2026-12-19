# Internal AI — Current State Assessment

Date: 2026-12-19. Scope: the rule-based Internal AI (`app/Services/InternalAi`, 8,554 lines in 25 files plus `Vocabulary/`), as it exists in the working tree today (71 uncommitted paths; nothing committed, nothing changed by this assessment).

How to read this report. Each claim is tagged:

- **[Verified]** I ran it or read the code today.
- **[Test evidence]** an existing automated test or a past report says so, and I did not re-derive it.
- **[Observation]** my judgement from what I saw.
- **[Assumption]** not proven.

Method for the understanding probe: about 120 messages sent through the real `assistant.chat` endpoint against an in-memory SQLite database seeded with 17 fabricated products (a fresh session per message, unless stated). The dev database was not used and no code or setting was changed. The probe lives only in the session scratch folder, not in the repository. **It uses a catalogue I wrote, so it shows how the engine behaves, not how real customers phrase things.**

---

## 1. Executive Summary

**What is the actual condition?** A large, careful, deterministic assistant that is safe by construction but narrow in understanding. It is reliable when the customer uses a product's name, a close misspelling of it, or a concept that someone has already listed (waterproof, rechargeable, foldable…). It is brittle when the customer describes the need in other words, uses a plural, asks a comparative question, or follows up on a product with variants.

**What can it reliably do today?**

- Find a product by name, partial name or keyword, including freshly uploaded products with no description **[Verified]**.
- Answer price, stock and specification questions from the product's own data, and say so honestly when two fields disagree **[Verified]**.
- Resolve "the second one", "how much is it", and a colour narrowing a variant list **[Verified]**.
- Answer delivery charge, offers and return policy from CMS data, in the customer's script (English, Bengali, Banglish) **[Verified]**.
- Refuse every customer-changing action while the CMS boxes are unticked, without changing anything **[Verified]**.
- Run the full ordering and account actions when the boxes are ticked **[Test evidence: 843 AI tests, plus a 47/48 staff-pilot run I executed on the dev database]**.

**Biggest weaknesses (all new today, all reproduced):**

1. A product question containing "warranty" is routed to shop-level information, so "does the quantum widget have warranty" answers "I don't have that information" even when the product's description says "2 year warranty".
2. A plural breaks a product search: "lamps" is not understood, and "show me lamps" says it could not find "night light" (a word the customer never typed).
3. A misspelling can return an unrelated product as if it were a match: "umbrela" returned the Laptop Riser under "Here is what I found".
4. Size never narrows variants. "L", "Red L price" and "blue t-shirt in L" still list sizes that were not asked for.
5. Follow-ups lose the product in places: "and the pro?" led with an unrelated "Kiln Mitt Pro"; "which one is better" is not understood.
6. No part of this has been validated with real customers.

**What should be improved first?** The P1 list in section 10: the warranty routing, the plural/synonym rewrite, the unrelated-product fallback on typos, and size narrowing. They are small, local, and each can be pinned with a regression test.

**Suitable for?**

- **Staff testing: yes.** It has already been exercised this way on the dev database (47 of 48 scenarios).
- **Limited customer testing: read-only only** (all action boxes unticked), with the P1 items fixed first and a staff member reviewing the unknown-message log daily. **[Observation]**
- **Customer testing with ordering/account actions ticked: not yet.** Not because I found a security hole (I did not), but because real people have never used it, and a wrong-information answer next to a real order is a trust risk. **[Observation]**

I found no P0 (data exposure, wrong order, financial error) in what I probed or read. I did not re-audit every checkout and race path today; that rests on earlier tests (section 8).

---

## 2. Current Architecture

**[Verified, from code]**

- `AiAssistantController::chat()` picks one provider: Internal AI or Groq. There is no fallback from one to the other. Internal AI keeps its context in the server session and ignores browser-sent history.
- Pipeline: `InternalAiService::respond()` → language detection (en/bn/bl) → `InternalAiUnderstanding::rewrite()` (typo/synonym/phrase rewriting using the lexicon, the vocabulary library, the CMS vocabulary and the catalogue's own words) → flow entry (ordering, phone and address flows) → `InternalAiIntentDetector::PATTERNS` (first match wins) → handlers → `InternalAiCatalog` (product search) / `InternalAiProductFacts` (spec answers) → `AiAssistantTools` for actions.
- Product search is two tiers: product name and `meta_keywords` first, then (only if nothing matched) descriptions, specifications, category, sub-category, brand and variant values, all read live from the tables. The word list used for typo correction is cached by a catalogue-version stamp that product saves bump (10-minute backstop for bulk writes).
- Actions are an allowlist read from the CMS (`internal_ai_actions`, six keys). Saved value wins; with nothing saved it falls back to `INTERNAL_AI_ACTIONS` in `.env`, default empty.
- Orders go through `InternalAiCheckoutBridge`, which reuses the real checkout; a "yes" only counts straight after a summary.
- **Groq:** `AiAssistantService` is untouched. But `AiAssistantTools`, `AiAssistantController`, `AiAssistantConfig` and `AppServiceProvider` are modified (uncommitted). The `AiAssistantTools` change is additive (an optional pinned product, null by default, so the Groq path is unchanged) and the Groq tests pass. So "Groq is unchanged" is true of its service and its behaviour, but not of every file it uses.

---

## 3. Capability Matrix

| # | Capability | Status | Evidence |
|---|---|---|---|
| 1 | General customer questions | Partially working | Delivery, offers, return policy, hours answered correctly (probe). Warranty routed wrongly (F1). Anything outside the shop's data says "I don't have that information" and links Contact (honest). |
| 2 | Product discovery, recommendations | Partially working | Name/keyword/budget lists work. "best earbuds" lists both earbuds in stock order, no judgement (by design: "I can't judge personal taste"). Need-based requests ("something to sit on") are not understood. |
| 3 | Product name and keyword recognition | Working and verified (names); partially (everything else) | Exact, partial, case, punctuation, many typos pass. Failures: plurals (F2), "erbuds", "ear buds", an unrelated product on "umbrela" (F3). |
| 4 | Specifications and attributes | Partially working | Load capacity, weight, fabric answered from the listing; disagreement between fields is reported. "does it fold" fails while "is it foldable" works (concept list is lexical). Warranty broken (F1). |
| 5 | Variants and price | Partially working | Colour narrows correctly and bare "L" is understood in context. Size does not narrow (F4). Unavailable size gives "xl clothing" wording (F5). Flash-sale price is used. |
| 6 | Bengali | Partially working | Product names, "আছে?", "দাম", delivery answered in Bengali script. Several short Bengali phrases rewrite oddly ("শার্ট আছে?" → "clothing"). |
| 7 | English | Partially working | Strongest language. Failures listed in section 4. |
| 8 | Mixed / Banglish | Partially working | "trekmate stool er dam koto", "sada ta", "ami eta kinbo" work. "kototuku weight nite pare" is not understood. |
| 9 | Context and follow-ups | Partially working | Pronouns, ordinals, "what about battery", topic switch and return all work. "and the pro?", "which one is better", "size L" after a variant product do not (F7). |
| 10 | Guest checkout | Implemented, tested on dev DB | 843 AI tests + 48-scenario run. No real guest has used it. |
| 11 | Authenticated checkout | Implemented, tested on dev DB | Same. |
| 12 | Order tracking | Working and verified | Guest must give order number (probe: "my last order" asks for it); logged-in sees own orders only (tests). |
| 13 | Account management | Implemented, tested on dev DB | Address, phone, default address through the existing rules. |
| 14 | Wishlist | Implemented, tested | Refused with no change when box unticked (probe). |
| 15 | Coupon handling | Implemented, tested | Needs the exact phrase "add coupon CODE" at the summary; a bare code is not recognised (earlier finding). |
| 16 | Order cancellation | Implemented, tested | Reuses existing cancellation rules; refused when box unticked (probe). |
| 17 | Security and isolation | Working and verified (as far as tests go) | No cross-account data in tests or probe. See section 7. |
| 18 | CMS and catalogue sync | Working and verified | A product uploaded mid-conversation was found on the next message, without any keyword work (probe). |
| 19 | Error handling, fallbacks | Partially working | Safe, but some wording misleads (F5, F6, "I didn't understand" for a product we simply don't stock). |
| 20 | Performance, maintainability | Unknown / needs validation | One product message ran 33 queries (about 20–40 ms on in-memory SQLite). No MySQL or production-size timing. The service files are large (`InternalAiService` 1,416 lines, `HandlesInternalAiOrdering` 1,200), with intent ordering that is easy to break (see F1). |

---

## 4. AI Understanding Quality

**It is lexical matching with layers of rewriting, not understanding.** The code says so itself ("Spelling only: this is lexical matching, not understanding of what the word means"). That is an acceptable design for a rule-based assistant, but it sets the ceiling.

**Verified failures (fresh-session probe):**

| ID | Input | What happened | Why it matters |
|---|---|---|---|
| F1 | "does the quantum widget have warranty" (description says "2 year warranty") | "I don't have that information", Contact link | The `store_info` intent pattern contains `\bwarranty\b` (`InternalAiIntentDetector.php:61`) and runs before the product-facts handler, so a product warranty question never reaches the product. A wrong "no information" about a stated fact. |
| F2 | "lamps", "show me lamps", "lamps price" | "I didn't understand" / `could not find "night light"` | The plural is rewritten to a vocabulary word the shop never sold. "lamp" works. |
| F3 | "umbrela" (typo) | "Here is what I found: Ergolift Laptop Riser" | A near-miss typo fell through to an unrelated product shown as a result. |
| F4 | "L", "Red L price", "blue t-shirt in L", "tshirt size L red ache?" | all sizes listed; last one shows total stock 12 not the 4 for Red L | Size values never narrow, only colours do. "size L" on its own lists other products that merely mention "size". |
| F5 | "tshirt", "t shirts", "শার্ট আছে?", "xl tshirt" | `I could not find "clothing"` followed by the T-shirt | The message contradicts the list under it. |
| F6 | "who is the prime minister" | `I could not find "who minister" in the shop` | Out-of-scope is not recognised when it contains word-like terms. The joke and weather questions are refused properly. |
| F7 | "nova earbuds" then "and the pro?" | leads with "Kiln Mitt Pro" | The follow-up matched the word "pro" across the catalogue instead of using the product in view. "which one is better" and "difference between them" are not understood. |
| F8 | "does it fold" (listing says "Foldable") | `could not find "fold"` | Only wordings in `InternalAiFeatureConcepts` (47 concepts) are linked to description text. |
| F9 | "airpods", "headphone", "hot pot holder", "gloves for oven", "something to sit on while camping" | "I didn't understand that…" | Not stocked or not named. For items we do not sell, "we don't have that" is the honest answer; "I didn't understand" implies the customer did something wrong. "do you sell iphone" gets the better wording. |
| F10 | "hammock for 2 people" | `could not find "people"` above the right product | Noise in the message. |

**What worked well (verified):** "foldng stol", "hammok", "hamock price", "NOVA EARBUDS!!!", "nova earbuds pls", "camp stool ache?", "trekmate stool er dam koto", "ট্রেকমেট স্টুল আছে?", "how heavy is the chopping slab" (reports 1.2 kg vs about 500 g disagreement instead of picking one), "is it foldable", "how much weight can it hold", "mini one price", "sada ta", and "price", "dam", "koto", "ache?" alone, which ask "Which product?" instead of guessing.

**Do not read the earlier blind datasets as customer accuracy.** **[Test evidence]** The first blind round was 79.4% correct, 13.6% safely clarified, 7.0% wrong; the second holdout about 80% / 16% / 4%. The authors of the datasets and the engine are the same, the first dataset was then tuned on, and 395 cases is small. A real figure needs real messages.

---

## 5. Product Catalogue Intelligence

**[Verified]**

- New products are searchable immediately by name, even with no description or keywords ("Zephyr Neck Fan"; "Quantum Widget" uploaded mid-conversation).
- Descriptions, specifications, category, sub-category, brand and variant values are used, but only as a **second tier**, when no product name or keyword matched at all.
- Unpublished products are not shown (the draft product never appeared). Out-of-stock products are shown as "Out of stock"; there is no restock information.
- Incomplete data is reported honestly ("The listing does not specify: rechargeable") rather than invented.
- Similar names are separated: "nova earbuds" returns only the base model; "nova earbuds pro" only the Pro; "lumina lamp" returns both and asks nothing; "mini one price" resolves correctly.
- Dynamic vocabulary comes from the catalogue's own words (typo correction and Bengali-letter matching) and from the CMS vocabulary page.

**Limits:**

- A customer who describes the need in words the listing does not contain will get nothing. Synonyms must come from the lexicon or the CMS vocabulary page; nothing generates them from the catalogue.
- Facts are limited to the concept list, so a new kind of question needs a developer (F1, F8).
- Each search is `LIKE '%word%'` over description and JSON columns with a row cap (60/80). Cheap at a few thousand products; unmeasured beyond that **[Assumption, as the DISC-183 report notes]**.
- Product facts shown to guests include exact stock counts ("In stock (6)"). I did not check whether the storefront shows the same; if it does not, that is a small business-information leak **[Observation]**.

---

## 6. Customer Journey Evaluation

**Strengths [Verified]:** no guessing when unsure (it lists choices or asks "Which product?"), the reply script follows the customer, an order needs a summary then a "yes" straight after (a "yes" right after an unrelated answer is refused; fixed in this cycle and re-run live), and it hands customers to the normal pages when an action is switched off.

**Friction:**

- Variant follow-ups: after the T-shirt list, "size L" jumps to unrelated products (F4); "red" then "price?" lose the product. The same chat with just "L" then "blue" works. So the journey depends on the exact word.
- Repeated "I didn't understand" with the same canned text and no hint of what to try next, other than the generic examples.
- Ordering needs "I want to buy X" or "place an order for X". A bare "buy X" or "order X" shows the product. Customers who type the short form will think nothing happened.
- Coupons need "add coupon CODE".
- "How do I buy" says "I can't place the order for you" even when ordering is on (earlier finding; reproduced above with actions off, where it is correct).
- Guests and logged-in customers see the same product answers. Account questions ask a guest for an order number and never show anyone's orders.
- Consistency with the website: prices, flash-sale prices and stock come from the same models; coupons and checkout reuse the real services. I did not compare screen by screen.

---

## 7. Security and Reliability

| Question | Answer | Basis |
|---|---|---|
| Own account only | Yes | Probe plus tests: another customer's order never shown (including "my last order") |
| Guest tracking needs verification | Yes (order number, phone) | Probe + tests; rate limits on failures |
| No order without explicit confirmation | Yes | Tests; live re-run of scenarios 11 and 32 |
| Duplicate submissions | Guarded | MySQL race tests 837/837 in DISC-189 on a disposable DB **[Test evidence, not re-run today]**; file locks, not proven on a host without cross-worker locking |
| Stock and price revalidated | Yes, through the real checkout | Tests |
| Coupon maths = website | Reuses the website service | Tests |
| Address/phone rules | Reuse existing rules | Tests |
| Cancellation eligibility | Reuses `OrderCancellationService` | Tests |
| Disabled actions stay disabled | Yes | Probe: cancel, wishlist, coupon, order all refused with "nothing was changed" |
| State leak between customers | None found | Session-owned state with an owner check; tests |
| Groq independent | Behaviourally yes | See section 2 caveat about shared files |

**Risks (none a P0, but worth recording):**

- The pilot has run only against the dev database, by me. No staff member has tried to break it.
- Rate limits: 60 chat messages/hour per visitor, 5 order attempts per 10 minutes. A shared mobile IP could hit them; real-world effect unknown.
- Wrong-information answers (F1, F3, F4) are not security problems but are the likeliest cause of a customer losing trust or ordering the wrong variant. The order summary lists the exact variant and total before "yes", which limits the damage **[Test evidence]**.

---

## 8. Test Coverage and Actual Results

**Run today [Verified]:**

| Run | Result |
|---|---|
| Full suite, `php artisan test --compact`, SQLite in memory, Vite stopped | 5,053 tests: 4,978 passed, 0 failed, 75 skipped, 45,926 assertions, 8 min 25 s, exit 0 |
| AI set (28 files plus admin language and settings tests) | 843 tests: 840 passed, 3 skipped (MySQL-only races), 24,491 assertions |
| `PreloadLinkHeaderTest` while the Vite dev server runs | Fails (environmental: `public/hot`); passes with Vite stopped |
| Full suite before the `phpunit.xml` change | Crashed twice with PHP out of memory (512 MB limit, peak about 723 MB, mPDF invoice rendering) |

The `memory_limit` change in `phpunit.xml` is uncommitted.

**Past evidence [Test evidence]:** MySQL on a disposable database (DISC-189): AI set plus website tracking tests, race tests enabled, 837/837; a full-suite MySQL run was never made. The 75 skipped tests include MySQL-only race tests across the site, so a green SQLite run does not cover them.

**Not covered:**

- Real customer messages. All datasets (395 cases) and my probe are synthetic and written by the same side as the engine.
- Scenario 42 of the staff record (31-minute draft expiry in real time) was never run live; only an automated test covers the 30-minute expiry.
- Real SMTP and real queue; mail went to the log.
- Production-size catalogue timing; real MySQL latency.
- Concurrent real users on the real host.

**Synthetic versus real:** 843 passing tests prove the engine does what its authors expected. They say little about what customers type.

---

## 9. Known Limitations

- Rule-based: no learning from conversations. Improvement means editing rules, the lexicon or the CMS vocabulary.
- Requests must name something findable. Need-based wording ("something to sit on") does not work.
- No comparison reasoning (which is better, difference between them) beyond showing both products' facts.
- Fact answers limited to a list of 47 concepts and a lexical match.
- Intent order matters: the first pattern that matches wins, so an early broad pattern can hide a later specific one (F1).
- Cart actions, returns and bonus claims are not offered through chat at all.
- Order and coupon wording is strict.
- Messages longer than 1,000 characters are rejected by the endpoint.
- Unknown messages are logged (sanitised) for the admin; no transcripts are kept. That is good for privacy and means there is no data yet on what real customers ask.

---

## 10. Prioritized Improvement Roadmap

No P0 items found.

### P1: significant understanding problems

| # | Problem | Evidence | Recommended fix | Benefit | Complexity | Risk / dependencies |
|---|---|---|---|---|---|---|
| 1 | Product warranty questions are answered as shop info | F1; pattern at `InternalAiIntentDetector.php:61` | When the message names a product (or the conversation has one in view), let the product-facts handler answer first; keep the shop-level answer only when no product is in view | Correct answer to a common question | Low | Intent order; add a regression test for "warranty" with and without a product |
| 2 | Plurals break product search | F2: "lamps" → `night light` | Singularise product words before the vocabulary rewrite, and make the rewrite never replace a word the catalogue already contains | Fewer false "not found" | Low–medium | `InternalAiUnderstanding::rewrite()` is shared by every flow |
| 3 | A typo can surface an unrelated product | F3: "umbrela" → Laptop Riser | When the only matches come from the weak second tier or a fuzzy correction, say "I couldn't find X; did you mean …?" and do not present them as results | Removes the most misleading answer I found | Low–medium | Interacts with the "other products you can look at" fallback |
| 4 | Size does not narrow variants | F4 | Match single-letter and numeric size values as whole tokens after "size", "in" or "number", and narrow like colours; show the stock of the narrowed variant | Right price and stock for the variant the customer asked about | Medium | Variant matching is also used by the order flow; test both |
| 5 | Follow-ups lose the product in view | F7 | When a product is in view and the message has no product name, treat "and the pro?" / "the pro" as a sibling lookup of that product; make "size L" a variant question of that product | Smoother journeys | Medium | Context handler is the largest file |

### P2: accuracy, catalogue intelligence, usability

| # | Problem | Evidence | Recommended fix | Benefit | Complexity |
|---|---|---|---|---|---|
| 6 | Contradictory "could not find X" above a found product | F5, F10 | Only print "could not find" when nothing is listed below it | Trust | Low |
| 7 | Out-of-scope questions with word-like terms | F6 | Treat "who/why/when is…" with no shop concept as out of scope | Cleaner refusals | Low |
| 8 | "I didn't understand" for items the shop doesn't sell | F9 | Say "we don't seem to have X" when the message names a likely product word | Honesty | Low |
| 9 | Facts limited to listed concepts, "fold" vs "foldable" | F8 | Add stems and concepts from the real unknown-message log after a pilot, through the existing CMS vocabulary page where possible | Real coverage grows from real data | Medium | Needs real traffic |
| 10 | Short wordings for ordering and coupons | Earlier findings | Accept "buy X" with a confirm question; accept a bare coupon code at the summary | Fewer silent no-ops | Medium | Order flow safety: keep the explicit "yes" rule |
| 11 | Comparison follow-ups | F7 | Support "which one is better" by showing a side-by-side of the two products in view | Journey | Medium | Must not claim a "better" product |
| 12 | Exact stock counts shown to guests | Section 5 | Compare with the storefront; match it | Consistency | Low | Business decision |

### P3

- Per-message query count (33): measure on MySQL before optimising; consider a FULLTEXT index only if measurements demand it (needs a migration and approval).
- Split the two 1,000+ line files by intent family to make ordering safer to change.
- Cross-device chat history (not requested; would need transcript storage and approval).

---

## 11. Staff Pilot Readiness

- **Ready.** CMS control works; guide and testing record exist; 47 of 48 scenarios passed on the dev database; failures found (scenarios 11 and 32) were fixed and re-run live.
- Remaining before a human staff round: tell testers about F1–F5 so they do not report them as new, or fix P1 first.
- Staff should use the real unknown-message log and record what customers-like phrasing fails.

## 12. Production Readiness Considerations

- **Not a go for ticked actions with real customers yet.** Needs one round by real staff on a staging copy and a decision on the P1 items.
- **Read-only limited release** is the lowest-risk step: all boxes unticked, Internal AI selected, a staff member reading the unknown-message log daily.
- Nothing here should touch production `.env`. Actions are CMS-controlled, so no environment change is needed.
- Memory: the test suite needs a higher PHP memory limit (`phpunit.xml` change pending your decision to commit); production memory use of the chat itself was not measured.
- The 75 skipped MySQL tests should be run on a disposable MySQL database before any real release.
- Everything above is uncommitted work. Deployment would need your explicit approval.

## 13. Final Recommendations

1. Fix the five P1 items, each with a pinned regression test, and run the AI set and the full suite again.
2. Run a short staff round with real staff, using different wordings from this team's own, and collect the unknown-message log.
3. Decide on read-only customer testing based on that log, not on test counts.
4. Keep the action boxes unticked for customers until a staff round with ordering ticked has been run by staff, not by me.
5. Do not describe the 395-case datasets or the 4,978 passing tests as customer accuracy.

Nothing in this assessment changed code, configuration, `.env` or the database; nothing was staged, committed, pushed or deployed. The Vite dev server (pid 26231) was stopped earlier in this session at your request to run `PreloadLinkHeaderTest`, and it has not been restarted.
