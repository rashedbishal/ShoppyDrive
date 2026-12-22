# FINAL_AUDIT_QUALITY_CONTROL

Quality-control review of the completed ShoppyDrive audit, 2026-12-21. Read-only: no application code, tests, migrations, configuration, dependencies, database, `.env`, CMS or provider settings were touched, and nothing was run that sends repository information outside this machine. Nothing here is an approval to implement anything; every item still needs the owner's explicit, per-item approval (CLAUDE.md).

Evidence labels: **CONFIRMED-QC** = I displayed the cited lines again in this review; **CONFIRMED-MAIN** = the main auditor confirmed it earlier (not re-read now); **CONFIRMED-AGENT** = a verification subagent opened the code and I accepted it without re-reading; **SOURCE-INFERRED**; **REPORTED**; **UNRESOLVED**.

---

## 1. Final verified coverage figures

Recomputed from the raw recorded ranges (`ranges.json`: previous and new passes merged per file) against the real byte content of every file, not against the manifest.

| Item | Previously reported | Verified now |
|---|---:|---:|
| Files in scope | 1,785 | 1,785 (18 binary files carry 0 lines) |
| Lines in scope | 361,896 | 361,896 |
| Fully read, files | 1,723 | **1,724** |
| Fully read, lines | 279,042 | **279,545** |
| Partially read, files | 2 | **1** (remediation tracker) |
| Partially read, recorded lines | 143 + 502 | **152** (tracker) |
| Not read | 42 | 42 (39 identical skill copies, 2 lock files, 1 word list; scripted scans only) |
| Lines inspected | 279,687 | **279,697** |
| Coverage | 77.3% | **77.28%** (rounds to 77.3%) |
| Remaining | 82,209 | 82,199 |

Arithmetic check: 279,545 fully-read lines + 152 partial lines = 279,697. 279,697 / 361,896 = 77.28%.

## 2. Coverage discrepancy resolution

**The 13-line discrepancy was real, and it was documentation versus record, not a counting error.**

1. **Tracker.** The documents said the tracker was read at lines 7-89, 278-288 and 515-576, which is 83 + 11 + 62 = 156 lines. The recorded ranges were 7-48, 51-89 and 515-576 = 42 + 39 + 62 = **143**. The 13 missing lines are 2 (lines 49-50, not recorded) plus 11 (lines 278-288, displayed in an earlier batch but never recorded).
2. **Why 49-50 stay unread.** I re-displayed them in this review: they are 13,579 and 14,701 characters long, and my display was cut at 1,500 characters, so they were not shown unfiltered. They are **not** counted. The same applies to lines 284-285 (5,181 and 6,773 characters). The other lines of 278-288 (278-283, 286-288) were displayed in full and are now recorded: +9 lines.
3. **Forensic text report.** The file has 502 newline characters and an unterminated 503rd line. The generator counted 503 lines; the recorded range stopped at 502. I displayed line 503 (a single short line) and recorded it. The file is now **Fully read** (+1 file, +1 line).
4. **Overlap and double counting.** Previous-pass and new-pass ranges overlap on 48,869 line-instances. They are merged per file before counting, so nothing is counted twice. Ranges that ran past the end of a file (238 line-instances across the files where a subagent wrote, for example, `1-144` for a 143-line file) are clipped by `min(count, file length)`; the percentage was never inflated. The manifest's display column used to print the unclipped range; the generator now clips it.
5. **File lengths.** All 1,767 text files match their recorded length. The 18 mismatches are binary assets, which are deliberately recorded as 0 lines and excluded from the totals.
6. Scripted scans (the two lock files, the 52,272-word list) and the 39 byte-identical skill copies are **not** marked as read.

Net change: lines inspected 279,687 → 279,697 (+9 tracker, +1 forensic); fully read files 1,723 → 1,724; partial files 2 → 1.

## 3. High and Medium findings consistency review

Severity below is the QC normalisation of MASTER_ANALYSIS.md section 4, whose "Medium-High / Medium" table has no per-row severity column; the log uses both words for some IDs, so I used "Medium-High" only where the finding exposes a secret that could forge courier or payment state. This does not change any High. Roadmap items: S/J/P ids are in IMPLEMENTATION_ROADMAP.md (S9-S13, J11, P-1, P-2 were added by this review because the findings had no item).

