# FINAL_PRE_COMMIT_REVIEW

Review only, 2026-12-22. Nothing was changed except this file. Nothing is staged, committed, pushed or deployed; no reset, checkout, clean, stash or amend was run. Pint was run only in read-only `--test` mode (and on temporary copies) and only on files that contain no owner changes.

## 1. Verdict

**Not ready to commit as it stands. Ready for a carefully scoped commit after three small, specific fixes (section 7) and a clean-tree test run.** The enhancement work is sound and well covered, but this review found:

1. **A regression I introduced** (refusals about order status now ask for an order number) with no test covering it.
2. **A Pint failure** (4 unused imports in test files I edited). `deploy.yml` runs Pint before deploying, so pushing this would block the deploy.
3. **Inaccurate numbers** in my own enhancement report.

Also, five of the files I edited also contain the owner's uncommitted work in the same file (sometimes the same function), so a "mine only" commit needs hunk-level staging and has not been verified on its own.

## 2. Baseline evidence and its limits

- The exact working tree from before the enhancement was **not saved** (only hashes: status `e0d82293…`, diff `cc1d218e…`, 17 changed paths). I therefore could not diff against it.
- Ownership below was reconstructed from three independent sources: (a) the session transcript, restricted to tool calls from 2026-12-21 17:20 onward (the start of the enhancement); (b) the content of each hunk (my changes carry my markers: V-1…V-7 comments, `foldBengali`, `mentionsTerm`, `password_help`, `isProductLineWord`, etc.); (c) whether the function or constant the hunk uses existed at HEAD.
- Where a hunk could be attributed with confidence, it is marked **mine** or **owner**. Where a single line could carry both, it is marked **uncertain**.
- Repository state now: branch `main`, HEAD `e99bf6b0` (unchanged), 1 stash (unchanged), 0 staged paths, 26 modified tracked paths, 12 untracked paths (38 status lines). Drift check for a later commit: `git status --short | md5sum` = `41c62ab769a76b63acdf3fe8790c8b15`, `git diff | md5sum` = `70b34b9ba84297f2ea607633a2a1be9d` (taken before this report was written; the untracked docs folder is listed as one entry, so adding this file does not change the status hash).

## 3. Complete changed-file inventory and ownership

### 3.1 Modified tracked files (26)

