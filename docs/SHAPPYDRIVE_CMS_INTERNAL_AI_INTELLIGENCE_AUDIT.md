# ShoppyDrive CMS ↔ Internal AI Intelligence Audit (DISC-180)

Audit only. No Internal AI, checkout, payment, order, shipping or inventory behaviour was changed. The only additions are the test file `tests/Feature/InternalAiCmsAuditTest.php` (16 tests, all pass) and this report. Customer-changing AI actions stay disabled (`config/internal_ai.php` `actions` = `[]`). Groq untouched. Nothing committed, pushed or deployed.

Method: admin section catalogue (`App\Support\AdminSections`), routes/controllers, models, the actual dev-database schema (column lists read via `Schema`, no customer rows read), the AI tool layer (`AiAssistantTools`, 30 tools) and the `InternalAiService` handlers, then exploratory probes and the 16 pinned tests on SQLite with disposable records. Probe transcripts were read by me; claims below are limited to what was executed or read in code.

## 1. How the Internal AI reaches CMS data (pipeline)
Customer message → `InternalAiUnderstanding` (rewrite, language: en/bn/bl) → `InternalAiIntentDetector` (≈40 regex intents) / library vocabulary → `HandlesInternalAiContext::answerFreely` (follow-ups, ambiguity, budget, scope) → `InternalAiService` handler → **`AiAssistantTools` method (Eloquent query)** → response template (`InternalAiResponses` / `InternalAiBanglish`). Wording is static templates; **facts come from the tool query at request time**, except where noted below. Intents with no tool (contact details, coupons, return-request status, tax, company/about) cannot reach the data at all.

## 2. Module inventory and classification
Legend: A = CMS-controlled + AI understands live data; B = CMS-controlled, AI cannot access; C = partial; D = hardcoded/static; E = not present; F = cannot verify.

