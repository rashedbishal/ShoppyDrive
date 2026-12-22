# AI_CAPABILITY_GAP_MATRIX

Compares (A) what a modern ecommerce assistant is expected to do (RESEARCH_REFERENCES.md, plus engineering judgement where marked), (B) what the ShoppyDrive website does (ECOMMERCE_WORKFLOW_MAP.md), and (C) what the Internal AI does (INTERNAL_AI_CAPABILITY_MATRIX.md).

> **Correction notice (2026-12-21):** see INSPECTION_PROGRESS_LOG.md. After reading the Internal AI core in full: coupon/wishlist/cart/bonus actions execute without a confirmation step once switched on; "warranty of X" is not a defect (honest answer); battery-life, "pro" sibling and size-narrowing items are unverified; the free-delivery mismatch is a website data issue; a delivery-time answer already exists in code. Roadmap item R1 must be re-scoped before approval.

**Status** (Internal AI): **Full** · **Partial** · **None** · **N/A** (not applicable to this shop) · **Verify** (could not be established from the evidence gathered).

**Type** (how it could be built, with the owner's constraint that the Internal AI stays rule-based and gets no LLM):
- **A** rule-based: deterministic rules, intents, state machines, existing services.
- **B** rule-based with better data: needs richer product metadata, synonyms, policy data or indexing that the shop must supply.
- **C** rule-based plus new infrastructure: new service, index, integration, table or workflow.
- **D** LLM/ML-dependent: not deliverable at equal quality deterministically.
- **E** not recommended for ShoppyDrive now.

Fuzzy matching, stemming and keyword lists are lexical techniques and are **not** counted as semantic understanding anywhere below.

"Website" = **Y** yes / **P** partly / **N** no / **?** not established. "Mkt" = how common the capability is among 2026 assistants in the sources: **Std** standard, **Adv** advanced in leading products, **Emg** emerging/experimental.

## A. Intelligent product discovery

| # | Capability | Mkt | Website | Internal AI | Gap and why it matters | Type | LLM/infra? | Risk / dependency |
|---|---|---|---|---|---|---|---|---|
| A1 | Natural-language product search | Std | Y (text search, suggestions) | **Partial** — name/keyword/listing lexical search; works when the customer uses product words | Customers describe needs, not names; Baymard (ref 16) reports 46 % of sites miss use-case queries | A/B | No for lexical; semantic = D | Data quality of listings; wrong matches ("phone case" → Laptop Riser) erode trust |
| A2 | Typo-tolerant search | Std | P (suggestions cached per query; typo handling in `ProductSearchQuery` not read) | **Full-ish** — dynamic vocabulary, keyboard-slip model, Bengali letter matcher (211 tests) | Residual Bengali typo cases; no real-traffic measurement | A | No | Needs real messages (unknown-message log) |
| A3 | Multilingual search (bn/en/Banglish) | Adv | N (site search is text) | **Partial/Full** for the three scripts | Banglish spelling is unbounded; short Bengali phrases rely on tables | A/B | No | CMS vocabulary page is the right place to grow it |
| A4 | Semantic search (meaning, synonyms not in text) | Adv | N | **None** — "something to sit on while camping" → not understood | Biggest ceiling of a rule system; partial mitigation by curated synonyms and category/use-case tags | B (curated) / D (true semantic) | True semantic needs embeddings = D | Must not be sold as understanding; keep "I could not find X" honesty |
| A5 | Attribute-based discovery | Std | Y (filters, attributes, variants) | **Partial** — colour/size narrow; specs only as lexical mention | No structured filter "battery > 20 h"; specs are free text key/value | B | No | Needs normalised numeric spec fields |
| A6 | Category discovery | Std | Y | **Full** (lists, products by category) | Sub-category navigation weak | A | No | — |
| A7 | Brand discovery | Std | Y | **Full** | — | A | No | — |
| A8 | Product recommendations | Std | P (related products, featured) | **Partial** — budget, gift, recipient, "why these" reasons; no taste model | Order = featured/price/stock; no popularity or co-purchase | B/C | No (popularity from `sold_count` is rule-based) | Must not claim "best" |
| A9 | Similar products | Std | P (same category) | **Partial** — same category only | Attribute/price-band similarity possible deterministically | A/B | No | — |
| A10 | Alternatives (out of stock) | Std | N | **Partial** — "alternative to X" lists same-category items; out-of-stock product answers do not proactively offer alternatives | Offer in-stock alternatives when an item is out of stock | A | No | Reuses `getRelatedProducts` |
| A11 | Related/complementary | Adv | N (no accessory relationships) | **None** ("accessories for the earbuds" lists the earbuds) | Needs a relation table (accessory-of) | C | No | Admin effort |
| A12 | Discovery by need | Adv | N | **Partial** (listing words only) | See A4 | B/D | | |
| A13 | Discovery by budget | Std | P (price filter on listing pages not read) | **Partial** — works on `recommend` path; **defect**: ignored with concept words ("wireless earbuds under 2000" included a ৳3,200 item) | Wrong price band shown as a result | A | No | Fix is local to the routing |
| A14 | Discovery by intended use | Adv | N | **Partial** (listing words: "kitchen", "oven heat") | Needs use-case tags | B | No | |
| A15 | Recipient/occasion | Adv | N | **Partial** — gift for brother/wife; no occasion calendar (Eid, wedding, birthday) | Bangladesh-specific occasions are high-value | B | No | Occasion→category mapping by admin |
| A16 | Conversational filtering/refinement | Std | N | **Partial** — "under 600" after a list, colour/size follow-ups; lost narrowing seen ("how much" after "size L") | Keep filter state across turns | A | No | Context file is the largest and most intricate |
| A17 | Multi-condition filtering | Std | Y (site filters) | **Partial** — budget + category/brand + colour/size; limited combinations | Compose filters in one state object | A | No | |
| A18 | Search across variants | Std | Y | **Full** — colour/size across variants with per-variant stock | — | A | No | |

## B. Product understanding and information

| # | Capability | Mkt | Website | Internal AI | Gap | Type | LLM/infra? | Risk |
|---|---|---|---|---|---|---|---|---|
| B1 | Descriptions | Std | Y | **Partial** — quotes sentences from the listing; never invents | Summaries are quotes, not tailored answers | A | No | Safe by design |
| B2 | Specifications | Std | Y | **Partial** — concept list (47) + key/value match; defect with statement form ("nova earbuds battery life") | Treat a named product + spec word as a question | A | No | |
| B3 | Features | Std | Y | **Partial** — lexical mention, labelled as such | Never "verified feature" unless the data says so (already honest) | A | No | |
| B4 | Variants | Std | Y | **Full** | — | A | No | |
| B5 | Size/colour/attributes | Std | Y | **Full** for size/colour; other attributes (Set, Light tone) via variant labels | — | A | No | |
| B6 | Current price | Std | Y | **Full** (flash-sale aware) | — | A | No | |
| B7 | Previous price/discount | Std | Y (`compare_price`) | **Full** ("save ৳400 (18%)") | No price **history** (Amazon offers 1 year, ref 7) — website has no history table | C | No | New data store |
| B8 | Stock availability | Std | Y | **Full** (availability wording; exact counts deliberately hidden) | — | A | No | Business decision already made |
| B9 | Variant-specific availability | Std | Y | **Full** | — | A | No | |
| B10 | Images | Std | Y (`ProductMedia`) | **None** | Chat panel is text-only | C (render product images/thumbnails) | No | Panel change; Groq shares the panel |
| B11 | Comparison | Std | N (no compare page found) | **Partial** — facts table, no winner; defect with "pro" matching other lines | Better entity resolution | A | No | Declining to pick a winner is a deliberate honesty rule |
| B12 | Pros and cons | Adv | N | **None** | Would be opinion; with no reviews data it would be invented | E/D | LLM | Do not fabricate |
| B13 | Suitability ("is it good for travel?") | Adv | N | **None** | Needs tags | B | No | |
| B14 | Compatibility | Adv | N | **None** ("compatible with iphone" → asks which product, then nothing) | Needs structured compatibility attributes | B | No | Wrong claims are costly |
| B15 | Usage/care instructions | Adv | P (in descriptions) | **Partial** only if text contains words | — | B | No | |
| B16 | Product FAQs | Adv | N | **None** | Admin-authored per-product FAQ field would make this deterministic | B/C | No | New field |
| B17 | Review summaries | Adv | Y (reviews) | **Partial** — count/average, no text summary | Text summarising = D; star distribution is A | A (stats) / D (text) | | |
| B18 | Customer feedback interpretation | Emg | N | **None** | | D | LLM | |

## C. Shopping assistance

| # | Capability | Mkt | Website | Internal AI | Gap | Type | LLM/infra? | Risk |
|---|---|---|---|---|---|---|---|---|
| C1 | Guided shopping | Adv | N | **Partial** — asks "Which product?" / what to show; no multi-step guided finder | Decision-tree finders per category are deterministic | A/B | No | Content effort |
| C2 | Budget shopping | Std | P | **Partial** (see A13) | | A | No | |
| C3 | Gift recommendations | Std | N | **Partial** | See A15 | B | No | |
| C4 | Occasion shopping | Adv | N | **None** | See A15 | B | No | |
| C5 | Shopping for people | Adv | N | **Partial** (recipient role) | | B | No | |
| C6 | Bundles | Std | Y (`bundle-deals`, `ProductBundle`) | **Partial** — via the offers answer only when active bundles exist; not exercised in probe | Verify; a "bundle deals" question should list bundles with components and price | A | No | |
| C7 | Cross-selling | Std | N | **None** | See A11 | C | No | |
| C8 | Upselling | Std | N | **None** | Could offer the Pro variant line; must be non-pushy | A/B | No | |
| C9 | Accessory recommendations | Std | N | **None** | See A11 | C | No | |
| C10 | Cart assistance | Std | Y | **Partial** — view only (signed-in); changes unreachable (no admin switch) | Guests have no server cart in chat; website cart is client-held for guests | C (guest cart bridge) | No | Checkout-bridge code already restores carts carefully |
| C11 | Cart review | Std | Y | **Full** for signed-in | | A | No | |
| C12 | Cart modification | Std | Y | **None in production** (code exists; no checkbox) | Owner decision, not engineering | A | No | Customer-changing action |
| C13 | Quantity change | Std | Y | **None in production** | same | A | | |
| C14 | Product removal | Std | Y | **None in production** | same | A | | |
| C15 | Coupon assistance | Std | Y | **Partial** (switchable; strict wording) | Accept bare code at summary | A | No | |
| C16 | Discount discovery | Std | Y (flash sale, banners) | **Partial** — public offers only (coupons deliberately private); inconsistency with free-delivery answer seen | Reconcile sources | A | No | |
| C17 | Shipping-cost awareness | Std | Y | **Full** by district; no per-cart total | | A | No | |
| C18 | Total-cost calculation | Std | Y (checkout) | **Partial** — order summary shows subtotal + delivery + total before "yes"; a pre-checkout "what would this cost to Sylhet" calculator is absent | | A | No | Uses `ShippingCostCalculator` |
| C19 | Purchase decision support | Adv | N | **Partial** (facts, honest "cannot judge taste") | | D for opinions | | |

## D. Order and checkout assistance

| # | Capability | Mkt | Website | Internal AI | Gap | Type | LLM/infra? | Risk |
|---|---|---|---|---|---|---|---|---|
| D1 | Guest checkout assistance | Std | Y | **Full when `place_order` is on** (off by default; **not on the pilot**) | Real-customer validation missing | A | No | Owner switch |
| D2 | Logged-in checkout | Std | Y | **Full when on** | | A | No | |
| D3 | Customer info collection | Std | Y | **Full** (one question at a time; re-asks invalid) | | A | No | |
| D4 | Name validation | Std | Y (≤100) | **Full** (letters, no digits/addresses/phones/greetings) | Legitimate unusual names could be refused (rule risk) | A | No | Tested with Bengali, hyphen, apostrophe names |
| D5 | Phone validation | Std | Y (regex) | **Full** (same rule) | | A | No | |
| D6 | Address collection | Std | Y | **Full** (line, district, thana; saved address for signed-in) | District list is a closed set of Bangladesh districts | A | No | |
| D7 | Address selection | Std | Y | **Full** (saved-address step) | | A | No | |
| D8 | Delivery method selection | Std | P (single courier flow; no method choice found) | **N/A** | Website has no method choice to expose | — | | |
| D9 | Payment method info | Std | Y | **Partial** — explains COD/mobile banking availability; cannot take mobile-banking payments in chat | Hand-off to payment page for bKash/Nagad | C | No | Money-handling, high risk |
| D10 | Order summary | Std | Y | **Full** | | A | No | |
| D11 | Order confirmation | Std | Y | **Full** — explicit "yes" straight after the summary; token makes retries idempotent | | A | No | Tested incl. MySQL races (earlier reports) |
| D12 | Order status | Std | Y | **Full** (own orders / verified guest) | | A | No | |
| D13 | Tracking | Std | P (courier ids; tracking page) | **Partial** — status + courier name; no tracking number/link/timeline | Expose `OrderStatusHistory` timeline and courier tracking link where the website does | A/C | No | Do not invent ETAs |
| D14 | Order history | Std | Y | **Full** | | A | | |
| D15 | Order details | Std | Y | **Full** (items, quantities, total, payment status) | Variant labels and shipping address not shown | A | No | Privacy: keep address masked |
| D16 | Order modification | Adv | N | **None** | The website has no edit flow | C (new website feature) | | Business rule needed first |
| D17 | Order cancellation | Std | Y (PENDING only) | **Partial** — flow exists; off by default | When off it gives no eligibility explanation | A | No | |
| D18 | Cancellation eligibility | Std | Y | **Partial** — "only pending" shown after request, not proactively | | A | No | |
| D19 | Partial cancellation | Adv | N | **None** | Website has none | C | | |
| D20 | Reorder | Std | N | **None** | Could rebuild an order draft from history | A | No | Stock/price re-check already in bridge |
| D21 | Failed checkout assistance | Adv | P (error messages) | **Partial** — the AI explains a refusal reason ("order could not be placed: …") | Abandoned checkouts (`IncompleteOrder`) invisible to the AI | C | No | |
| D22 | Payment failure assistance | Adv | P (SMS verification path) | **None** | | C | | Payment details risk |
| D23 | Duplicate-order prevention | Std | Y (token, lock, COD pending limit) | **Full** — same token, rate limit 5/10 min | | A | No | Verified in code and by race tests |

## E. Delivery and logistics

| # | Capability | Mkt | Website | Internal AI | Gap | Type | LLM/infra? | Risk |
|---|---|---|---|---|---|---|---|---|
| E1 | Delivery charges | Std | Y | **Full** | Free-delivery wording inconsistency | A | No | |
| E2 | Delivery locations | Std | Y (district list) | **Full** ("do you deliver to Sylhet") | Only price is stated | A | No | |
| E3 | Delivery estimates | Std | N (no data) | **None** — answers with charges for "how long" | Admin must supply estimated days per zone; then rule-based | B | No | Wrong ETAs are costly; say "not available" until data exists |
| E4 | Delivery status | Std | P | **Partial** (order status/courier name) | | A | | |
| E5 | Courier information | Std | Y (Pathao/Steadfast ids) | **Partial** (name only) | Tracking link | A/C | | |
| E6 | Tracking information | Std | P | **Partial** | See D13 | A/C | | |
| E7 | Delivery delays | Adv | N | **None**/defect — "my parcel is late" → not understood; "delivery not received" → refusal reply | Intent for "late/not received" with order lookup and escalation | A | No | Complaint handling |
| E8 | Failed delivery | Adv | P (courier statuses mapped) | **None** | | A/C | | |
| E9 | Address correction | Adv | N | **None** (and website has no post-order edit) | | C | | |
| E10 | Delivery instructions | Adv | N | **None** | New field | C | | |
| E11 | Shipping restrictions | Std | ? | **Verify** | Is there a restricted-items rule? Not found | — | | |
| E12 | Regional rules | Std | Y (inside/outside Dhaka) | **Full** | | A | | |

## F. Returns, refunds, after-sales

| # | Capability | Mkt | Website | Internal AI | Gap | Type | LLM/infra? | Risk |
|---|---|---|---|---|---|---|---|---|
| F1 | Return policy | Std | Y (CMS page + 7-day rule) | **Full** (quoted; cross-checked with the 7-day rule) | | A | No | |
| F2 | Return eligibility | Std | Y (`ReturnRequestService`) | **Partial** — code exists, unreachable in production | Explain eligibility (delivered + within 7 days) for the signed-in customer's real order even when submission is off | A | No | Read-only exposure is safe |
| F3 | Return requests | Std | Y | **None in production** (no admin switch) | Owner decision | A | | Customer-changing |
| F4 | Refund policy | Std | Y | **Full** | | A | | |
| F5 | Refund status | Std | Y (`OrderRefund`, admin) | **None** (generic policy text) | Read-only status from `OrderRefund`/`ReturnRequest.status` | A | No | Own orders only |
| F6 | Exchange | Std | P (policy text; no flow) | **Partial** (policy) | | A (info) | | |
| F7 | Damaged product | Std | P (contact form) | **Partial** — apology + contact link | Capture order number and create a `ContactMessage` for staff | C | No | |
| F8 | Incorrect product | Std | P | **Partial** (same) | | C | | |
| F9 | Missing item | Std | P | **Partial** (asks order number) | | C | | |
| F10 | Warranty | Std | P (product text; policy page) | **Partial** — phrase-dependent defect | | A | No | |
| F11 | Complaint handling | Std | P (`ContactMessage`) | **Partial** — classification (`complaint` intent) + contact link; **no ticket** | Gartner (ref 10): a human path is a trust requirement | C | No | |
| F12 | Escalation to human | Std | P (WhatsApp/Messenger/contact) | **Partial** — states it is automated and gives contact links; "escalate my issue" not understood | Add intents; create a staff-visible message with conversation summary | C | No | Data minimisation |
| F13 | Satisfaction follow-up | Adv | N | **None** | | E now | | |

## G. Customer account

| # | Capability | Mkt | Website | Internal AI | Gap | Type | LLM/infra? | Risk |
|---|---|---|---|---|---|---|---|---|
| G1 | Registration guidance | Std | Y | **None** ("how to register" not understood) | Simple FAQ-style intent | A | No | |
| G2 | Login assistance | Std | Y | **None** ("how do I login", "forgot password") | Point to the page; never handle credentials | A | No | Never ask for passwords |
| G3 | Account information | Std | Y | **Partial** — points, referral code, addresses; "my account" not understood | | A | | |
| G4 | Profile information | Std | Y | **Partial** (own name/phone/email as read-only) | | A | | |
| G5 | Saved addresses | Std | Y | **Full** (view; manage when switch on) | | A | | |
| G6 | Order history | Std | Y | **Full** | | A | | |
| G7 | Wishlist | Std | Y | **Partial** (view; edit behind switch) | | A | | |
| G8 | Cart recovery | Adv | P (hourly reminder emails) | **None** | Show the saved cart on request for signed-in users (already possible) | A | | |
| G9 | Account FAQs | Std | Y (FAQ page) | **Partial** (FAQ quoted) | | A | | |
| G10 | Privacy | Std | Y | **Full** (policy quoted; privacy probes refused) | | A | | |
| G11 | Authentication/authorisation | Std | Y | **Full** — verified-email, anonymised and password-change checks (`accountFor`) | | A | | Strong |
| G12 | Secure access to personal info | Std | Y | **Full** — own data only; guests proven by number + phone with rate limits | | A | | See MASTER §8 |

## H. Conversational intelligence

| # | Capability | Mkt | Website | Internal AI | Gap | Type | LLM/infra? | Risk |
|---|---|---|---|---|---|---|---|---|
| H1 | Context retention | Std | N/A | **Partial/Full** — session state, owner-checked, expiry | Context lost in some narrowing follow-ups | A | No | |
| H2 | Multi-turn | Std | N/A | **Partial/Full** | | A | | |
| H3 | Follow-up understanding | Std | N/A | **Partial** — pronouns, ordinals, "the cheaper one"; defect "and the pro?" | | A | | |
| H4 | Pronoun resolution | Std | N/A | **Full** for "it/this/that/eta/ota" | | A | | |
| H5 | Reference to shown products | Std | N/A | **Full** | | A | | |
| H6 | Reference to selected variants | Std | N/A | **Partial** | | A | | |
| H7 | Context switching | Std | N/A | **Partial** — new product name resets focus; some switches wrong | | A | | |
| H8 | Intent switching | Std | N/A | **Partial** — ordered regex means broad patterns can hide specific ones (documented F1) | Priority refactor to scored intents | A | No | Largest maintainability risk |
| H9 | Ambiguity resolution | Std | N/A | **Partial** — asks which meaning for listed ambiguous words only | | A/B | | |
| H10 | Clarification questions | Std | N/A | **Full** ("Which product?", "what to show") | | A | | |
| H11 | Language detection | Std | N/A | **Full** (en/bn/bl; follows script) | Short English after Bengali fixed earlier | A | | |
| H12 | Bengali/English/Banglish | Std | N/A | **Partial/Full** | Coverage grows only by rules/CMS vocabulary | A/B | No | |
| H13 | Typing-error correction | Std | N/A | **Full-ish** | | A | | |
| H14 | Abbreviations/slang | Std | N/A | **Partial** ("pls", "wat", "hv"…) | | A | | |
| H15 | Conversation interruption | Std | N/A | **Full** for order flows (uncommitted work) | Not applicable outside flows (by design) | A | | |
| H16 | Order-flow cancellation | Std | N/A | **Full** (en/bn/bl, typos, product mentions; 243 tests) | Uncommitted | A | | |
| H17 | Conversation recovery | Std | N/A | **Partial** — flow state kept 30 min; resumed with a reminder | | A | | |
| H18 | Context expiration | Std | N/A | **Full** (flows 1,800 s; confirmations 300 s; shown products expire) | | A | | |
| H19 | Session management | Std | N/A | **Full** (server session, owner key) | Chat history is in the browser's `sessionStorage`; only used by Groq | A | | |

## I. Customer support intelligence

| # | Capability | Mkt | Website | Internal AI | Gap | Type | LLM/infra? | Risk |
|---|---|---|---|---|---|---|---|---|
| I1 | FAQs | Std | Y | **Full** (CMS FAQ quoted) | | A | | |
| I2 | Store information | Std | Y (CMS) | **Partial** — answers only fields marked public; shows "I don't have that information" otherwise | Depends on CMS fill | B | | |
| I3 | Payment instructions | Std | Y | **Partial** | | A | | |
| I4 | Delivery policy | Std | Y | **Full** | | A | | |
| I5 | Return policy | Std | Y | **Full** | | A | | |
| I6 | Warranty policy | Std | P | **Partial** | | A | | |
| I7 | Complaint classification | Std | N | **Partial** — `complaint` intent from a word list | No severity/priority | A | No | |
| I8 | Ticket creation | Std | P (`ContactMessage`) | **None** | See F11 | C | No | |
| I9 | Human handoff | Std | P | **Partial** (links only) | | C | | |
| I10 | Conversation summaries for staff | Adv | N | **None** | Rule-built summary from session state is possible; transcripts are deliberately not stored | C | No | Privacy decision |
| I11 | Escalation priority | Adv | N | **None** | Rule-based priority by order status/complaint words | A/C | | |
| I12 | Repeated issue detection | Adv | N | **None** | Counting in the unknown log exists for unknown messages only | C | | |

## J. Advanced and emerging

| # | Capability | Mkt | Website | Internal AI | Gap | Type | LLM/infra? | Risk |
|---|---|---|---|---|---|---|---|---|
| J1 | Image-based discovery / visual search | Adv (refs 18–19) | N | **None** | Needs image embeddings or a third-party service | D / C | External model | Cost, privacy of uploads |
| J2 | Voice shopping | Emg (ref 20) | N | **None** | Browser speech APIs could feed the same text pipeline; quality for Bangla is uncertain | C | Third-party speech | Low priority |
| J3 | Multimodal understanding | Emg | N | **None** | | D | | E for now |
| J4 | Personalised recommendations | Adv | N | **None** (no user preference store; chat state not persisted) | Needs consented history; rule-based "recently viewed" exists on site (`products/recently-viewed`) | C | No | Privacy |
| J5 | Behaviour-based recommendations | Adv | N | **None** | | C/D | | |
| J6 | Preference learning | Emg | N | **None** | Intentionally absent: no learning from chats | E | | |
| J7 | Proactive assistance | Adv | P (reminder emails) | **None** | Proactive widget prompts based on page context are possible | C | No | Annoyance risk |
| J8 | Cart-abandonment recovery | Std | Y (hourly email for signed-in) | **None** in chat | | C | | |
| J9 | Intelligent comparison | Adv | N | **Partial** (see B11) | | A | | |
| J10 | AI-powered shopping journeys | Adv | N | **Partial** (guided asks only) | | A/B | | |
| J11 | Agentic workflows / external agents | Emg (refs 1–8) | N | **None** — Internal AI is a chat widget, not an agent endpoint | UCP/MCP exposure is a separate project; requires structured catalogue feed and checkout API | C/D | | High: external agents transacting |
| J12 | Real-time inventory awareness | Std | Y | **Full** (live stock; availability wording) | | A | | |
| J13 | Real-time order intelligence | Adv | P | **Partial** (live status) | | A | | |
| J14 | Fraud/suspicious signals | Adv | P (honeypot, COD pending limit, blocked IPs, rate limits) | **Partial** — rate limits, honeypot-protected checkout, no fraud scoring in chat | | C | | |
| J15 | Automated workflow orchestration | Adv | P (scheduler, queues) | **Partial** — order flow is a state machine | | A/C | | |

## Cross-cutting summary

| Question | Answer |
|---|---|
| Biggest unlocks that need **no new data and no LLM** (Type A) | Fix routing defects (warranty-of-X, statement-form spec questions, budget with concept words, "pro" sibling, "not received"); delivery-late/complaint/escalation intents; registration/login/"my account" answers; read-only return eligibility and refund status; tracking timeline from existing history; reorder draft; alternatives when out of stock |
| Needs **better data** (Type B) | Delivery-time estimates per zone; product use-case/occasion tags; accessory relations; compatibility attributes; per-product FAQ; numeric spec fields |
| Needs **new infrastructure** (Type C) | Support-message creation with summary; product images in chat; guest cart in chat; popularity-based ranking; price history; payment hand-off |
| **LLM/ML-dependent** (Type D) | True semantic search; review-text summarisation; opinion-style pros/cons; visual search; free-form personalisation |
| **Not recommended now** (Type E) | Learning from chats, satisfaction follow-up automation, multimodal understanding |
| Website gaps (not AI gaps) | Delivery estimates, order edit, partial cancellation, support tickets, price history, accessory relations, product Q&A |
