# ECOMMERCE_WORKFLOW_MAP

How the ShoppyDrive customer and admin journeys actually work, reconstructed from the route table (`php artisan route:list`, 364 routes: 260 admin, 95 storefront/auth/account, 9 API), controller/service code that was read, `CLAUDE.md`, and model `$fillable` lists.

**Evidence levels used in this file** (see PROJECT_FILE_INSPECTION_MANIFEST.md for what was and was not read):
- **[Read]** I read the source lines this session.
- **[Routes]** Confirmed from the live route table only (controller body not read).
- **[Grep]** Confirmed by targeted search of the file (structure and rules, not the whole body).
- **[Docs]** Stated in `CLAUDE.md` (project documentation, 342 lines, read) and not independently re-verified in code.

## 1. Architecture at a glance

| Layer | What exists | Evidence |
|---|---|---|
| Frontend | React 19 + Inertia v3 + Tailwind v4 SPA; 361 front-end files (pages: account 10, admin 81, auth 7, blog 2, cart 1, catalog 6, category 1, checkout 2, landing 3, newsletter 2, order 2, search 1, static 4); zustand stores `cartStore`, `wishlistStore`, `uiStore`; 16 hooks | Inventory |
| Backend | Laravel 13 / PHP 8.3; 410 backend files; controllers per domain; services for inventory, shipping, coupons, loyalty, referrals, refunds, couriers | Inventory, [Docs] |
| Database | MySQL in production/dev, SQLite in-memory in tests; 170 migrations; 61 model files (Order, OrderItem, Product, ProductVariant, ProductBundle, Cart, CartItem, Coupon, FlashSale, Review, Wishlist, ReturnRequest, OrderRefund, Address, ContactMessage, IncompleteOrder, PendingCheckout, Setting, Page, Blog…) | Model list |
| Auth | Two guards: `web` (customers, `User`) and `admin` (`Admin`, one mother admin + per-section permissions); email verification by custom 6-digit OTP; social login (Google/Facebook); no 2FA by owner decision | [Docs] |
| API | No public JSON API for storefront data. `api.php`: search suggestions, product live-viewers, CSP report, Steadfast webhook, SMS forwarder, admin native-app API (`api/admin/v1/*`). The AI chat is a web route `POST assistant/chat` | [Routes] |
| Payments | Cash on delivery (direct order) and manual bKash/Nagad via transaction ID verified against forwarded SMS (`PendingCheckout`). The card gateway (ZiniPay) is retired. `PlaceOrderRequest` accepts `payment_method` in `cod,mobile_banking` | [Read] `PlaceOrderRequest` rule line, [Docs] |
| Couriers | Pathao and Steadfast; booking only through `CourierSubmissionService`; status sync by scheduled commands; Steadfast webhook | [Docs] |
| AI | `POST assistant/chat` → `AiAssistantController::chat` → one provider (Groq or Internal), no fallback between them | [Read] |
| Scheduler | Order/courier sync, abandoned-cart reminders (hourly), rewards, pruning, sitemap, health checks, queue drain | [Docs] |

## 2. Customer journey

Legend for the AI column: **Y** the Internal AI can answer or act today (verified by probe or test); **P** partly; **N** not at all; **info** read-only information only.