| # | Module | CMS? (admin section) | Table / model (key fields) | Frontend live? | AI access | AI data source | Class |
|---|---|---|---|---|---|---|---|
| 1 | Products | Yes (`products`) | `products` / Product: name, slug, sku, description, short_description, specifications, price, compare_price, stock_quantity, is_active, published_at, free_delivery, meta_keywords | Yes | name, tier-2 listing search, facts (DISC-178/179) | live DB | **A** (price/stock live; compare_price and free_delivery flag not read, see 3) |
| 2 | Variants / attributes | Yes (`products`, `attributes`) | `product_variants`, `attributes`, `attribute_values` | Yes | variant labels, search by value | live DB | **A** (tested: new attribute "Strap: Leather" found, price ৳950) |
| 3 | Categories, sub-categories | Yes | `categories`, `sub_categories` | Yes | list, lookup, search | live DB | **A** (new category listed; disabled category removed) |
| 4 | Brands | Yes | `brands` | Yes | list, products by brand | live DB | **A** |
| 5 | Stock | Yes (`stock`) | `products.stock_quantity`, `inventory_logs` | Yes | stock text | live DB | **A** |
| 6 | Coupons | Yes (`coupons`) | `coupons`: code, type, value, min_order_amount, max_uses, per_user_limit, starts_at, expires_at, is_active | Checkout only | only the *apply* action (disabled) | live, but no description path | **C** — cannot say what a code does, its minimum or expiry; cannot list coupons (deliberately; codes may be private). "do you have any coupon?" returns generic offers |
| 7 | Flash sales | Yes (`flash_sales`) | `flash_sales`, `flash_sale_items` | Yes | price shown on product, offers list | live DB (active window, stock cap) | **A** (end time exists in the tool result but is not told: "when does it end?" gets the plain list) |
| 8 | Bundles | Yes (`bundles`) | `product_bundles`, `product_bundle_items` | Yes | offers list | live DB | **A** (bundle needs ≥2 buyable items; disabling removes it) |
| 9 | Promotional banners | Yes (`homepage`) | `promotional_banners` | Yes | listed as promotions | live DB | **A** (title only; description not used) |
| 10 | Announcement bar / free-delivery threshold | Yes (`homepage`) | `homepage_settings` (`announcement_bar`, metadata.free_delivery_amount) | Yes | offers + shipping | live DB | **A** |
| 11 | Delivery charges | Yes (`settings`) | `settings` keys `shipping_rate_inside_dhaka`, `shipping_rate_outside_dhaka` | Yes | shipping handler | live (cached layout settings) | **A** for what exists: only **two flat rates** exist |
| 12 | Delivery zones / methods / rates | Not wired | `shipping_zones`, `shipping_methods`, `shipping_rates` exist, unused by checkout | No | — | — | **E (scaffolding)** — a "new delivery district" cannot be created in the CMS; any district is charged the outside-Dhaka rate |
| 13 | Per-product free delivery, bundle free delivery | Yes (`products.free_delivery`, bundle type) | `products.free_delivery` | Yes (checkout) | **not read** | — | **B** — AI says no free-delivery offer exists even when a product is flagged (pinned as GAP) |
| 14 | Payment methods | Partly | COD fixed in code; bKash/Nagad numbers in `settings` (`bkash_number`, `nagad_number`); availability from the SMS-forwarder heartbeat | Yes | one template sentence | static text + `SmsForwarderHeartbeat` | **C/D** — no CMS on/off toggle exists; numbers are not shared by the AI (and "what is your bkash number" is routed to the "can't transfer to a person" reply) |
| 15 | Tax | Hardcoded 0 | `tax_rates` unwired | — | not understood ("is there VAT?" → not understood; "do you charge VAT" → asks about delivery "charge") | — | **D/E** |
| 16 | Policy pages (privacy, terms, shipping, return, refund, FAQ) | Yes (`pages`) | `pages`: slug, content, is_published | Yes | `getStorePolicy` excerpts (≤500 chars) + link | live DB | **A** (edit and unpublish tested) — but see the return window below |
| 17 | Return window | **Code constant** (`ReturnRequestService::ELIGIBILITY_WINDOW_DAYS = 7`) | — | Enforced in code | AI states "7 days" from the constant | static, correct to enforcement | **D**; contradicts any edited Return Policy page (tested: AI says 7 days then quotes "30 days") |
| 18 | Return requests (customer) | Yes (`returns`) | `return_requests` | Yes | create action disabled; **no status read tool** | — | **B** ("my return request" is treated as a refused action) |
| 19 | Refunds | Yes (orders) | `order_refunds` | Admin | none | — | **B** (customer-facing refund status not exposed) |
| 20 | Orders / status / tracking | Yes (`orders`) | `orders`, `order_status_histories`, courier fields | Yes | `lookupOrder`, `listMyOrders` | live DB | **A** (pending → shipped → cancelled followed live; soft-deleted order invisible) |
| 21 | Cart | n/a (customer data) | `carts`, `cart_items` | Yes | view; add/set/coupon actions disabled | live DB | **A** read / actions disabled |
| 22 | Wishlist | n/a | `wishlists` | Yes | view; add/remove disabled | live DB | **A** read / actions disabled |
| 23 | Customer account/profile, addresses | Customer | `users`, `addresses` | Yes | saved addresses, points, referral code | live DB, owner-only | **A** (isolation tested); profile fields (email, phone) not exposed by design |
| 24 | Loyalty / reward points, referral | Yes (`referral_program`) | `users.points_balance`, `referral_point_transactions` | Yes | balance + referral code; daily-bonus action disabled | live DB | **C** — balance yes; program *rules* (how many points, rewards) are not explained from the CMS |
| 25 | Reviews | Yes (`reviews`) | `reviews` (is_approved) | Yes | average + titles, approved only | live DB | **A** (unapproved hidden) |
| 26 | Blog | Yes (`blog`) | `blogs` (is_published, published_at) | Yes | title links search | live DB | **A** (unpublish tested) |
| 27 | Contact details (phone, email, address, support hours, legal name, licence) | Yes (`contact_page`, `settings`) | `settings`: contact_phone, contact_email, contact_address, contact_page_support_hours, legal_business_name, trade_licence_number | Yes | **not read** (only `whatsapp_number`, `messenger_link` buttons) | — | **B** — AI answers "I don't have that information", even after the CMS value is set (pinned as GAP) |
| 28 | Opening hours / store location | Partly (`contact_page_support_hours`, `contact_address`) | settings | Yes | not read | — | **B** |
| 29 | About page / company info | Yes (`about_page`) | settings / pages (CMS) | Yes | no intent ("about us" not understood) | — | **B** |
| 30 | Homepage sections, hero slides, display order | Yes | `homepage_settings`, `hero_slides`, `popular_keywords` | Yes | new arrivals / best sellers / featured via tool; hero slides and keywords not used | live DB | **C** |
| 31 | Landing pages | Yes | `landing_pages` | Yes | not read | — | **B** (marketing funnels; low customer-question value) |
| 32 | Newsletter, contact messages, push, tracking pixels | Yes | various | n/a | none | — | **B/D** (no customer Q&A value; "how to subscribe" not answered) |
| 33 | Blocked IPs, security, audit, health, backups, couriers, SMS | Admin only | — | n/a | not applicable | — | **D** (must not be exposed) |
| 34 | Gift cards, store credit, subscriptions, multi-currency | No table or code | — | — | — | — | **E** |
| 35 | Discount on a product via `compare_price` | Yes (product form) | `products.compare_price` | Yes (strike-through) | "classic watch discount ache?" with compare 1,200 / price 900 → "no discount seen" | — | **B** — verified by probe; the AI only knows flash-sale/coupon discounts |

