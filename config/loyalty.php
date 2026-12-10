<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Stamps Per Card
    |--------------------------------------------------------------------------
    |
    | The starting rules of the stamp card. The rules in use are the
    | program's (loyalty_programs: stamps_per_card, min_order_total,
    | max_stamps_per_day, card_valid_months), set by the HQ outlet's POS in
    | Program Promo; these values only fill it when it is first created.
    |
    */

    'stamps_per_card' => (int) env('LOYALTY_STAMPS_PER_CARD', 10),

    /*
    |--------------------------------------------------------------------------
    | Card Validity (starting value, see Stamps Per Card)
    |--------------------------------------------------------------------------
    |
    | A card is valid for this many months from when its first stamp is
    | issued (recorded), up to the end of that day: first stamp issued 30
    | November -> valid through 28 February. Stored in
    | loyalty_cards.expires_at; a card without stamps has no expiry yet.
    |
    */

    'card_valid_months' => (int) env('LOYALTY_CARD_VALID_MONTHS', 3),

    /*
    |--------------------------------------------------------------------------
    | POS API and Outlets
    |--------------------------------------------------------------------------
    |
    | Every outlet's pos-backend calls /api/pos/* with "Authorization: Bearer
    | <token>", its own token (loyalty_outlets; php artisan loyalty:outlet).
    | No outlet at all: the API answers 503 to everyone.
    |
    | Loyalty data from before outlets goes to a first outlet, HQ, named
    | default_outlet, whose token is pos_api_token: the token the one POS
    | there was already sends. Only read by that migration.
    |
    */

    'pos_api_token' => env('LOYALTY_POS_API_TOKEN', ''),

    'default_outlet' => [
        'code' => env('LOYALTY_DEFAULT_OUTLET_CODE', 'PUSAT'),
        'name' => env('LOYALTY_DEFAULT_OUTLET_NAME', 'Outlet Pusat'),
    ],

    /*
    |--------------------------------------------------------------------------
    | First Dashboard Admin
    |--------------------------------------------------------------------------
    |
    | Made by php artisan db:seed (LoyaltyAdminSeeder) when no admin has this
    | email yet. Without a password: "password" locally, elsewhere a random
    | one, printed once. More admins: php artisan loyalty:admin.
    |
    */

    'admin' => [
        'name' => env('LOYALTY_ADMIN_NAME', 'Admin'),
        'email' => env('LOYALTY_ADMIN_EMAIL', 'admin@gmail.com'),
        'password' => env('LOYALTY_ADMIN_PASSWORD', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Stamp Rules (minimum and daily limit: starting values)
    |--------------------------------------------------------------------------
    |
    | A POS order earns one stamp when it has a customer phone, its type is
    | listed here (the POS only keeps the phone of Offline orders) and its
    | total_with_tax (what the customer pays) is at least the minimum.
    | Bundling (menus of a Kategori Promo, categories.is_bundle) earns no
    | stamp: its share of the total is left out, and an order of bundling
    | only gets none. The POS sends these figures with the order (POST
    | /api/pos/stamps): the loyalty app does not read the POS database.
    |
    */

    'stamp_order_types' => ['Offline'],

    'stamp_min_order_total' => (int) env('LOYALTY_STAMP_MIN_ORDER_TOTAL', 25000),

    // At most this many stamps per phone number per day, counted by the
    // order's date (Asia/Jakarta): a second order the same day earns none.
    // 0: no limit.
    'max_stamps_per_day' => (int) env('LOYALTY_MAX_STAMPS_PER_DAY', 1),

    // Demo/test numbers accepted although they are not a real mobile number
    // (e.g. 0987654321), comma separated. Leave empty in production.
    'test_numbers' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('LOYALTY_TEST_NUMBERS', '')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Rewards (starting list only)
    |--------------------------------------------------------------------------
    |
    | The rewards live in loyalty_rewards and are managed from the HQ POS
    | (Program Promo: add, move to another stamp, switch on/off, rename,
    | delete one never handed over); this list only fills that table once,
    | on the first migrate. Each reward is redeemed on its own: the free roti
    | kukus at stamp 5 does not reset the card.
    |
    | stamps: the stamp that unlocks it (its slot is marked on the card)
    | label:  full name, shown in the reward list
    | short:  one or two words, printed inside the reward slot
    | kind:   bun, drink or other: the card's pictures (set from the name)
    |
    | Claimed in the POS with the Kategori Promo menu each outlet links to
    | the reward (loyalty_reward_menus: a free promo whose roti kukus /
    | coffee the cashier picks): redeemed when the order is saved, linked to
    | the order and that promo menu.
    |
    */

    'rewards' => [
        ['stamps' => 5, 'label' => 'Roti Kukus gratis', 'short' => 'Roti Kukus'],
        ['stamps' => 10, 'label' => 'Minuman gratis', 'short' => 'Minuman'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Stamp Images
    |--------------------------------------------------------------------------
    |
    | Product photos shown in the stamp slots of a card. A slot shows the
    | photos of the kind of the reward it leads to (the first reward on it or
    | after it: a reward's kind is bun, drink or other), in list order, and
    | the run starts again after each reward: with the roti kukus on stamp 5
    | and the drink on 10, slots 1-5 show the 5 bun photos and 6-10 the 5
    | drinks. A reward of kind other, or slots after the last reward, take
    | the whole list in slot order. Files are 400px square WebP in
    | public/images/stamps.
    |
    */

    'stamp_images' => [
        ['file' => 'images/stamps/roti-kukus-original-coklat.webp', 'label' => 'Roti Kukus Original Coklat', 'kind' => 'bun'],
        ['file' => 'images/stamps/roti-kukus-original-strawberry.webp', 'label' => 'Roti Kukus Original Strawberry', 'kind' => 'bun'],
        ['file' => 'images/stamps/roti-kukus-pandan-coklat.webp', 'label' => 'Roti Kukus Pandan Coklat', 'kind' => 'bun'],
        ['file' => 'images/stamps/roti-kukus-pandan-stroberi.webp', 'label' => 'Roti Kukus Pandan Stroberi', 'kind' => 'bun'],
        ['file' => 'images/stamps/roti-kukus-pandan-tiramisu-tanpa-papan.webp', 'label' => 'Roti Kukus Pandan Tiramisu', 'kind' => 'bun'],
        ['file' => 'images/stamps/americano.webp', 'label' => 'Americano', 'kind' => 'drink'],
        ['file' => 'images/stamps/aren-latte.webp', 'label' => 'Aren Latte', 'kind' => 'drink'],
        ['file' => 'images/stamps/butterscotch-latte.webp', 'label' => 'Butterscotch Latte', 'kind' => 'drink'],
        ['file' => 'images/stamps/matcha-latte.webp', 'label' => 'Matcha Latte', 'kind' => 'drink'],
        ['file' => 'images/stamps/montblanc.webp', 'label' => 'Montblanc', 'kind' => 'drink'],
    ],

];