| # | Step | Frontend → route → backend | Models / tables | Rules found | Internal AI reach |
|---|---|---|---|---|---|
| 1 | Visitor arrives | `GET /` → `HomeController`; shared layout props from `LayoutCache` | `HomepageSetting`, `HeroSlide`, `PromotionalBanner`, categories | Home sections deliberately uncached because stock is live [Docs] | The chat widget (`AiAssistantPanel`) is offered when `ai_assistant_enabled` [Read] |
| 2 | Discovery, search, filters | `GET products`, `category/{slug}`, `brand/{slug}`, `search`, `api/search/suggestions` → `ProductListingController`, `SearchController` | `Product`, `Category`, `SubCategory`, `Brand`, `Attribute*`, `SearchLog`, `PopularKeyword` | Suggestions cached per query; catalogue filter options cached [Docs] | **P** — own text search (SQL `LIKE` over name/keywords, then listings); does not use `SearchController`, `ProductSearchQuery` or the search log |
| 3 | Product page | `GET product/{slug}` → `ProductController` | `Product`, `ProductVariant`, `ProductMedia`, `Review`, flash-sale items | Related products: same category, limited list [Read, via `AiAssistantTools::getRelatedProducts`] | **P** — price, availability, specs, reviews summary, related; no images |
| 4 | Variant selection | Product page UI; `ProductVariant.attributes` labels by attribute name | `ProductVariant`, `Attribute`, `AttributeValue` | Each variant has price/stock; identity is the value set [Docs] | **Y** — colour/size narrowing verified (e.g. "red t-shirt in L" → "Out of stock") |
| 5 | Add to cart | `POST cart`, `cart/sync`, `cart/state` (poll 15 s) → `CartController`, `CartManager` | `Cart`, `CartItem` | Cross-device versioning; max quantity cap in AI tool = 20 | **P** — read-only by default; add/update/remove exist in code but the admin cannot switch them on (not in `INTERNAL_ACTIONS`) [Read] |
| 6 | Cart review | `GET cart` | same | `CartManager::revalidatePrices` refuses a changed price | **Y (account)** — "show my cart" works for a verified signed-in customer; guests are told to log in |
| 7 | Coupon | `POST coupon/validate` | `Coupon`, `CouponUse`, targets | `Coupon::eligibilityError`; consumed only at order creation | **P** — switchable action `coupon`; coupon wording strict |
| 8 | Checkout | `GET/POST checkout` → `CheckoutController` (999 lines [Grep]) | `Order`, `OrderItem`, `PendingCheckout`, `Payment` | Idempotency token (`order_token` uuid) + lock; honeypot `sd_confirm_ref`; COD pending-limit; free-order refused; points and referral discounts; price revalidation | **Y (when `place_order` is ticked)** — via `InternalAiCheckoutBridge` calling the same `CheckoutController::store` [Read] |
| 9 | Guest checkout | Same route; `EnsureCheckoutAccess`; setting `guest_checkout_enabled` | — | Email optional for guests only when the setting is on; phone always required (`/^01[3-9][0-9]{8}$/`) [Read] | **Y** — AI order does not send an email for guests |
| 10 | Registered checkout | Same | `User`, `Address` | Saved address (`address_id`) allowed only for logged-in users; `address_id` prohibited for guests [Read] | **Y** — saved-address choice step in the AI flow |
| 11 | Customer info & address | `PlaceOrderRequest`: name ≤100, phone regex, `address_line1` ≤200, `state` must be a Bangladeshi district (`BangladeshDistricts::ALL`), `city` ≤60 | — | Phone normaliser handles Bangla digits and `+880`/`880` prefixes [Read] | **Y** — name/phone/address/district/thana asked one by one; validation tightened this week |
| 12 | Shipping calculation | `ShippingCostCalculator` | `Setting` rates, `HomepageSetting.announcement_bar.free_delivery_amount`, `Product.free_delivery(_min_qty)`, bundles | 3 steps: free-delivery threshold → per-product/bundle free delivery → district rate (inside Dhaka vs rest) [Read] | **Y** — "delivery charge to Sylhet" → ৳120 (probe) |
| 13 | Payment selection | Checkout UI | `Payment`, `PendingCheckout`, `ReceivedSms`, `SmsPattern` | Mobile banking is staged as `PendingCheckout` until SMS verification; the AI payment answer reflects the SMS-forwarder heartbeat | **P** — explains methods; the AI order uses COD only [Read: `'payment_method' => 'cod'`] |
| 14 | Order creation | `CheckoutController::completeCheckout` inside a transaction | `Order`, `OrderItem`, `InventoryLog`, `OrderStatusHistory` | Stock and flash-sale caps through `InventoryService`; coupon via `CouponService`; mails dispatched from `Order::booted()` | **Y** (see 8) |
| 15 | Confirmation | `order/{order}/confirmation`, invoice routes | — | Confirmation access rules; invoice PDF via `OrderInvoice` [Docs] | **P** — the chat gives the order number and total, not a link |
| 16 | Tracking | `GET order/track`, `order/track/check` → `OrderTrackingController`; account order pages | `Order`, courier ids | Guest must match order number + email/phone | **Y** — signed-in sees own orders; guest needs number + phone, rate-limited 6/15 min by IP and 15 by order number [Read]; shows status, payment, total, items, courier name; **no tracking number/URL, no status history, no ETA** [Read `orderPayload`] |
| 17 | Order history | `account/orders`, `account/orders/{n}` | `Order` | Own orders only | **Y** |
| 18 | Cancellation | `PATCH account/orders/{n}/cancel` → `OrderCancellationService::cancelAsCustomer` | `Order`, `OrderStatusHistory` | **Only PENDING**; blocked once a Pathao/Steadfast consignment exists or a courier submission is unresolved; stock/loyalty/coupon reversal in `Order::booted()` [Read] | **P** — `cancel_order` action (off unless ticked); explains status; no cancellation-eligibility explanation when off |
| 19 | Returns/refunds | `POST account/orders/{n}/return` → `ReturnRequestService`; admin approves | `ReturnRequest`, `OrderRefund`, `Payment` | Only DELIVERED orders, within **7 days** of `delivered_at`; remaining-quantity race-safe; refunds only by admin via `RefundService` [Read] | **P** — policy answers; `return_request` code exists but is not switchable; status of a return appears in order lookup (`return_request_status`) |
| 20 | Customer support | `contact` form → `ContactController` creates `ContactMessage`, mails the shop | `ContactMessage` | Throttling of the form not checked | **P** — the AI links to the Contact page / WhatsApp / Messenger from CMS; it does **not** create a message or ticket |
| 21 | Reordering | None as a dedicated feature found | — | — | **N** ("reorder my last order" asks for an order number) |
| 22 | Wishlist | `account/wishlist/*` | `Wishlist` | Cross-device sync | **P** — view works; add/remove switchable (`wishlist`) |
| 23 | Account | `account/profile`, `addresses`, `password`, `referral`, daily login | `User`, `Address`, `ReferralPointTransaction` | Address saving through `AddressController` validation | **P** — addresses/phone via switchable actions; points and referral code readable; no "how to register / forgot password" guidance |
| 24 | Abandoned checkout | `checkout/track-incomplete`; hourly `cart:remind-abandoned` mail only for signed-in users | `IncompleteOrder` | Reminder per `reminder_sent_at` | **N** — the AI neither sees nor triggers this |

