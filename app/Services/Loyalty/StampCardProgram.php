<?php

namespace App\Services\Loyalty;

use App\Enums\LoyaltyRewardKind;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyOutlet;
use App\Models\LoyaltyProgram;
use App\Models\LoyaltyReward;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The stamp card program as the HQ POS sets it (Program Promo): on or off,
 * its rules (stamps per card, minimum order, stamps per day, validity) and
 * its rewards (loyalty_rewards), each on or off and on a stamp of its own.
 * Off, no order earns a stamp and no reward is handed over; the stamps and
 * the history stay. Switched back on, orders from then on count again.
 *
 * A card keeps the slots and reward stamps it started with (its first
 * stamp: LoyaltyCard::startRules()), so changing them only changes cards
 * started afterwards. A reward's name, kind and on/off are read live.
 */
final class StampCardProgram
{
    public const CODE = 'stamp_card';

    /**
     * What Program Promo accepts for each rule: [min, max].
     *
     * @var array<string, array{0: int, 1: int}>
     */
    public const LIMITS = [
        'stamps_per_card' => [2, 20],
        'min_order_total' => [0, 100_000_000],
        'max_stamps_per_day' => [0, 10],
        'card_valid_months' => [1, 24],
    ];

    public static function program(): LoyaltyProgram
    {
        return LoyaltyProgram::query()->firstOrCreate(
            ['code' => self::CODE],
            [
                'name' => 'Stamp Card',
                'is_active' => true,
                'stamps_per_card' => (int) config('loyalty.stamps_per_card'),
                'min_order_total' => (int) config('loyalty.stamp_min_order_total'),
                'max_stamps_per_day' => (int) config('loyalty.max_stamps_per_day'),
                'card_valid_months' => (int) config('loyalty.card_valid_months'),
            ],
        );
    }

    public static function isActive(): bool
    {
        return self::program()->is_active;
    }

    /**
     * @return array{stamps_per_card: int, min_order_total: int, max_stamps_per_day: int, card_valid_months: int}
     */
    public static function rules(?LoyaltyProgram $program = null): array
    {
        $program ??= self::program();

        return [
            'stamps_per_card' => $program->stamps_per_card,
            'min_order_total' => $program->min_order_total,
            'max_stamps_per_day' => $program->max_stamps_per_day,
            'card_valid_months' => $program->card_valid_months,
        ];
    }

    /**
     * Slots on a card started from now.
     */
    public static function stampsPerCard(): int
    {
        return self::program()->stamps_per_card;
    }

    public static function minOrderTotal(): int
    {
        return self::program()->min_order_total;
    }

    /**
     * PHP_INT_MAX when there is no daily limit (max_stamps_per_day 0).
     */
    public static function maxStampsPerDay(): int
    {
        $max = self::program()->max_stamps_per_day;

        return $max > 0 ? $max : PHP_INT_MAX;
    }

    public static function cardValidMonths(): int
    {
        return self::program()->card_valid_months;
    }

    /**
     * The rewards on the stamps they are on now, in stamp order (only the
     * active ones unless $all). $all also has the switched-off rewards whose
     * stamp another reward took (stamps null, last): off today's card, but
     * the cards that started with them still have them (rewardsOf).
     * promo_menu_item_id: the menu $outlet's POS gives for it (null without
     * an outlet or a menu).
     *
     * @return Collection<int, array{id: int, stamps: int|null, label: string, short: string, kind: string, active: bool, promo_menu_item_id: int|null}>
     */
    public static function rewards(?LoyaltyOutlet $outlet = null, bool $all = false): Collection
    {
        return LoyaltyReward::query()
            ->when($all, fn ($query) => $query->where(
                fn ($kept) => $kept->whereNotNull('stamps_required')->orWhere('is_active', false)
            ))
            ->when(! $all, fn ($query) => $query->whereNotNull('stamps_required')->where('is_active', true))
            ->when($outlet !== null, fn ($query) => $query->with([
                'menus' => fn ($menus) => $menus->where('loyalty_outlet_id', $outlet->id),
            ]))
            ->orderByRaw('stamps_required IS NULL')
            ->orderBy('stamps_required')
            ->orderBy('id')
            ->get()
            ->map(fn (LoyaltyReward $reward) => self::rewardToArray($reward, $outlet))
            ->values();
    }

