<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * loyalty_customer_id duplicates the card's customer; whatever writes a
 * redemption must keep the two consistent.
 *
 * loyalty_outlet_id: the outlet that handed it over. order_id, order_code,
 * menu_item_id (that outlet's POS ids), menu_name, redeemed_by and
 * cashier_name are as its POS sent them.
 */
#[Fillable([
    'loyalty_customer_id', 'loyalty_card_id', 'reward_id', 'loyalty_outlet_id',
    'order_id', 'order_code', 'menu_item_id', 'menu_name',
    'redeemed_by', 'cashier_name', 'redeemed_at',
])]
class LoyaltyRedemption extends Model
{
    protected function casts(): array
    {
        return [
            'redeemed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LoyaltyCustomer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCustomer::class, 'loyalty_customer_id');
    }

    /**
     * @return BelongsTo<LoyaltyCard, $this>
     */
    public function card(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCard::class, 'loyalty_card_id');
    }

    /**
     * @return BelongsTo<LoyaltyReward, $this>
     */
    public function reward(): BelongsTo
    {
        return $this->belongsTo(LoyaltyReward::class, 'reward_id');
    }

    /**
     * @return BelongsTo<LoyaltyOutlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(LoyaltyOutlet::class, 'loyalty_outlet_id');
    }
}
