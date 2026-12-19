# Internal AI implementation report (DISC-173, 2026-12-17)

> Superseded in part: see INTERNAL_AI_VERIFICATION_AUDIT.md and INTERNAL_AI_REMEDIATION_REPORT.md. Actions are now off by default.

Status: implemented and tested locally. Not committed, pushed or deployed.

## Architecture

```
AiAssistantPanel → POST assistant.chat → AiAssistantController
                                          ├─ provider = groq     → AiAssistantService (unchanged) → Groq API
                                          └─ provider = internal → InternalAi\InternalAiService
                                                                    └─ AiAssistantTools → existing services
```

The provider is read on the server from the `ai_assistant_provider` setting. Only the selected engine runs; there is no fallback between them. An unset or unknown value means Groq.

## Internal AI design

It is a rule-based assistant, **not a language model**. It does not understand free text the way Groq does.

| File in `app/Services/InternalAi/` | Job |
|---|---|
| `InternalAiLanguage` | Normalises text, detects Bengali / Banglish / English, maps common product words to English |
| `InternalAiIntentDetector` | Keyword patterns for intents, yes/no, off-topic |
| `InternalAiCatalog` | Product search, variant matching, suggestions (read only) |
| `InternalAiResponses` | Fixed sentences in English and Bengali |
| `InternalAiService` | Context, permissions, confirmations, calls to `AiAssistantTools` |

Safety rules:
- Account actions need a signed-in, email-verified, not anonymised customer whose session predates no password change.
- Guests see an order only with its number plus the matching email or phone.
- Cancel and return run only after an explicit "yes" within 5 minutes, from the same account. Any other message drops the request.
- Cart changes need an unambiguous product and exact variant, are checked against stock, and report the quantity actually added.
- Context is kept in the server session, per account. Chat text is not stored there.

## Capabilities

Product search, price and stock, variants, budget suggestions, compare two products, similar products, reviews, categories, brands, featured/new/best sellers, offers, blog search; view and change cart, coupons, wishlist; order status, order list, cancel, return; delivery charges, payment methods, policy pages, account points, saved addresses, daily bonus, contact links. Off-topic questions are refused.

## CMS changes

Admin › AI Assistant Settings has a Provider selector (Groq AI / Internal AI). Groq key and model show only for Groq. Internal AI shows a status card (visible products, published policy pages, contact set). Existing permissions apply. Saving never clears the Groq key. A save without `provider` (the native app) keeps the current choice.

Also changed for both providers: the widget's chat history is now tied to the signed-in account and is cleared when the account changes.

## Database, routes, dependencies

No migrations, new tables, routes, packages or environment variables. One new row in `settings` (`ai_assistant_provider`), written on the first save.

## Hosting compatibility

Plain PHP and SQL inside the web request. No external API, model files, GPU or background process. Replies took under 20 ms on the local MySQL catalogue; production timing has not been measured.

## Modified files

New:
- `app/Services/InternalAi/` (5 files)
- `tests/Feature/InternalAiChatTest.php`
- `tests/Feature/AiAssistantProviderTest.php`
- `docs/INTERNAL_AI_IMPLEMENTATION_REPORT.md`

Changed:
- `app/Support/AiAssistantConfig.php`
- `app/Http/Controllers/AiAssistantController.php`
- `app/Http/Controllers/Admin/AiAssistantSettingsController.php`
- `app/Services/AiAssistantTools.php` (optional product/variant pin; unpinned behaviour unchanged)
- `resources/js/pages/admin/settings/ai-assistant.tsx`
- `resources/js/components/layout/AiAssistantPanel.tsx`
- `docs/SHAPPYDRIVE_AUDIT_REMEDIATION_TRACKER.md`

## Test results

- Full Pest suite with `memory_limit=2G`: 4,358 tests, 4,286 passed, 72 skipped (not run), 0 failed.
- Pint, Prettier, ESLint and TypeScript: clean on changed files.
- Tests run on SQLite. No MySQL test run. A read-only guest probe on the local MySQL catalogue answered correctly.
- Groq is tested with faked HTTP responses; no live Groq request was made.
- **Not checked in a browser:** the settings page and the chat widget, including history clearing on logout.

## Known limitations

Internal AI:
- Unusual phrasing and spelling mistakes are often not understood.
- Product names are matched in the language they are written in. Only a small list of Bengali/Banglish words is translated (for example ঘড়ি → watch).
- English policy pages are linked, not translated.
- Suggestions come from stock and featured flags, not personal taste.
- One product per cart message. A return covers one product or the whole order, not a chosen quantity.
- It cannot give delivery times, place orders, or hand the chat to a person.

Widget (both providers): welcome text, placeholder and connection-error message are English only. The 20 messages/hour limit is shared by both providers.

Native CMS app: cannot switch the provider yet.

Existing Groq-path issues found in review and deliberately left unchanged:
- A short variant description can match the wrong variant.
- Cancel/return confirmation relies only on the model's instructions.
- The chat route does not re-check email verification, account status or a changed password.
- Add-to-cart can report more than was actually added.
- A very long reply can make the next request fail validation (4,000-character history limit).

## Deployment

1. Review the diff.
2. Commit and push to `main` (this deploys automatically; approval required).
3. After the deploy succeeds, choose **Internal AI** in Admin › AI Assistant and save. Until then customers keep getting Groq.
4. Ask a few real questions on the live site.

## Rollback

- Immediate: switch the provider back to **Groq AI** and save.
- Code: revert the commit and push. The extra settings row is ignored by the old code.