| ID | Severity | Evidence now | Source re-checked in QC | Root cause addressed by roadmap? | Roadmap item | Regression test needed |
|---|---|---|---|---|---|---|
| R1-14 | High | CONFIRMED-QC | `AiAssistantTools.php` 1171-1184: both sides stripped to `[a-z0-9]`, haystack is `json_encode($variant->attributes)` (names plus values), `str_contains`, `first()` wins | Yes: exact value matching (S4) | S4 | "L" must not match a colour variant; ambiguous description asks instead of picking |
| DOC-1 / AI-G1 | High | CONFIRMED-QC (route and tool count); prompt-only confirmation CONFIRMED-MAIN | `routes/commerce.php` 169-171 only `throttle:ai-assistant`; `AiAssistantService.php` has 29 `'name' =>` tool entries; account tools return a login prompt for guests (line ~202), so write tools need a **logged-in** customer, not any visitor | Yes (S4) provided D2 chooses to keep or drop write tools | S4, D2 | write tool refuses without a server-issued confirmation token; guests refused; cancel guards equal the customer route |
| ADM-1 | Medium-High | CONFIRMED-QC | `SettingController` 45-52 field groups, 138-150 pages, 595-601 `settingsProp` returns every value | Yes (S1) | S1 | view-only admin payload holds no secret; blank on update keeps stored value |
| M18-44 | Medium | CONFIRMED-QC | `AiAssistantSettingsController` 29-30, 64-66: `fullKey` only for admins with `ai_assistant` update; others get a masked key (`maskKey`, last 6) | Yes (S2) | S2 | rewrite the tests that assert `fullKey` (`AdminAppAiAssistantSettingsTest` 37, `Admin/AiAssistantSettingsTest` 64) |
| M18-45 | Medium-High | CONFIRMED-QC | `routes/admin.php` 276: regenerate has only the section-update middleware; controller 45-58 flashes `newToken` and returns it in the session; no throttle, no password | Yes: S2 plus new S10 | S2, S10 | regenerate throttled and re-authenticated; token not flashed |
| BK1 | Medium | CONFIRMED-MAIN | not re-read | Yes (S3) | S3, S13 | encrypted round-trip, backup/restore, `LayoutCache` allow-list |
| BK7 | Medium | CONFIRMED-QC | `SocialAuthController` 141-143 and 284-286 store `token`, `refresh_token`, expiry; `SocialAccount` `$hidden` and comment "never stored for reuse" | Yes (S5) | S5, S13 | tokens not persisted (or encrypted); comment corrected |
| M18-38 | Medium | CONFIRMED-MAIN | not re-read | Was missing; now P-1 | P-1 | rewrite TST-1 |
| M18-41 | Medium | CONFIRMED-MAIN | not re-read | Yes, needs D4 | Phase 3 | purge/encrypt after agreed period |
| T8-19 | Medium | CONFIRMED-QC | `CustomerErasureService.php` 207 and 211: `DB::table('order_refunds')` and `DB::table('courier_delivery_evidence')` `->delete()` | Partly: Phase 3 says "route through append-only-aware path or document the exception"; the owner must choose because CLAUDE.md calls these ledgers append-only | Phase 3 | erasure test asserts ledger behaviour and audit entry |
| D2-13 | Medium | CONFIRMED-QC | `AiAssistantConfig::internalActions()` 81-93: any saved array (even empty) overrides `config('internal_ai.actions')` | Was missing; now S11 | S11 | saved empty list overrides a non-empty env value |
| SEC-001 | Medium | CONFIRMED-QC | `SmsParserService.php` 85-90: null/empty `sender_regex` returns true | Was missing; now S9 | S9 | empty-regex pattern refuses |
| C2-1 | Medium | CONFIRMED-QC | `OrderConfirmation.tsx` 40-52 uses `order.payment_status`; `OrderConfirmationAccess.php` contains no `payment_status` | Yes (J1) | J1 | payload carries `payment_status`; label per status |
| C2-2 | Medium | CONFIRMED-QC | `TrackOrder.tsx` 399-401 Button with no href/handler | Yes (J1) | J1 | link present or button removed |
| CUS-3 | Medium | CONFIRMED-QC | `AppLayout.tsx` 50-56 removes the pending key before the request; `WishlistController.php` 78-86 `ids.*` `exists:products,id` rejects the batch | Yes (J2) | J2 | mixed deleted/live batch; key kept until success |
| CUS-1 / M18-48 | Medium | CONFIRMED-MAIN | not re-read | Yes (J6), owner decision D7 | J6 | label and backdating tests |
| ADM-8 | Medium | CONFIRMED-QC | `FailedJobSummary.php` 47 and 50 list the two banned mails | Yes (S6) | S6 | retry refused |
| BK2-7 | Medium | CONFIRMED-QC (path corrected to `resources/views/emails/orders/placed.blade.php:37`) | line 37 "We'll email you again once it ships." | Was missing; now J11 | J11 | email text test |
| BK2-3 | Medium | CONFIRMED-QC | `app.blade.php` 101-117 print the code with `{!! !!}` via `CspNonce::addToScripts`; `MarketingSettingsController` 62-66 is mother-only and requires `BalancedScriptTags` | Was missing; now S12 | S12 | password required; audit entry |
| ADM-15 | Medium | CONFIRMED-MAIN; exploitability not demonstrated | not re-read | Yes (S7) | S7 | http/private hosts rejected |
| C1-4..C1-8 | Medium | CONFIRMED-AGENT | not re-read | Yes (J2, J3) | J2, J3 | one test per entry point |
| C2-3,4,5,7,17,19,23,24,25,30 | Medium | CONFIRMED-AGENT | not re-read | Yes (J3-J7) | J3-J7 | per item |
| A2-7, A2-17, BK5, BK2-6, BK2-21 | Medium | CONFIRMED-AGENT; A2-17 partly refuted (Pixel clear is audited) | not re-read | Was missing; now P-2 | P-2 | per item |
| BK4 | Low | CONFIRMED-MAIN | not re-read | none needed now | none | none |

