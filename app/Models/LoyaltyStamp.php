<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One stamp, for one order of one outlet's POS: order_id is that outlet's
 * orders.id, unique per outlet (loyalty_outlet_id, order_id). order_code,
 * created_by (the POS users.id) and cashier_name are as the POS sent them;
 * the POS tables are in the outlet's own database.
 */
#[Fillable(['loyalty_card_id', 'loyalty_outlet_id', 'order_id', 'order_code', 'stamp_number', 'created_by', 'cashier_name', 'stamped_at'])]
class LoyaltyStamp extends Model
{
    protected function casts(): array
    {
        return [
            'stamp_number' => 'integer',
            'stamped_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LoyaltyCard, $this>
     */
    public function card(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCard::class, 'loyalty_card_id');
    }

    /**
     * @return BelongsTo<LoyaltyOutlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(LoyaltyOutlet::class, 'loyalty_outlet_id');
    }
}
