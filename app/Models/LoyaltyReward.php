<?php

namespace App\Models;

use App\Enums\LoyaltyRewardKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A reward of the stamp card, managed from the HQ POS (Program Promo).
 * stamps_required: the stamp it is on for cards started from now (a card
 * keeps the stamp it had when it started: LoyaltyCard::reward_slots).
 * short_name: one word for its card slot; kind: the card's pictures. The
 * menu Tukar gives is per outlet (menus).
 */
#[Fillable(['stamps_required', 'reward_name', 'short_name', 'kind', 'description', 'is_active'])]
class LoyaltyReward extends Model
{
    protected $attributes = [
        'kind' => 'other',
    ];

    protected function casts(): array
    {
        return [
            'stamps_required' => 'integer',
            'kind' => LoyaltyRewardKind::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<LoyaltyRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(LoyaltyRedemption::class, 'reward_id');
    }

    /**
     * @return HasMany<LoyaltyRewardMenu, $this>
     */
    public function menus(): HasMany
    {
        return $this->hasMany(LoyaltyRewardMenu::class);
    }
}
