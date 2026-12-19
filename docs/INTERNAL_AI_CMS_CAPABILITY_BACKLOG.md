# Internal AI — Remaining CMS Capabilities: Prioritised Backlog (DISC-183)

Nothing here is implemented. Priorities come from risk of a wrong or missing answer in a pilot, not from effort. Every item that touches a business rule, a migration or a dependency needs the owner's approval first.

## Priority 1 — decisions the owner must make before a wider launch
### 1. Return eligibility: single source of truth
Today the window is the code constant `ReturnRequestService::ELIGIBILITY_WINDOW_DAYS` (7). The Return Policy page is free text. The assistant compares the two and, if they differ, says so and sends the customer to confirm. It never changes the rule.

| Option | What changes | Consequence |
|---|---|---|
| A. Keep the constant, keep the page in step by hand | Nothing in code. Owner edits the page when needed | Zero risk to returns. A mismatch is possible and the assistant will report it to customers, which looks unprofessional until the page is fixed |
| B. A Setting (for example `return_window_days`) read by `ReturnRequestService`, the page template and the assistant | Return business logic and an admin field | One number everywhere. Changing it affects which delivered orders can still be returned, including orders already delivered. Needs tests on the return flow, an audit-trail entry and an explicit rule for orders already in flight |
| C. Read the number out of the page text | Parsing page content | Rejected: fragile, and an editing slip would change who may return goods |
| D. Different windows per product or category | Schema and return logic | Largest change. Only if the business really has different windows |

Recommendation: A now (publish the correct page before the pilot), B later if the owner wants the number editable. No code was changed in this task.

### 2. Transcript logging
No conversation text is stored, so confident wrong answers cannot be reviewed. Options: none, sanitised sampled transcripts with a short retention, or a "report this answer" button. Privacy and retention are the owner's decision.

## Priority 2 — customer-visible gaps found by the pilot dataset
3. **Bengali product words that map to a broad category** ("স্পিকার", "বেল্ট" found nothing when the shop's categories were named differently). Fix idea: when a Bengali word maps to a concept, also try the English product names that contain the transliterated word; add regression cases from real unknown-question log entries first.
4. **"battery life" style questions** answered with a features search instead of the specification. Route spec-key questions to the specification first.
5. **Browse requests** ("what products do you have?") should show a few products or categories instead of asking which product.
6. **Variant label order on MySQL** (JSON key order): order labels by the product's attribute order. Cosmetic.
7. **Phrasings not understood:** "apnader office kothay?", "দোকানের নাম কী?", "refund koto din e pabo?" (answers with a link to an English page).

## Priority 3 — missing CMS data in answers
8. **Public/private coupons.** Needs a flag or an owner rule for which codes may be mentioned; until then no code is ever shown. Never list private codes.
9. **Payment method availability.** Read the enabled methods and the bKash/Nagad switch; never show account numbers. Needs a read-only tool.
10. **Return-request status.** A logged-in customer's own requests only (`return_requests`), status words from `ReturnStatus`. Ownership checks as for orders.
11. **Refund status.** Own refunds only (`order_refunds`); amounts and states, never courier evidence. Refund business rules stay unchanged.
12. **Loyalty rules.** Read the earn and redeem settings; explain them; no balance changes.
13. **Tax / VAT.** Tax is hardcoded to 0. Add one fixed, owner-approved sentence, or nothing, until tax is real.
14. **Long About Us.** Today: first 300 characters, mission, up to four values and stats. Option: split into answerable sections ("mission", "values") and link for the rest.
15. **Bengali/Banglish content.** English-only CMS text gets a link in Bengali/Banglish chats. Option: an optional Bengali field per page, which is a CMS change, not an AI change.

## Not planned
Customer-changing actions (cart, wishlist, coupon, cancel, return) stay disabled.
