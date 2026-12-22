# Internal AI — Adaptive Hybrid Intelligence (Groq fallback + self-learning)

Date: 2026-12-22. Status: implemented, **uncommitted, undeployed, off by default**.

## 1. Final architecture

The rule-based Internal AI is still the only thing that answers customers. One new step sits around its existing `reply()` in `InternalAiService::replyWithHybrid()`:

1. Try a **learned pattern** (local, no Groq).
2. Otherwise run the engine exactly as before.
3. Only if the engine itself flagged the message as not understood, no conversation is in progress, the switch is on and the budget allows: ask Groq **what the message means**. Groq returns tiny JSON; the engine then answers from the real catalogue using wording built only from validated parts.
4. A validated interpretation becomes a **provisional pattern**; repeat evidence promotes it; the daily review keeps the set honest.

New code: `app/Services/InternalAi/Hybrid/{GroqInterpreter,HybridLearning,HybridStats}.php`, `app/Support/InternalAiHybridConfig.php`, `config/internal_ai_hybrid.php`, command `internal-ai:learn-patterns`, models/tables below, an admin panel inside the existing vocabulary page. The existing Groq assistant (`AiAssistantService`, tools, provider selection) is **untouched**; the fallback has its own isolated understanding-only HTTP call that only reads the stored key/model.

## 2. Local-first decision logic

Normalise → built-in vocabulary → approved enriched vocabulary → catalogue → conversation context (all inside the existing engine) → "confident?" The engine's own signals decide, not a keyword list: the plain "I didn't understand" reply, "I could not find X, here are other products", "X is not in the shop", or any answer it recorded as `low_confidence`/`not_understood`/`product_not_found`. Never a fallback for: a known question, an off-topic/refused message, a private-data probe, a message in an order/confirmation flow, a message containing personal details, the same unresolved message again inside the window, or when the budget/cooldown/switch say no. Evidence: tests "never calls Groq…", "does not use Groq in the middle of a confirmation", "sends no personal detail", "does not ask again…".

## 3. Request and response format

Request (no tools, `temperature` 0, `response_format` JSON, `max_tokens` ≤ 140): a fixed ~490-character system prompt + `Categories: <≤40 names>` + `Message: <anonymised text ≤160 chars>`. Anonymising reuses the existing log sanitiser; a message that had an email, number, name, address, order number or password-like word is **not sent at all**. No history, no account, no order data, no catalogue beyond category names.

Response (strict, everything else discarded): `{"i": intent, "c": category|null, "a": attribute|null, "k": [≤6 keywords], "l": en|bn|bl, "n": "short English meaning", "f": 0–1, "q": clarify?}`. Allowed intents: product_search, product_detail, delivery, returns, payment, store_info, other — none can act.

## 4. Token measurements — read carefully

