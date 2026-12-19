# Internal AI: understanding upgrade (DISC-173, 2026-12-17)

It is still a rule-based assistant. It does not understand language as a person or a language model does. It now recognises more wording and follows a short conversation. All customer-changing actions remain **off** (`config/internal_ai.php`, `actions => []`). Nothing is committed, pushed or deployed. No migration, package or outside service.

## Architecture

```
message → normalise (digits, Bengali forms)
        ├─ pending confirmation / question just asked   (as before)
        ├─ reads as a change → action handlers, with the customer's EXACT words
        └─ otherwise → understanding layer → several questions? follow-up? doubtful match? → tools → reply
```

The one safety rule of the upgrade: rewriting (synonyms, spelling, admin wording) is used **only to answer**. It is never used to decide what to change.

| New file (`app/Services/InternalAi/`) | Job |
|---|---|
| `InternalAiLexicon` | Built-in synonyms and phrases; words never to "correct" |
| `InternalAiUnderstanding` | Rewrite, spelling correction, intent, confidence, entities |
| `HandlesInternalAiContext` | Follow-ups, several questions, doubtful matches, suggestions |
| `InternalAiVocabulary` | Owner-approved wording (one `settings` row) |
| `InternalAiUnknownLog` | Unanswered messages (private file) |

## Implemented

- **Wording:** English, Bengali, Banglish and mixed; synonyms ("wristwatch", "হাতঘড়ি", "sosta", "daam", "tnx"); typo correction for English-letter words ("wacth", "retrun polcy").
- **Entities:** price range, quantity, colour, size, category, brand, district, order number, "cheap".
- **Follow-ups:** "show me the black one" (checks real variant stock), "cheaper", "show more", "etar price koto" (asks which if several), budget given after being asked.
- **Several questions:** up to two answered together; "show watches under 1500 and compare the best two" compares the first two and says it cannot judge "best". A change mixed with a question is not carried out.
- **Doubt:** if most words fit no product it asks "did you mean"; a product that is not sold is named as not found, not passed off as another.
- **Replies:** a repeated greeting, thanks or "not understood" is worded differently; complaints get an apology and the team's contact.
- **Admin:** AI Assistant ▸ "Review unanswered messages and manage wording": synonyms, spelling fixes, example phrases, own wording for four fixed replies.

## Confidence

A fixed score by the kind of evidence, not a probability: 0.9 a direct intent pattern, 0.8 an owner-approved phrase, 0.7 understood only after rewriting or from "show/want" plus something sold, 0.2 nothing. **The number is not compared at run time.** The three behaviours come from rules: answer; ask "did you mean" (a mostly unmatched product); say it was not understood. `analyse()` does not return secondary-intent or missing-information fields; those are handled by clause splitting and the existing follow-up questions.

## Context

Held in the server session, per account: last products shown, the one in focus, the last search (words, price range, category, brand, what was already shown). Forgotten after 30 minutes and on any account change. Chat text is not stored there.

## Product matching

Exact name, then matched words (with Bengali/Banglish product words and plurals), category and brand filters, variant colour. Spelling correction: one edit for 4–7 letters, two from 8, same first letter, never when two words are equally close. Several plausible products → it asks.

## Safety verification

- All 67 audit messages and the earlier regression tests pass.
- Misspelt commands ("ad robot toy to crt", "cancle my ordr") change nothing even with actions switched on in the test.
- Admin wording cannot define negations, yes words or action verbs, and examples can only point to read-only answers.
- Negation, question, exact variant and quantity, ownership, confirmation, expiry, replay and re-check rules are unchanged.

## Privacy of the unanswered list

Emails, links, order numbers, long numbers, names after "my name is"/"amar nam"/"আমার নাম" and address text are removed; messages mentioning passwords, OTP or PIN are not kept; 120 characters, 200 entries, 30 days. No account, session or IP. **A name typed in another way can remain.** The file is in `storage/app/private`, which deploys keep and database backups do not include.

## Tests

| Run | Result |
|---|---|
| AI, admin wording and layout-cache tests on MySQL 8.0.46 (final code, disposable `shoppydrive_test_disc173`, dropped) | 463 passed, 0 failed |
| Full suite, SQLite, `memory_limit=2G` | 4,648 tests: 4,576 passed, 72 skipped, 0 failed |
| Pint, Prettier, ESLint, TypeScript | Clean on changed files |

**Unseen wording:** 60 new messages written after the engine, run before any tuning: **43 passed (72%)**. The gaps were fixed and all 60 now pass, but that is regression cover, not a measure of unseen accuracy. Expect real customers to do no better than about that first figure until wording is added from the review list. The messages were written by the engine's author, so even 72% may be generous.

**Browser (headless Chrome, isolated copy):** the wording page opens, lists an unanswered message, saves, keeps values and shows the validation message. The "Clear list" button and mobile widths were not clicked (clearing is covered by a test).

## Performance

About 2,000 products on local MySQL: 12–196 ms per message, 8–15 queries. Product words are cached for 10 minutes. Not measured on Hostinger.

## Known limitations

- Banglish is answered in Bengali script, not in Banglish.
- Spelling correction does not cover Bengali script.
- A newly added product name can be "corrected" for up to 10 minutes.
- Catalogue search looks at up to 60 matches and suggestions at 100 products.
- "Best", taste and fit are not judged.
- Unusual phrasing is still not understood.
- The native app has no screen for the wording page.

## Proposed, not implemented

Replies in Banglish; structured missing-information fields; adding wording from a logged message in one click; measuring accuracy on real logged messages.

## Files changed in this upgrade

New: the five classes above, `app/Http/Controllers/Admin/InternalAiLanguageController.php`, `resources/js/pages/admin/settings/internal-ai-language.tsx`, `tests/Feature/InternalAiUnderstandingTest.php`, `tests/Feature/Admin/InternalAiLanguageTest.php`, this report.

Modified: `InternalAiService`, `InternalAiIntentDetector`, `InternalAiCommand`, `InternalAiCatalog`, `InternalAiNumbers`, `InternalAiResponses`; `routes/admin.php` (three `ai_assistant` routes); `ai-assistant.tsx` (one link); the tracker.

Groq: `AiAssistantService.php` has no diff, and no Groq path changed in this upgrade. No checkout, payment, order, product, inventory, shipping, authentication, SEO or analytics code changed.
