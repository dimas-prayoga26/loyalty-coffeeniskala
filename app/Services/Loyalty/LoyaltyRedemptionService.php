<?php

namespace App\Services\Loyalty;

use App\Enums\LoyaltyCardStatus;
use App\Exceptions\InvalidWhatsAppNumberException;
use App\Exceptions\LoyaltyRuleException;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyCustomer;
use App\Models\LoyaltyOutlet;
use App\Models\LoyaltyRedemption;
use App\Models\LoyaltyReward;
use App\Support\WhatsAppNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A cashier of any outlet hands over a reward (an active one of Program
 * Promo). It comes off the customer's oldest card that has it ready, so a
 * full card's reward is used before the new card's. Nothing is handed over
 * while the program is off.
 *
 * Each reward is redeemed once per card, at the stamp it is on for that
 * card (StampCardProgram::rewardsOf). A Completed (full) card whose active
 * rewards are all redeemed becomes Redeemed. A card past its validity is
 * Expired first: what was still on it can't be handed over.
 */
class LoyaltyRedemptionService
{
    /**
     * $reward: the reward's id, or (POS before reward ids) the stamp it is
     * on in today's rules. $given: what the outlet's POS sent with it, the
     * order it went out with and the menu given when claimed with an order.
     *
     * @param  array{id?: int|null, stamps?: int|null}  $reward
     * @param  array{cashier_id?: int|null, cashier_name?: string|null, order_id?: int|null, order_code?: string|null, menu_item_id?: int|null, menu_name?: string|null}  $given
     *
     * @throws LoyaltyRuleException
     */
    public function redeem(LoyaltyOutlet $outlet, string $phone, array $reward, array $given = []): LoyaltyRedemption
    {
        if (! StampCardProgram::isActive()) {
            throw LoyaltyRuleException::programInactive();
        }

        $rewardRow = $this->activeReward($reward);

        try {
            $phone = WhatsAppNumber::normalize($phone);
        } catch (InvalidWhatsAppNumberException) {
            throw LoyaltyRuleException::invalidPhone();
        }

        return DB::transaction(function () use ($outlet, $phone, $rewardRow, $given) {
            // Locks the customer: two cashiers can't hand over the same reward.
            $customer = LoyaltyCustomer::query()->where('phone_number', $phone)->lockForUpdate()->first()
                ?? throw LoyaltyRuleException::customerNotRegistered();

            LoyaltyCard::expireOverdue($customer->id);

            $rewards = StampCardProgram::rewards(all: true);
            $card = $customer->cards()
                ->whereIn('status', [LoyaltyCardStatus::Active, LoyaltyCardStatus::Completed])
                ->with('redemptions')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->first(fn (LoyaltyCard $card) => $this->isReadyOn($card, $rewardRow->id, $rewards))
                ?? throw LoyaltyRuleException::rewardNotReady($rewardRow->reward_name);

            $redemption = LoyaltyRedemption::create([
                'loyalty_customer_id' => $customer->id,
                'loyalty_card_id' => $card->id,
                'reward_id' => $rewardRow->id,
                'loyalty_outlet_id' => $outlet->id,
                'order_id' => $given['order_id'] ?? null,
                'order_code' => $given['order_code'] ?? null,
                'menu_item_id' => $given['menu_item_id'] ?? null,
                'menu_name' => $given['menu_name'] ?? null,
                'redeemed_by' => $given['cashier_id'] ?? null,
                'cashier_name' => $given['cashier_name'] ?? null,
                'redeemed_at' => now(),
            ]);

            $this->closeCardWhenDone($card->load('redemptions'), $rewards);

            return $redemption->setRelation('card', $card)->setRelation('reward', $rewardRow);
        });
    }

    /**
     * @param  array{id?: int|null, stamps?: int|null}  $reward
     *
     * @throws LoyaltyRuleException
     */
    private function activeReward(array $reward): LoyaltyReward
    {
        if (isset($reward['id'])) {
            return LoyaltyReward::query()->whereKey($reward['id'])->where('is_active', true)->first()
                ?? throw LoyaltyRuleException::unknownRewardId((int) $reward['id']);
        }

        $stamps = (int) ($reward['stamps'] ?? 0);

        return LoyaltyReward::query()->where('stamps_required', $stamps)->where('is_active', true)->first()
            ?? throw LoyaltyRuleException::unknownReward($stamps);
    }

    /**
     * @param  Collection<int, array{id: int, stamps: int, active: bool}>  $rewards
     */
    private function isReadyOn(LoyaltyCard $card, int $rewardId, Collection $rewards): bool
    {
        $reward = StampCardProgram::rewardsOf($card, $rewards)->firstWhere('id', $rewardId);

        return $reward !== null
            && $card->total_stamps >= $reward['stamps']
            && ! $card->redemptions->contains('reward_id', $rewardId);
    }

    /**
     * @param  Collection<int, array{id: int, stamps: int, active: bool}>  $rewards
     */
    private function closeCardWhenDone(LoyaltyCard $card, Collection $rewards): void
    {
        if ($card->status !== LoyaltyCardStatus::Completed) {
            return;
        }

        $allRedeemed = StampCardProgram::rewardsOf($card, $rewards)
            ->where('active', true)
            ->every(fn (array $reward) => $card->redemptions->contains('reward_id', $reward['id']));

        if ($allRedeemed) {
            // A delayed POS callback or retry must not award an order already
            // placed while the customer was waiting to redeem this full card.
            $card->status = LoyaltyCardStatus::Redeemed;
            $card->last_blocked_at = now();
            $card->save();
        }
    }
}
