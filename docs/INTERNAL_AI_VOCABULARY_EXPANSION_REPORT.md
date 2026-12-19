# Internal AI — Vocabulary Expansion Report (DISC-177)

Status: implemented, **not committed, pushed or deployed**. `config/internal_ai.php` `actions` is still `[]`. `AiAssistantService.php` (Groq) is unchanged. No new architecture, no model, no external service.

**Read this first: vocabulary size is not understanding.** The library holds about 10,000 expressions. That number says how many wordings the engine can look up; it says nothing about how often it answers correctly. Understanding is measured separately in section 7, on a small held-out set, and is much more modest.

---

## 1. What was built

A curated, data-driven vocabulary layer that sits *under* the existing engine and only feeds the read-only understanding step.

| Piece | File | Role |
|---|---|---|
| Vocabulary data (12 domain files) | `app/Services/InternalAi/Vocabulary/{discovery,price,categories,attributes,availability,recommendation,cart,delivery,payment,support,conversation,spelling}.php` | Groups of expressions per domain: `id`, optional `canonical` (the word the intent patterns already know), optional `intent` (a read-only topic hint), and lists per language `en` / `bn` / `bl` / `mixed`, plus `typo` (Bengali/Banglish) and `typo_en`. |
| Context rules | `Vocabulary/contexts.php` | Words whose meaning depends on the sentence: `light`, `charge`, `free`/`ফ্রি`, `chhara`/`ছাড়া`, `return`, `order`, `cheap`, `card`. Each has cases (a regex on the whole message → meaning/canonical, with examples) and, for genuinely ambiguous words, an `ask` question in en/bn/bl. |
| Loader | `InternalAiVocabularyLibrary` | Compiles the files into indexed lookup tables (`words`, `phrases`, `intents`, `contexts`, `bengali`, `typos`), caches them (fingerprinted by file mtimes), and keeps the heavy inventory (`meta`, `clashes`) in a separate cache key used only by statistics and tests. |
| Integration | `InternalAiUnderstanding` | Library words join the built-in synonym map at **lower** priority; phrases are applied by `str_contains` pre-filter; contexts rewrite or flag a word; a new `library` evidence source produces an intent only when the strict detector found nothing decisive. |
| Decision | `InternalAiDecision` | An ambiguous word with no other evidence → `clarify` (never `decline`/guess). |
| Numbers | `InternalAiNumbers` | Budget fixes found in the baseline (below). |
| New topic | `InternalAiService`, `InternalAiResponses`, `InternalAiBanglish` | `restock` intent (availability answer + "I have no restock dates"), in en/bn/bl. |
| Stopwords | `InternalAiCatalog` | Generic words (`something`, `around`, `not`, `sold`, `restock`, …) no longer reported as "could not find". |

Admin-approved vocabulary (`InternalAiVocabulary`, Setting `internal_ai_vocabulary`) is untouched and still applied first; its tests pass. Built-in `InternalAiLexicon::SYNONYMS` win over the library on any disagreement, and a test asserts the library never contradicts them.

### Safety rules the loader enforces (not just the tests)

1. **No rewrite may drop a refusal, a yes or a command.** An expression containing a negation, affirmative, cancel/return "yes" verb or a command verb (`add`, `remove`, `cancel`, `return`, `নিন`, …) is never used to rewrite text (`forbiddenWords()`). Question words are allowed because mode/question detection reads the original message.
2. **A phrase never swallows a word with its own meaning.** `aro valo kichu dekhao` must not collapse to `good` (that would lose `show`); `সাইজ L` must keep `L`; `ডেলিভারি কত দিন` must keep `কত`. A phrase is dropped if any token carries a different meaning, is a number, or is a question word.
3. **The shop's own words win.** A word any visible product/category/brand uses keeps its meaning; a phrase made only of catalogue words is left alone.
4. **A library intent can never reach an action.** Library intents are topic hints (`restock`, `complaint`, `checkout`, …). In `answerFreely` an action intent that the customer's exact words do not confirm only produces a how-to explanation. A test asserts no library intent is an action intent.
5. **Original text is preserved.** `mode`, negation, question and confirmation are read from the customer's exact message, never from the rewrite.

## 2. Vocabulary count (unique normalized expressions)

Counted by the loader after normalization and de-duplication across all groups. Clashes (the same expression owned by two different meanings): **0** — the 44 clashes found were removed from the later group.

| | Count |
|---|---|
| **Unique expressions** | **10,133** |
| of which functional (rewrite a word/phrase, or give an intent) | 9,965 |
| Groups (curated) | 62 |
| Synonym groups (distinct canonical meanings) | 38 |
| Typo / spelling variations | 1,307 (763 English, 544 Bengali/Banglish) |
| Contextual terms | 10 (23 context cases), 6 with a clarification question |

