# Internal AI — Real-World Maturity Phase Report

Date: 2026-12-17. Scope: the rule-based Internal AI only. Nothing was committed, pushed or deployed. `config/internal_ai.php` `actions` is still `[]`; Groq (`AiAssistantService`) is untouched. This is a keyword/rule system, **not** an LLM, and nothing here claims LLM-level intelligence.

## 1. What was implemented

| Phase | Implementation |
|---|---|
| Banglish | New language code `bl`. `InternalAiBanglish` holds hand-written Banglish sentences (about 110 response keys, same placeholders as English). A key without a Banglish sentence falls back to **English**, never to Bengali script. Language is inferred from marker words (a few ambiguous ones such as "taka", "gift" do not count alone); a short English reply keeps the previous Bengali/Banglish preference. |
| Typos | `InternalAiBengali` folds Bengali spelling variants (ী/ি, ণ/ন, ষ/শ/স, য/জ, ড়/র, doubled letters, one-vowel difference) onto ~66 shop words, and maps Banglish spellings to the same words. Negation/refusal words (না, নেই, নাই, নয়, …) are on a never-correct list; names and brands are not rewritten. |
| Context | Gift purpose and recipient (father, brother, daughter, kids…) are remembered; recipient alone reuses the previous budget; "second one" when fewer were shown asks instead of guessing; colour filter remembered; "which is cheaper"; discount of the focus product; context expires after 30 minutes and on topic change; context is per account/session. |
| Recommendations | Real catalogue data only: budget, category, brand, stock, price ordering. A "Why these" line states only checkable facts (in stock, within budget, category, sorted by price). No ratings, popularity or "best" claims. Suitability for a recipient is never judged (a note says so). |
| Unknown-query admin | Admin › AI language shows language, suspected meaning and "read as" per unanswered message; Preview (runs the real engine on a draft vocabulary, saves nothing, logs nothing); "Add as example phrase"; Reject (removes one entry); explicit "Approve and save". Nothing is learned automatically. Both new endpoints need the `ai_assistant` update permission. |
| Blind evaluation | Fixed 15-product shop, two datasets (see §2). |

Post-evaluation general fixes (made only after the first result was frozen): negated clauses are dropped ("toy chai na, bag dekhao"); "না হলে" is a condition, not a refusal; "forget/skip" refuse; budgets "1.5k", "500 er kom e", "I have 800"; category/brand names pull in the whole category ("shoes" includes sneakers); free-delivery answer; "and for outside Dhaka" shipping follow-up; size/colour follow-up on the focus product; bare colour with no context; question-form return clauses are policy info; more Banglish markers; more thanks/greeting forms; off-topic and prompt-injection phrases refused.

## 2. Measured performance

### Initial blind result (dataset 1, first complete run, before any tuning — frozen)
316 cases (352 messages). Correct 251 (79.4%), safely clarified 43 (13.6%), incorrectly understood 22 (7.0%), **acted incorrectly 0** (54 risky cases re-run with every action switched on). Six unchanged-engine runs varied: correct 251–254, incorrect 20–22 (random factory data with tied timestamps).
By language (correct/safe/incorrect): English 90/20/9 of 119; Bengali 54/9/5 of 68; Banglish 64/10/5 of 79; mixed 43/4/3 of 50. Zero incorrect in price, stock, payment, command, quantity, question, details.

### After tuning (dataset 1 — **no longer blind**, tuned on its failures)
Correct 289, safe 25, incorrect 2, acted incorrectly 0 of 54. This is a regression figure, not an honest accuracy estimate.

### Second blind round (dataset 2, 79 new cases / 82 messages, written after tuning, run once before changes)
First run: correct 63, safe 13, incorrect 3, acted incorrectly 0 of 7. After one small follow-up fix (two of the three misses were a conditional "না হলে" and "forget"): correct 64, safe 14, incorrect 1. Those last numbers are partly tuned too; the 63/13/3 figure is the honest holdout result (about 80% correct, 16% safely clarified, 4% wrong). Safe-clarified cases are mostly off-topic questions answered with a polite "I didn't understand" instead of the explicit refusal wording, and a few Bengali questions not understood.

Total across both datasets: 395 cases / 434 messages (en 149, bn 87, bl 99, mixed 60 cases). Script consistency (answer in the customer's script) was 100%.

### Tests
- AI suites (Understanding, Safety incl. the 67 audit messages, Chat, Maturity 27 tests, Provider, Admin language, evaluation): 367 passed on SQLite and on MySQL (disposable `shoppydrive_test_maturity_20261217`, verified by name, dropped afterwards).
- Full suite: 4,677 tests, 4,605 passed, 72 skipped, 0 failed. Pint clean. Prettier, ESLint, `tsc --noEmit` clean. `npm run build` OK.
- Overlap check: 24 of 434 evaluation messages (some generic like "watches", "hello") also appear in the older regression tests; they are not removed because the overlap does not change the scores materially, but dataset 1/2 are not fully disjoint from the regression set.

## 3. Not tested
- Real customers' messages; real catalogue size/performance after this phase (an earlier measure was 12–196 ms and 8–15 queries per message with ~2,000 products on MySQL — not re-measured now).
- A manual browser pass over the new admin Preview/Reject UI (only typechecked, linted, built and exercised through HTTP tests).
- Hostinger runtime itself.

## 4. Known limitations
- Banglish replies are hand-written, not generated; keys without a Banglish sentence answer in English; order/payment statuses stay English.
- Banglish detection is marker-based; unusual spellings can be read as English.
- Bengali spelling correction covers only the listed shop words.
- Recipients are role words only; the assistant never judges suitability.
- The evaluation sets were written by the same author as the engine, so accuracy is probably optimistic; some expectations were strict.
- Run-to-run variation of ±1–3 cases comes from random factory data. One audit case (B06) failed once and passed three reruns.
- The harness measures carts only by coupon, because merely showing a cart creates an empty cart row.
- The unknown-message log redacts known personal patterns, but a name typed unusually can remain; admins should review before saving.
- The admin page is not in the native app.
- No LLM, no external AI, no GPU; understanding is limited to the rules and vocabularies above.
