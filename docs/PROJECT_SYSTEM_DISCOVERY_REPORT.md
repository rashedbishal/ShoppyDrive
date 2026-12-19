# ShoppyDrive: Project System Discovery Report

Date: 2026-12-17. Code: local `main` at `72d10659`. Read-only analysis.

**How findings were established**

- Unless stated otherwise, by reading the source code.
- The variant-matching problem (11.1) was also reproduced with a standalone copy of the function.
- Catalogue facts come from the local development database and from `docs/SHOPPYDRIVE_SEO_CONTENT_DRAFT.md` (live-site observations dated 27–28 Nov 2026).
- The live site was not accessed. Groq was not called. Tests were not run, because they execute migrations.
- **UNKNOWN** means it cannot be verified from the code.

---

## 1. Executive summary

ShoppyDrive is a Laravel 13 + Inertia 3 + React 19 online store for Bangladesh, with a public storefront, a permission-controlled admin area (also used by a native CMS app), manual bKash/Nagad verification, cash on delivery, and Pathao/Steadfast courier booking.

The chatbot is **much more than a question-answering bot**. It calls Groq's chat-completions API from Laravel and offers the model **29 tools** (15 for guests, 14 more for logged-in customers). For a logged-in customer it can change the real cart, apply coupons, cancel pending orders, submit return requests, edit the wishlist and claim loyalty points. It cannot place an order, take payment or hand over to a human.

Most important findings:

1. **Wrong product option can be added to the cart.** Asking for size "L" can select size "S" (11.1).
2. **The chat route has weaker access checks than the website.** Unverified, anonymized or password-revoked sessions are not filtered out (11.2).
3. **Cancel and return confirmations depend only on the model obeying its instructions** (11.3).
4. **Chat history stays in the browser tab after logout** and is sent with the next user's messages in that tab (11.4).
5. **The cart tool can report success for a quantity it did not add** (11.5).
6. **One long reply can make the next several messages fail** (11.6).

---

## 2. E-commerce business overview

**Type:** single-merchant, business-to-consumer online retail. No marketplace or vendor features exist in the code.

**Products:** the live catalogue on 28 Nov 2026 was small (5 products, 4 categories, 16 sub-categories, 11 of them empty): watches, night lights, toys and gift items. The local database differs (20 products; categories Electronics and Toys; brands Apple and xiaomi), so it is test data. The current live catalogue is **UNKNOWN**.

**Target customers:** shoppers in Bangladesh (inference from taka pricing, district list, Bangladeshi phone validation, bKash/Nagad, local couriers, Bengali support on landing pages and invoices). Demographics are **UNKNOWN**.

### 2.1 Customer journeys

| Journey | Path |
|---|---|
| Browse and buy | Home → category / brand / search → product → cart → checkout → confirmation |
| Buy Now | Product → checkout with a temporary basket (the real cart is untouched) |
| Landing page | `/lp/{slug}` single-product guest funnel with its own order and payment pages |
| Track order | `/order/track` with order number plus email or phone |
| Account | Register or social login → email code → orders, addresses, wishlist, referral, returns |
| Ask the assistant | Floating chat button on storefront and landing pages |

### 2.2 Browsing

`ProductController::show`, `ProductListingController::index`/`category`, `SearchController`, `BrandController`, `FlashSaleController`, `BundleController` (`routes/catalog.php`). A product is publicly visible only if it is active, published, and its category, sub-category and brand are active (`Product::scopeVisible()`). Variants are built from attributes such as colour and size.

### 2.3 Cart

`App\Support\CartManager` owns all cart writes and pricing. Guests have a browser cart (zustand) and session cart; logged-in carts are stored in `carts`/`cart_items` and synced across devices (`CartController::sync`/`state`, version hash in `CartManager::version()`). Price is always decided by the server (`CartManager::resolvePrice()`): bundle price, then flash-sale price, then variant or product price.

### 2.4 Checkout