- Measured request for the example message with a 2-category shop: **779 bytes of JSON (system 490 chars, user 87 chars)**. Roughly 200 input tokens by the usual ~4 chars/token estimate; larger with a real category list (+~100 for 40 names). This is an **estimate**.
- **Real Groq usage has not been measured**: I did not call Groq (it uses the shop's key and an external service, and tests must not). Usage fields are recorded from every real response (`usage.prompt_tokens/completion_tokens` → `internal_ai_hybrid_daily`), shown in Admin; the unit tests feed *mocked* usage (212/41) only to prove it is recorded and that a reused pattern adds **0** tokens. Real before/after numbers will exist only after the owner switches it on.
- Before/after by mechanism (measured in tests with call counts): first unknown phrase = 1 call; same phrase again = 0; reworded phrase with the same rare words = 0; same words in a different category = not reused.

## 5. Contextual vocabulary learning

A pattern = **distinctive words** (the message minus words already understood, minus stop-words; 2–6 words) + the **category it was used with** + the plain rewrite ("water resistant watches"). Reuse needs all words present **and** the message's category equal to the stored one; the same words with another category are not reused and keep a separate observation (a bag reading and a watch reading coexist). Single words are never learned this way (they stay in the existing enrichment, which already holds context words). Two different readings of the same words *in the same category* are a conflict: both go to pending and neither is used.

## 6. Reusable local patterns

Data, not code: rows in `internal_ai_vocabulary_terms` (`vocabulary_type = learned_pattern`, `pattern_tokens`, `context_words`, `canonical`). They are excluded from the exact-phrase rewrite map and matched only by `HybridLearning::reuse()`. Built-in vocabulary always wins (see §17 for the final-verification hardening of this rule).

## 7. Daily learning (`internal-ai:learn-patterns`, 05:00 Asia/Dhaka, no external call)

Promotes a trial pattern to permanent after ≥ 3 sightings on ≥ 2 separate days (configurable, bounds 2–20 / 1–10) with no conflict; lapses a trial after 30 days without evidence; returns to pending any pattern whose category vanished, whose attribute no product mentions, whose word is now built-in, or that now conflicts; prunes old rejected/lapsed rows; stores a report (local %, calls, tokens). Admin-decided rows are never overwritten. Learning runs after the customer's reply, never waiting on enrichment.

## 8. Budget and safeguards (all in Admin, clamped to bounds, off by default)

Daily requests (150), daily tokens (60,000), max input/output tokens, timeout (6 s), retries (0), per-visitor cooldown, duplicate window (24 h; failures cached too), minimum confidence (0.7), master switch. Over budget → no call, `budget_blocked` counted, the engine answers locally. Groq timeout/5xx/429/malformed JSON → counted as failed, nothing learned, conversation continues.

## 9. Admin monitoring

On Admin › AI Assistant › Vocabulary: local %, calls today/total, tokens, usable-answer rate, patterns reused/learned/on trial/permanent/pending/rejected, budget stops, recent observations with source and reason, limits form, switch. Approve/reject/deactivate use the existing word list (new `provisional` status filter). No key or customer data is shown. Same permission (`ai_assistant`: view / update).

## 10. Database changes (migration `2026_12_22_200000_create_internal_ai_hybrid_learning_tables`, **not run on any real database**)

`internal_ai_vocabulary_terms`: + `pattern_tokens` JSON, `expires_at`. New `internal_ai_learning_observations` (anonymised phrase, hash, intent, category, attribute, evidence counters, tokens, status, FK→terms SET NULL; unique per phrase+meaning) and `internal_ai_hybrid_daily` (counters and report). Verified on MySQL 8.0.46 disposable DB (up, down, up). MariaDB 11.8 → CI job only. Note: with a NULL category the unique key does not bind (MySQL NULL semantics); code looks rows up before inserting.

## 11. Security and privacy

Groq never gets customer identity, contact, address, payment or order data; unsafe messages are not sent. It has no tools and cannot place/cancel/return/coupon/wishlist/cart/ticket anything: the only thing it produces is a rewrite string for the same read-only engine. Intent, category (must exist and be active), attribute (must appear in the catalogue: attribute, value, or a visible product's text), action words and confidence are validated before use. Observations store only the anonymised phrase.

## 12. Exact test results

Final verification pass (2026-12-22), run on the final code with no edits during the runs:

- **SQLite, full broad set, re-run from scratch** (the same command as before: `tests/Feature --filter='InternalAi|ValidationLimitsFitColumns|QueueWorkerSchedule|ProductSearch|SearchSuggestions|CourierDeliveryEvidenceArch|AdminPermission|AdminProduct|AdminCategory|AdminBrand|AdminAttribute|Category|Brand'` plus the same filter on `tests/Unit`): Feature **1,885 tests, 1,855 passed, 30 skipped, 0 failed** (36,772 assertions); Unit **7/7**. The 30 skips are MySQL/MariaDB- or environment-gated files that skip on SQLite (`InternalAiVocabularyMysqlTest` 10, `SearchSuggestionsTest` 9, `InternalAiConcurrentCheckoutRaceTest` 3, `InternalAiHybridConcurrencyMysqlTest` 3, `ProductSearchTest` 2, `SearchCaseFoldingMysqlTest` 2, one evaluation test 1). The earlier 1,877-test result is superseded; the difference of 8 is exactly the 5 new hybrid tests plus the 3 new MariaDB-gated concurrency tests (30 skipped = the earlier 27 + those 3).
- **MariaDB 11.8.2** (see §18): 97/97 passed on the seven MySQL-sensitive files, 5,805 assertions.
- **`InternalAiHybridLearningTest`** is now 25 tests (5 new: trial-pattern scope, built-in precedence and confidence, immediate conflict handling, admin deactivation, disabled-by-default).
- Frontend: `tsc --noEmit`, ESLint, Prettier clean on the two touched TSX files (earlier pass; no frontend change since).
- Not run: the complete application suite (CI `deploy.yml` `checks` runs it), browser checks, a real Groq call (forbidden here).

The requested sequence is a test: 1st unknown phrase = 1 call and a stored provisional pattern; 2nd identical = 0; 3rd reworded = 0; different category not reused.

## 13. Before/after Groq usage

See §4: call counts proven in tests; token numbers real only after enabling.

## 14. Limitations

Patterns match words, so a rewording that drops the rare words needs one more Groq call; only unambiguous categories are learned (no brand/attribute-only patterns); intents other than product search and four fixed shop topics are not learned; "light" style multi-meaning single words are left to the existing enrichment context words; the per-visitor cooldown uses the session id; the system prompt is re-sent on each call (no provider-side prompt cache assumed); production load untested; a pattern can be promoted by repeated use alone (see §17, finding 6); the UI was type-checked, not seen in a browser.

## 15. `internal_ai_actions`

Remains `[]`; tests assert it. Groq has no action path.

## 16. Owner changes preserved

No reset/checkout/clean/stash/amend/stage/commit/push/deploy. Owner-modified files received only small additive hunks (`InternalAiService.php`: constructor + `replyWithHybrid()`, the only function touched in the final pass; `routes/admin.php`, `routes/console.php`, `QueueWorkerScheduleTest.php`: one line each). Stash count 1, nothing staged.

## 17. Provisional-learning safety review (final verification)

What was found and what was done (all covered by tests in `InternalAiHybridLearningTest`):

1. **Built-in vocabulary did not strictly come first.** The learned pattern was tried *before* the engine. Now the engine answers first and a pattern is consulted only when the engine itself reports a miss. Additionally `reuse()` skips any pattern holding a word the built-in vocabulary now maps. (The consequence of engine-first: a phrase answered through a pattern is also written to the anonymised unknown-phrase log, because the engine did miss it before the pattern answered.)
2. **A single Groq answer was reused too widely.** A trial pattern matched any message that contained its words. A *provisional* pattern is now reused only for its own phrase: if the message carries any other unfamiliar word, it is a different question and the pattern is not applied. Only repeat evidence (an `active` pattern) or an admin approval widens it. Rewordings that change known/stop words still match.
3. **Confidence was not re-checked at reuse.** Reuse now requires the stored confidence to meet the configured minimum unless an admin has reviewed the pattern.
4. **Conflicts kept the pattern usable until the next daily run.** When two readings of the same words in the same category appear, both observations *and their patterns* now go to `pending` at once and the pattern cache is flushed, so neither is reused. Same words in a different category stay two separate contextual meanings. A repeated identical reading (same intent and attribute) is not a conflict.
5. **Admin deactivation is immediate:** `decide()` flushes the pattern cache; tested (reuse is null straight after deactivation).
6. **Remaining limitation (not changed, by instruction not to redesign):** promotion needs ≥3 uses on ≥2 days, and uses are not tied to distinct visitors, so one visitor repeating a phrase on two days could promote one wrong-but-catalogue-valid reading. It is validated against the real category and attribute, remains reversible by an admin (deactivate/reject, effective immediately); counting distinct visitors would need a new stored key and was not added.
7. **A real race found and fixed on MariaDB (§18):** the observation's unique key includes nullable `category` and `attribute`, and a unique index never treats NULLs as equal, so parallel requests could create duplicate observations for fixed-intent or attribute-less phrases. `learn()` now records one phrase at a time under a short cache lock (a lost lock only skips learning; the customer is already answered).

## 18. MariaDB 11.8 verification

Engine: **MariaDB 11.8.2** (official generic Linux binary from archive.mariadb.org, sha256 `a05c7d1c…fdd2a3` matched the published checksum), run as a private non-root server on a local port with a disposable database `shoppydrive_test_maria`. Production's exact patch level is not known to this session; 11.8.x is the same series as CI's `mariadb:11.8`. The server and its files were stopped and deleted afterwards. Production was never contacted.

- `php artisan migrate --force` on an empty database: every migration succeeded, including `2026_12_22_100000` (246 ms) and `2026_12_22_200000` (153 ms); a second run reported "Nothing to migrate".
- Schema checked: InnoDB; `utf8mb4_bin` on `normalized_term`/`canonical_key`; JSON columns are `longtext` with `json_valid` checks; `confidence` decimal(3,2); unique keys `ai_vocab_term_unique`, `ai_learn_obs_unique`, `internal_ai_hybrid_daily_day_unique`; all four foreign keys `ON DELETE SET NULL`.
- Rollback of both migrations (`--step=2`): both new tables and both new columns gone; re-application restored them; with a row in `internal_ai_vocabulary_terms`, rolling back only the hybrid migration kept the row.
- Nullable category/attribute: the DB unique key cannot stop duplicates when those are NULL (finding 7). Parallel-process tests (6 processes, same phrase, started on a shared clock): with a category and no attribute, and with no category at all, exactly **1 observation and 1 pattern** with `groq_calls = 6`. **Negative control:** with the lock temporarily removed the same test produced 2 observations and failed on MariaDB; the file was restored byte-for-byte.
- Enrichment concurrency: 5 parallel processes enriching the same category stored every candidate once (no duplicate normalized-term/canonical/language key); the queued job is `ShouldBeUnique` and gated by the enrichment switch.
- Scheduled commands on MariaDB with both features off: `internal-ai:enrich-vocabulary` printed "Vocabulary enrichment is disabled." and made no request; `internal-ai:learn-patterns` ran and wrote its day report; both appear in `schedule:list` (05:00 and the enrichment time, Asia/Dhaka).
- Test suites on MariaDB: Mysql, Enrichment, AdminAndLearning, Hardening, HybridLearning, HybridConcurrency and QueueWorkerSchedule files — **97/97 passed, 5,805 assertions**. The first run had one failure, a test that listed two tables without `ORDER BY` (MariaDB returned them in the other order); a test-only fix, then 10/10.

## 19. Disabled by default, and the safety review

- Hybrid fallback default `enabled = false` (`config/internal_ai_hybrid.php`); enrichment default `INTERNAL_AI_ENRICHMENT_ENABLED = false`. A fresh install with no stored setting: test asserts both off, **0 HTTP requests** for a message the engine cannot read, 0 vocabulary rows created, and `internal-ai:enrich-vocabulary` reports "disabled". The enrichment job, command and enricher each check the switch themselves, so a queued job cannot bypass it. Normal Internal AI answers are unaffected (the whole Internal AI suite passes with both off).
- `internal_ai_actions` stays `[]` (asserted by tests); the Groq request carries no `tools`; Groq output only ever supplies a rewrite the engine re-answers from the catalogue.
- No personal data to Groq: only a sanitised message (anything removed, any 4+ digit run, password/OTP words → nothing is sent) plus category names; the visitor/session id is only hashed into a local cache key.
- `AiAssistantService`, `AiAssistantTools`, `AiAssistantConfig` and the provider selection: no diff against HEAD. No secret appears in the admin props or panel.
- Owner work: HEAD `e99bf6b0`, nothing staged, stash count 1 untouched, `git diff --check` clean. Pint was run only on files that are mine.

## 20. Recommendation and deployment blockers

**READY — to commit and deploy with both features left OFF**, subject to the owner's explicit approval of each step.

Exact blockers: **none found.** Conditions and non-blocking caveats:
1. Nothing is committed, staged or deployed; the hybrid work is mixed in the working tree with the owner's other uncommitted Internal AI changes, so the owner decides what is committed together.
2. `deploy.yml` will run the two new migrations on production (`migrate --force`). Both are additive and verified on MariaDB 11.8.2 (apply, repeat, rollback, re-apply). Deploy-time CI will also run the complete suite, which this session did not.
3. Real Groq token usage is **unmeasured** until the owner enables the switch with the existing Groq key; the request-size numbers in §4 are estimates.
4. The admin hybrid panel was type-checked and tested through Inertia responses but not looked at in a browser.
5. Promotion by repetition alone (finding 6) is the one accepted learning-safety limitation; keep the fallback off until the owner is comfortable reviewing `provisional`/`pending` patterns in the admin page.

## Deployment prerequisites

Run the two new migrations (only on owner approval); enable by Admin switch (it needs the existing Groq key); Groq usage is unmeasured until then.