## 3. Admin journey (routes enumerated; bodies not read)

Admin controllers (53, 260 routes): AdminAuth, Admin, AiAssistantSettings, Attribute, AttributeValue, AuditTrail, BlockedIp, Blog, BrandColor, Brand, Category, ContactMessage, ContentImage, Coupon, CourierVerificationReadiness, Customer, CustomerErasure, Dashboard, DatabaseBackup, DisplayOrderSettings, ErrorLog, FailedJob, FlashSale, HeroSlide, Homepage, IncompleteOrder, InternalAiLanguage, LandingPage, MarketingSettings, MetaTrackingLog, Newsletter, Order (15 routes), OrderCourier, OrderDeliveryVerification, Page, PopularKeyword, ProductBundle, Product, PromotionalBanner, PushSubscription, ReceivedSms, Return, Review, SecuritySettings, Setting, SmsForwarderSettings, SmsPattern, StockController, StorageCleanup, SubCategory, SystemHealth, SystemMonitor.

| Admin capability | Controller | Already used by the Internal AI? |
|---|---|---|
| Product CRUD, variants, attributes, images | `Admin\ProductController` (1,050 lines), `Attribute*`, `Category`, `SubCategory`, `Brand` | **Yes, live** — every chat message reads the live tables, so edits appear immediately (earlier test evidence in `INTERNAL_AI_CURRENT_STATE_ASSESSMENT.md`, and the catalogue-version stamp in `InternalAiCatalogVersion`) |
| Stock and pricing, flash sales, bundles, coupons | `Stock`, `FlashSale`, `ProductBundle`, `Coupon` | Prices and flash-sale prices yes; bundles via the offers answer only when active bundles exist (code at `AiAssistantTools` lines 316–330; not exercised with data in my probe); coupon codes deliberately never disclosed |
| Orders, status, couriers, refunds, returns | `Order`, `OrderCourier`, `Return`, `OrderDeliveryVerification` | Status/payment/courier name only; no return/refund decision data beyond return status |
| Shipping and delivery settings | `Setting` (rates), `Homepage` (free-delivery bar) | Yes (rates and threshold) |
| Payment settings, SMS forwarder | `SmsForwarderSettings`, `SmsPattern` | Heartbeat-based availability sentence only |
| CMS pages and policies | `Page` (return, refund, shipping, privacy, terms, FAQ) | Yes — policies quoted from the CMS pages; return window cross-checked against the 7-day rule (`InternalAiBusinessInfo::compareReturnWindow`) |
| Contact details, WhatsApp, Messenger | `Setting` (public flags) | Yes (only fields the admin marks public) |
| Customers, incomplete orders, newsletter, reviews | `Customer`, `IncompleteOrder`, `Newsletter`, `Review` | Own reviews summary only; the rest no |
| AI settings | `AiAssistantSettings` (provider switch, Groq key, action checkboxes), `InternalAiLanguage` (CMS vocabulary, unknown-message log) | n/a — they configure it |
| Native admin app | `api/admin/v1/*` | n/a |

## 4. Relationships that matter for the AI

- **One order-creation path.** Every order — website, landing page, AI — ends in the same `InventoryService`, coupon, shipping and idempotency rules. The AI reuses `CheckoutController::store` through `PlaceOrderRequest`, so a rule change on the website changes the AI automatically.
- **One cancel rule and one return rule**, shared by account pages and the AI tools (`OrderCancellationService`, `ReturnRequestService`).
- **State lives in the server session** for the AI (`internal_ai` key, owner-checked), and in Cart/PendingCheckout tables for the website.
- **Two AI providers share `AiAssistantTools`.** Any change to a tool method affects both Groq and Internal AI, so tool methods are a shared contract.
- **Things the website has that the AI never touches:** `SearchController`/`ProductSearchQuery`, `SearchLog`, `PopularKeyword`, `ProductMedia`, `ContactMessage`, `IncompleteOrder`, `OrderStatusHistory`, `delivered_at` (apart from return eligibility inside the return service), `Blog` content beyond a search tool, push subscriptions.
- **Data the website does not have at all** (so an AI cannot invent it): delivery time estimates (no estimate field found by search), product Q&A, support tickets beyond `ContactMessage`, a price-history table, stock notifications/back-in-stock subscriptions, a customer order-edit flow (address/item change after placing) — none found in the routes.