`CheckoutController::store()` → `placeOrder()`; input is validated by `PlaceOrderRequest`. Guest checkout is allowed only if the admin setting is on (`EnsureCheckoutAccess`); logged-in users must have a verified email. A one-time order token prevents duplicate orders. Stock is checked and reduced inside a database transaction by `InventoryService::decrementForOrderItem()`; coupons are counted by `CouponService::consume()`.

### 2.5 Payments

| Method | State |
|---|---|
| Cash on delivery (`cod`) | Implemented. Limited per phone and product by `PendingCodLimit`. Whether it is enabled live is **UNKNOWN**. |
| bKash / Nagad (`mobile_banking`) | Manual transfer. Customer enters a transaction ID (`MobilePaymentController::submit()`), matched against SMS forwarded from a phone (`SmsTestController::receive()` → `SmsParserService::parse()` → `received_sms`). The SEO draft recorded it as switched off on 28 Nov. |
| ZiniPay (card gateway) | Retired. The enum value remains for old orders. |

No other payment gateway exists.

### 2.6 Order management

Statuses: `pending`, `processing`, `shipped`, `delivered`, `cancelled`, `refunded`. Payment statuses: `unpaid`, `pending`, `paid`, `failed`, `refunded`. `Order::booted()` handles emails, stock restoration, loyalty and coupon reversal. Admins can create orders manually, convert abandoned checkouts, cancel, trash, restore and (mother admin only) permanently delete. Customers can cancel pending orders not yet with a courier, and request returns within 7 days of delivery.

### 2.7 Shipping

`ShippingCostCalculator`: free above the announcement-bar threshold, or when every item qualifies for free delivery; otherwise `Setting::shippingRateFor()` (inside Dhaka City Corporation versus elsewhere; code defaults ৳60 / ৳120; live was ৳70 / ৳120 on 28 Nov). Tax is 0. Couriers: Pathao and Steadfast, booked only through `CourierSubmissionService`. Status updates arrive by scheduled polling and, for Steadfast, a signed webhook.

### 2.8 Customer accounts

Dashboard, order history and detail, invoices, returns, referral and loyalty points, daily login bonus, wishlist, saved addresses, profile and email change, password, connected Google/Facebook accounts, account deletion (`routes/account.php`).

### 2.9 Admin

Products and stock, categories, brands, attributes, coupons, flash sales, bundles, orders, incomplete orders, returns, customers, reviews, contact messages, newsletter, blog, pages, homepage, hero slides, banners, landing pages, settings (courier, payment SMS, marketing, referral, AI assistant, security), admins, audit trail, system health, error log, storage clean-up, database backup. Access is per section (`App\Support\AdminSections`); one "mother" admin bypasses all checks.

---

## 3. Technology stack

| Layer | Technology |
|---|---|
| Language / framework | PHP 8.3, Laravel 13.45 |
| Bridge | Inertia 3 (`inertiajs/inertia-laravel`, `@inertiajs/react`) |
| Frontend | React 19.2, TypeScript, Tailwind 4, Vite 8, zustand, framer-motion, shadcn/Radix |
| Auth | Fortify (customers), hand-written admin guard, Socialite, Sanctum (native app) |
| Database | MySQL locally; MariaDB 11.8 is what CI uses to match production; SQLite in tests |
| Cache / session / queue | file / file / database (no Redis) |
| Hosting | Hostinger shared hosting; GitHub Actions deploys on push to `main` |
| AI | Groq chat-completions API |

---

## 4. Laravel backend architecture

**Structure:** `app/Http` (controllers, middleware, form requests), `app/Services` (business rules), `app/Support` (helpers such as `CartManager`), `app/Concerns` (model traits), `app/Models`, `app/Enums`, `app/Jobs`, `app/Mail`. There is no repository layer; controllers and services use Eloquent directly. 170 migrations; 359 application routes, 255 of them under `/admin`.

