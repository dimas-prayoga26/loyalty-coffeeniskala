<?php

namespace App\Services\Loyalty;

use App\Enums\LoyaltyCardStatus;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyCustomer;
use App\Models\LoyaltyOutlet;
use App\Models\LoyaltyRedemption;
use App\Models\LoyaltyStamp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What a customer's loyalty looks like right now, for the POS (toArray)
 * and for the customer's own page (cardsForDisplay).
 *
 * Open cards: the Active one, plus Completed (full) cards that still have
 * a reward to hand over. Each card has its rewards on the stamps it
 * started with (StampCardProgram::rewardsOf). Rewards are told apart by id;
 * stamps is where the reward is on the card. The POS's $outlet gets its own
 * reward menus (promo_menu_item_id).
 */
final class LoyaltyCustomerSummary
{
    private const OPEN = [LoyaltyCardStatus::Active, LoyaltyCardStatus::Completed];

    public static function findByPhone(string $normalizedPhone): ?LoyaltyCustomer
    {
        return self::load(LoyaltyCustomer::query()->where('phone_number', $normalizedPhone)->first());
    }

    /**
     * The customer with their cards, stamps and redemptions. Cards past their
     * validity are closed (Expired) first, so nothing reads them as open.
     */
    public static function load(?LoyaltyCustomer $customer): ?LoyaltyCustomer
    {
        if ($customer !== null && LoyaltyCard::expireOverdue($customer->id) > 0) {
            $customer->unsetRelation('cards');
        }

        return $customer?->loadMissing([
            'cards' => fn ($query) => $query->orderBy('id'),
            'cards.stamps' => fn ($query) => $query->orderBy('stamp_number'),
            'cards.redemptions.reward',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function toArray(LoyaltyCustomer $customer, ?LoyaltyOutlet $outlet = null): array
    {
        $customer = self::load($customer);
        $current = self::currentCard($customer);
        $rewards = StampCardProgram::rewards($outlet, all: true);

        return [
            // Off (Program Promo): the POS shows no stamp card at all.
            'program_active' => StampCardProgram::isActive(),
            'registered' => true,
            'stamp_blocked_by_full_card' => $current?->status === LoyaltyCardStatus::Completed,
            'customer' => [
                'code' => $customer->customer_code,
                'name' => $customer->customer_name,
                'phone' => $customer->phone_number,
            ],
            'card' => $current ? [
                'number' => $current->card_number,
                'stamps' => $current->total_stamps,
                'slots' => StampCardProgram::slotsOf($current),
                'status' => $current->status->value,
            ] : null,
            'ready_rewards' => self::readyRewards($customer, $rewards),
            'next_reward' => self::nextReward($current, $rewards),
            // Today's stamp already given: another order today earns none.
            'daily_limit_reached' => self::stampsToday($customer) >= LoyaltyStampService::maxStampsPerDay(),
        ];
    }

    /**
     * One member in the POS list (Stamp Card → Riwayat → Member): every stamp
     * earned so far on all cards, the card now and the rewards handed over or
     * ready. The customer comes with stamps_count, stamps_max_stamped_at and
     * redemptions_count (PosProgramController::members()).
     *
     * @param  Collection<int, array{id: int, stamps: int, label: string, active: bool}>  $rewards  StampCardProgram::rewards(all: true)
     * @return array<string, mixed>
     */
    public static function memberRow(LoyaltyCustomer $customer, Collection $rewards): array
    {
        $customer = self::load($customer);
        $current = self::currentCard($customer);
        $lastStampAt = $customer->getAttribute('stamps_max_stamped_at');

        return [
            'id' => $customer->id,
            'customer' => [
                'code' => $customer->customer_code,
                'name' => $customer->customer_name,
                'phone' => $customer->phone_number,
            ],
            'registered_at' => $customer->created_at?->toIso8601String(),
            // false: still the first PIN (the last 4 digits of the number).
            'own_pin' => ! $customer->hasDefaultPin(),
            'total_stamps' => (int) $customer->getAttribute('stamps_count'),
            'last_stamp_at' => $lastStampAt ? Carbon::parse($lastStampAt)->toIso8601String() : null,
            'cards' => $customer->cards->count(),
            'card_history' => self::cardHistory($customer),
            'card' => $current ? [
                'number' => $current->card_number,
                'stamps' => $current->total_stamps,
                'slots' => StampCardProgram::slotsOf($current),
                'status' => $current->status->value,
                // Set by the card's first stamp; null before it.
                'expires_at' => $current->expires_at?->toIso8601String(),
            ] : null,
            'rewards_redeemed' => (int) $customer->getAttribute('redemptions_count'),
            'rewards_ready' => (int) collect(self::readyRewards($customer, $rewards))->sum('count'),
        ];
    }

    /**
     * @return Collection<int, array{number: string, status: string, stamps: int, redemptions: Collection<int, array{id: int, label: string, redeemed_at: Carbon}>}>
     */
    public static function cardHistory(LoyaltyCustomer $customer): Collection
    {
        return $customer->cards
            ->whereIn('status', [LoyaltyCardStatus::Expired, LoyaltyCardStatus::Redeemed])
            ->sortBy([['created_at', 'desc'], ['id', 'desc']])
            ->values()
            ->map(fn (LoyaltyCard $card) => [
                'number' => $card->card_number,
                'status' => $card->status->value,
                'stamps' => $card->total_stamps,
                'redemptions' => $card->redemptions->sortBy('redeemed_at')->values()
                    ->map(fn (LoyaltyRedemption $redemption) => [
                        'id' => $redemption->id,
                        'label' => $redemption->reward->reward_name,
                        'redeemed_at' => $redemption->redeemed_at,
                    ]),
            ]);
    }

    private static function stampsToday(LoyaltyCustomer $customer): int
    {
        return $customer->cards
            ->flatMap(fn (LoyaltyCard $card) => $card->stamps)
            ->filter(fn (LoyaltyStamp $stamp) => $stamp->stamped_at?->isToday())
            ->count();
    }

    /**
     * Props for <x-loyalty.stamp-card>, current card first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function cardsForDisplay(LoyaltyCustomer $customer): Collection
    {
        $customer = self::load($customer);
        $current = self::currentCard($customer);

        $cards = $customer->cards
            ->sortBy([['created_at', 'desc'], ['id', 'desc']])
            ->reject(fn (LoyaltyCard $card) => $card->is($current))
            ->prepend($current)
            ->filter();

        $rewards = StampCardProgram::rewards(all: true);

        return $cards->values()->map(function (LoyaltyCard $card) use ($customer, $rewards): array {
            $onCard = StampCardProgram::rewardsOf($card, $rewards);
            $redeemed = self::redeemedOn($card);

            return [
                'customerCode' => $customer->customer_code,
                'customerName' => $customer->customer_name,
                'cardNumber' => $card->card_number,
                'phone' => $customer->phone_number,
                'stamps' => $card->stamps->pluck('stamped_at')->all(),
                'slots' => StampCardProgram::slotsOf($card),
                'status' => $card->status,
                'redeemedRewards' => $onCard->whereIn('id', $redeemed)->pluck('stamps')->values()->all(),
                'rewards' => $onCard->filter(fn (array $reward) => $redeemed->contains($reward['id'])
                    || ($card->status !== LoyaltyCardStatus::Redeemed && $reward['active']))->values()->all(),
                'redeemedAt' => self::redeemedAtOn($card, $onCard)->all(),
                'expiresAt' => $card->expires_at,
            ];
        });
    }

    /**
     * A full card waiting for redemption takes precedence over an active
     * card already issued under the previous rollover rule.
     */
    private static function currentCard(LoyaltyCustomer $customer): ?LoyaltyCard
    {
        return $customer->cards->first(fn (LoyaltyCard $card) => $card->status === LoyaltyCardStatus::Completed)
            ?? $customer->cards->first(fn (LoyaltyCard $card) => $card->status === LoyaltyCardStatus::Active)
            ?? $customer->cards->sortBy([['created_at', 'desc'], ['id', 'desc']])->first();
    }

    /**
     * Active rewards the cashier can hand over now, counted over all open
     * cards, in the order of their stamp on the oldest card that has them.
     * None while the program is off.
     *
     * @param  Collection<int, array{id: int, stamps: int, label: string, active: bool, promo_menu_item_id: int|null}>  $rewards  StampCardProgram::rewards(all: true)
     * @return list<array{id: int, stamps: int, label: string, count: int, promo_menu_item_id: int|null}>
     */
    private static function readyRewards(LoyaltyCustomer $customer, Collection $rewards): array
    {
        if (! StampCardProgram::isActive()) {
            return [];
        }

        $ready = [];

        foreach ($customer->cards as $card) {
            if (! in_array($card->status, self::OPEN, true)) {
                continue;
            }
            $redeemed = self::redeemedOn($card);
            foreach (StampCardProgram::rewardsOf($card, $rewards) as $reward) {
                if (! $reward['active'] || $card->total_stamps < $reward['stamps'] || $redeemed->contains($reward['id'])) {
                    continue;
                }
                $ready[$reward['id']] ??= [
                    'id' => $reward['id'],
                    'stamps' => $reward['stamps'],
                    'label' => $reward['label'],
                    'count' => 0,
                    // The POS Promo loyalty menu Tukar puts in the order.
                    'promo_menu_item_id' => $reward['promo_menu_item_id'],
                ];
                $ready[$reward['id']]['count']++;
            }
        }

        return collect($ready)->sortBy([['stamps', 'asc'], ['id', 'asc']])->values()->all();
    }

    /**
     * @param  Collection<int, array{id: int, stamps: int, label: string, active: bool}>  $rewards
     * @return array{id: int, stamps: int, label: string, remaining: int}|null
     */
    private static function nextReward(?LoyaltyCard $card, Collection $rewards): ?array
    {
        if ($card === null || $card->status !== LoyaltyCardStatus::Active) {
            return null;
        }

        $reward = StampCardProgram::rewardsOf($card, $rewards)
            ->first(fn (array $reward) => $reward['active'] && $reward['stamps'] > $card->total_stamps);

        return $reward ? [
            'id' => $reward['id'],
            'stamps' => $reward['stamps'],
            'label' => $reward['label'],
            'remaining' => $reward['stamps'] - $card->total_stamps,
        ] : null;
    }

    /**
     * The ids of the rewards handed over on $card.
     *
     * @return Collection<int, int>
     */
    private static function redeemedOn(LoyaltyCard $card): Collection
    {
        return $card->redemptions->pluck('reward_id')->map(fn ($id) => (int) $id)->values();
    }

    /**
     * When each reward on the card was handed over, by its stamp on the card.
     *
     * @param  Collection<int, array{id: int, stamps: int}>  $onCard  StampCardProgram::rewardsOf($card)
     * @return Collection<int, Carbon>
     */
    private static function redeemedAtOn(LoyaltyCard $card, Collection $onCard): Collection
    {
        $stampOf = $onCard->pluck('stamps', 'id');

        return $card->redemptions
            ->filter(fn (LoyaltyRedemption $redemption) => isset($stampOf[$redemption->reward_id]) && $redemption->redeemed_at)
            ->sortBy('redeemed_at')
            ->mapWithKeys(fn (LoyaltyRedemption $redemption) => [
                (int) $stampOf[$redemption->reward_id] => $redemption->redeemed_at,
            ]);
    }
}