## 3. Exact test cases and results (executed)
Pinned in `InternalAiCmsAuditTest` (all 16 pass). "Live" = the next message reflected the DB change with no code/vocabulary/cache action other than the app's own layout-cache flush for settings.

| Test | Result |
|---|---|
| Delivery rates 120/60 → 150/70 and free-delivery threshold 2,000 | AI followed all three (live) |
| Unknown district "Atlantis" | does not invent a cost (shows generic rates) |
| New district in CMS | impossible: no zone model is wired (E) |
| Policy page edit 5 → 9 working days, then unpublish | followed both |
| Return policy page says 30 days | AI says 7 days (constant) *and* quotes 30 days — contradiction (GAP) |
| Flash sale price 700, banner, bundle (2 items), then all disabled | appeared, then disappeared; product price returned to 900 |
| Coupon WELCOME25 created / deactivated / expired | AI never mentions it (GAP, intentional privacy side effect) |
| New category + brand; category disabled; blog published/unpublished | all live |
| Contact phone/email/address/hours and bKash number set in CMS | none appear in any answer (GAP) |
| Payment methods | fixed sentence (GAP) |
| Reviews approved vs unapproved | unapproved hidden |
| Orders: owner pending→shipped→cancelled→soft-deleted | each state followed; deleted order invisible |
| Orders: other customer, guest without proof, guest with wrong email | no order data; with right email → data |
| Account isolation: points, addresses, orders for two customers | each sees only their own |
| Return-request status | not answered (GAP) |
| Actions (cart, wishlist, daily bonus) | refused with "nothing was changed"; config `actions` = `[]` |
| New attribute "Strap" + variant | found with price |
Other exploratory results (not pinned): `কুপন আছে?` and `ki ki coupon ache?` are understood as "offers" (all three languages route correctly); Bengali and Banglish shipping, offers, reviews and address answers are produced in the customer's language from live data; the Bengali policy answer says the page is English-only when it is.

## 4. Unsupported customer questions (verified)
Phone number, email, address, opening/support hours, bKash/Nagad number, company/about us, "what is on your homepage", VAT/tax, "do you have a physical store", coupon details/minimum/expiry, "is this product free delivery", "does this product have a discount" (compare price), return-request or refund status, "how long does the flash sale last", "how many days to return?" (misrouted to return-request flow), loyalty program rules, newsletter how-to.