**Routes:** `routes/web.php` requires `admin.php`, `settings.php`, `auth.php`, `catalog.php`, `commerce.php`, `account.php`. `routes/api.php` holds search suggestions, live-viewer check-in, Steadfast webhook, CSP reports, SMS forwarder and native-app login. `routes/console.php` holds the scheduler.

**Controllers:** storefront controllers in `app/Http/Controllers`; admin controllers in `Controllers/Admin` (`OrderController`, `ProductController`, `SettingController` and others).

**Middleware** (`bootstrap/app.php`): security headers, host and HTTPS checks, blocked-IP check, app-token authentication, admin gates, Inertia shared data, visit and traffic-source tracking.

**Authentication:** two session guards, `web` (`User`) and `admin` (`Admin`). Email verification uses a 6-digit code. The native app uses a Sanctum token accepted on approved `/admin` paths and actions (`AuthenticateAdminAppToken`).

**Product and inventory:** `Admin\ProductController`; `InventoryService` (decrement, restore, low-stock alert); `StockAdjustmentService`; `InventoryLog`.

**Customer management:** `Admin\CustomerController`, `CustomerErasureService` (anonymize or erase).

### 4.1 How the parts communicate

```
Browser (React) ──Inertia / fetch──> route ──middleware──> controller
   controller ──> service / support class ──> Eloquent model ──> database
   Order model events ──> queued mail, stock and loyalty updates
   scheduler (cron) ──> courier sync, queue drain, health checks
   courier and SMS phone ──> /api webhooks ──> service ──> database
```

---

## 5. React frontend architecture

**Folders** (`resources/js`): `pages/` (account, admin, auth, blog, cart, catalog, category, checkout, landing, order, search, static), `components/` (layout, shared, ui, admin, landing), `layouts/`, `stores/`, `hooks/`, `lib/`.

**Entry:** `app.tsx` chooses layouts, sets the global `route()` helper and runs cart and wishlist synchronisation. `actions/`, `routes/`, `ziggy.js` are generated.

**State:** server data arrives as Inertia page props; `cartStore`, `wishlistStore`, `uiStore` hold client state.

**Communication with Laravel:**
- Inertia visits and forms for pages and most actions.
- `fetch` for background calls (cart sync and polling, search suggestions, live viewers, assistant chat), with the CSRF token from `lib/csrf.ts`.

**Authentication flow:** Fortify and custom controllers set a session cookie; the logged-in user is shared to React by `HandleInertiaRequests`.

**Key screens:** product list and detail (`pages/catalog/`), cart (`pages/cart/Cart.tsx`, `components/layout/CartDrawer.tsx`), checkout (`pages/checkout/Checkout.tsx`), customer dashboard (`pages/account/`), admin dashboard (`pages/admin/dashboard.tsx`, `layouts/admin-layout.tsx`).

**Errors and loading:** `components/error-boundary.tsx` reports crashes to `/client-errors`; `pages/errors/ErrorPage.tsx`; flash toasts; `PageLoadingOverlay`, skeletons and lazy loading (`lib/deferred-ui.ts`). SSR is skipped for admin, auth, account and checkout.

**Responsive behaviour:** Tailwind breakpoints, mobile menu, mobile-specific product and landing layouts. Visual behaviour was not tested in a browser for this report.

---

## 6. Database and data relationships

```
Category ─< SubCategory          Category/SubCategory/Brand ─< Product
Product ─< ProductVariant        Product ─< ProductMedia, Review
Attribute ─< AttributeValue >─< Product
User ─< Order, Address, Wishlist, SocialAccount, ReferralPointTransaction
Cart ─< CartItem (→ Product, Variant, Bundle);  Cart → Coupon
Order ─< OrderItem, OrderStatusHistory, ReturnRequest, OrderRefund,
         CourierSubmission, CourierDeliveryEvidence, OrderDeliveryVerification
Coupon ─< CouponUse, CouponProductTarget
FlashSale ─< FlashSaleItem       ProductBundle ─< ProductBundleItem
LandingPage → Product;  LandingPage ─< Order
```

