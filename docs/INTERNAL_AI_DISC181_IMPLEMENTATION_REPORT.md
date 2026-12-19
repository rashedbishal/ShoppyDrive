# DISC-181 — CMS-to-Internal-AI Integration Remediation: Implementation Report

Implemented locally, **not committed, pushed or deployed**. Rule-based only: no LLM, no external AI API, no new dependency, no migration. `config/internal_ai.php` `actions` is still `[]`. `AiAssistantService` (Groq) and `AiAssistantTools` were not touched. No checkout, payment, order, shipping, inventory or return-eligibility logic changed (the 7-day constant `ReturnRequestService::ELIGIBILITY_WINDOW_DAYS` is read, never modified).

## 1. What was implemented (all six capabilities, each with passing tests)

| # | Capability | CMS fields connected | Where |
|---|---|---|---|
| 1 | Contact and business information | `settings`: `contact_phone`, `contact_email`, `contact_address`, `contact_page_support_hours`, `legal_business_name` (public); `whatsapp_number`, `messenger_link` (existing buttons) | `InternalAiBusinessInfo::contact()`, `InternalAiService::contactInfo()`, new intent `contact_info` |
| 2 | Return-policy consistency | `pages` (`return-policy`: `content`, `is_published`) compared with `ReturnRequestService::ELIGIBILITY_WINDOW_DAYS` | `InternalAiBusinessInfo::compareReturnWindow()`, `InternalAiService::policy()` |
| 3 | Product discount intelligence | `products.compare_price`, `products.price`; flash price from `FlashSaleItem::activePricesForProducts` | `HandlesInternalAiContext::discountOfFocus()`, `discountOfNamedProduct()` |
| 4 | Product free delivery | `products.free_delivery`, `products.free_delivery_min_qty`; threshold `homepage_settings.announcement_bar.metadata.free_delivery_amount` | `InternalAiService::productFreeDelivery()` |
| 5 | Flash-sale end time | `flash_sales.ends_at`, `is_active`, `starts_at`; `flash_sale_items.stock_limit`, `sold_count` (via `FlashSaleItem::findActiveFor` and the existing `getCurrentOffers` tool) | `InternalAiService::flashEnd()` |
| 6 | About Us | `settings`: `about_hero_title`, `about_hero_title_highlight`, `about_hero_description`, `about_mission_title`, `about_mission_body`, `about_values`, `about_stats` | `InternalAiBusinessInfo::about()`, `InternalAiService::aboutUs()`, new intent `about_us` |

## 2. Rules the implementation follows
- **Only saved values are used.** The storefront shows built-in defaults (a placeholder phone `+880 1XXX XXXXXX`, `support@shoppydrive.com`, "Every day, 9 AM–9 PM", and sample About copy such as team names and "50,000+ happy customers"). None of these is ever repeated: a field that is not saved gets the existing "I don't have that information… [Contact page]" reply, and an unsaved About page gets a link, not invented history.
- **Public fields are an explicit list**: `config('internal_ai.public_business_fields')` (new key in `config/internal_ai.php`). The trade licence number is not on it; the owner must add `trade_licence_number` to share it. bKash/Nagad numbers have no path to any answer.
- **Return policy.** The published page wording and the enforced rule are shown separately. Day figures on the page (including Bengali digits, "30-day", "৩০ দিন") are compared with 7. Match: window + page excerpt. Conflict: *"Our published Return Policy says 30 days, but the rule applied when a return request is submitted is 7 days after delivery. These do not match, so I cannot confirm whether a return would be accepted. Please confirm with our team…"* plus the page link, no eligibility promise. Page without a day figure or unpublished: the enforced window plus the existing wording.
- **Discounts are three separate things.** compare price (reduced listing), flash price, and coupons/bundles are never merged; coupon codes are never mentioned.
- **Free delivery mirrors `ShippingCostCalculator`**: a flagged product only qualifies when *every* item in the order qualifies (with its minimum quantity), or the order reaches the announcement-bar amount; the answer says so and never promises.
- **Flash end time** respects `is_active`, start/end dates and the stock cap through the same `findActiveFor` the storefront uses; shown in Bangladesh time with time left.
- **Catalogue and CMS text is data**: all quoted text goes through `InternalAiProductFacts::safe()` (tags, URLs, markup removed; instruction-like text dropped).