## 5. Security and privacy
- Good: order lookup requires login ownership or order number + the order's own email/phone; deleted orders hidden; other customers' data unreachable (tested); coupons are not enumerable; guest tracking and chat are throttled (`ai-assistant` limiter); unknown-question log strips contact details and numbers, no IP/session stored, 30-day expiry; catalogue/policy text is sanitised and instruction-like text dropped (DISC-178/179); actions disabled.
- Gaps: (1) the AI states a return window from code that can contradict the editable policy page; (2) guest order tracking by order number + phone/email is guessable only within the throttle but has no per-order lockout beyond it (same as `OrderTrackingController`); (3) product names and CMS banner/announcement text are displayed as written (labels, never obeyed); (4) chat history lives in the customer's `sessionStorage` and is resent (bounded) each turn.
- No customer-private data is returned for another account in any tested path.

## 6. Performance concerns
Each reply issues ~20–50 queries; the offers path runs five queries on every "offers" question; category/brand listings are unpaginated; `LIKE '%…%'` scans on product text do not scale to 50,000 products (see DISC-179: 4–6 s worst case at 50k, ≤1.4 s at 10k). No new measurements were taken in this audit.

## 7. Prioritised missing capabilities (suggestions, none implemented)
1. **Contact/business info** from `contact_*`, support hours, legal name (read-only, public fields) — highest customer value, trivial risk.
2. **Return window consistency**: either read the days from the CMS page/setting or stop quoting the constant when the page differs.
3. **Product free-delivery flag, `compare_price` discount, bundle free-delivery** in product answers (currently the AI can say "no offer" when checkout would waive delivery).
4. **Payment**: expose bKash/Nagad numbers only if the owner wants them public; add a CMS on/off for payment methods or keep the heartbeat wording.
5. **Coupons**: a public/private flag would let the AI explain public codes; without it keep the current privacy-safe silence.
6. **Return-request and refund status** (read-only, owner-only) tool.
7. Flash-sale end time; loyalty program rules; about-us text; FULLTEXT search for large catalogues.

## 8. Readiness matrix
| Area | Customer-facing readiness |
|---|---|
| Catalogue (products, variants, categories, brands, stock, price) | Ready |
| Offers (flash, bundles, banners, announcement) | Ready (end time missing) |
| Delivery charges | Ready for the two-rate system; no district-level pricing exists |
| Policy pages | Ready, **except** the 7-day constant conflict |
| Orders, tracking, addresses, points, reviews, blog | Ready; ownership isolation verified |
| Contact info, hours, about | **Not ready** (data not read) |
| Coupons | Not ready for questions (apply action disabled) |
| Payment methods | Partial (static sentence) |
| Returns/refund status | Not ready |
| Tax | Not applicable (hardcoded 0) |
| Actions (cart, wishlist, bonus, cancel, return, coupon) | Disabled by design |

Overall: the AI genuinely reads live data for the catalogue, offers, delivery rates, policy pages, orders, reviews, blog and the logged-in customer's own account. It does not read contact settings, coupons, payment configuration, return status, `compare_price` or the per-product free-delivery flag, and it states the return window from code. Test status of the tests added here: 16/16; full suite after adding them: 4,870 tests, 4,797 passed, 72 skipped, 1 failed (`PreloadLinkHeaderTest`, needs the Vite build, unrelated).

## 9. DISC-182 status update (verified 2026-12-18, after DISC-181)

Classes as in section 2. "Verified" means a test in `InternalAiDisc181Test` / `InternalAiDisc182Test` / `InternalAiCmsAuditTest` passes against the current code.