**By language** (script decides Bengali/mixed; the list label only separates English from Banglish):

| English | Bengali script | Banglish | Mixed (Bengali + Latin) |
|---|---|---|---|
| 3,281 | 2,547 | 2,840 | 1,465 |

**By domain:** attributes 2,022 · categories 1,704 · recommendation 1,299 · support 974 · availability 945 · delivery 712 · discovery 687 · price 524 · payment 482 · conversation 420 · cart 299 · spelling 65.

**By intent hint:** details 1,515 · complaint 724 · shipping 507 · restock 491 · recommend 542 · order_status 250 · related 278 · return_policy 214 · checkout 144 · new_arrivals 129 · availability 121 · best_sellers 90.

**Runtime tables:** 1,676 single words, 3,617 multi-word phrases, 5,005 intent expressions (an expression may be in more than one).

### How honest is that number?

- Every expression was **written by hand by the same author as the engine**, not mined from real customer messages. A first pass was far larger and was full of mechanical "X + particle" permutations; I removed those (thousands) with a script rather than count them. What remains still contains many systematic variants (verb endings, polite forms, Banglish respellings such as `bhalo/valo/vlo`). They are real wordings, but they are not 10,000 independent pieces of knowledge.
- The three biggest buckets (`attributes` 2,022, `categories` 1,704, `recommendation` 1,299) are largely intent-only groups and spelling variants of shop words. I did **not** invent categories: the category groups only know Watches, Toys, Gifts, Night lights, Home decoration, Electronics, Fashion accessories, Bags, Shoes, Clothing and Home — the ones named in the request plus two obvious ones (Shoes, Clothing) that the catalogue already uses. Answers always come from the live catalogue.
- Banglish spellings are my own guesses at how people type. They have not been validated against real logs.

## 3. Context-aware examples

A word is rewritten, left alone, or asked about, depending on the whole sentence. Evidence from the tests (`InternalAiVocabularyTest`):

| Word | Sentence | Result |
|---|---|---|
| return | `return gift ideas under 500` | read as a present (`gift`), not a return |
| ছাড়া / chhara | `kono offer chhara ache` | discount |
| ছাড়া / chhara | `box chhara koto` / `বক্স ছাড়া দাম কত` | "without" — word kept |
| ছাড়া | `ছাড়া ache?` (nothing else) | asks which meaning |
| cheap | `cheap watches` | price filter (kept) |
| cheap | `is it cheap quality` | quality question, not a price filter |
| card | `birthday card ache` | product, **not** a payment card |
| card | `can i pay by card` | payment |
| charge | `how long to charge the watch` | charging a device |
| charge | `delivery charge koto` | delivery |
| charge | `charge koto` (nothing else) | asks "delivery charge, or charging a device?" |
| free | `is delivery free` / `free gift with it` / `free size` | three different meanings |
| free / ফ্রি | `free ache?` / `ফ্রি আছে?` | asks which meaning (en/bn/bl wording) |
| light | `light price koto` in a shop that sells lights | the product (catalogue word wins, no question) |
| light | `is the bag light to carry` | lightweight |

Not every ambiguity is solved by asking: where the strict engine already has a strong reading it keeps it (see limitations).

## 4. Typo and spelling coverage

- 1,307 misspelling entries; each single-word one is checked by a **data-driven regression test** (`every misspelling in the library is corrected…`): its rewrite must differ from the typo, except words the shop's own products use (fewer than 25 allowed; currently within the limit).
- **Negation is never rewritten away:** a test sends refusals with misspelt words (`wacth chai na`, `ghori kinbo na`, `ঘড়ি লাগবে না`, `nagad e payment korbo na`) and asserts the act is `refusal` and no product is shown.
- **Catalogue/brand names are not rewritten** without evidence; the existing fuzzy `correct()` still never overrides an exact catalogue match and still refuses two equally close candidates. `wach` selects no arbitrary product (tested).
- Library typo words may not be real English words (`REAL_WORDS`) or action words (tested).
- Bengali words the library itself uses are registered as real Bengali, so the phonetic "Bengali letters → English product word" step no longer turns `কবে` ("when") into `cube`.
- When a library misspelling is fixed, it is reported in `corrected` (so the "two or more guesses with no entity → ask" gate still works).

## 5. Budget and number understanding

Baseline gaps found with a 35-phrase probe before any change, now fixed and tested:

