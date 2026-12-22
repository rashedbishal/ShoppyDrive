# Internal AI — Automated Vocabulary Discovery & Self-Enrichment (2026-12-22)

Status: implemented locally, UNCOMMITTED. It adds a migration that has NOT been run on any database (tests use in-memory SQLite). Deploying it will run the migration through the normal deploy.

## 1. Architecture overview
Catalogue edit → model event → de-duplicated, delayed queue job (never in the request) → discovery (public APIs) → validation → store (`active` or `pending`) → the Internal AI reads active rows on the next message. The existing assistant is not rewritten: enriched wording is one more read-only layer applied in `InternalAiUnderstanding::rewrite()` right after the admin-approved synonyms, with the same safeguard (a word the catalogue itself uses is never rewritten). No LLM, no AI API; the sources return only words.

## 2. External sources integrated
- Wikidata API (`wbsearchentities`, `wbgetentities`): English label and aliases, Bengali label and aliases, description. Data licence CC0.
- MediaWiki API (English Wikipedia `query`): Bengali interlanguage title and redirect titles (alternative names). Licence CC BY-SA 4.0 (only titles are read).
- Catalogue itself: category, sub-category, brand, attribute and specification names (what to look up) and customer spellings (see 9).
- Not integrated: manufacturer websites (no stable API, scraping excluded by design). Every stored word keeps its source, a link to the exact entry and its licence; the admin page shows them.

## 3. Discovery workflow
Triggers: category, sub-category, brand, attribute, attribute value and product create/update (name, category, sub-category, brand, specifications, variant attributes), and variant create/attribute change. A product enriches its specification names as features (linked to the product) and also its category, sub-category, brand and attributes if not done in the last day. Plain-text only: tags, control and invisible characters are stripped; length-capped.

## 4. Database structure
- `internal_ai_vocabulary_terms`: term, normalized_term, canonical (+key), language (en/bn/bl), vocabulary_type (product/category/subcategory synonym, brand alias, attribute, feature, specification, technical terminology, Bengali translation, Banglish variation), category/sub-category/product links (nullOnDelete), alternatives, context_words, source, source_ref, license, confidence, status (pending/active/rejected/deactivated), status_reason, reviewed_at/by, last_verified_at, timestamps. Unique (normalized_term, canonical_key, language); indexes on status/language, category, product.
- `internal_ai_enrichment_runs`: subject, status (running/succeeded/partial/failed/skipped), attempts, counts, error, timings.
- Existing architecture reused: the Setting-backed admin vocabulary and the file library are untouched (a table was needed only because 100-entry, admin-typed Setting storage cannot hold provenance or scale).

## 5. Scheduling and queue
`internal-ai:enrich-vocabulary` daily (config `schedule_time`, default 04:30 Asia/Dhaka, `withoutOverlapping(1440, false)` like its neighbours). It queues up to 40 entities per day that are new, changed since their last success, or older than 30 days, skips ones that failed within the hour, re-checks automatic words locally, and runs customer-spelling learning. Job: unique per entity, 3 tries, backoff 60/300/900 s, final failure recorded. Idempotent: one row per term/meaning/language; an admin decision is never overwritten. Source calls are cached 7 days, limited to 30 per minute, with 6 s timeouts. The drain command already runs queued jobs on shared hosting.

## 6. Validation and collision detection
A word is skipped if equal to its own name or already known; rejected if not plain text, mixed script, wrong language, containing an action/refusal/confirmation word, or another category/sub-category/brand's name. It stays pending when the built-in vocabulary uses it for something else, its meaning is context-dependent (e.g. "light"), it also appears in other categories' products, it is a very short generic word, the source entry may be about something else, or the source lists several meanings. Only the rest, at confidence 0.80 or higher, are activated. Bengali spelling variants (ী/ি, ূ/ু) are matched against the built-in vocabulary. Context-limited words (`context_words`) apply only when the message also contains one of them. Automatic words are re-checked daily and go back to pending if a new clash appears. A lint test feeds every built-in word, phrase and context term (over 1,000) to the validator and fails if any becomes active; it found one real hole (Bengali variants) during development.