| Module | Was (DISC-180) | Now | Evidence |
|---|---|---|---|
| Contact phone / email / address / support hours / legal name | D/E (not read) | **A** (allowlist `internal_ai.public_business_fields`) | d181 contact tests; d182 allowlist test |
| Trade licence, bKash/Nagad numbers | not read | **withheld by design** | d181 privacy test; d182 contact/about leak test |
| About Us | E (not read) | **A**, saved text only; long text cut at 300 characters + link | d181 about tests; probe with a 1,000-character text |
| Return policy page vs enforced 7-day rule | conflict hidden | **A**; any day figure other than 7 reports a conflict | d181 and d182 return tests |
| `compare_price` discount | **E** | **A** | d181/d182 discount tests |
| Flash price vs compare price | merged | **A** (separate lines; a flash price not below the regular price is ignored) | d182 |
| Product free delivery (`free_delivery`, `free_delivery_min_qty`, threshold) | C | **A** | d181/d182 |
| Flash-sale end time | C | **A** (Bangladesh time, status, dates, stock cap) | d181 |
| Coupons | C | **C**, unchanged (see gaps) | probe: "any coupon code?" returns the general offers list |
| Payment methods | C | **C** (static sentence, mentions bKash/Nagad unavailable) | probe |
| Return-request status | B | **B** | probe: "status of my return request" while logged out gives the generic return sentence |
| Refund status / refund timing | B | **B** (Banglish: link to an English page) | probe |
| Loyalty and reward rules | C | **C** (balance only for a logged-in customer; rules are not explained) | probe |
| Tax / VAT | D/E | **D/E** ("is there VAT on products?" is not understood) | probe |

### Remaining gaps, not implemented (as instructed)
1. **Public vs private coupons.** No `is_public` flag exists, so coupons are never described. A flag (or an owner decision) is needed first.
2. **Payment method availability.** The reply is a static sentence plus the bKash/Nagad switch; it does not read enabled methods per order.
3. **Return-request status** and **refund status.** No tool reads `return_requests` / `order_refunds` for the logged-in customer.
4. **Loyalty and reward rules.** Rule values (earn rate, redemption) live in Settings and are not read.
5. **Tax / VAT.** Hardcoded `0`; no intent, so the question is not understood.
6. **Long About Us.** Only the first 300 characters of the introduction, the mission and up to four values/stats are quoted.
7. **Bengali / Banglish limits.** English-only CMS text is not translated: a Bengali or Banglish customer gets a link. Some natural phrasings are not understood: "apnader office kothay?", "দোকানের নাম কী?", "refund koto din e pabo?" (answers with a link only).
8. **Return eligibility single source of truth.** `ReturnRequestService::ELIGIBILITY_WINDOW_DAYS` (7) is a code constant; the CMS page can say anything. The AI only detects and reports a conflict. The owner must decide whether the constant becomes a setting.
9. **Cache freshness.** `LayoutCache::settings()` is cached forever and flushed when a Setting is saved through the model (admin save). A value changed with raw SQL stays stale until `cache:clear`.

## 10. DISC-183 matrix refresh (2026-12-18)

No capability changed class in DISC-183; the pilot dataset (131 messages, `docs/INTERNAL_AI_REAL_CUSTOMER_PILOT_PLAN.md`) and a MySQL run confirmed the section 9 states. Prioritised backlog: `docs/INTERNAL_AI_CMS_CAPABILITY_BACKLOG.md`.

| Area | Class | Pilot status | Evidence |
|---|---|---|---|
| Products, categories, brands, stock, variants | A | Ready | pilot S, D, V cases; SQLite and MySQL agree (variant label order differs on MySQL, cosmetic) |
| Prices, `compare_price`, flash price | A | Ready | P cases |
| Free delivery, delivery rates | A | Ready | H cases |
| Offers and flash end time | A | Ready | O cases |
| Contact, About (saved fields only) | A | Ready once the owner fills the CMS fields | C cases; 1 phrasing gap (C11) |
| Policy pages | A | Ready; owner must align the Return Policy page with the 7-day rule | L cases |
| Orders (own), guest lookup | A | Ready; no cross-customer leak (R05, R08, R10, Z05) | R cases |
| Returns (how many days, how to start) | A/C | Ready for the rule; no request status | T cases |
| Coupons, payment methods, return/refund status, loyalty rules, VAT | B/C/D | Not answered by design or gap | backlog 8 to 13 |
| Bengali product words | C | Gap for products whose names are English (S10, S11) | backlog 3 |
| Customer-changing actions | — | Disabled (`actions` = `[]`), verified by N cases | N cases |