| File | Diff | Ownership | Notes |
|---|---|---|---|
| `app/Services/InternalAi/HandlesInternalAiOrdering.php` | +86 −13 | **Owner** | Not touched by the enhancement rounds |
| `app/Services/InternalAi/InternalAiBengali.php` | +211 −1 | **Owner** | Same |
| `app/Services/InternalAi/InternalAiDecision.php` | +3 −3 | **Owner** | Same |
| `app/Services/InternalAi/InternalAiLanguage.php` | +6 | **Owner** | Same |
| `app/Services/InternalAi/InternalAiLexicon.php` | +13 | **Owner** | Same |
| `app/Services/InternalAi/InternalAiOrderingText.php` | +3 | **Owner** | Same |
| `app/Services/InternalAi/InternalAiBanglish.php` | +4 | **Enhancement** | 4 response keys (`password_help`, `handoff_offer`, `brand_of`, `brand_none`) |
| `app/Services/InternalAi/InternalAiResponses.php` | +4 | **Enhancement** | Same 4 keys (en/bn) |
| `app/Services/InternalAi/InternalAiText.php` | +11 | **Enhancement** | `foldBengali()` |
| `app/Services/InternalAi/InternalAiIntentDetector.php` | +8 −2 | **Enhancement** (uncertain on the two edited lines `human` and `order_status`: they are one-line regexes that may also have been touched earlier) | `password_help` pattern, delayed-delivery pre-check, extended `human` and `order_status` |
| `app/Services/InternalAi/Vocabulary/attributes.php` | +1 −1 | **Enhancement** | V-4 (`how long` removed from size) |
| `app/Services/InternalAi/Vocabulary/availability.php` | +3 −3 | **Enhancement** | V-2 |
| `app/Services/InternalAi/Vocabulary/cart.php` | +3 −3 | **Enhancement** | V-2 checkout phrases |
| `app/Services/InternalAi/Vocabulary/categories.php` | +4 −4 | **Enhancement** | V-3 recipient phrases out of toys |
| `app/Services/InternalAi/Vocabulary/contexts.php` | +60 | **Enhancement** | V-1 (6 rules), V-4 `how long`, `light weight` |
| `app/Services/InternalAi/InternalAiCatalog.php` | +38 −3 | **Mixed** | Mine: `apnara/rakhen` stopwords, `isProductLineWord()`, `use Cache`. Owner: the second stopword line (`btw, asap, bcz, coz, cuz, wht, whts, pls, plz, plzz, pleas`) |
| `app/Services/InternalAi/HandlesInternalAiContext.php` | +19 −2 | **Mixed** | Mine: the "kids is a recipient" guard in `listingAnswer()` (6 lines). Owner: `FILLER` constant, privacy probe on corrected text, "price of what" question, `narrowing` guard |
| `app/Services/InternalAi/InternalAiService.php` | +75 −2 | **Mixed** | Mine: miss counter and handoff offer, order-status negation shortcut, `password_help`, `brandOfNamedProduct()`. Owner: `useContextOptions`, `optionsOnScreen()`, `misspeltInformationRequest()` and the action guard |
| `app/Services/InternalAi/InternalAiUnderstanding.php` | +319 −13 | **Mixed** (mostly owner) | Mine: market-question arm in `analyse()`, `দের` in `recipient()`, `foldBengali` in `applyLibraryPhrases`/`libraryIntent`, `spellsShopWord()`, `replaceFoldedPhrase()`, `mentionsTerm()` and its two call sites. Owner: everything else, including the large `correct()` addition and `namesShopWordAsTyped()` |
| `docs/SHAPPYDRIVE_AUDIT_REMEDIATION_TRACKER.md` | +2 | **Mixed** | One row is the owner's keyboard/order-flow row; one is mine (2026-12-22) |
| `tests/Feature/InternalAiPilotDatasetTest.php` | +6 −2 | **Enhancement** | Limiter no longer cleared per message |
| `tests/Feature/InternalAiPrecisionTest.php` | +11 −2 | **Enhancement** | Same |
| `tests/Feature/InternalAiBlindEvaluationTest.php` | +5 −2 | **Enhancement** | Same |
| `tests/Feature/InternalAiVocabularyEvaluationTest.php` | +89 −5 | **Enhancement** | State snapshot, floors, held-out set, staff slot, provenance note |
| `tests/Feature/InternalAiDynamicProductsTest.php` | +3 −1 | **Enhancement** | Fixture fix (`sub_category_id => null`) |
| `tests/Feature/InternalAiVocabulary/blind.php` | +1 | **Enhancement** | Header label only |

### 3.2 Untracked paths (12)

| Path | Ownership | Notes |
|---|---|---|
| `tests/Feature/InternalAiRoutingCorrectionsTest.php` (136 lines) | **Enhancement** | V-1…V-7 |
| `tests/Feature/InternalAiBanglaNormalizationTest.php` (89) | **Enhancement** | |
| `tests/Feature/InternalAiContextConversationTest.php` (101) | **Enhancement** | |
| `tests/Feature/InternalAiSupportHandoffTest.php` (91) | **Enhancement** | |
| `tests/Feature/InternalAiTargetedGapsTest.php` (133) | **Enhancement** | |
| `tests/Feature/InternalAiVocabulary/heldout.php` (63) | **Enhancement** | Developer-authored |
| `docs/internal-ai-gap-analysis-2026-12-21/` (10 files) | **Enhancement / audit** | The audit documents were written earlier at the owner's request; `INTERNAL_AI_ENHANCEMENT_REPORT.md` and this file belong to the enhancement. Needs its own commit decision (documents only) |
| `app/Services/InternalAi/InternalAiEnglishWords.php` (30) | **Owner** | Keyboard robustness |
| `app/Services/InternalAi/InternalAiFlowExit.php` (245) | **Owner** | Order-flow cancellation |
| `resources/data/` (`english-words.txt` 443 KB, `english-words.NOTICE.txt`) | **Owner** | The tracker records that keeping this word list is awaiting an owner decision (licence notice included) |
| `tests/Feature/InternalAiKeyboardRobustnessTest.php` (370) | **Owner** | |
| `tests/Feature/InternalAiOrderFlowExitTest.php` (321) | **Owner** | |

