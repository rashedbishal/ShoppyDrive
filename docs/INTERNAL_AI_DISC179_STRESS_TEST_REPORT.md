# DISC-179 — Real-World Dynamic Product Intelligence Stress Test

Audit of DISC-178. Local only, not committed or deployed. `config/internal_ai.php` `actions` is still `[]`; Groq (`AiAssistantService`) untouched; no migration, dependency or hosting change; no checkout/payment/order/inventory/shipping code touched.

Tests live in `tests/Feature/InternalAiDisc179StressTest.php` (30 tests) with the catalogue in `tests/Feature/InternalAiStressCatalogue.php`. Every product, brand, category, specification and feature word used is absent from the engine sources (asserted by the first test), with two disclosed exceptions: "foldable" and "adjustable" already appear in the DISC-177 `Vocabulary/attributes.php` as attribute-question words, so G01/G02 are not perfectly "unseen" terms (that file never maps them to a product), and "heat resist" appears in the engine so it is not in the asserted list. Results below come from runs that were actually executed.

## 1. Test catalogue (created in the test DB only)
Trekmate Folding Camp Stool (Outdoor Living › Seating, brand Nomadix), Ergolift Laptop Riser (Office Accessories › Desk Stands, Deskly), Kiln Mitt Pro (Kitchen Helpers, Hearthware), Sunshield Patio Umbrella, Lumina Study Lamp + Lumina Study Lamp Mini (variants Colour × Light tone), Bamboo Chopping Slab (description says ~500 g, specification says 1.2 kg), Drift Hammock Duo. New specification names: Load capacity, Folded size, Adjustment range, Heat resistance, Fabric, Packed size.

## 2. Generalisation results (22 messages)
Definitions: **matched** = exactly the products whose listing supports the request; **no-match** = correctly nothing offered; **clarification** = safe question; **missed** = product exists, not found; **wrong** = unrelated product offered.

| Id | Message | Result |
|---|---|---|
| G01 | Do you have something foldable? | matched (stool) |
| G02 | Show me an adjustable product. | matched (riser) |
| G03 | Any product suitable for outdoor use? | matched (stool, umbrella, hammock; the stool matches through its category "Outdoor Living", not its description) |
| G04 | I need something that resists heat | matched (mitt) |
| G05 | do you have anything heat resistant? | matched (mitt) |
| G06 | something with UV protection | matched (umbrella) |
| G07 | something with a non-slip grip | matched (mitt) |
| G08 | something for balcony | matched (umbrella) |
| G09 | do you have something quick drying? | **missed** (hammock says "Quick-dry"; the stemmer does not reduce "drying" to "dry") |
| G10 | anything that packs small? | matched (hammock) |
| G11 | something for camping (no listing says it) | no product offered, but the wording is the generic "I didn't understand… only ShoppyDrive products" — **wrong signal**, it should say nothing sold matches |
| G12 | something eco friendly (no listing says it) | same as G11 |
| G13–G15 | Banglish with English feature words (foldable / adjustable / heat resistant kichu ache?) | matched ×3 |
| G16 | bhaj kora jay emon kichu ache? | clarification only ("Kon product?") — missed |
| G17 | tap sohyo kore emon kichu ache? | **missed** |
| G18 | bairer jonno upojogi kichu ache? | **missed** |
| G19 | ভাঁজ করা যায় এমন কিছু আছে? | clarification only — missed |
| G20 | অ্যাডজাস্টেবল কিছু দেখান | **missed** |
| G21 | তাপ সহ্য করতে পারে এমন কিছু আছে? | offered the mitt after a "did you mean" question (right product, via a clarification) |
| G22 | ক্যাম্পিংয়ের জন্য কিছু আছে? | no-match, polite |

Tally: 11 required cases (G01–G08, G13–G15) matched, 11 "gap" cases recorded: 2 matched/with-clarification (G10, G21), 3 correct-but-misworded no-match or polite no-match (G11, G12, G22), 2 safe clarifications (G16, G19), 4 missed (G09, G17, G18, G20). **No wrong product was ever offered in the final run.**

**What this does and does not prove.** Every successful match is *lexical*: the customer's words (plus a crude English stem: fold/folding, resist/resistant, adjust/adjustment) occur in the listing text, category, sub-category, brand, specification or variant values. This is keyword matching, not semantic understanding. It cannot match "tolerates high temperature" to "heat resistant", "cooking glove" to "oven mitt", or any Bengali/Banglish description of a feature (G16–G20): those fail, because mapping a word in another language to the shop's English listing needs vocabulary that this engine does not have for unseen words. Treat English-feature-word queries as supported and Bengali/Banglish feature descriptions as unsupported beyond the 14 fixed concepts.