**Key-area answers requested by the brief.** Groq variant matching, the 29 tools, admin secret exposure, SMS-forwarder token handling, header/footer rendering, payment-SMS sender validation, erasure versus append-only ledgers and the action-switch precedence were all re-read in this review and match their MASTER descriptions. Plaintext integration credentials (BK1), the anonymisation snapshot (M18-41) and the review findings were not re-read here.

**"Tests that lock in a defect".** `tests/Feature/Admin/AdminPermissionsTest.php` 238-263 (the MASTER cited it without the `Admin/` directory; corrected) asserts that a view-only forwarder admin does **not** get the full token and an update admin **does**. That encodes today's design (SEC-007), not an accident, so it is better described as "must be rewritten if the owner chooses re-authentication to reveal", not as a defect test. The same applies to `AdminAppAiAssistantSettingsTest` and `Admin/AiAssistantSettingsTest` for `fullKey`.

## 4. Contradictory or unsupported claims found

| # | Claim or gap | Resolution |
|---|---|---|
| 1 | Coverage 1,723 / 2 partial / 279,687; tracker "7-89, 278-288, 515-576" | Wrong. Corrected in section 1 and in MASTER, manifest, log header |
| 2 | Forensic report "Partially read 1-502 of 503" | Line 503 is an unterminated last line; now read; corrected |
| 3 | Manifest display ranges beyond end of file (for example `1-144`) | Generator now clips; figures unaffected |
| 4 | Roadmap had no item for SEC-001, D2-13, BK2-3, BK2-7, M18-38, A2-7/BK5/BK2-21 and the M18-45 throttle/re-auth | Added S9-S13, J11, P-1, P-2 |
| 5 | Wrong paths: `emails/orders/placed.blade.php`; `AdminPermissionsTest` | Corrected in MASTER |
| 6 | MASTER section 4 lists some items also marked source-inferred in section 5 (C1-4 soft-deleted leg, C1-8, C2-19, BK2-6, A2-17) | Clarified by a note: confirmed for the leg in section 4, inferred for the leg in section 5; none upgraded |
| 7 | "Groq write tools can be used by a prompt-injected model" read as if guests could | Guests are refused by a login check; the risk is for logged-in customers |
| 8 | MASTER appendix (first draft) says about 0.8% was read | Historical; superseded and flagged |
| 9 | The `composer audit` wording said only "contacts an advisory service" | Rewritten in section 7 |
| 10 | Roadmap says "No P0 was established" while R1-14 and DOC-1 are High | Not contradictory (High maps to P1), but it depends on D1, since the live provider is unknown. If Groq is live, the owner may reasonably treat S4 as P0 |

No finding was reclassified. No finding was upgraded from reported or inferred to confirmed.

## 5. Remaining unresolved questions

Saved production `internal_ai_actions` (must be `[]`; cannot be proven from Git); which AI provider is live; production `SESSION_DRIVER` and `CACHE_STORE`; whether the GitHub `production` environment has required reviewers; whether the repository is public (tracked docs hold real-looking customer numbers and host details); whether every production SMS pattern has a sender rule; whether the forwarder app retries SMS sent while its token was invalid; the live privacy-policy text; the status of the 2026-11-05 evidence items (HSTS/CSP, gitleaks, Symfony advisories); the official Ordinance text and the vendor sources (not opened); and tracker lines 49-50, 90-277, 289-514, 577-2,700 (scanned by keyword only). No legal conclusion is drawn anywhere.