## 3. Files changed
New: `app/Services/InternalAi/InternalAiBusinessInfo.php`, `tests/Feature/InternalAiDisc181Test.php`, this report.
Modified (Internal AI only): `InternalAiService.php` (constructor, `contactInfo`, `aboutUs`, `contactLinks`, `policy`, `productFreeDelivery`, `flashEnd`, dispatch), `HandlesInternalAiContext.php` (discount, raw-message capture), `InternalAiIntentDetector.php` (new `contact_info`, `about_us`; `offers` gets "original price/MRP"; `store_info` no longer takes "original price"; `return_policy` takes "ferot policy"), `InternalAiVocabulary.php` (intent labels), `InternalAiResponses.php` and `InternalAiBanglish.php` (new templates), `config/internal_ai.php` (`public_business_fields`), the tracker.
Test files adjusted, with reasons: `InternalAiCmsAuditTest.php` (the three `GAP:` tests that pinned the DISC-180 gaps were renamed `FIXED in DISC-181` and now assert the new behaviour); `InternalAiMaturityTest.php` and `InternalAiSafetyTest.php` (their product factory leaves `compare_price` and `is_featured` random, which now changes discount answers and list order; both are pinned to `null`/`false` so the intended assertions are deterministic. The pre-existing random `is_featured` ranking had been causing an occasional failure of `L03`/`5k` before this change).

## 4. Tests (all executed)
`tests/Feature/InternalAiDisc181Test.php` — 18 tests, all pass; the full AI set (15 files) is 578 tests, all pass.

| Area | What is verified |
|---|---|
| Contact | unsaved → no invented value (EN/BN/BL); saved phone/email/address/hours/legal name answered in EN/BN/BL; edits and deletion reflected on the next message with no cache clearing; placeholder phone never repeated; trade licence withheld, then shared only after the config lists it; bKash/Nagad never shared; instruction-like address dropped; private setting (`steadfast_api_key`) never shown |
| About | nothing saved → link only, sample copy never repeated; saved text quoted and edit followed; Bengali text quoted; English-only text in a Bengali chat → link; injection dropped |
| Returns | match, conflict (EN/BN/BL, "how many days"), Bengali digits, edit → re-compare, unstated, unpublished; never "you are eligible" |
| Discount | original/current/amount/percent (25%, 40%), none for null / equal / lower compare price; Bengali product name; flash + compare shown apart, coupon never mentioned |
| Free delivery | flagged, minimum quantity, unflagged, flag removed, list (visible and flagged only), empty list, threshold sentence, EN/BN/BL |
| Flash end | Dhaka time and date, edit, stock cap reached, disabled, not yet started, already ended, general list; EN/BN/BL phrasing |
| Security | `actions` `[]`; no bKash, token, or private coupon code in any answer |

Full suite (run alone, in-memory SQLite): 4,888 tests, 4,815 passed, 72 skipped, 1 failed (`PreloadLinkHeaderTest`, needs the Vite build; unrelated and failing before DISC-181). `vendor/bin/pint --dirty` passes. `InternalAiSafetyTest` was run 15 times in a row after the catalogue was pinned and passed every time. A full-suite run made while other test files ran at the same time showed image-test failures; those share one test disk, and they pass when the suite runs alone.

## 5. Before / after (real replies)
| Question | Before (DISC-180) | After |
|---|---|---|
| What is your contact number? | "I'm an automated assistant and can't transfer this chat…" | "Our phone number is 01800000001." |
| তোমাদের ঠিকানা কী? | "এই তথ্যটি আমার কাছে নেই…" | "আমাদের ঠিকানা: 5 Mirpur Road, Dhaka।" |
| apnader support hours koto? | not understood | "Amader support-er shomoy: Sat-Thu 10am-8pm." |
| What is your return policy? (page says 30 days) | "…within 7 days…" then the page's "30 days" | the conflict message above |
| classic watch discount ache? (compare 1,200, price 900) | "no discount" | "ager dam ৳1,200, ekhon ৳900. Apni ৳300 bachachchen (25% chhar)." |
| Does classic watch have free delivery? (flagged, min 2) | "no free-delivery offer on record" | "…marked free delivery when you buy 2 or more. Delivery is free only when every item in your order qualifies… Checkout shows the final charge." |
| When does the offer end? | plain list | "Classic Watch: flash sale price ৳700, ends Sat, 19 Dec 2026, 6:00 PM (Bangladesh time) (1d 20h left)." |
| tell me about ShoppyDrive | not understood | quotes the saved About text + link |

## 6. Limitations
- Defaults the storefront shows when nothing is saved (placeholder phone, default support email/hours, sample About copy) are deliberately not quoted, so a fresh install answers "I don't have that information" where the footer shows text.
- About Us quotes only a few saved fields (title, description, mission, up to 4 values/stats); long About pages are summarised by the link. Admin text in English is not translated for Bengali/Banglish chats (link shown instead, like policy pages).
- Discount intelligence works at product level (`products.price` vs `compare_price`); variant-level price differences are not described. Bundle free delivery is still only visible in the offers list; the per-product free-delivery answer does not evaluate a cart.
- The return-window conflict check reads day numbers from the page text; a page that states windows in words ("one week") counts as "unstated". The 7-day constant itself is untouched, as instructed; making the CMS the single source of truth still needs an owner decision.
- Coupons are still not described (no public/private flag exists). Return-request/refund status, payment-method configuration and tax answers remain as in DISC-180.
- Banglish/Bengali phrasing coverage is what the tests cover; unusual wordings may fall back to the safe "I don't have that information" reply.
- "Time left" uses d/h/m abbreviations in all languages.
