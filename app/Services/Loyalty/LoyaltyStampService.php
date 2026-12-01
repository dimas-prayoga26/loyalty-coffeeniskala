<?php

namespace App\Services\Loyalty;

use App\Enums\LoyaltyCardStatus;
use App\Exceptions\InvalidWhatsAppNumberException;
use App\Exceptions\LoyaltyRuleException;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyStamp;
use App\Models\Pos\PosOrder;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Gives a POS order its one stamp. The order is read from the POS database,
 * never taken from the request, so the POS only says which order.
 *
 * Safe to call more than once for the same order (the POS right after
 * saving, loyalty:sync-stamps later): loyalty_stamps.order_id is unique, a
 * repeat returns the stamp already given.
 *
 * A full card stays Completed until its rewards are redeemed or it expires.
 * Purchases made during that interval forfeit their stamp. A card's first stamp
 * sets its expires_at (LoyaltyCard::expiryAfterFirstStamp()). An Active
 * card past it becomes Expired instead of taking the stamp: its stamps
 * start again from 0, and this stamp is stamp 1 of a new card, with a new
 * validity.
 *
 * A number earns at most max_stamps_per_day stamps on the order's day: the
 * next order that day is refused (daily_limit), whichever card it is on.
 */
class LoyaltyStampService
{
    private const ATTEMPTS = 3;

    public function __construct(private LoyaltyRegistrationService $registration) {}

    /**
     * @throws LoyaltyRuleException
     */
    public function stampOrder(int $orderId, ?int $cashierId = null): LoyaltyStampResult
    {
        $order = PosOrder::query()->find($orderId) ?? throw LoyaltyRuleException::orderNotFound($orderId);

        if ($existing = $this->existingStamp($orderId)) {
            return new LoyaltyStampResult($existing, created: false);
        }

        $this->assertEligible($order);

        try {
            return DB::transaction(function () use ($order, $cashierId) {
                $registration = $this->registration->registerOrRetrieve(
                    (string) $order->customer_phone,
                    $this->customerNameOf($order),
                );
                // Registration holds the same customer lock as redemption.
                // Recheck after acquiring it in case another callback just won.
                if ($existing = LoyaltyStamp::query()->where('order_id', $order->id)->lockForUpdate()->first()) {
                    return new LoyaltyStampResult($existing, created: false);
                }
                $card = $registration->card;
                if ($card->status === LoyaltyCardStatus::Completed || $this->wasBlockedAtCheckout($card, $order)) {
                    throw LoyaltyRuleException::cardFull();
                }
                $stamp = $this->addStamp($card, $order, $cashierId);

                return new LoyaltyStampResult($stamp, created: true, customerCreated: $registration->customerCreated);
            }, self::ATTEMPTS);
        } catch (InvalidWhatsAppNumberException) {
            throw LoyaltyRuleException::invalidPhone();
        }
    }

    /**
     * Same checks as stampOrder, without writing: for loyalty:sync-stamps.
     */
    public function isEligible(PosOrder $order): bool
    {
        try {
            $this->assertEligible($order);

            return true;
        } catch (LoyaltyRuleException) {
            return false;
        }
    }

    private function wasBlockedAtCheckout(LoyaltyCard $card, PosOrder $order): bool
    {
        return LoyaltyCard::query()->where('loyalty_customer_id', $card->loyalty_customer_id)
            ->where(function (Builder $query) use ($order) {
                // The order that actually redeemed the last reward may itself
                // qualify. An earlier partial redemption cannot be replayed.
                $query->where(fn (Builder $redeemed) => $redeemed
                    ->where('last_blocked_order_id', '>=', $order->id)
                    ->whereRaw('COALESCE((SELECT r.order_id FROM loyalty_redemptions r
                        WHERE r.loyalty_card_id = loyalty_cards.id ORDER BY r.id DESC LIMIT 1), 0) <> ?', [$order->id]))
                    ->orWhere(fn (Builder $expired) => $expired
                        ->where('status', LoyaltyCardStatus::Expired)
                        ->where('total_stamps', '>=', config('loyalty.stamps_per_card'))
                        ->where('expires_at', '>=', $order->order_date ?? now()));
            })->exists();
    }