## 6. Owner decisions required

Mandatory before any implementation: **D1** (live provider and saved actions value, checked by the owner read-only) and **D2** (keep Groq? keep write tools?). Mandatory before the listed items: D3 (public repo, environment reviewers) for doc cleanup; D4 (retention) for S5, S13, P-1, Phase 3; D5 (tracking/consent) for C1-3; D6 (delivery promises, shipped email) for J4, J7, J11; D7 (admin-written reviews) for J6; D8 (agent guidance, pre-approvals) for Phase 5. Also needed: whether erasure may delete append-only ledger rows (T8-19), and whether `npm audit`/`composer audit` are ever authorised (never approved so far).

## 7. Composer audit rule breach (documented accurately)

During the final pass, a **subagent** (docs-B) ran `composer audit --locked`, which the standing rules forbade. That command **transmits dependency (locked package) information to an external advisory service**, so dependency information from this repository did leave the machine. The subagent reported only an abandoned-package notice and, **by its own report, changed no files**; I re-verified that Git status and diff hashes were unchanged. Its output is **excluded from every finding** and is not audit evidence (SEC-017 stays UNKNOWN). The command was not repeated, and this review ran no network or audit commands. I do not claim that no policy breach occurred: one did.

## 8. Prioritised implementation sequence

One approval per item; never combine items from different rows into one commit. Nothing below runs against production. Items that touch a data table need a disposable `shoppydrive_test_*` MySQL check first.

| Order | Phase / priority | Finding IDs | Expected outcome | Likely files | Depends on | Regression tests | Risk and rollback | Owner approval |
|---:|---|---|---|---|---|---|---|---|
| 0 | Phase 0 | D1, D2 | Decisions recorded | none | owner read-only check | none | none | decisions only |
| 1 | P1 Phase 1 | S6 (ADM-8) | banned mails not retryable | `FailedJobSummary` | none | retry refused | trivial; revert commit | yes |
| 2 | P1 | S9 (SEC-001) | empty sender rule refuses | `SmsParserService`, pattern admin | owner checks existing patterns first | empty-regex test | patterns without a rule stop verifying; revert commit and fix patterns | yes |
| 3 | P1 | S1 (ADM-1) | courier/social secrets masked; blank keeps | `SettingController`, courier/social pages, **native CMS app** consumes the same endpoints | none | view-only payload; blank keeps | native app forms must handle masks; revert commit | yes; separate from native change |
| 4 | P1 | S2, S10 (M18-44, M18-45) | Groq key and forwarder token masked; regenerate throttled and re-authenticated; token not flashed | `AiAssistantSettingsController`, `SmsForwarderSettingsController`, routes, native app | S1 pattern | rewrite TST-2/TST-3 first | forwarder must be updated after rotation | yes |
| 5 | P1 | S4 (R1-14, DOC-1, T4-1) | exact variant matching; server-side confirmation or no write tools | `AiAssistantTools`, `AiAssistantService`, `commerce.php` | D1, D2 | wrong-variant, confirmation, guest and cancel-guard tests | **affects Groq only** and the live default if Groq is live; keep behind owner decision | yes, own batch |
| 6 | P1 | S7 (ADM-15), S12 (BK2-3), S11 (D2-13) | push endpoints validated; custom code needs password; switch precedence visible | `PushSubscriptionController`, `WebPushSender`, `MarketingSettingsController`, `AiAssistantConfig` page | none | per item | S12 affects every page if misused; S11 is Internal AI config display only | yes, three separate approvals |
| 7 | P1/P2 Phase 2 | J1 (C2-1, C2-2), J2 (CUS-3, C1-4), J11 (BK2-7) | confirmation label, dead button, wishlist merge, cart sync, email wording | `OrderConfirmationAccess`, `OrderConfirmation.tsx`, `TrackOrder.tsx`, `AppLayout.tsx`, `WishlistController`, `CartController`, email view | none | per item | frontend build and SSR path; revert commit | yes |
| 8 | P2 | J3-J7, J9, J10, P-1, P-2 | remaining journey, review, static-page, limits and visibility fixes | see roadmap | D6, D7 for some | per item | J3 spans checkout paths; do alone | yes, each |
| 9 | P2 Phase 1 | S3, S5, S13 (BK1, BK7) | encrypted credentials and tokens | `Setting`, migration, services, backup format | D4; S1, S2 | round-trip, backup/restore | **data migration**; production migrations run automatically on push of `main`, without pre-migration backup or rollback in `deploy.yml` | yes, plus disposable-DB proof first |
| 10 | Phase 3 | M18-41, T8-19, BK6, M18-40 | retention and erasure behaviour | `User::anonymize`, `CustomerErasureService`, prune commands | D4; legal advice | erasure assertions incl. ledgers | irreversible deletes; owner decision on append-only exception | yes |
| 11 | Phase 4 | TST-1/2/3, T2-1, T4-1, T7-1 | defect-locking tests rewritten with their fixes | tests | with each fix | the rewritten tests | CI breaks if landed separately | with each fix |
| 12 | Phase 5 | docs, guardrails | CLAUDE.md wording, trackers | docs, `.claude/settings.json` | D3, D8 | none | none | yes |
| 13 | Phase 6 | J8 (V-1..V-7), R1-R23 | Internal AI routing and capability work, **rule-based only; no LLM, external AI API or autonomous agent** | `app/Services/InternalAi/*`, vocabulary data | D1 | one regression per phrase in en/bn/bl | Internal AI only; keep `internal_ai_actions = []` | yes, own batches |