Orders store the shipping address as JSON and keep product snapshots on their lines. Orders and coupons use soft deletes. Settings, including third-party credentials, are key/value rows in `settings`. There is no table for chat conversations or messages.

---

## 7. External integrations

| Service | Purpose | Code | Credentials |
|---|---|---|---|
| Groq | Chatbot | `AiAssistantService` | `settings` table |
| Pathao | Courier | `PathaoCourierService` | `settings` table |
| Steadfast | Courier | `SteadfastCourierService`, `SteadfastWebhookController` | `settings` table |
| SMS forwarder phone | Payment SMS | `SmsTestController`, `SmsParserService` | token in `settings` |
| Google / Facebook | Customer login | `Auth\SocialAuthController` | `.env` |
| Meta Conversions API | Marketing events | `MetaEventRecorder`, `SendMetaTrackingEventJob` | admin settings |
| GTM / analytics | Tracking | `resources/js/lib/analytics.ts` | admin settings |
| Web Push | Admin SMS alerts | `WebPushSender` | admin settings |
| Mail (SMTP) | Transactional email | `app/Mail` | `.env` |

---

## 8. AI chatbot architecture

### 8.1 Integration

| Question | Answer |
|---|---|
| Provider | Groq, OpenAI-compatible API (`AiAssistantService::ENDPOINT`) |
| Model | Admin choice from five (`AiAssistantConfig::CANDIDATE_MODELS`); default `llama-3.1-8b-instant`. Model in use live: **UNKNOWN** |
| Called from | Laravel only (`AiAssistantService::call()`); the browser never contacts Groq |
| Route | `POST /assistant/chat`, `routes/commerce.php:169` |
| Controller | `AiAssistantController::chat()` |
| Logic | `AiAssistantService::respond()`, tools in `AiAssistantTools` |
| UI | `components/layout/AiAssistantPanel.tsx`, opened from `SocialChatWidget.tsx` |
| Admin | `Admin\AiAssistantSettingsController`, `pages/admin/settings/ai-assistant.tsx` (also open to the native app) |
| On/off | Requires the switch on **and** a key (`AiAssistantConfig::isAvailable()`) |
| Timeout / retry | 20 s; one retry only for HTTP 429 and 503; connection failures not retried |
| Request settings | Model, messages, tools, `tool_choice: auto`. No `max_tokens` or temperature |

### 8.2 What the model receives

- A fixed system instruction (`AiAssistantService::systemInstruction()`): store topics only, never invent facts, use tools, short replies, no tables, answer in the customer's language (English, Bengali or Banglish). A second part differs for guests and logged-in users.
- Up to 20 earlier messages supplied by the browser, plus the new message.
- All tool definitions available to that visitor, on every call.
- Tool results, only when the model asks for them.

It is **not** given the catalogue or the customer's profile up front. There is no knowledge base, vector database, embedding search or document retrieval: retrieval means ordinary database queries inside the tools.

### 8.3 Tools

**Everyone (15)**

| Tool | Data returned | Limit |
|---|---|---|
| `search_products` | name, URL, price, compare price, flash price, stock, short description | 5 |
| `check_product_availability` | price and stock, per variant | 1 product |
| `list_categories`, `list_sub_categories`, `list_brands` | names and URLs | all active |
| `list_products_in_category`, `list_products_by_brand` | product cards | 10 |
| `get_related_products` | same category | 5 |
| `get_featured_products` | featured, new arrivals, best sellers | 8 for featured |
| `get_product_reviews` | approved reviews and average | 5 |
| `get_current_offers` | flash sales, banners, announcement, bundles (no coupon codes) | 5 flash items |
| `get_store_policy` | published Page text for privacy, shipping, returns, refund, terms, FAQ | 3,000 characters |
| `estimate_shipping_cost` | flat rate and free-delivery threshold | — |
| `search_blog_posts` | title, excerpt, URL | 3 |
| `lookup_order` | status, payment status, date, total, items, courier name, return status | 1 order |