    private function addStamp(LoyaltyCard $card, PosOrder $order, ?int $cashierId): LoyaltyStamp
    {
        // Checked under the card lock: two orders of one number at once
        // can't both take the day's stamp.
        $stampedAt = $order->order_date ?? now();
        if (self::stampsOn($card->loyalty_customer_id, $stampedAt) >= self::maxStampsPerDay()) {
            throw LoyaltyRuleException::dailyLimitReached();
        }

        $number = $card->total_stamps + 1;

        $stamp = $card->stamps()->create([
            'order_id' => $order->id,
            'order_code' => $order->order_code,
            'stamp_number' => $number,
            'created_by' => $cashierId,
            'stamped_at' => $stampedAt,
        ]);

        $card->total_stamps = $number;
        if ($number === 1) {
            $card->expires_at = LoyaltyCard::expiryAfterFirstStamp($stamp->created_at);
        }
        if ($number >= config('loyalty.stamps_per_card')) {
            $card->status = LoyaltyCardStatus::Completed;
        }
        $card->save();

        return $stamp->setRelation('card', $card);
    }

    /**
     * @throws LoyaltyRuleException
     */
    private function assertEligible(PosOrder $order): void
    {
        // Program Promo: off, no stamps; switched back on, only orders since.
        $program = StampCardProgram::program();
        if (! $program->is_active) {
            throw LoyaltyRuleException::programInactive();
        }
        if ($program->active_since && $order->order_date && $order->order_date->lt($program->active_since)) {
            throw LoyaltyRuleException::beforeProgram();
        }

        if (trim((string) $order->customer_phone) === '') {
            throw LoyaltyRuleException::orderWithoutPhone();
        }

        if (! in_array($order->order_type, config('loyalty.stamp_order_types'), true)) {
            throw LoyaltyRuleException::orderTypeNotEligible((string) $order->order_type);
        }

        // Bundling (Kategori Promo packages) earns no stamp: only the rest of
        // the order counts toward the minimum.
        [$total, $hasBundle] = $this->stampTotalOf($order);
        if ($hasBundle && $total <= 0) {
            throw LoyaltyRuleException::bundleOnly();
        }

        $minimum = (int) config('loyalty.stamp_min_order_total');
        if ($total < $minimum) {
            throw LoyaltyRuleException::belowMinimum($minimum, $hasBundle);
        }
    }

    /**
     * What the customer pays for the part of $order that can earn a stamp:
     * total_with_tax less the share of its bundling lines (menus of a
     * category marked is_bundle in the POS), by line value, so tax and
     * charges follow each line. A line whose menu was deleted counts as a
     * normal menu.
     *
     * @return array{0: float, 1: bool} [total, has bundling]
     */
    private function stampTotalOf(PosOrder $order): array
    {
        $lines = $order->getConnection()->table('order_items as oi')
            ->leftJoin('menu_items as mi', 'mi.id', '=', 'oi.menu_item_id')
            ->leftJoin('categories as c', 'c.id', '=', 'mi.category_id')
            ->where('oi.order_id', $order->id)
            ->selectRaw('COALESCE(SUM(oi.price), 0) AS all_lines')
            ->selectRaw('COALESCE(SUM(CASE WHEN c.is_bundle = 1 THEN oi.price ELSE 0 END), 0) AS bundle_lines')
            ->selectRaw('COALESCE(SUM(CASE WHEN c.is_bundle = 1 THEN 1 ELSE 0 END), 0) AS bundle_count')
            ->first();

        $total = (float) $order->total_with_tax;
        if ((int) $lines->bundle_count === 0) {
            return [$total, false];
        }

        $all = (float) $lines->all_lines;
        $others = $all - (float) $lines->bundle_lines;

        return [$all > 0 ? round($total * $others / $all, 2) : 0.0, true];
    }

    /**
     * The POS names walk-in customers Guest-1, Guest-2, ...: not a name.
     */
    private function customerNameOf(PosOrder $order): ?string
    {
        $name = trim((string) $order->customer_name);

        return $name === '' || preg_match('/^guest(-\d+)?$/i', $name) ? null : $name;
    }

    /**
     * Stamps the customer got on $day, over all their cards.
     */
    public static function stampsOn(int $customerId, CarbonInterface $day): int
    {
        return LoyaltyStamp::query()
            ->whereHas('card', fn ($query) => $query->where('loyalty_customer_id', $customerId))
            ->whereBetween('stamped_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
            ->count();
    }

    /**
     * PHP_INT_MAX when there is no daily limit (max_stamps_per_day 0).
     */
    public static function maxStampsPerDay(): int
    {
        $max = (int) config('loyalty.max_stamps_per_day');

        return $max > 0 ? $max : PHP_INT_MAX;
    }

    private function existingStamp(int $orderId): ?LoyaltyStamp
    {
        return LoyaltyStamp::query()->with('card')->where('order_id', $orderId)->first();
    }
}