Migrations: only row 9 (and possibly P-1 if a column changes). Native CMS app impact: rows 3, 4 and 9 (shared settings endpoints). Groq-only: row 5. Internal-AI-only: rows 6 (S11) and 13.

## 9. Regression test requirements (summary)

Every fix ships with the failing-first test that proves it, and the tests that currently assert the old behaviour are rewritten in the same change: TST-1 (`PaidMobilePaymentOutOfStockAlertTest`), TST-2 (`Admin/AdminPermissionsTest`, `AdminAppSmsForwarderSettingsTest`), TST-3 (`Admin/AiAssistantSettingsTest`, `AdminAppAiAssistantSettingsTest`), T2-1, T4-1, T7-1. The 14-item missing-test list is in MASTER_ANALYSIS.md section 9. Run the narrowest SQLite test first; MySQL only on a disposable `shoppydrive_test_*` database. I ran no tests in this review.

## 10. Production deployment and migration risks

Pushing `main` auto-deploys to Hostinger and runs `php artisan migrate --force` with no manual approval gate, no pre-migration backup and no rollback step (INFRA-002, deferred). Hence: no migration without a disposable-database run and explicit approval; credential encryption (row 9) needs backup/restore compatibility proven first; settings-prop masking changes the contract the native CMS app uses; Groq changes affect the default live provider; SMS-sender and token changes can silently stop payment verification or mobile banking until the forwarder or patterns are updated; legal items (retention, consent) need qualified advice.

## 11. Corrections made to the audit documents in this review

| # | File | Correction |
|---|---|---|
| 1 | MASTER_ANALYSIS.md section 1, 2 | Coverage figures and tracker ranges corrected (1,724 / 1 partial / 279,697) |
| 2 | MASTER_ANALYSIS.md section 4 | Added classification note; corrected two paths (`resources/views/emails/orders/placed.blade.php`, `tests/Feature/Admin/AdminPermissionsTest.php`) |
| 3 | MASTER_ANALYSIS.md section 12 | Composer-audit breach rewritten in full (section 7 above) |
| 4 | PROJECT_FILE_INSPECTION_MANIFEST.md | Regenerated with clipped ranges; status blockquote restored and updated |
| 5 | INSPECTION_PROGRESS_LOG.md | Header superseded note; QC entry appended at the end (history otherwise untouched) |
| 6 | IMPLEMENTATION_ROADMAP.md | Phase 1 addendum (S9-S13, J11, P-1, P-2) |
| 7 | FINAL_AUDIT_QUALITY_CONTROL.md | New |

RESEARCH_REFERENCES.md, ECOMMERCE_WORKFLOW_MAP.md, INTERNAL_AI_CAPABILITY_MATRIX.md and AI_CAPABILITY_GAP_MATRIX.md were reviewed for consistency and needed no change (they carry no coverage figures, and their earlier correction notices stay).

## 12. Confirmation: application and Git state

Only files inside `docs/internal-ai-gap-analysis-2026-12-21/` were written, plus scratch copies of the pre-edit documents under the session scratchpad. No application code, test, migration, configuration, dependency, database, `.env`, CMS or provider setting was changed; `internal_ai_actions` was not touched. Read-only Git check (before the QC document was written): branch `main`, HEAD `e99bf6b0`, 17 changed paths, 1 stash entry, `git status --short | md5sum` e0d822932a4d85fcb7a0a67eac03b588, `git diff | md5sum` cc1d218eaaa323596259125eb4fff37e, both identical to the baseline; 0 `Zz*` files in the project. The analysis folder is untracked, so edits there do not alter those hashes. The final recheck is reported in the completion message.
