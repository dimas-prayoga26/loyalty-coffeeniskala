<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The menu an outlet's POS gives for a reward (a Kategori Promo menu set as
 * Promo loyalty). menu_item_id is that outlet's menu_items.id: every outlet
 * has menus of its own, so there is no key to it.
 */
#[Fillable(['loyalty_reward_id', 'loyalty_outlet_id', 'menu_item_id'])]
class LoyaltyRewardMenu extends Model
{
    protected function casts(): array
    {
        return [
            'menu_item_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<LoyaltyReward, $this>
     */
    public function reward(): BelongsTo
    {
        return $this->belongsTo(LoyaltyReward::class, 'loyalty_reward_id');
    }

    /**
     * @return BelongsTo<LoyaltyOutlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(LoyaltyOutlet::class, 'loyalty_outlet_id');
    }
}