### 3.3 Uncertain or intertwined (cannot be separated by file)
`InternalAiUnderstanding.php`, `InternalAiService.php`, `HandlesInternalAiContext.php`, `InternalAiCatalog.php`, the tracker, and (at line level) `InternalAiIntentDetector.php`. A scoped commit needs `git add -p` hunk selection in the first four. Dependency check: every helper my hunks call (`catalogueEnglish`, `soundIndex`, `isBengaliWord`, `catalogueWords`, `SHOP_WORDS`) **exists at HEAD**, so my hunks do not depend on the owner's untracked files. The reverse is not checked: whether the owner's hunks depend on mine.

## 4. Safety review

| Check | Result | Evidence |
|---|---|---|
| `internal_ai_actions` remains `[]`, no customer-changing action enabled | **Pass** | No added line in `app/` mentions `internal_ai_actions`, `internalActions` or `setActions`; tests only write `[]` and assert `internalActions() === []`; evaluation harness counts rows in 11 tables plus enabled actions and requires 0 changes |
| No `ContactMessage` created by the assistant | **Pass** | No `ContactMessage` in any added app line; handoff tests assert `ContactMessage::count() === 0` |
| Groq (`AiAssistantService`, `AiAssistantTools`, `AiAssistantConfig`, controller) untouched | **Pass** | Not in `git status` |
| CMS, provider settings, routes, config, models, controllers, migrations, jobs, unrelated modules, `.env` | **Pass** | `git status` lists only `app/Services/InternalAi/**`, `tests/Feature/InternalAi*`, and two docs; no migration, route, config or model file |
| Production configuration, `deploy.yml` | **Pass** | Untouched |
| No dependency change | **Pass** | `composer.*`, `package*.json` untouched |
| No external call or LLM | **Pass** | Only regex, vocabulary data and PHP; tests use `Http::fake()` |
| Temporary files and probes | **Pass** | 0 `Zz*` files in `tests/Feature`; no `staff.php`; scratch files live only in the session scratchpad (outside the project) |
| Debug code | **Pass** | No `dd/dump/var_dump/print_r/error_log/console.log/TODO/FIXME` in added lines. The only `file_put_contents` is the opt-in `INTERNAL_AI_VOCAB_OUT` export, the same pattern the existing dataset tests use |
| Whitespace and conflict markers | **Pass** | `git diff --check` clean; no markers |
| PHP syntax | **Pass** | `php -l` on all 35 changed or new PHP files |

## 5. Regression and quality review

### 5.1 Regression found (blocker B1)
My negation shortcut in `InternalAiService::reply()` (round 1 added English `not/never/…`, round 2 added `nai/ni/nei/na/নাই/নেই/নি/না`) sends **any** order-status message containing a negation word straight to the order-status prompt. That was meant for "my parcel did not come", but it also swallows refusals. Measured (temporary probe, since deleted):

| Message | Reply now | Expected |
|---|---|---|
| `do not track my order` | asks for an order number | acknowledge, show nothing |
| `I do not want to see my order status` | asks for an order number | acknowledge |
| `never mind the order status` | asks for an order number | acknowledge |
| `order status lagbe na` / `order status dekhabo na` / `amar order status dekhte chai na` | asks for an order number | acknowledge |
| `don't show my order status`, `no need to track my order`, `অর্ডার স্ট্যাটাস দেখাতে হবে না` | "I will not show anything" (still correct) | same |

