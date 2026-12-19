<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Actions the Internal AI may carry out
    |--------------------------------------------------------------------------
    |
    | Empty means read-only: the assistant answers and links to the normal
    | pages, but changes nothing. Add a name to enable that action alone:
    | cart_add, cart_remove, cart_update, wishlist, coupon, cancel_order,
    | return_request, claim_bonus, and the DISC-186 conversations:
    | place_order (guest or signed-in order through the real checkout),
    | address (add, change or default a saved address), phone_update.
    | The CMS (Admin ▸ AI Assistant checkboxes) is the normal control and wins once saved; INTERNAL_AI_ACTIONS is only the fallback before anything is saved, e.g.
    | INTERNAL_AI_ACTIONS=place_order,address,phone_update,wishlist,coupon,cancel_order
    | Reading (products, profile, own orders, addresses, wishlist, tracking)
    | never needs an entry. Does not affect the Groq provider.
    |
    */

    'actions' => array_values(array_filter(array_map('trim', explode(',', (string) env('INTERNAL_AI_ACTIONS', ''))))),

    /*
    |--------------------------------------------------------------------------
    | Business details the Internal AI may tell customers
    |--------------------------------------------------------------------------
    |
    | CMS setting keys the assistant may quote. The trade licence number is
    | deliberately absent; add 'trade_licence_number' only if the owner wants it
    | shared in chat. Mobile-banking numbers are never shared.
    |
    */

    'public_business_fields' => ['contact_phone', 'contact_email', 'contact_address', 'contact_page_support_hours', 'legal_business_name'],

];