    /**
     * @return array{id: int, stamps: int|null, label: string, short: string, kind: string, active: bool, promo_menu_item_id: int|null}
     */
    public static function rewardToArray(LoyaltyReward $reward, ?LoyaltyOutlet $outlet = null): array
    {
        return [
            'id' => $reward->id,
            'stamps' => $reward->stamps_required !== null ? (int) $reward->stamps_required : null,
            'label' => $reward->reward_name,
            'short' => $reward->short_name ?: Str::before($reward->reward_name, ' '),
            'kind' => ($reward->kind ?? LoyaltyRewardKind::Other)->value,
            'active' => (bool) $reward->is_active,
            // The Promo loyalty menu Tukar puts in the order at this outlet.
            'promo_menu_item_id' => $outlet !== null && $reward->relationLoaded('menus')
                ? $reward->menus->first()?->menu_item_id
                : null,
        ];
    }

    /**
     * The slots of $card: what it started with, or today's rule for a card
     * not started yet.
     */
    public static function slotsOf(LoyaltyCard $card): int
    {
        return $card->slots ?? self::stampsPerCard();
    }

    /**
     * The rewards of $card on the stamps they are on for it, in stamp order:
     * $rewards (rewards(all: true), read once by the caller) placed as the
     * card started with them; a card not started yet takes them as they are.
     *
     * @param  Collection<int, array{id: int, stamps: int, label: string, short: string, kind: string, active: bool, promo_menu_item_id: int|null}>  $rewards
     * @return Collection<int, array{id: int, stamps: int, label: string, short: string, kind: string, active: bool, promo_menu_item_id: int|null}>
     */
    public static function rewardsOf(LoyaltyCard $card, Collection $rewards): Collection
    {
        $slots = self::slotsOf($card);

        if ($card->reward_slots === null) {
            return $rewards->filter(fn (array $reward) => $reward['stamps'] !== null && $reward['stamps'] <= $slots)->values();
        }

        $byId = $rewards->keyBy('id');

        return collect($card->reward_slots)
            ->map(fn (array $slot) => isset($byId[$slot['id']]) ? [...$byId[$slot['id']], 'stamps' => (int) $slot['stamps']] : null)
            ->filter(fn (?array $reward) => $reward !== null && $reward['stamps'] <= $slots)
            ->sortBy('stamps')
            ->values();
    }

    /**
     * What a card starting now keeps: today's slots and the stamp of every
     * reward (switched off ones too: switched back on, they count again).
     *
     * @return array{slots: int, reward_slots: list<array{id: int, stamps: int}>}
     */
    public static function rulesForNewCard(): array
    {
        $slots = self::stampsPerCard();

        return [
            'slots' => $slots,
            'reward_slots' => self::rewards(all: true)
                ->filter(fn (array $reward) => $reward['stamps'] !== null && $reward['stamps'] <= $slots)
                ->map(fn (array $reward) => ['id' => $reward['id'], 'stamps' => $reward['stamps']])
                ->values()
                ->all(),
        ];
    }

    /**
     * Switched on after being off, it counts orders from now on.
     */
    public static function setActive(bool $active): LoyaltyProgram
    {
        $program = self::program();

        if ($active && ! $program->is_active) {
            $program->active_since = now();
        }
        $program->is_active = $active;
        $program->save();

        return $program;
    }

    /**
     * @param  array{stamps_per_card?: int, min_order_total?: int, max_stamps_per_day?: int, card_valid_months?: int}  $rules
     */
    public static function updateRules(array $rules): LoyaltyProgram
    {
        $program = self::program();
        $program->fill(array_intersect_key($rules, self::LIMITS));
        $program->save();

        return $program;
    }

    /**
     * What Program Promo shows to $outlet's POS. can_manage: it may change
     * the rules and rewards (HQ); every outlet sets its own reward menus.
     *
     * @return array<string, mixed>
     */
    public static function summary(?LoyaltyOutlet $outlet = null): array
    {
        $program = self::program();
        // A reward ever handed over stays in the history: it can only be
        // switched off.
        $redeemed = LoyaltyReward::query()->whereHas('redemptions')->pluck('id');

        return [
            'code' => $program->code,
            'name' => $program->name,
            'active' => $program->is_active,
            'active_since' => $program->active_since?->toIso8601String(),
            'rules' => self::rules($program),
            'limits' => collect(self::LIMITS)->map(fn (array $range) => ['min' => $range[0], 'max' => $range[1]])->all(),
            'reward_kinds' => LoyaltyRewardKind::options(),
            'rewards' => self::rewards($outlet, all: true)
                ->map(fn (array $reward) => [...$reward, 'deletable' => ! $redeemed->contains($reward['id'])])
                ->all(),
            'outlet' => $outlet ? [...$outlet->toSummary(), 'is_hq' => $outlet->is_hq] : null,
            'can_manage' => (bool) $outlet?->is_hq,
        ];
    }
}