**Logged-in only (14):** `add_to_cart`, `update_cart_item`, `view_cart`, `apply_coupon`, `remove_coupon` (1–20 units per cart tool call), `cancel_order`, `submit_return_request`, `list_my_orders`, `get_account_info` (points, referral code), `list_saved_addresses` (name, phone, address, city), `add_to_wishlist`, `remove_from_wishlist`, `view_wishlist`, `claim_daily_login_bonus`.

A guest who triggers an account tool is refused in code (`AiAssistantService::runTool()`), independently of the instructions.

`get_product_reviews` does not return product specifications or full descriptions, and no other tool does either: the model only ever sees the **short** description.

### 8.4 Conversation management

| Question | Answer |
|---|---|
| Stored on server? | No. No table and no server-side session copy |
| Stored where? | Browser `sessionStorage`, key `shoppydrive-ai-assistant-v2` |
| Remembers messages? | Yes, the last 20 are resent each turn. Tool results are not kept between turns |
| Conversation ID | None |
| Guests and accounts | Both can chat; the key is not tied to either |
| After refresh | Restored in the same tab; lost when the tab closes; not shared between tabs or devices |
| When saved | Only after a successful reply |
| Limits | Message 1,000 characters; history 40 entries of 4,000 characters (server), 20 sent; 8 tool rounds; 20 requests per hour per user or guest IP |
| Token usage and cost | **Not recorded.** The response's `usage` field is never read; no budget or alert. Groq plan and limits: **UNKNOWN** |

---

## 9. Chatbot current capabilities

"Fully" means the code path exists and enforces its own rules; it does not mean the model was observed to use it correctly.

| Capability | Status | Note |
|---|---|---|
| Answer product questions | Partially | Name, price, stock, short description only |
| Recommend products | Partially | Search, same category, curated sections; no personalisation |
| Compare products | Partially | No tool; the model can compare results itself |
| Check availability | Fully | |
| Explain product features | Partially | No specifications or long description |
| Help choose | Partially | Conversation only |
| Explain shipping and delivery | Fully | Policy page plus flat-rate estimate; no delivery-time data |
| Explain returns and refunds | Fully | Published policy pages |
| Track orders | Fully | Status and courier name; no tracking number or history |
| Payment questions | Partially | Can see an order's payment status; no payment-method tool, and the logged-in instructions tell it not to describe payment methods |
| Assist checkout | Partially | Cart and coupon only, logged-in; links to checkout |
| Cancel orders / request returns | Fully | Logged-in only; see 11.2 and 11.3 |
| Handle complaints | Not implemented | No complaint or ticket tool |
| Transfer to human | Not implemented | WhatsApp and Messenger are separate buttons beside the assistant; no handover, and the instructions do not mention them |

---

## 10. Complete chatbot request flow

Example: a logged-in customer types "add the blue one to my cart".

| # | Step | File and function |
|---|---|---|
| 1 | Customer submits text | `AiAssistantPanel.tsx` → `sendMessage()` |
| 2 | Builds last-20 history and POSTs with CSRF token | same function |
| 3 | Web middleware, then limiter `ai-assistant` (20/hour) | `routes/commerce.php:169`; `AppServiceProvider.php:264` |
| 4 | Availability check and validation | `AiAssistantController::chat()` |
| 5 | System instruction + history + message assembled | `AiAssistantService::respond()` |
| 6 | Call to Groq with tool definitions | `call()`, `toolDeclarations()` |
| 7 | Model asks for a tool | `respond()` loop (maximum 8 rounds) |
| 8 | Tool dispatched | `runTool()` → `runAccountTool()` |
| 9 | Database work | `AiAssistantTools::addToCart()` → `resolveProductByName()`, `matchVariant()`, `CartManager::syncUserCart()` |
| 10 | Full cart set aside for the browser; summary returned to the model | `respond()` (`$latestCart`), `cartSummary()` |
| 11 | Model writes the answer | back to steps 6–7 until no tool call |
| 12 | JSON `{reply, cart}` | `AiAssistantController::chat()` |
| 13 | Reply stored, rendered, cart updated | `sendMessage()`, `renderMessageContent()`, `useCartStore.hydrateCart()` |

