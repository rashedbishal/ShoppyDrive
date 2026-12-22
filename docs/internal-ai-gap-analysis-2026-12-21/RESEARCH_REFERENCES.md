# RESEARCH_REFERENCES

**Consolidated final version, 2026-12-21.** The first-draft version (10 search-tool queries, summaries only) is kept unchanged as the appendix. This file separates what was **opened and read**, what is **vendor marketing**, what is **industry practice**, and what is **our own recommendation**. Nothing here introduces an LLM or an external AI service into the Internal AI, which must stay rule-based; the Groq path is untouched.

**Method limits (read first).**
- Pages in Part A were opened with a fetch tool that returns the page through a small summarising model. They are *read second-hand*, not copied verbatim; detail behind paywalls was not seen.
- No web access was used in the final pass (the standing rule forbids network use unless separately approved). The official Bangladesh Ordinance text and the vendor sources in Part C were **not** opened.
- No legal conclusion is drawn from any source. Quotes are avoided; findings are paraphrased.

## Part A — Sources opened (OPENED)

| # | Source | Publisher / date | What was verified (paraphrase) | Limits |
|---|---|---|---|---|
| A1 | Baymard Institute, search query-types article and e-commerce search research page | Baymard; article 2024-09-12, updated 2026-04-29 | 56% of 170+ sites fail to adequately support users' search needs. Issue rates by query type: exact 12%, product type 20%, symptom 37%, feature 39%, use case 43%, compatibility 44%, abbreviation/symbol 54%, non-product (e.g. return policy) 66%. | Detail beyond headlines is paywalled. **Correction:** the earlier figures 60% (exact jargon), 46% (thematic) and 69% (misspelling) are **not** on the opened pages and must not be cited. |
| A2 | OWASP Top 10 for LLM Applications 2025 — index, LLM06 Excessive Agency, LLM02 Sensitive Information Disclosure | OWASP GenAI Security Project, 2025 | LLM06 mitigations: minimal functionality and permissions, human approval for high-impact actions, enforce authorization in downstream systems rather than in the model. LLM02: least privilege, redaction/sanitisation, published retention policy. | About LLM systems; applying them to a rule-based bot is an **analogy**. Directly relevant to the Groq tool path (29 tools). |
| A3 | NIST AI Risk Management Framework page; NIST AI 600-1 (Generative AI Profile) | NIST, AI 600-1 July 2024 | AI RMF is voluntary. AI 600-1 lists data privacy (leakage, unauthorised use, de-anonymisation) as a generative-AI risk. Landing page mentions a draft RMF update (date reported by the fetch tool: 2026-12-09, not independently confirmed). | Only the cover and the data-privacy section of AI 600-1 were read. |
| A4 | Yao et al., tau-bench (arXiv 2406.12045), abstract page | arXiv, 2024 | Agent evaluation judged by final database state against a goal state; pass^k measures reliability across repeated trials. | Abstract only. |
| A5 | W3C, Understanding SC 4.1.3 Status Messages (WCAG 2.2) | W3C | Level AA: status messages must be programmatically determinable without moving focus; role=status / role=log are standard techniques, role=alert for errors. | Understanding page, not the normative text. |
| A6 | Shopify Help/Docs — order status page; Order MCP documentation | Shopify | For unauthenticated viewers the tracking number, payment info, addresses and shipping method are redacted; status, line items and price stay visible. | Platform behaviour of Shopify, not a standard. |
| A7 | The Daily Star (2025-10-21) and The Business Standard (about 2025-11-09) on Bangladesh's Personal Data Protection Ordinance 2025 | News outlets | TBS reports gazette notifications issued 2025-11-06; Daily Star says some sections take effect 18 months after gazette notification; reported provisions include purpose-limited collection and retention, withdrawable consent, and a right to restrict automated decisions. Neither article mentions chat assistants. | **News, not the legal text.** A reported 2026 amendment (penalty provisions) and any change to the effective-date timeline are **UNRESOLVED**. |

## Part B — What this means for ShoppyDrive (separated by evidence class)

