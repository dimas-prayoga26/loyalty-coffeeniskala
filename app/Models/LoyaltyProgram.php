<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A promo program, switched on and off and given its rules from the HQ
 * POS (Program Promo). active_since: when it was last switched on; orders
 * before it earn nothing.
 *
 * stamps_per_card: slots on a card started from now. min_order_total: what
 * an order must come to (bundling left out) to earn a stamp.
 * max_stamps_per_day: per phone number, 0 = no limit. card_valid_months:
 * from a card's first stamp.
 */
#[Fillable([
    'code', 'name', 'is_active', 'active_since',
    'stamps_per_card', 'min_order_total', 'max_stamps_per_day', 'card_valid_months',
])]
class LoyaltyProgram extends Model
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'active_since' => 'datetime',
            'stamps_per_card' => 'integer',
            'min_order_total' => 'integer',
            'max_stamps_per_day' => 'integer',
            'card_valid_months' => 'integer',
        ];
    }
}