There is no separate response-filtering or moderation step. The browser converts any table to bullet lines and turns links and bold text into elements; React escapes the text.

---

## 11. Security and reliability analysis

### Controls that are in place

- API key stays on the server for customers and is not shared to the storefront; only the on/off flag is.
- Tools use fixed Eloquent queries; the model has no direct database access.
- Account tools are scoped by `user_id`; guest order lookup needs the order number plus matching email or phone.
- CSRF protection and a rate limit apply to the chat route.
- Provider errors are logged without message text (`SafeLogContext::aiProviderResponse()`).
- Cart pricing, coupon eligibility, cancellation and return rules reuse the website's services.

### 11.1 Wrong variant selected — High (reproduced)

`AiAssistantTools::matchVariant()` (line 1143) strips punctuation from the variant's JSON, **including attribute names**, and takes the first variant containing the customer's words.

| Request | Result with variants S/Red, XL/Red, L/Red, L/Blue |
|---|---|
| `L` | **S / Red** (the letter "l" occurs in the word "Color") |
| `red, L` | no match |
| `large, blue` | no match |
| `লাল` (Bengali) | no match (non-Latin characters are removed) |

The tool's own example, "red, large", depends on word order matching the stored data. The existing test covers only a successful simple match.

### 11.2 Weaker access checks than the website — Medium

`/assistant/chat` has only `throttle:ai-assistant`. The website's cancel and return routes require `auth, verified, auth.session, account.active` (`routes/account.php:22`); cart sync requires `auth, auth.session, account.active`. So through the chat:
- a customer with an unverified email can use cancel, return, coupon and account tools;
- a session that should be ended after a password change on another device is not checked;
- an anonymized account's leftover session is not rejected.

Tools still only reach that account's own data. The comment at `routes/commerce.php:167` says leaving out `auth.session` is deliberate; no reason is given. The chat route also skips the `account-action` limiter used by those website actions.

### 11.3 Confirmation is instruction-only — Medium

`cancel_order` and `submit_return_request` execute as soon as the model calls them. "Confirm the order number first" exists only in the system instruction. No button or second step exists. If no product is named, `submitReturnRequest()` returns **every** eligible item; if a name is given, the first line containing it is chosen.

### 11.4 Chat history survives logout — Medium (privacy)

The storage key is a single constant and nothing clears it on logout or login. On a shared device, the next user of the same tab sees earlier messages (possibly order details or addresses), and they are sent as history with that user's next message. Not tested in a browser.

### 11.5 Cart results can be misreported — Medium

- `addToCart()` says "Added {requested} ×" even when `CartManager::mergeItemPayloads()` capped the quantity at stock.
- A product or variant with zero stock is still added, with a success message.
- `resolveProductByName()` takes the first match without checking for several similar products, so wishlist, review and cart actions can target the wrong one.

### 11.6 Long replies can break the conversation — Medium

The server rejects any history entry over 4,000 characters, but replies have no length limit and are resent as history. A longer reply causes a validation error on following turns until it drops out of the last 20 messages. The customer only sees "couldn't reach the assistant". The same message appears for rate limiting.

### 11.7 Prompt injection — Low to Medium

- The browser supplies history, including `assistant` entries, so a user can invent earlier model replies. Server authorisation is unaffected.
- Approved reviews, page text, blog excerpts and banners enter the model's context as tool results with no separation from instructions. A crafted review that passes moderation could influence replies or, for a logged-in reader, tool calls.
- "Store topics only" is enforced by the instruction alone.

### 11.8 Hallucination and accuracy — Medium