## 7. Internal AI integration
Active words are cached under a version stamp that changes on any change, so approvals and switch-offs apply to the very next message. If the table, cache or all sources are unavailable, `enriched()` returns nothing and the assistant answers from its built-in and admin wording. Verified by tests: a new category's Bengali name finds its product ("গিজমো আছে?" finds nothing before enrichment, finds the product after, and not an unrelated one); an unsold category's word finds nothing; a catalogue word is never overridden.

## 8. Admin management
Admin › AI Assistant › Vocabulary discovery (`/admin/settings/ai-assistant/vocabulary`, linked from the AI Assistant page): counts, last run, failed runs, filter/search, source and licence links, approve/reject/activate/switch-off, queue discovery for a chosen category/sub-category/brand/attribute, and "suggest from customer spellings". It uses the existing `ai_assistant` permission (view to look, update to act). No credential exists or is sent: the sources are keyless.

## 9. Customer search learning (implemented, conservative)
Input is only the assistant's existing anonymised "not understood" log (no account, session, IP or contact detail; 30-day expiry). Single words seen at least 3 times that are one close spelling of exactly one catalogue word become PENDING suggestions (confidence 0.4, never automatic). Only the word and a count are stored; test proves phone numbers, emails and other words do not reach the table.

## 10. Security and privacy
No LLM or inference call; external content is stored and shown as plain text only and never executed or treated as an instruction (tests: script tags and "add to cart" text). Failures never reach customers. `internal_ai_actions` stays `[]`; no order, cart, support message or action is created (tested). Production is not accessed. Enrichment is off in `phpunit.xml`, and tests use `Http::preventStrayRequests()` with mocked responses, so no test touches the internet.

## 11. Tests and exact results
New: `InternalAiVocabularyEnrichmentTest` (15) and `InternalAiVocabularyAdminAndLearningTest` (17), 32 tests, 5,415 assertions: new category/product/spec enrichment, queueing after commit, not queuing for irrelevant updates, idempotence, daily command and schedule, duplicate/ambiguity/conflict/reject paths, language detection, plain-text safety, source outage/garbage/timeouts, rate limit and caching, retry/backoff/final failure, admin permissions (guest, no access, view-only), decisions and their immediate effect on answers, manual enrichment validation, privacy of the page and of learning, table-missing fallback, and no changed orders/messages/carts/actions. Mutation checks: disabling the integration hook, and disabling the validator's built-in check, each made tests fail; restored.
Runs (SQLite): all `InternalAi*Test.php` plus ValidationLimitsFitColumns, QueueWorkerSchedule, ProductSearch, SearchSuggestions(+Cache), CourierDeliveryEvidenceArch: 1,556 tests, 1,540 passed, 15 skipped, 1 failed, 35,049 assertions. The one failure was QueueWorkerScheduleTest pinning 18 scheduled tasks; it now expects 19 (my daily task) and passes (5/5). Admin/catalogue guard subset after the final trigger change: 82 passed. TypeScript: no errors. ESLint reports one import-order error in ai-assistant.tsx that exists in HEAD, not from my 6-line link addition. Pint ran only on files that are new or were clean. Not run: the full application suite, MySQL, browser checks (not approved/needed here); the migration was not run on any database.

## 12. Remaining limitations
- Banglish: no Bengali-to-Banglish romaniser exists, so Banglish variants come only from validated customer spellings. Those overlap with the built-in typo corrector, which already fixes close spellings; the value is mainly for words it does not fix.
- Single-word product names such as coined models are not looked up externally (they would only add noise); product value comes from specification names and its category/brand.
- Ambiguous words need an admin; no automatic disambiguation beyond `context_words`, which is set by admin data/tests but has no editing field in the page yet.
- Source quality: Wikidata coverage for local retail terms is partial; failing sources just add nothing.
- English Wikipedia/Wikidata only; Bengali Wikipedia and other sources are not queried.
- Enrichment is on by default in production (`INTERNAL_AI_ENRICHMENT_ENABLED`, no `.env` change was made).

