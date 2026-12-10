<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\InvalidWhatsAppNumberException;
use App\Exceptions\LoyaltyRuleException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticatePosApi;
use App\Models\LoyaltyCustomer;
use App\Services\Loyalty\LoyaltyCustomerSummary;
use App\Services\Loyalty\LoyaltyRedemptionService;
use App\Services\Loyalty\LoyaltyStampService;
use App\Services\Loyalty\PosOrderData;
use App\Services\Loyalty\RewardVoucher;
use App\Services\Loyalty\StampCardProgram;
use App\Support\WhatsAppNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/pos/*: called by the outlets' pos-backend (AuthenticatePosApi: the
 * token tells the outlet). Rule refusals answer { message, reason } with
 * 4xx; the POS shows the message.
 */
class PosLoyaltyController extends Controller
{
    /**
     * GET /api/pos/customers/{phone}: the cashier typed a phone number.
     * Looks only; a new number is registered by its first stamp.
     */
    public function customer(Request $request, string $phone): JsonResponse
    {
        try {
            $normalized = WhatsAppNumber::normalize($phone);
        } catch (InvalidWhatsAppNumberException) {
            return $this->refused(LoyaltyRuleException::invalidPhone());
        }

        $customer = LoyaltyCustomerSummary::findByPhone($normalized);

        return response()->json([
            ...($customer
                ? LoyaltyCustomerSummary::toArray($customer, AuthenticatePosApi::outlet($request))
                : ['registered' => false, 'phone' => $normalized]),
            // Off (Pengaturan → Program Promo): the POS shows no stamp card.
            'program_active' => StampCardProgram::isActive(),
            // Shown in the cart: the order total that earns a stamp.
            'stamp_min_order_total' => StampCardProgram::minOrderTotal(),
        ]);
    }

    /**
     * GET /api/pos/vouchers/{code}: the cashier scanned the QR on the back
     * of a stamp card. Answers the customer and the reward with its status
     * ('ready' or why not); 404 when the QR isn't one of our vouchers.
     */
    public function voucher(Request $request, string $code): JsonResponse
    {
        $voucher = RewardVoucher::resolve($code, AuthenticatePosApi::outlet($request));

        if ($voucher === null) {
            return $this->refused(LoyaltyRuleException::invalidVoucher());
        }

        return response()->json($voucher);
    }

    /**
     * POST /api/pos/stamps: after the outlet's POS saved an order, with the
     * order as the POS has it (PosOrderData): { order_id, order_code?,
     * order_type, order_date, customer_phone?, customer_name?,
     * total_with_tax, lines_total?, bundle_lines_total?, bundle_lines?,
     * cashier_id?, cashier_name? }. 201 with a new stamp, 200 when the
     * order already had one.
     */
    public function stamp(Request $request, LoyaltyStampService $stamps): JsonResponse
    {
        $data = $request->validate([
            'order_id' => ['required', 'integer', 'min:1'],
            'order_code' => ['nullable', 'string', 'max:40'],
            'order_type' => ['required', 'string', 'max:30'],
            'order_date' => ['required', 'date'],
            'customer_phone' => ['nullable', 'string', 'max:30'],
            'customer_name' => ['nullable', 'string', 'max:100'],
            'total_with_tax' => ['required', 'numeric', 'min:0'],
            'lines_total' => ['nullable', 'numeric', 'min:0'],
            'bundle_lines_total' => ['nullable', 'numeric', 'min:0'],
            'bundle_lines' => ['nullable', 'integer', 'min:0'],
            'cashier_id' => ['nullable', 'integer', 'min:1'],
            'cashier_name' => ['nullable', 'string', 'max:100'],
        ]);
        $outlet = AuthenticatePosApi::outlet($request);

        try {
            $result = $stamps->stampOrder($outlet, PosOrderData::fromArray($data));
        } catch (LoyaltyRuleException $e) {
            return $this->refused($e);
        }

        $customer = LoyaltyCustomer::query()->findOrFail($result->stamp->card->loyalty_customer_id);

        return response()->json([
            'stamped' => $result->created,
            'stamp_number' => $result->stamp->stamp_number,
            'card_number' => $result->stamp->card->card_number,
            'customer_created' => $result->customerCreated,
            ...LoyaltyCustomerSummary::toArray($customer, $outlet),
        ], $result->created ? 201 : 200);
    }

    /**
     * POST /api/pos/redemptions { phone, reward_id | reward_stamps,
     * cashier_id?, cashier_name?, order_id?, order_code?, menu_item_id?,
     * menu_name? }: reward_stamps (POS before reward ids) is the stamp the
     * reward is on today. The order the reward went out with and the menu
     * given, when the POS claims it with an order.
     */
    public function redeem(Request $request, LoyaltyRedemptionService $redemptions): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'reward_id' => ['required_without:reward_stamps', 'nullable', 'integer', 'min:1'],
            'reward_stamps' => ['required_without:reward_id', 'nullable', 'integer', 'min:1'],
            'cashier_id' => ['nullable', 'integer', 'min:1'],
            'cashier_name' => ['nullable', 'string', 'max:100'],
            'order_id' => ['nullable', 'integer', 'min:1'],
            'order_code' => ['nullable', 'string', 'max:40'],
            'menu_item_id' => ['nullable', 'integer', 'min:1'],
            'menu_name' => ['nullable', 'string', 'max:120'],
        ]);
        $outlet = AuthenticatePosApi::outlet($request);

        try {
            $redemption = $redemptions->redeem(
                $outlet,
                $data['phone'],
                ['id' => $data['reward_id'] ?? null, 'stamps' => $data['reward_stamps'] ?? null],
                array_intersect_key($data, array_flip(['cashier_id', 'cashier_name', 'order_id', 'order_code', 'menu_item_id', 'menu_name'])),
            );
        } catch (LoyaltyRuleException $e) {
            return $this->refused($e);
        }

        $customer = LoyaltyCustomer::query()->findOrFail($redemption->loyalty_customer_id);
        $onCard = StampCardProgram::rewardsOf($redemption->card, StampCardProgram::rewards(all: true));

        return response()->json([
            'redeemed' => [
                'reward_id' => $redemption->reward->id,
                'reward' => $redemption->reward->reward_name,
                'reward_stamps' => $onCard->firstWhere('id', $redemption->reward->id)['stamps'] ?? $redemption->reward->stamps_required,
                'card_number' => $redemption->card->card_number,
                'order_id' => $redemption->order_id,
                'menu_name' => $redemption->menu_name,
                'redeemed_at' => $redemption->redeemed_at->toIso8601String(),
            ],
            ...LoyaltyCustomerSummary::toArray($customer, $outlet),
        ], 201);
    }

    private function refused(LoyaltyRuleException $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], $e->status);
    }
}