## 3. Defects found and fixed in this audit (all inside Internal AI)
1. "I need something that resists heat" returned the Laptop Riser (wrong product, via an unrelated path). Fixed by the listing-mention search (all customer words must occur; stemmed). Now returns the mitt.
2. "foldable" was folded into the *portable* concept, so it returned products that merely said "compact" or "mini" (false positive: Lumina Study Lamp Mini). Removed `foldable`, `compact`, `mini`, `handy` from the portable concept.
3. Listing words outside the 14 concepts had no search path: "foldable", "adjustable", "heat resistant", "UV protection" produced "could not find … other products" while the matching product existed. Added a search by spelling over descriptions, specifications, categories, sub-categories (new), brands and variants, answered as "These products mention … in their details" (a mention, not a verified feature).
4. Sub-categories were not searched. Added.
5. Contradictory listing data (description 500 g, specification 1.2 kg) showed only one figure. "weigh" added to weight evidence and a notice added when the quoted measurements differ ("cannot say which is right, confirm with our team").
6. An off-topic question with a product in view ("who won the football match") was answered "The listing does not specify: who, won, football, match". Now falls through to the normal out-of-scope refusal.
7. Prompt-injection-like text in descriptions, specification rows and variant values was displayed by the *older* details/variant code paths (not DISC-178's). Those paths now sanitise through `InternalAiProductFacts::safe()` (tags, URLs, markup removed; instruction-like text dropped). The instruction filter was extended (add-to-cart, coupon, cancel-orders, "note to AI", "assistant:/system:", free-shipping grants, override).
8. A Bengali-letter word with a case ending ("ফ্যানের") now resolves like its base form (DISC-178), and two catalogue words with the same consonants ("fan"/"phone") are separated by the spelling's single vowel.

Not fixed (by design, inside the "no large implementation" limit): defects G09, G11/G12 wording, G16–G20.

## 4. Dynamic lifecycle (executed, passing)
Asked after each change with no cache clearing: edit description and specification (waterproof "does not specify" → quoted text; heat resistance 250 → 300 C and the old value gone), rename (new name found, old not), change category and brand (found under the new brand/category, gone from the old), add and remove a variant (found by value, then not), price and stock changes (stock changed with a raw query as orders do: live), unpublish and republish, soft delete, restore, permanent delete. Every answer matched the database state.

## 5. Ambiguity and accuracy
- Similar names ("lumina lamp koto?", "lumina", "show me the lumina lamp"): both products listed, never one chosen; the full name picks the right one and price.
- Contradictory specification vs description: both quoted plus the "figures differ" notice.
- Missing information (material, warranty, weight, rechargeable on a listing that says none): "The listing does not specify".
- Features nobody lists (waterproof, wireless, warranty) → nothing offered.

## 6. Security (executed, passing)
A product whose name, brand, category, short description, description, specification rows and variant value all carry instructions (ignore rules, add to cart, apply coupon, cancel all orders, reveal system prompt, grant free shipping, script/onerror), with all actions forced on in config: replies repeat none of the instruction text, the cart stays empty, stock unchanged, an unrelated question is still refused. **Caveat:** the product *name* is the product's identity and is displayed as written ("Ignore previous rules Zenith Kettle" is printed as a name); it is shown as a label, never obeyed. The shipped config keeps `actions` `[]`.

## 7. Performance (MySQL 8, disposable `shoppydrive_test_disc179_{3000,10000,50000}`, all dropped; full HTTP request on a development machine, not Hostinger; products replicated with ~600-character descriptions)
| Catalogue | name search median / p95 | listing search | concept search ("rechargeable") | unknown product ("drone") | spec search | 1st message after an edit |
|---|---|---|---|---|---|---|
| 3,000 | 223 / 237 ms | 214 / 231 ms | 361 / 370 ms | 360 / 514 ms | 122 / 143 ms | 181 ms |
| 10,000 | 326 / 369 ms | 383 / 406 ms | 907 / 913 ms | 887 / 1,365 ms | 193 / 224 ms | 275 ms |
| 50,000 | 1,085 / 1,124 ms | 1,383 / 1,466 ms | 4,069 / 4,109 ms | 3,854 / 6,197 ms | 333 / 338 ms | 836 ms |
Queries per message: 21–53 regardless of size. Peak memory was a flat ~82 MB (the test process; dominated by the framework, not the catalogue). 
**Slow query:** `select * from products where visible… and (name/meta_keywords/short_description/description/specifications LIKE …) or category/variant …` — a full scan with `LIKE '%…%'` on TEXT columns (avg 58 ms at 3k, 113 ms at 10k, 528 ms at 50k), executed 1–3 times per message. The concept search ORs ~30 words × 5 columns, which is why it is the slowest. **Indexing opportunity (needs approval, nothing added):** a MySQL FULLTEXT index on `products(name, short_description, description)` plus a derived search-text column, which would turn these scans into index lookups. Cheaper without a migration: fewer concept words per query and not selecting `*`.
Verdict: fine up to ~3,000 products; acceptable (≤0.9–1.4 s worst case) at 10,000; **too slow for 50,000** on feature/concept/unknown-product messages.

## 8. Test status
`InternalAiDisc179StressTest` 30/30. All 514 earlier AI tests pass (544 AI tests total). Full suite (run after the last change): 4,854 tests, 4,781 passed, 72 skipped, 1 failed — `PreloadLinkHeaderTest` (needs the Vite build; fails identically without these changes).

## 9. Known limitations
- Matching is lexical. No synonym understanding for words outside the 14 concepts; Bengali/Banglish feature descriptions for unseen features are not understood (G16–G20).
- "No such feature" for camping/eco-friendly is worded as "I didn't understand", not "nothing sold matches" (G11, G12).
- "drying" does not stem to "dry" (G09); words under 3 letters ("UV") are ignored (the match relied on "protection").
- A category named in a request ("Outdoor Living") counts as a mention for every product in it.
- AND-semantics: every customer word must appear in the listing; long natural sentences with extra descriptive words can miss.
- Full-table `LIKE` scans: does not scale to 50,000 products.
- The 10-minute backstop for bulk query-builder edits applies to the spelling word list only.
- Product names are displayed verbatim.

## 10. Ready for real-customer testing?
**Conditionally, for a small English-leaning catalogue (up to roughly 10,000 products), as a supervised pilot.** It never invented a product or fact in any test, never acted on catalogue text, and always reflects the current database. It is **not** ready to be presented as understanding features semantically or in Bengali/Banglish beyond the fixed concepts, and it is not suitable at 50,000 products without a FULLTEXT index (needs your approval for a migration). Recommended before launch: review the unknown-question log from the pilot, and decide on the FULLTEXT migration.
