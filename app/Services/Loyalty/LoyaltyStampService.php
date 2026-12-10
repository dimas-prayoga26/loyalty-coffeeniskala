<?php

namespace App\Services\Loyalty;

use App\Enums\LoyaltyCardStatus;
use App\Exceptions\InvalidWhatsAppNumberException;
use App\Exceptions\LoyaltyRuleException;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyOutlet;
use App\Models\LoyaltyStamp;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Gives a POS order its one stamp. The order comes from its outlet's POS
 * (PosOrderData, sent with the outlet's own token): the loyalty app has no
 * access to the outlets' databases.
 *
 * Safe to call more than once for the same order (the POS right after
 * saving, its retry later): an order is unique per outlet
 * (loyalty_outlet_id, order_id), a repeat returns the stamp already given.
 *
 * Stamps from every outlet go on the same card. A full card stays
 * Completed until its rewards are redeemed or it expires. Purchases made
 * during that interval forfeit their stamp. A card's first stamp starts
 * its rules (LoyaltyCard::startRules(): slots, reward stamps, expires_at).
 * An Active card past its expiry becomes Expired instead of taking the
 * stamp: its stamps start again from 0, and this stamp is stamp 1 of a new
 * card, with a new validity.
 *
 * A number earns at most max_stamps_per_day stamps on the order's day: the
 * next order that day is refused (daily_limit), whichever card or outlet
 * it is on.
 */
class LoyaltyStampService
{
    private const ATTEMPTS = 3;

    public function __construct(private LoyaltyRegistrationService $registration) {}

    /**
     * @throws LoyaltyRuleException
     */
    public function stampOrder(LoyaltyOutlet $outlet, PosOrderData $order): LoyaltyStampResult
    {
        if ($existing = $this->existingStamp($outlet, $order->orderId)) {
            return new LoyaltyStampResult($existing, created: false);
        }

        $this->assertEligible($order);

        try {
            return DB::transaction(function () use ($outlet, $order) {
                $registration = $this->registration->registerOrRetrieve(
                    (string) $order->customerPhone,
                    $order->customerNameOrNull(),
                );
                // Registration holds the same customer lock as redemption.
                // Recheck after acquiring it in case another callback just won.
                $existing = LoyaltyStamp::query()
                    ->where('loyalty_outlet_id', $outlet->id)
                    ->where('order_id', $order->orderId)
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    return new LoyaltyStampResult($existing, created: false);
                }
                $card = $registration->card;
                if ($card->status === LoyaltyCardStatus::Completed || $this->wasBlockedAtCheckout($card, $outlet, $order)) {
                    throw LoyaltyRuleException::cardFull();
                }
                $stamp = $this->addStamp($card, $outlet, $order);

                return new LoyaltyStampResult($stamp, created: true, customerCreated: $registration->customerCreated);
            }, self::ATTEMPTS);
        } catch (InvalidWhatsAppNumberException) {
            throw LoyaltyRuleException::invalidPhone();
        }
    }

    /**
     * An order placed while the card was waiting for its last reward: the
     * card's last reward went out after it (last_blocked_at), unless this
     * very order is the checkout that handed it over; or the card was full
     * when it expired after the order.
     */
    private function wasBlockedAtCheckout(LoyaltyCard $card, LoyaltyOutlet $outlet, PosOrderData $order): bool
    {
        return LoyaltyCard::query()->where('loyalty_customer_id', $card->loyalty_customer_id)
            ->where(function (Builder $query) use ($outlet, $order) {
                // The order that actually redeemed the last reward may itself
                // qualify. An earlier partial redemption cannot be replayed.
                $query->where(fn (Builder $redeemed) => $redeemed
                    ->where('last_blocked_at', '>=', $order->orderDate)
                    ->whereRaw('NOT EXISTS (SELECT 1 FROM loyalty_redemptions r
                        WHERE r.id = (SELECT MAX(l.id) FROM loyalty_redemptions l WHERE l.loyalty_card_id = loyalty_cards.id)
                        AND r.loyalty_outlet_id = ? AND r.order_id = ?)', [$outlet->id, $order->orderId]))
                    ->orWhere(fn (Builder $expired) => $expired
                        ->where('status', LoyaltyCardStatus::Expired)
                        ->whereRaw('total_stamps >= COALESCE(slots, ?)', [StampCardProgram::stampsPerCard()])
                        ->where('expires_at', '>=', $order->orderDate));
            })->exists();
    }

    private function addStamp(LoyaltyCard $card, LoyaltyOutlet $outlet, PosOrderData $order): LoyaltyStamp
    {
        // Checked under the card lock: two orders of one number at once
        // can't both take the day's stamp.
        if (self::stampsOn($card->loyalty_customer_id, $order->orderDate) >= self::maxStampsPerDay()) {
            throw LoyaltyRuleException::dailyLimitReached();
        }

        $number = $card->total_stamps + 1;

        $stamp = $card->stamps()->create([
            'loyalty_outlet_id' => $outlet->id,
            'order_id' => $order->orderId,
            'order_code' => $order->orderCode,
            'stamp_number' => $number,
            'created_by' => $order->cashierId,
            'cashier_name' => $order->cashierName,
            'stamped_at' => $order->orderDate,
        ]);

        $card->total_stamps = $number;
        if ($number === 1) {
            $card->startRules($stamp->created_at);
        }
        if ($card->isFull()) {
            $card->status = LoyaltyCardStatus::Completed;
        }
        $card->save();

        return $stamp->setRelation('card', $card);
    }

    /**
     * @throws LoyaltyRuleException
     */
    private function assertEligible(PosOrderData $order): void
    {
        // Program Promo: off, no stamps; switched back on, only orders since.
        $program = StampCardProgram::program();
        if (! $program->is_active) {
            throw LoyaltyRuleException::programInactive();
        }
        if ($program->active_since && $order->orderDate->lt($program->active_since)) {
            throw LoyaltyRuleException::beforeProgram();
        }

        if ($order->customerPhone === null) {
            throw LoyaltyRuleException::orderWithoutPhone();
        }

        if (! in_array($order->orderType, config('loyalty.stamp_order_types'), true)) {
            throw LoyaltyRuleException::orderTypeNotEligible($order->orderType);
        }

        // Bundling (Kategori Promo packages) earns no stamp: only the rest of
        // the order counts toward the minimum.
        [$total, $hasBundle] = $order->stampTotal();
        if ($hasBundle && $total <= 0) {
            throw LoyaltyRuleException::bundleOnly();
        }

        $minimum = $program->min_order_total;
        if ($total < $minimum) {
            throw LoyaltyRuleException::belowMinimum($minimum, $hasBundle);
        }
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
        return StampCardProgram::maxStampsPerDay();
    }

    private function existingStamp(LoyaltyOutlet $outlet, int $orderId): ?LoyaltyStamp
    {
        return LoyaltyStamp::query()->with('card')
            ->where('loyalty_outlet_id', $outlet->id)
            ->where('order_id', $orderId)
            ->first();
    }
}
