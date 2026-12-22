# IMPLEMENTATION_ROADMAP

**Consolidated final version, 2026-12-21.** The first-draft roadmap (rows R1–R23, Internal-AI focused) is kept unchanged as the appendix. **Nothing here has been implemented or approved.** Per CLAUDE.md every item needs the owner's explicit approval, one item at a time, and no staging, commit, push or deploy without separate approval (pushing `main` auto-deploys and runs production migrations).

Priority: **P0** critical · **P1** high · **P2** medium · **P3** low. Complexity: S (hours–1 day) · M (days) · L (a week+). "Needs owner decision" means the audit cannot choose for the owner. IDs refer to MASTER_ANALYSIS.md section 4 and the log. No P0 was established. This roadmap is the implementation/gap-analysis companion to AI_CAPABILITY_GAP_MATRIX.md (capability gaps of the Internal AI) and covers system-level fixes too.

## Phase 0 — Owner decisions that gate everything (no code)

| # | Decision | Why it matters |
|---|---|---|
| D1 | Which AI provider is live, and the saved `internal_ai_actions` value (read-only check on the owner's side) | Groq is the default provider and has write tools; the `[]` invariant cannot be proven from Git |
| D2 | Keep Groq at all? If yes, which tools stay (read-only vs write) | R1-14, DOC-1, T4-1 |
| D3 | Is the GitHub repo public? Are GitHub `production` environment reviewers set? | Tracked docs contain real-looking customer numbers and host details; deploy gate wording conflicts |
| D4 | Retention rules for: anonymisation snapshot, raw SMS, guest pending checkouts, contact messages, newsletter rows, transcripts (legal advice needed; this audit gives none) | M18-40/41, BK6 |
| D5 | Tracking vs cookie banner policy (Pixel/GTM/CAPI before consent) | C1-3, FE-013 |
| D6 | Self-cancel promise for mobile-banking orders; delivery-time claims | C2-3/4 |
| D7 | Admin-written reviews: allow, label, or restrict backdating | M18-48 |
| D8 | Whether to remove the Laravel Cloud skill/`AGENTS.md`/`GEMINI.md` guidance and `.claude/settings.json` pre-approvals | D1-3, BK8, FA-8 |

## Phase 1 — Secrets and privilege (P1, do first after approval)

| ID | Item | Cx | Depends on | Tests needed | Risks |
|---|---|---|---|---|---|
| S1 | Mask secrets in `courierConfig`/`socialConfig` props (send "set/unset" + last 4); accept blank = keep | M | none | view-only admin gets no secret; update keeps existing when blank (ADM-1) | native app and settings forms must handle masked values |
| S2 | Do the same for the Groq key and SMS-forwarder token; require mother password or re-auth to reveal/regenerate; add route throttle; stop flashing the plain token | M | S1 pattern | rewrite TST-2/TST-3 first (they assert the defect) | admins lose copy-paste convenience |
| S3 | Encrypt `Setting` values for credential keys (Laravel `encrypted` cast or per-key) with a data migration done on a disposable DB first | L | S1,S2; owner-approved migration | round-trip, backup/restore, `LayoutCache` allow-list | key rotation; backup format; never on production without approval |
| S4 | Groq path: replace `matchVariant` with exact attribute-value matching; make write tools require a server-side confirmation token (not prompt text) or drop write tools; stop sending `stock_count`; add `auth.session`/`account.active` to write tools | M–L | D2 | wrong-variant regression, confirmation-required tests, cancel guards equal to customer route (R1-14, T4-1, T6-20) | behaviour change for existing Groq users |
| S5 | Encrypt or drop stored OAuth tokens; correct the `SocialAccount` comment | S–M | D4 | token not stored/hidden | existing rows |
| S6 | Retry list: remove banned mails from `RETRYABLE_JOBS` | S | none | retry of those jobs refused (ADM-8) | none |
| S7 | Push endpoint: https-only, host allow-list or provider-domain check; validate keys; do not log the endpoint | S | none | rejects http/private hosts (ADM-15, BK3) | legit providers list must be maintained |
| S8 | Hero/banner links: scheme allow-list; banner `accent`: reject `url(`; newsletter send: audit entry, double-submit guard, attachment type check | M | none | (ADM-10/11/14, J2-10) | none |

### Phase 1 addendum (QC review, 2026-12-21): findings that had no roadmap item

| ID | Item | Findings | Cx | Depends on | Tests needed | Risks |
|---|---|---|---|---|---|---|
| S9 | Payment SMS sender rule: refuse a pattern with an empty `sender_regex` (or require an explicit "any sender" flag) | SEC-001 | S | D-prod check of existing patterns (owner runs read-only check) | empty-regex pattern does not match; existing tests that rely on it updated | existing patterns with empty regex would stop verifying payments until given a sender rule |
| S10 | SMS-forwarder regenerate: add a route throttle and password/mother re-auth; stop flashing the plain token in the session | M18-45 (completes S2) | S–M | S2 | rewrite TST-2 first; regenerate throttled | forwarder phone must be updated after rotation (mobile banking degrades to COD after 5 min) |
| S11 | Make the CMS-saved `internal_ai_actions` precedence explicit: fix docs and show the effective value in the admin page (no behaviour change unless owner decides otherwise) | D2-13 | S | D1 | test that the saved list (even empty) overrides the env value | none (documentation plus display) |
| S12 | Custom header/footer code: require mother password re-entry on save and log a content hash in the audit trail | BK2-3 | S–M | none | non-mother refused; password required; audit entry written | runs on every page including checkout, so a mistake affects all customers |
| S13 | Plaintext credentials and OAuth tokens: covered by S3/S5; list BK1 and BK7 there | BK1, BK7 | L | S3, S5, D4 | see S3, S5 | data migration; backup/restore format |
| J11 | Order-placed email promises a shipped email that is never sent: reword or (only with owner approval, since owner policy 2026-11-14 limits order emails to three) send one | BK2-7 | S | D6-like owner decision | email text test | none for rewording |
| P-1 | SMS marker orphaning on delete of a Received SMS; align marker retention with SMS pruning | M18-38 | M | D4 | rewrite TST-1 with the fix | alerts for paid-out-of-stock orders |
| P-2 | Pixel/CAPI log and admin-created payment records: limit what view-only admins see; require a transaction reference on manual `mobile_banking` paid orders | A2-7, BK5, BK2-21 | M | none | view-only does not see IP/UA/fbp; manual order rule | delegated admins lose visibility |

## Phase 2 — Customer-journey correctness (P1/P2)

| ID | Item | Cx | Tests |
|---|---|---|---|
| J1 | Add `payment_status` to the confirmation payload (C2-1); wire or remove "Track on Carrier Site" (C2-2) | S | payload + label test |
| J2 | Wishlist merge: keep the pending key until success, batch-tolerant server rule (CUS-3); cart sync tolerant of deleted products (C1-4) | M | mixed-batch tests |
| J3 | Unify limits across entry points: quantity cap, free-delivery minimum per line, `PendingCodLimit`, `checkout.access`/guest-checkout for landing pages, landing late-payment grace/locking/cleanup (C1-5..8, C2-24) | L | cross-entry-point test per rule |
| J4 | Mobile-banking self-cancel or correct the promise (C2-4); expired-session message tells payers to contact support (C2-25) | M | cancel + message tests |
| J5 | Account: store registration phone (M18-29), social-only delete path (C2-23), reset confirmation banner (C2-19), erasure wording (M18-42/43) | M | per item |
| J6 | Review hygiene: honest "Verified Purchase", label admin-written reviews, grouped `orWhereHas`, anonymised-user approval email (CUS-1, M18-46/47/48) | M | review tests |
| J7 | Static pages server-rendered (C2-7); delivery estimates from one source (C2-3); `?search[]` guard (C2-27) | M | tests |
| J8 | Vocabulary routing fixes with tests: `ashe`→`ache`, bare `out/শেষ`, recipient→toys, `how long`→size, `company`→brand, order-confirm and `rakhen` collisions (V-1..V-7) | M | one regression per entry |
| J9 | Remove exact remaining stock from the AI `reduced` message or accept as policy (DOC-7) | S | wording test |
| J10 | Variant-removal rules: refuse or warn when bundles/flash/coupons reference the variant (M18-3, M18-27) | M | TST-18 |

## Phase 3 — Privacy and retention (needs D4/D5)

Prune expired unconverted `pending_checkouts`, contact messages, newsletter rows, raw SMS and marker rows on a documented schedule (BK6, M18-40); purge or encrypt the anonymisation snapshot after the agreed period (M18-41); make erasure go through the append-only-aware path or document the exception, and add activity-log/audit assertions (T8-19, P-5); consent gating for Pixel/GTM/CAPI if decided (C1-3); update the live privacy text (BK2-8, outside code); re-check against the official Ordinance text.

## Phase 4 — Tests that can fail

Fix the tests listed as locking in defects *in the same change as each fix* (TST-1/2/3, T2-1, T4-1, T7-1); replace raw-PDO race tests by tests that call the real services; stop clearing limiters in AI tests; make `actions_changed` count; add held-out evaluation sets; add a non-all-powerful `createAdmin(['section'=>['view']])` helper and a route-wiring test for intended abilities; remove `expect(true)` placeholders; run the MySQL race suite on a disposable `shoppydrive_test_*` database when the owner approves; document the 10 known MySQL failures in the tracker.

## Phase 5 — Documentation and agent guardrails

Update CLAUDE.md (29 Groq tools, approval-gate wording, `internal_ai_actions` precedence, "no 2FA" rule); mark superseded forensic evidence/reports; collapse the three trackers into the one the protocol names; remove tracked personal data and host details from docs (owner decides git history handling); fix agent-skill conflicts (Socialite, scheduling, Fortify, Cloud) by CLAUDE.md exceptions since `boost:update` regenerates the skill trees; fix `.env.example`/ARTIFACT_TASK_TRACKER log wording; replace the stale SQL pack assumptions (MariaDB, 170 migrations).

## Phase 6 — Internal AI capability roadmap (rule-based only)

Keep to the first-draft rows R1–R23 in the appendix ( routing defects, everyday account/problem answers, action policy, real-traffic measurement, MySQL performance), plus: human-handoff record via the existing `ContactMessage`, delivery-area/courier/returns/coupon vocabulary groups, Bangla vowel-sign folding with a lint test, an admin-maintained use-case→category map, a live-region chat widget, and a real held-out evaluation set built from staff-written questions. **No LLM, no external AI API.**

## Dependencies and implementation risks (summary)

- Phase 1 S3 and any migration: disposable `shoppydrive_test_*` MySQL first; production migrations run automatically on push of `main`, with no pre-migration backup and no rollback in `deploy.yml` (INFRA-002 deferred).
- Test rewrites must land with the fix they accompany, or CI breaks.
- Groq changes affect the default live provider — confirm D1/D2 first.
- Changes to settings props affect the native CMS app (same endpoints).
- Legal items (retention, consent) need qualified advice; this audit does not provide it.

## Appendix — previous version of this roadmap (first draft, superseded where it conflicts)

# IMPLEMENTATION_ROADMAP

**Nothing here has been implemented.** This is a recommendation list for the owner to approve item by item (one approval per item, as the project protocol requires). All items respect the owner's constraint: **the Internal AI stays rule-based; no LLM is introduced.** Items marked "needs LLM" are listed only so the boundary is explicit; none is recommended.

Priority: **P0** critical · **P1** high · **P2** medium · **P3** low · **Future** experimental.
Complexity: S (hours to a day) · M (days) · L (a week or more) · XL (multi-week, new subsystem).
"Independent" = can be done without the other items.
IDs in brackets refer to rows in AI_CAPABILITY_GAP_MATRIX.md.

No P0 was found: in the probe and in the code read, there was no path that exposed another customer's data, created an order without an explicit confirmation, or bypassed the action switches (see MASTER_ANALYSIS §8). The P1 items are about wrong or misleading answers and missing everyday answers.

> **Correction notice (2026-12-21):** see INSPECTION_PROGRESS_LOG.md. After reading the Internal AI core in full: coupon/wishlist/cart/bonus actions execute without a confirmation step once switched on; "warranty of X" is not a defect (honest answer); battery-life, "pro" sibling and size-narrowing items are unverified; the free-delivery mismatch is a website data issue; a delivery-time answer already exists in code. Roadmap item R1 must be re-scoped before approval.

## Immediate (next 1–2 weeks)

| ID | Pri | Recommendation | Expected outcome | Dependencies / modules | Cx | Tests needed | Risks | LLM? | Independent? |
|---|---|---|---|---|---|---|---|---|---|
| R1 | **P1** | **Fix the routing/answer defects found in the 2026-12-21 probe**: (a) "warranty of X" → product answer (not shop-level "no information"); (b) "X battery life" statement form → the product's spec, not "products that mention rechargeable"; (c) a budget ("under 2000") must filter when a feature word is present; (d) sibling/compare resolution: "and the pro?", "difference between X and pro" must prefer the product line in view over other products containing "pro"; (e) a weak second-tier match ("phone case") must not be shown as "Here is what I found"; (f) "delivery not received"/"parcel is late" must not take the refusal path; (g) a size/colour narrowing must survive the next follow-up ("size L" then "how much") | Removes the answers most likely to mislead a customer; restores the trust cost Gartner (ref 11) says is hard to recover | `HandlesInternalAiContext` (`listingAnswer`, `followUp`, `compareRequest`, `answerFreely`), `InternalAiIntentDetector` patterns, `InternalAiCatalog::searchListings` | M | One regression test per phrase and its Bengali/Banglish forms; rerun the full AI group, the 155-message comparison and the blind sets | Intent ordering is the project's known fragility: each fix can hide another intent. Land one defect at a time | No | Yes |
| R2 | **P1** | **Answer the everyday account and problem questions**: registration, login, "forgot password", "my account", "open a ticket / call me back / escalate" (as a pointer to Contact/WhatsApp, no write), "delivery late / not received", "how long does delivery take" (say plainly that the shop publishes no estimate until data exists) [G1–G3, E3, E7, I8] | Closes the "I didn't understand" answers for the most common support wording | `InternalAiIntentDetector::PATTERNS`, `InternalAiResponses`/`InternalAiOrderingText` 3-language sentences, CMS contact data | S–M | Tests in en/bn/bl; no-write assertion | Low; static answers only | No | Yes |
| R3 | **P1** | **Decide the action policy before any customer pilot**: which of the six checkboxes (`place_order`, `address`, `phone_update`, `wishlist`, `coupon`, `cancel_order`) a customer pilot may have; decide whether cart edits, return requests and daily bonus should ever get a checkbox (today they are unreachable) | A conscious owner decision; removes dead code or makes it reachable safely | `AiAssistantConfig::INTERNAL_ACTIONS`, admin settings page | S (decision) | If any switch is added: tests that it is off by default and refused when off | Customer-changing: needs explicit approval | No | Yes |
| R4 | **P1** | **Measure on real traffic**: run a read-only staff/customer round, review the unknown-message log daily, and record (not estimate) the share of messages answered, clarified, wrong | Replaces synthetic accuracy (79–80 % on same-author sets) with real numbers | `InternalAiUnknownLog`, Admin ▸ Internal AI language | M (process) | A fixed measurement sheet | Privacy (log is sanitised); no transcripts kept | No | Yes |
| R5 | **P1** | **Measure performance on MySQL with a production-size catalogue** (query count and latency per message; `LIKE '%x%'` behaviour) | Evidence for or against a FULLTEXT index; today no number exists | `InternalAiCatalog`, `InternalAiProductFacts` | S–M | A benchmark on a disposable `shoppydrive_test_*` database | Adding an index needs a migration and approval | No | Yes |
| R6 | P1 | **Reconcile the two free-delivery answers** ("Free delivery on orders over ৳999" in offers vs "I do not have a free-delivery offer on record" in the delivery answer) — first confirm whether it is a data artefact of the probe [C16, E1] | One consistent statement | `offers()`/`shipping()`, `AiAssistantTools::getCurrentOffers`/`estimateShippingCost` | S | A test with the announcement-bar threshold set | Low | No | Yes |

## Short term (1–2 months)

| ID | Pri | Recommendation | Outcome | Dependencies | Cx | Tests | Risks | LLM? | Indep.? |
|---|---|---|---|---|---|---|---|---|---|
| R7 | P2 | **Read-only after-sales answers**: eligibility of a delivered order for return (delivered + 7-day window), refund/return request status, status timeline (`OrderStatusHistory`), courier name with tracking link where the website shows one [D13, F2, F5, E5] | Customers see why they can or cannot return, without any write | `ReturnRequestService::eligibilityError`, `OrderRefund`, `ReturnRequest`, `OrderStatusHistory`; own-order checks as in `lookupOrder` | M | Cross-account tests (another customer's order never shown), guest verification, en/bn/bl | Privacy: show nothing beyond what the website shows to the same person | No | Yes |
| R8 | P2 | **Alternatives for out-of-stock products** and **reorder draft** (rebuild the last order's lines into the existing order flow, with price/stock re-check) [A10, D20] | Fewer dead ends | `related()`, order flow, `InternalAiCheckoutBridge` | M | Flow tests; stale price handling | Reorder is a customer-changing path → behind `place_order` | No | Yes |
| R9 | P2 | **Support handoff that leaves a trace**: with the customer's consent create a `ContactMessage` (name, phone/email, order number, a one-line rule-built summary, no transcript) [F7–F12, I8–I10] | A human actually receives the complaint; matches the Gartner point that a human path is a trust requirement (ref 10) | `ContactMessage`, `ContactController` rules, admin ContactMessage page | M | Consent step, rate limit, no-write when declined, injection-safe text | New write path from chat: owner approval; spam | No | Yes |
| R10 | P2 | **Refactor intent routing for safety**: replace first-match regexes by ordered, named, testable rule groups with a priority table; split `HandlesInternalAiContext` (1,510 lines) and `InternalAiService` (1,664) by intent family; build a golden corpus of real messages (from R4) as a regression suite | Fewer "early pattern hides later pattern" bugs (F1, R1 defects) | All of `app/Services/InternalAi` | L | The golden corpus; the 155-message comparison | Large diff in the riskiest files; do it after R1/R4 so there is a corpus | No | Partly (after R1) |
| R11 | P2 | **Delivery-time data and answers**: add admin-entered estimated days per zone, then answer "how long" from it [E3] | Answers the second most common delivery question without guessing | New `Setting` fields or shipping-rate columns (website change), `shipping()` | M | Tests with and without the data (must say "not published" when empty) | A wrong ETA is worse than none | No | Needs a website change first |
| R12 | P2 | **Product metadata for discovery** (Type B): use-case/occasion tags (Eid, wedding, birthday, travel), numeric spec fields, accessory relations, per-product FAQ, compatibility attributes [A4, A11, A14, A15, B13, B14, B16] | The only rule-based route to need-based search; admin-curated, so no guessing | Product admin form, `Product` columns or JSON, `InternalAiCatalog`/`ProductFacts` | L | Tests per tag type; honesty tests ("not listed") | Admin effort; stale tags | No | Yes |
| R13 | P2 | **Bundle answers**: confirm "bundle deals" lists active bundles with components and price when bundles exist (code path exists, unverified) [C6] | Surfaces an existing website feature | `AiAssistantTools::getCurrentOffers`, `BundleService` | S | Test with a bundle | Low | No | Yes |

## Medium term (a quarter)

| ID | Pri | Recommendation | Outcome | Dependencies | Cx | Tests | Risks | LLM? | Indep.? |
|---|---|---|---|---|---|---|---|---|---|
| R14 | P3 | **Product images/cards in chat** (thumbnail, price, link) [B10] | Customers see what they are choosing | `AiAssistantPanel.tsx` (shared with Groq), `ProductMedia` | M | Frontend tests, mobile width, accessibility | The panel is shared with Groq: no behaviour change for it | No | Yes |
| R15 | P3 | **Guest cart in chat** (server cart for guests) [C10] | Cart assistance for guests | `CartManager`, session handling, `InternalAiCheckoutBridge` cart restore | L | Concurrency tests (the bridge already guards carts) | Cart integrity, duplicate orders | No | After R3 |
| R16 | P3 | **Popularity-aware ranking** from `sold_count`/featured/rating, explained in the reply ("most ordered") [A8, J4] | Better ordering than price/stock | `Product.sold_count`, reviews | M | Deterministic ordering tests | Must not claim "best" | No | Yes |
| R17 | P3 | **Price history** for "was cheaper before?" [B7] | Parity with Amazon's price-history feature (ref 7) | New table fed on price changes | L | Data migration, backfill | New data model | No | Website change first |
| R18 | P3 | **Mobile-banking payment hand-off** (link/continue page, never collecting payment details in chat) [D9] | Fewer COD-only limits | `MobilePaymentController`, `PendingCheckout` | L | Security review | Money handling: owner approval and a separate review | No | After R3 |
| R19 | P3 | **Proactive prompts** from page context (e.g. on a product page: "ask about delivery") [J7] | Engagement | Frontend only | M | Frontend tests | Annoyance, accessibility | No | Yes |

## Long term / future

| ID | Pri | Recommendation | Why only later | LLM? |
|---|---|---|---|---|
| R20 | Future | Semantic/embedding search for need-based queries [A4] | Cannot be matched deterministically; contradicts the current owner constraint | **Yes** (embeddings/ML) — *not recommended without a new decision* |
| R21 | Future | Visual search, voice shopping [J1, J2] | Needs vision or speech services; Bangla speech quality uncertain; privacy of uploads | **Yes** (external) |
| R22 | Future | Agentic-commerce exposure (UCP/MCP endpoints so external AI agents can browse and buy) [J11] | A separate project from the chat widget; needs a structured catalogue feed, a checkout API contract and a risk review of agents transacting; Google/Shopify specs (refs 1–5) are new | Not for the Internal AI itself |
| R23 | Future | Review-text summarisation, pros/cons [B12, B17, B18] | Opinion text would be invented without a model; star-distribution statistics are possible now (Type A) | **Yes** for text |

## Not recommended now (Type E)

- Learning from conversations or per-customer preference learning [J6]: contradicts the "no learning, no transcripts" design that is also a privacy strength.
- Automated satisfaction follow-up [F13]: low value before a human handoff exists.
- Any LLM in the Internal AI: out of scope by owner decision.

## Suggested order

1. R1 → R2 → R6 (one defect or answer at a time, each with tests), in parallel with R4 (real-traffic measurement) and R5 (MySQL timing).
2. R3 (owner decision) before any customer pilot with actions ticked.
3. R7, R8, R9, R13, then R10 once a real-message corpus exists.
4. R11/R12 are **website data work first**; the AI follows.
5. Everything from R14 down only after the above show real demand in the unknown-message log.