- Nothing checks the reply against tool results. A small default model can misstate prices or policy.
- Product list tools use product-wide flash sales only; the per-product check also covers variant sales.
- Policy text is cut at 3,000 characters; two local pages are longer (privacy 6,994, terms 4,578 characters).
- `estimate_shipping_cost` cannot see the cart.
- `get_featured_products` does not keep the admin's ordering for new arrivals and best sellers.

### 11.9 Personal data sent to Groq — needs a business decision

Chat text and, when tools are used, order contents and saved addresses with names and phone numbers go to Groq. The local privacy policy page does not mention an AI provider. The live page is **UNKNOWN**.

### 11.10 Guest order lookup — Low

It distinguishes "no such order" from "contact does not match", as the tracking page does. It runs under the chat limit rather than the order-tracking limit, and one request may contain several lookups.

### 11.11 API key handling — Low

Stored as plain JSON in `settings` (so also in database backups, which are mother-admin only). The settings page sends the full key to the browser of any admin with `ai_assistant` update permission.

### 11.12 Failure handling and monitoring

Failures return friendly text; tool exceptions are reported. There is no usage, cost, success-rate or conversation monitoring, so wrong answers or wrong actions cannot be reviewed afterwards. Cancellations made by chat are labelled in the order history; return requests and cart changes are not labelled as chat actions. In the worst case one request can occupy a PHP worker for several minutes (8 rounds × 20 s, plus retries); the host's limit is **UNKNOWN**.

### 11.13 Tests

Three files cover chat flow, tools and admin settings (`tests/Feature/AiAssistantChatTest.php`, `AiAssistantToolsTest.php`, `Admin/AiAssistantSettingsTest.php`), with Groq faked. No test covers real model behaviour. They were not run for this report.

---

## 12. Existing limitations

- No human handover, complaint handling or ticketing.
- No stored conversations, transcripts, analytics or cost tracking.
- No access to long descriptions, specifications, images, delivery times or tracking numbers.
- Guests cannot use cart tools.
- No streaming; the customer sees "Typing…" until the whole answer is ready.
- One provider; no fallback model if it fails.
- The welcome text mentions only products and order status, although far more is possible.
- Documentation is out of date: `CLAUDE.md` and the `AiAssistantConfig` docblock describe three tools; there are 29. A rate-limiter comment still names Gemini.

---

## 13. Important files

| File | Responsibility |
|---|---|
| `app/Services/AiAssistantService.php` | Prompt, tool definitions, Groq calls, tool loop |
| `app/Services/AiAssistantTools.php` | All 29 tool implementations |
| `app/Support/AiAssistantConfig.php` | Key, model list, switch |
| `app/Http/Controllers/AiAssistantController.php` | Validation and response |
| `app/Http/Controllers/Admin/AiAssistantSettingsController.php` | Admin settings |
| `resources/js/components/layout/AiAssistantPanel.tsx` | Chat UI and history |
| `resources/js/components/layout/SocialChatWidget.tsx` | Floating button menu |
| `app/Support/CartManager.php` | Cart, pricing, sync |
| `app/Services/InventoryService.php` | Stock |
| `app/Services/OrderCancellationService.php` | Customer cancellation |
| `app/Services/ReturnRequestService.php` | Return submission |
| `app/Services/CourierSubmissionService.php` | Courier booking |
| `app/Models/Order.php` | Order lifecycle side effects |
| `bootstrap/app.php` | Middleware |
| `routes/*.php` | Routing |

---

## 14. Unknowns requiring further investigation

1. Is the assistant switched on live, with which model and Groq plan?
2. What are Groq's limits for that account, and how often are they hit?
3. How often do customers use it, and how accurate are its answers? Nothing records this.
4. Are all five model IDs in the admin list currently offered by Groq?
5. How well do the models handle Bengali and Banglish?
6. Does the live privacy policy mention sending data to an AI provider?
7. Current live catalogue, variant naming, payment methods and delivery settings.
8. Do live products use multi-word or Bengali variant values (affects 11.1)?
9. Host execution-time limit and concurrency.
10. Which outcomes the owner expects from the assistant (sales, support, order actions).