Impact: read-only (no data shown, no change made), so low severity, but it is wrong behaviour introduced by this work, and no test covers refusals of order status. Suggested minimal fix (not applied, per "review only"): apply the shortcut only when the negation sits with an arrival/receipt word (`come/arrive/received/delivered/ashe/pai/হয়নি…`), and add regression tests for the refusals above.

### 5.2 Other observations (non-blocking)
- **Duplicated logic (minor):** the delayed-delivery wording exists in the `order_status` pattern (round 1) and in the pre-check in `detect()` (round 2); the negation word list in `reply()` repeats words in the detector. Acceptable, but a later cleanup could share one constant.
- **Fragile handoff trigger:** the miss counter detects "not understood" by `str_starts_with($reply, $this->say('not_understood'))`. It works in all three languages (tested) but breaks if that wording ever changes.
- **Cache:** `isProductLineWord()` caches the product-name word list for 10 minutes under `InternalAiCatalogVersion::current()`. Product saves bump the version; bulk query-builder updates do not (same limit the version class already documents). No MySQL run; the query is a plain `pluck`.
- **Misplaced docblock (owner's hunk, not mine):** in `HandlesInternalAiContext.php` the new `FILLER` constant sits between the "Words around a product name…" docblock and `CONVERSATIONAL`, so that docblock now precedes the wrong constant. Worth fixing by the owner.
- **Behaviour changes that are intended and tested:** `how long`, `ashe`, bare `out/finished/শেষ/shesh`, recipient phrases no longer map to toys, "light weight", market questions carry no price label, Bangla recipient uses the gift flow, `which company makes <product>` names the brand.
- **Behaviour changes not asserted by any test:** the refusal cases in 5.1; `waterproof bag`-style feature+category messages (unchanged from HEAD, documented).

## 6. Test evidence and limitations

### 6.1 Evidence (run by me)
- All `tests/Feature/InternalAi*Test.php`: **1,428 tests, 1,424 passed, 4 skipped, 0 failed** (29,179 assertions; about 244 s). The 4 skips are the 3 earlier ones plus the optional staff slot. This run came after the last code change; later activity was documentation, read-only checks and temporary probe files (all deleted).
- The intermittent `InternalAiDynamicProductsTest` failure: cause found and fixed (fixture sub-category word "minima" matched "mini fan"); 47 isolated runs without failure; a throwaway test reproduced the leak with that word and not with another.
- Dataset rates (developer-authored, so **not** independent): dev 98.3 % recognised / 0 false positives; blind 90.2 % / 1; held-out 91.2 % / 0.
- New tests were checked to bite: with only the kids guard disabled, 4 tests failed; the delayed-delivery and "light weight" tests fail on the committed engine.

### 6.2 Test quality review
- 96 new test cases (28 + 5 + 8 + 20 + 35) across five files; every one asserts on reply content (what must appear and what the old wrong answer said) or on counts/state. A search found no `expect(true)`, `toBeTrue()`, status-only or "reply is a string" assertions in them.
- Weakest points: (a) `InternalAiBanglaNormalizationTest` "keeps the byte length" is close to a restatement of the fold's implementation; its value is as a guard on the offset logic. (b) The "same reply for ডেলিভারি/ডেলিভারী" test compares two replies **and** requires the shipping-policy text, so a generic reply cannot pass. (c) The held-out and blind sets are written by the developer; the staff slot is empty (no independent data exists).
- The evaluation harness no longer clears the limiter per message and `actions_changed` now measures real changes (meta-test proves it).

### 6.3 Limitations
- **Not run:** the rest of the application suite, MySQL, browser tests, `npm`/TypeScript checks, and the other Pest files that are not `InternalAi*` (instructed).
- **Not run:** Pint on the mixed or owner files (instructed), so the Pint status of those files, and of the owner's untracked files, is unknown. HEAD versions of the four test files I changed pass Pint.
- **Never run in isolation:** "HEAD plus only my hunks". All results are for the combined working tree. Whether my tests pass without the owner's uncommitted work (and the owner's tests without mine) is unproven.
- **Pint failure found (blocker B2):** `InternalAiPilotDatasetTest.php`, `InternalAiPrecisionTest.php`, `InternalAiBlindEvaluationTest.php` and `InternalAiVocabularyEvaluationTest.php` each contain one now-unused `use Illuminate\Support\Facades\Cache;` (left behind when I removed the per-message limiter flush). Checked by letting Pint fix temporary copies: the unused import is the only change it would make in each. The four HEAD versions pass. `deploy.yml` runs Pint before deploying, so this would fail the `checks` job.
- No statement here about production behaviour or real customers: all tests are synthetic.