**Verified platform capabilities / standards (from Part A).**
- Search must cope with non-product, abbreviation and use-case queries (A1) — these are exactly the classes where ShoppyDrive's lexical Internal AI is weakest (no returns/delivery/payment/contact answers beyond fixed phrases; gaps V-15..V-22).
- An unauthenticated order-status viewer should see status and items, not tracking number, address or payment data (A6) — compare with ShoppyDrive's guest lookup (order number + phone only in the Internal AI; website tracker and Groq tool still accept email; enumeration hints noted in T7-4/C2).
- Authorization for write actions belongs in server code, with human approval for high-impact actions (A2) — the Internal AI does this; the Groq tools rely on prompt text (DOC-1).
- Status messages from a chat widget should be announced via a live region, errors via alert (A5) — the chat and several form components lack live regions (J1-3/4, J2-15).
- Evaluate by end state and by repeated-run consistency (A4) — ShoppyDrive's AI tests check replies mostly, clear limiters, and use same-author datasets (T6-18..26).

**Industry practice (not verified here; widely repeated, treat as guidance).** Redact tracking/address/payment details until the viewer is verified; least-privilege assistants; scenario-based end-state evaluation with paraphrase variants; maintaining synonym/alias tables for search.

**Vendor marketing claims (NOT verified; see Part C).** Conversion or support-deflection percentages from Gartner/Intercom/Tidio/Amazon/Google/Shopify marketing pages, "agentic checkout" protocols (Google Universal Commerce Protocol, Shopify Checkout MCP). These are out of scope for the approved rule-based Internal AI and none is recommended.

**Our recommendations (rule-based only; no LLM or external AI API).**
1. Add non-product intents answered from admin-edited pages: returns, delivery, payment, contact, account/login/reset.
2. Maintain alias, abbreviation and Banglish tables in the existing Vocabulary files, with a normalisation fold for Bangla vowel signs and a lint test for duplicates and clashing entries (V-31..43, V-71).
3. Add an admin-maintained use-case → category map; keep it data, not code.
4. Keep verify-before-disclose for order lookup; consider removing exact-stock disclosure in the order-quantity message (DOC-7).
5. Put the chat message list in a live region inside the widget; use `role="alert"` only for errors.
6. Build an end-state scenario suite with paraphrase variants and a real held-out set; stop clearing rate limiters in tests.
7. Owner to review chat-log retention and any cross-border transfer against the **official** Ordinance text (including the reported amendment) before storing transcripts.

## Part C — Sources NOT opened (UNVERIFIED)

Official Gazette/bdlaws text of the Ordinance; Daily Sun on the 2026 amendment (HTTP 403 at the time); law-firm/DataGuidance summaries; Gartner, Tidio, Intercom, Amazon, Google Universal Commerce Protocol, Shopify Checkout MCP, bKash and Bangla/Banglish NLP sources cited in the first draft. Their entries in the appendix remain **summary-only / vendor** quality.

## Appendix — previous version (first draft, superseded where it conflicts with Parts A–C)

# RESEARCH_REFERENCES

Research run on 2026-12-21 with a web search tool (10 searches). **The search tool returns summaries of result pages, not the pages themselves; I did not open and read the full source documents.** Every claim below is therefore "as reported by the search result for that URL". Where a number comes from a vendor blog it is labelled *vendor claim, unverified*. Where I could not find a source, the claim is not made.