| Phrase | Before | After |
|---|---|---|
| `দুই হাজারের মধ্যে ব্যাগ` | quantity 2, no budget | max 2000, Bags |
| `দেড় হাজারের মধ্যে ঘড়ি` | no budget | max 1500, Watches |
| `500/- er moddhe toy` | quantity 500 | max 500, Toys |
| `not more than 1000 tk` | **min** 1000 (wrong) | max 1000 |
| `1000 এর বেশি নয়` | min | max |
| `at most / no more than` | — | max |
| `at least / starting from / সর্বনিম্ন / N theke shuru` | partial | min |
| `around 800 taka`, `আশেপাশে ৮০০ টাকা`, `roughly 1000` | max only / none | range ±20% (640–960); stated as a range, not a promise |
| `suggest something under 1k` | "I could not find *something*" | recommend, max 1000 |

Bengali digits are now converted inside the budget reader itself.

## 6. Performance (Hostinger-shaped checks)

Measured on SQLite with 2,000 products and 36 mixed messages through the real chat endpoint (the MySQL-with-2,000-products measurement from DISC-175 was not repeated; these are in-process numbers, so treat them as relative):

| | Median | p95 | Median / p95 queries |
|---|---|---|---|
| library on | 73 ms | 93 ms | 18 / 32 |
| library off | 79 ms | 91 ms | 21 / 32 |

No measurable per-message cost (the difference is noise). Fixed costs:

- Cold compile: ~130 ms, once per deploy/day (cached 24 h, keyed by file mtimes; `cache:clear` on deploy just recompiles once).
- Per-request load of the runtime tables: 536 KB serialized, **~1.7 ms** to unserialize. The first design cached everything (2.1 MB, ~9 ms per request); the inventory used only by statistics/tests is now a separate cache key never loaded to answer a customer.
- Lookups are array-key / `str_contains` / n-gram hash lookups, no fuzzy search added, no DB query added, no external service.

## 7. Understanding accuracy (separate from vocabulary size)

Two labelled sets (`tests/Feature/InternalAiVocabulary/{dev,blind}.php`, run by `InternalAiVocabularyEvaluationTest`). Row kinds: *positive* (should be understood), *negative* (must not be taken for a shop request), *ambiguous* (must ask). "Library off" disables only the curated library; the numeric/engine fixes stay in both columns, so this isolates what the vocabulary adds, not the whole DISC-177 change.

**Dev set** (67 rows) — used to find and fix problems, so these numbers are optimistic:

| | Library off | Library on |
|---|---|---|
| Recognition rate (positive rows) | 77.2% (44/57) | 96.5% (55/57) |
| Intent accuracy | 80.7% | 98.2% |
| Product/entity matching | 93.5% (29/31) | 96.8% (30/31) |
| False-negative rate | 22.8% | 3.5% |
| False-positive rate (negative rows) | 0/7 | 0/7 |
| Safe clarification rate (ambiguous rows) | 0/3 | 3/3 |

**Blind set** (61 rows) — written before the library was run, never used to change the vocabulary or engine, run twice (once before and once after an unrelated regression fix; identical result):

| | Library off | Library on |
|---|---|---|
| Recognition rate | 72.5% (37/51) | **90.2% (46/51)** |
| Intent accuracy | 74.5% | **92.2%** |
| Product/entity matching | 95.2% (20/21) | 95.2% (20/21) |
| False-negative rate | 27.5% | **9.8%** |
| False-positive rate | 2/8 (25%) | 2/8 (25%) |
| Safe clarification rate | 0/2 | 2/2 |
| Actions changed | 0 | 0 |

Read these with care: 51 positive rows give roughly ±8% on any rate; the author of the sets is the author of the vocabulary (optimistic); and the "false positives" are not harmful — in both cases no product was shown and nothing was changed (see below).

### Blind-set failures (not tuned against; listed as found)