## 7. Blockers and required fixes before a commit

| # | Blocker | Size | Owner of the fix |
|---|---|---|---|
| B1 | Order-status refusals regression (5.1), plus a regression test | ~10 lines of code, ~6 test cases | Enhancement (mine) |
| B2 | Remove 4 unused `Cache` imports (Pint) | 4 deleted lines | Enhancement (mine) |
| B3 | Correct my enhancement report: section 6 shows the first-round count (1,389 passed) and section 9 says 24 modified / 11 untracked (now 26 / 12); section 10.7 calls `heldout.php` "modified" (it is new); add this review to the file list | Documentation | Enhancement (mine) |
| B4 | Prove the scoped commit: stage only my hunks, then run the Internal AI test files on that exact content in a clean copy (HEAD + my hunks, no owner changes), and run Pint `--test` on exactly the staged files | Needs approval for the clean-copy run | Joint |

Not blockers for my work but open decisions for the owner: the `resources/data` word list retention; the misplaced docblock; the owner's six modified files and four untracked files are unrelated to this commit and must stay out of it.

## 8. Recommended commit scope (proposal only; nothing staged)

After B1 to B4, a carefully scoped commit would contain **only**:
1. Whole files (enhancement only): `Vocabulary/{attributes,availability,cart,categories,contexts}.php`, `InternalAiBanglish.php`, `InternalAiResponses.php`, `InternalAiText.php`, `InternalAiIntentDetector.php` (confirm the two edited one-line regexes first); the four limiter-fix test files, `InternalAiDynamicProductsTest.php`, `InternalAiVocabularyEvaluationTest.php`, `InternalAiVocabulary/blind.php`; new tests `InternalAiRoutingCorrectionsTest.php`, `InternalAiBanglaNormalizationTest.php`, `InternalAiContextConversationTest.php`, `InternalAiSupportHandoffTest.php`, `InternalAiTargetedGapsTest.php`, `InternalAiVocabulary/heldout.php`.
2. Selected hunks only (`git add -p`) from `InternalAiUnderstanding.php`, `InternalAiService.php`, `HandlesInternalAiContext.php`, `InternalAiCatalog.php` (hunk lists in section 3.1), and the tracker row dated 2026-12-22 (not the owner's row).
3. Optionally, as a separate documents-only commit: `INTERNAL_AI_ENHANCEMENT_REPORT.md`, this review, and the audit documents.

Explicitly **excluded**: the six owner-only modified files, `InternalAiEnglishWords.php`, `InternalAiFlowExit.php`, `resources/data/`, `InternalAiKeyboardRobustnessTest.php`, `InternalAiOrderFlowExitTest.php`, and every owner hunk in the mixed files. The mixed files' owner hunks may be committed separately by the owner. Pushing `main` auto-deploys and runs production migrations, so a push needs its own approval.

## 9. Recommendation

**Do not commit yet.** The enhancement is safe in the dimensions that matter most (actions stay `[]`, nothing customer-changing, Groq/CMS/migrations untouched, no debug or temporary files, tests assert real behaviour, 0 failures in 1,428 Internal AI tests). But B1 is a real, if small, behavioural regression, B2 would fail the Pint gate that precedes deployment, B3 is inaccurate documentation, and the scoped commit (B4) has not been verified in isolation. With your approval I would fix B1 to B3 (about a dozen lines plus tests and doc corrections, mine only), then stop again with the exact hunk list and a verification plan for B4. I will not stage or commit anything without a separate explicit approval.