Rating: **P** = primary/official (vendor's own documentation, standards body, regulator-style publisher); **R** = reputable research or trade press; **V** = vendor marketing / blog (treat figures as unverified).

## 1. Agentic commerce and protocols (Phase 1, category J)

| # | Source | Date | Rating | Claim it supports |
|---|---|---|---|---|
| 1 | Google, "Getting started with Universal Commerce Protocol on Google" — https://developers.google.com/merchant/ucp | undated (spec version string `2026-01-11` shown in Google's developer blog) | P | UCP is an open standard connecting AI surfaces (AI Mode in Search, Gemini) to merchant back ends for product discovery and checkout; the merchant stays the seller of record; availability limited to select merchants. |
| 2 | Google Developers Blog, "Under the Hood: Universal Commerce Protocol (UCP)" — https://developers.googleblog.com/under-the-hood-universal-commerce-protocol-ucp/ | 2026 | P | UCP capabilities (checkout, discount, fulfilment, catalog); transports A2A, MCP and plain APIs. |
| 3 | Google Merchant Center help, "About the Universal Commerce Protocol (UCP) and UCP-powered checkout feature on Google" — https://support.google.com/merchants/answer/16837055 | undated | P | UCP checkout button on eligible listings; compatibility with AP2 and MCP. |
| 4 | Shopify, "Checkout MCP" — https://shopify.dev/docs/agents/carts-and-checkout/checkout-mcp | undated | P | Tools: create, get, update, complete, cancel checkout; `continue_url` hands the buyer to the merchant checkout when an agent cannot finish; stricter rate limits than Cart MCP. |
| 5 | Shopify, "Migrate from Storefront MCP" — https://shopify.dev/docs/apps/build/storefront-mcp | undated | P | The older Storefront MCP catalog/cart tools were removed in favour of UCP endpoints (`/api/ucp/mcp`). |
| 6 | TechCrunch, "Shopify opens checkout to browser-based AI agents" — https://techcrunch.com/2026/09/28/shopify-opens-checkout-to-browser-based-ai-agents/ | 2026-09-28 | R | Browser-based agents get a WebMCP route into checkout (the search summary mentions eligibility limits; details not verified). |
| 7 | Amazon, "Alexa for Shopping" — https://www.aboutamazon.com/news/retail/alexa-for-shopping-ai-assistant | 2026-05-13 | P | Rufus merged into Alexa for Shopping; price history up to a year; price alerts; Auto-buy for Prime members on Amazon-fulfilled items, active up to six months. |
| 8 | Axios, "Amazon pushes Alexa+ deeper into AI-powered shopping" — https://axios.com/2026/05/13/amazon-alexa-ai-shopping-assistant | 2026-05-13 | R | Corroborates item 7. |
| 9 | Industry commentary: nShift, Invisible Technologies, Brainvire, Atlas Marketing and others (search results for "agentic commerce 2026") | 2026 | V | Agents moving from recommendation to purchase; replenishment; "trust gap" (*vendor claim, unverified*: 72 % of US consumers have used an AI assistant, 23 % trust one to pay). A reported 4 % protocol fee and conversion uplifts are *unverified*. |

## 2. Customer-service AI, handoff and trust (categories F, I, H)

| # | Source | Date | Rating | Claim |
|---|---|---|---|---|
| 10 | Gartner press release, "…87 percent of customers say companies using GenAI for customer service must provide access to a human agent" — https://www.gartner.com/en/newsroom/press-releases/2026-08-04-gartner-survey-finds-87-percent-of-customers-say-companies-using-genai-for-customer-service-must-provide-access-to-a-human-agent0 | 2026-08-04 | P | Human access is a trust requirement; GenAI works best gathering information and resolving only when confidence is high, with a clear human path. |
| 11 | Gartner press release, "Only 27% of Customers Would Try a Chatbot Again After a Negative Experience" — https://www.gartner.com/en/newsroom/press-releases/2026-09-02-gartner-finds-only-27-percent-of-customers-would-try-a-chatbot-again-after-a-negative-experience | 2026-09-02 | P | Recovery after a bad bot experience is poor; scope the bot to issue types with proven resolution and expand only when reliable; route each customer to the fastest resolving path rather than maximising containment. |
| 12 | CMSWire, "the cost-cutting case for customer service bots is falling apart" — https://www.cmswire.com/customer-experience/the-cost-cutting-case-for-customer-service-bots-is-falling-apart/ | 2026 | R | Reports a Gartner prediction on cost per resolution; *not checked against the original Gartner note*. |
| 13 | Tidio, "AI customer service statistics" — https://www.tidio.com/blog/ai-customer-service-statistics/ | 2026 | V | Hybrid human + bot resolution 57 % vs bot-only 29 % (cites Contentsquare; *not verified*). |
| 14 | Intercom, "AI agents that take action" — https://www.intercom.com/learning-center/ai-agents-that-take-action and "Fin Procedures" — https://fin.ai/learn/fin-procedures-guide | undated | V (vendor docs) | Pattern: conversation is generative, the policy checks (return window, refund threshold) are deterministic code steps inside a procedure; above a threshold the agent collects details and escalates to a human with context. |
| 15 | Usefini guide on automating refunds/cancellations — https://www.usefini.com/guides/ai-customer-support-automate-refunds-cancellations-orders | undated | V | Recommends refund caps, confidence thresholds and clean handoff (competitor's view). |

No Forrester source was found. No independent resolution-rate benchmark was found; vendor figures (50–70 % ecommerce, 76–92 % "autonomous") are not relied on.

## 3. Search and product discovery (category A, B)

| # | Source | Date | Rating | Claim |
|---|---|---|---|---|
| 16 | Baymard Institute, ecommerce search research — https://baymard.com/research/ecommerce-search and "query types" — https://baymard.com/research-articles/ecommerce-search-query-types | 2026 benchmark | P (research firm; detail paywalled) | 2026 benchmark of 170+ sites: 56 % do not adequately support users' search needs; 46 % do not support thematic/use-case queries; 60 % require the site's exact jargon (older figure cited in a Baymard presentation); 69 % fail to offer autocomplete for closely misspelled terms. Only headline figures were visible. |
| 17 | Smashing Magazine, "The Current State Of E-Commerce Search" (Baymard data) — https://www.smashingmagazine.com/2014/08/18/the-current-state-of-e-commerce-search/ | 2014 | R (historical) | Only 30 % mapped synonyms to product/category names; "blow dryer" vs "hair dryer" example. **Old; used for direction only.** |

## 4. Visual and voice (category J)

| # | Source | Date | Rating | Claim |
|---|---|---|---|---|
| 18 | eMarketer, "Amazon, Google enhance visual search features" — https://www.emarketer.com/content/amazon--google-enhance-visual-search-features | 2025–26 | R | Google reports ~20 billion Lens searches a month, ~4 billion shopping-related; Amazon reports 70 % YoY growth in visual searches. Other sources in the results gave 12–15 billion; figures conflict. |
| 19 | Pinterest / other statistics pages | 2025–26 | V | Pinterest Lens 500 million–1.5 billion a month (conflicting); conversion uplift claims (up to 30 %) are *vendor claims, unverified*. |
| 20 | OpenCart blog on voice commerce — https://www.opencart.com/blog/voice-commerce-and-visual-search-should-your-online-store-care-yet | undated | V | Average voice order value $34 vs $86 (cites OC&C; *unverified*); Meesho reported ~25 % of search volume via voice (older). |

## 5. Security of AI assistants (Phase 8)

| # | Source | Date | Rating | Claim |
|---|---|---|---|---|
| 21 | Cloud Security Alliance, "The OWASP Top 10 for LLM Applications 2026: What Changed" — https://cloudsecurityalliance.org/blog/2026/10/21/the-owasp-top-10-for-llm-applications-2026-what-changed-and-why-it-matters | 2026-10-21 | R | Prompt injection stays first; "excessive agency" rose to third; excessive agency = excessive functionality, permissions or autonomy; mitigations: minimal tools and permissions, human approval for critical actions. |
| 22 | HackerOne, "The OWASP Top 10 for LLMs 2025" — https://www.hackerone.com/ai/owasp-top-10-llms-2025 | 2025 | R | Sensitive-information disclosure ranked second in 2025. |

These LLM-specific risks apply to the optional Groq provider; the Internal AI has no model to inject into (it is deterministic), which changes the threat model (see MASTER_ANALYSIS §8).

## 6. Bangladesh and Bangla/Banglish (categories H, A)

| # | Source | Date | Rating | Claim |
|---|---|---|---|---|
| 23 | "BanglAssist: A Bengali-English Generative AI Chatbot for Code-Switching and Dialect-Handling in Customer Service" — https://arxiv.org/abs/2503.22283 | 2025-03 | R (preprint) | Authors report correct response language/script in Bengali, English and Banglish; note generative models under-perform on under-represented languages and dialects. |
| 24 | Dhaka Tribune, "Banglalink launches AI-powered chat engine" — https://www.dhakatribune.com/business/370103/banglalink-launches-ai-powered-chat-engine ; Financial Express (2025-01-07) | 2025-01 | R | A Bangladeshi telecom runs an AI chatbot supporting English, Bangla and mixed language (telecom, not ecommerce). |
| 25 | Nucamp guide (2025) and LinkedIn commentary listing Bangladeshi chatbot tools (Jadubot, Bangla Chatbot, Omnistra) | 2025 | V | Messenger commerce bots (product showcase, order updates inside chat) exist locally; "24/7 Bangla support is a competitive necessity" is opinion. |

No Daraz-specific source was found; I make no claim about Daraz's own tooling.

## 7. What is NOT sourced

These statements in the analysis come from the project's own code and tests, not from external research: everything about ShoppyDrive's behaviour, the proposed rule-based feasibility classes, and the prioritisation. Anything labelled "typical" for a feature (e.g. data needed) is engineering judgement and is marked as such.