## 13. Files changed
New: app/Services/InternalAi/Enrichment/{ExternalVocabularySources,CandidateValidator,VocabularyEnricher,EnrichmentTrigger,SearchLearning}.php; app/Jobs/EnrichInternalAiVocabularyJob.php; app/Console/Commands/EnrichInternalAiVocabularyCommand.php; app/Models/{InternalAiVocabularyTerm,InternalAiEnrichmentRun}.php; database/factories/InternalAiVocabularyTermFactory.php; database/migrations/2026_12_22_100000_create_internal_ai_vocabulary_tables.php; config/internal_ai_enrichment.php; app/Http/Controllers/Admin/InternalAiEnrichmentController.php; resources/js/pages/admin/settings/internal-ai-vocabulary.tsx; two test files; this report.
Edited (small, additive hunks): InternalAiVocabulary.php (`enriched()`, `flushEnriched()`), InternalAiUnderstanding.php (one loop block in `rewrite()`), AppServiceProvider.php (2 lines), routes/admin.php (4 routes + import), routes/console.php (1 task), phpunit.xml (1 env line), ai-assistant.tsx (a link), QueueWorkerScheduleTest.php (count), tracker (one row).

## 14. Owner changes preserved
Nothing owner-modified was reset, reformatted or removed. The only owner-modified file touched is InternalAiUnderstanding.php, with one inserted block; Pint was not run on it. The stash is intact (1), nothing is staged.

## 15. Confirmations
Groq, its tools and the provider selection are untouched. `internal_ai_actions` remains `[]`. Nothing was staged, committed, pushed or deployed.

---

## 16. Final hardening before deployment (2026-12-22) — supersedes the earlier sections where they differ

**Safe default.** `INTERNAL_AI_ENRICHMENT_ENABLED` defaults to **off** (`config/internal_ai_enrichment.php`). While off: the schedule entry's `->when()` skips the daily command; the command is a no-op; `EnrichInternalAiVocabularyJob::handle()` returns before anything; `ExternalVocabularySources::lookup()` refuses before any network call (the last gate); `VocabularyEnricher::enrich()` records a skipped run; the admin "Queue discovery" / "Suggest from customer spellings" actions answer "switched off" and the buttons are disabled; catalogue-save listeners do nothing for variants. Already-approved words and the built-in vocabulary keep working, and conversations are unaffected (tests cover each). Switching it on is `INTERNAL_AI_ENRICHMENT_ENABLED=true` in the server `.env` (not deployed; set by hand).

**Migration and database.** `utf8mb4_bin` on `normalized_term` and `canonical_key` (MySQL/MariaDB only) so the unique key distinguishes accents, case and Bengali vowel signs; unique-key size 648 bytes (limit 3072); FKs are SET NULL; JSON columns; `confidence` decimal read back as float; rollback and re-run verified. Verified on **MySQL 8.0.46** on a disposable `shoppydrive_test_enrich` database. **MariaDB 11.8 (production) could not be tried locally**: it is covered only by the CI `mariadb-migrations` job. No real database was migrated.

**Queue safety.** Job `$timeout` 40 s (worker `--timeout` 45 s, `retry_after` 90 s); per-job time budget 25 s; product dependents are separate jobs, not inline; the job is unique per subject; a second worker skips a subject whose run started in the last 10 minutes; rows are written without `lockForUpdate` (no gap-lock deadlocks) and a duplicate-key race is recovered from; admin-reviewed rows are never overwritten (conditional update). Retry 3 tries, backoff 60/300/900 s.

**Validator.** Also rejects a full product name; marks as pending any word that is part of a product or brand name (Max, Pro, Mini …) and shop words that map to themselves; the runtime always lets the built-in vocabulary win, and `revalidateActive()` sends an approved word back to pending when the built-in vocabulary learns it.

**Admin.** An optional `context_words` field (at most 5 short words, none an action word, none equal to the term) on approve/activate, with the same permission checks; "why pending" shows `reason`.

**Tests.** `InternalAiEnrichmentHardeningTest` (22 tests) and `InternalAiVocabularyMysqlTest` (10 tests, MySQL only). On MySQL 8.0.46 (disposable DB): the five enrichment/hybrid files, **84 tests, 84 passed, 5,704 assertions**. Mutation checks (job enabled-check, network gate, duplicate-key recovery turned off) each made a test fail.

**Remaining blockers.** Migrations must run on production (only when the owner approves a deploy); MariaDB 11.8 only in CI; browser and full-app checks not run by me.