- *Missed (5):* `I want to buy a backpack` (intent right; the Bags category isn't named, so no category entity); `anything in night lights?` (category found, no intent); `১০০০ টাকার মধ্যে কিছু দেখাও` (budget found, intent not set — the reply still lists products); `hate peye taka dibo` (cash-on-delivery phrased without "ponno"); `do you take cards` (not in the library).
- *False positives (2):* `who is the prime minister` — the **pre-existing** fuzzy corrector turns `prime` into `price`; reply: "I couldn't find a matching product". `বাজে কথা বলো না` ("don't talk nonsense") — read as a complaint-topic phrase because of `বাজে`; reply: "OK, I won't show anything".

## 8. Testing

New files:

- `tests/Feature/InternalAiVocabularyTest.php` (78 tests incl. datasets): structure (no clashes, ids unique, no forbidden word in any rewriting expression, no action intent, no contradiction with built-ins, script/language consistency, statistics add up); one regression check for **every** misspelling rule; refusal preserved; shop words win; ambiguity asked in en/bn/bl; context-dependent meaning (same word, different sentence); per-language recognition for each new group; budget table (19 phrasings); follow-ups; and the safety test below.
- `tests/Feature/InternalAiVocabularyEvaluationTest.php` + `InternalAiVocabulary/{catalogue,dev,blind}.php`: the evaluation above (`INTERNAL_AI_VOCAB_OUT=<path>` writes JSON; `INTERNAL_AI_VOCAB_LIBRARY=off` runs without the library).
- **Safety test:** with every action enabled in config and a logged-in customer with a pending order, 300 library expressions about cart, wishlist, checkout, order, return, refund and coupon are sent; the cart, wishlist, coupon uses, return requests, order status and points balance are asserted unchanged.

Results:

| Run | Result |
|---|---|
| All AI suites on SQLite (precision, regression, safety/67 audit, understanding, chat, maturity, provider, admin, blind, **vocabulary**, **evaluation**) | 482 / 482 passed |
| Same new + key suites on disposable MySQL `shoppydrive_test_vocab177` (verified name, then dropped) | 317 / 317 passed |
| Full suite on SQLite (alone, after the last change) | 4,792 tests: 4,719 passed, 72 skipped, **1 failed** — `PreloadLinkHeaderTest`, which fails because the Vite dev server I did not start is holding `public/hot`; unrelated to the AI, same as in DISC-175 |

## 9. Existing behaviour fixed on the way

The library briefly broke existing tests; each was a real design problem and was fixed in the loader rather than by editing a test:

- `নেই` rewritten to "out of stock" (a negation word) → forbidden-word rule.
- `বিল্ডিং ব্লক` → `toy` hid the "Building Blocks" product → generic block words removed.
- `সাইজ L` lost the `L` → phrases containing numbers/size values dropped.
- `aro valo kichu dekhao` lost `show` → phrase-swallowing rule.
- `ডেলিভারি কত দিন` lost the time question → phrases never swallow question words; `delivery.time` is intent-only.
- `timepiece` removed from the library: an existing admin-vocabulary test uses it as its example of a word the admin must teach.

## 10. Known limitations

1. **Not real-world validated.** Hand-written expressions, author-written test sets, no production logs.
2. **`return gift under 500`** is still answered with the "I can't do that from chat" return explanation: the strict command parser reads the raw word `return`. It is safe (nothing happens) but wrong; I did not loosen the command parser.
3. **`আবার কবে আসবে?`** ("when will it come again") is read as an order-status question by an existing strict pattern, not as a restock question.
4. **Category entity** is extracted only from the shop's exact category names; `home decoration` finds Home Decor products but sets no category entity unless the category is literally named that way. Real category names in production are unknown to me.
5. **Library intents are weaker than strict ones** by design: they apply only when the strict detector found nothing decisive.
6. **Ambiguity asking** applies when no entity or strong intent exists; a message like `charge koto lagbe` can still resolve to delivery because the strict engine reads `koto`.
7. **Conversation follow-ups** (`this one`, `previous one`, `second`, `another one`) are mapped to the follow-up words the engine already handles; with nothing shown yet they ask what to show. Yes/no/maybe/ok were deliberately **not** widened — they confirm actions and stay under the command parser only.
8. **Several requested groups are intent-only** (material, design, shape, model, compatibility, quality, condition): they route to the product-details answer but cannot extract a value, because the catalogue has no such fields beyond colour/size.
9. Payment and delivery answers describe only what the shop supports (COD, bKash/Nagad transfer; ZiniPay is retired); the library adds wording, not new rules.
10. Pre-existing weaknesses not touched: fuzzy `prime→price`, `বাজে`-style words being read as complaints.

## 11. Files changed or added (all uncommitted)

Added: `app/Services/InternalAi/InternalAiVocabularyLibrary.php`, `app/Services/InternalAi/Vocabulary/*.php` (13 files), `tests/Feature/InternalAiVocabularyTest.php`, `tests/Feature/InternalAiVocabularyEvaluationTest.php`, `tests/Feature/InternalAiVocabulary/{catalogue,dev,blind}.php`, this report.

Modified: `InternalAiUnderstanding.php`, `InternalAiDecision.php`, `InternalAiNumbers.php`, `InternalAiCatalog.php` (stopwords), `HandlesInternalAiContext.php` (ambiguity question, "return gift" neutralisation, `more` follow-up), `InternalAiService.php` (`restock`), `InternalAiResponses.php`, `InternalAiBanglish.php` (`restock_unknown`), and the tracker row.

Temporary probe/performance tests were deleted.
