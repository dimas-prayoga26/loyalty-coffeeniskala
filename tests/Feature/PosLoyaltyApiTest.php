<?php

namespace Tests\Feature;

use App\Enums\LoyaltyCardStatus;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyOutlet;
use App\Models\LoyaltyRedemption;
use App\Models\LoyaltyStamp;
use App\Services\Loyalty\RewardVoucher;
use App\Services\Loyalty\StampCardProgram;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CallsPosApi;
use Tests\Concerns\CreatesLoyaltyOutlets;
use Tests\TestCase;

/**
 * /api/pos/*, as an outlet's pos-backend calls it: with its own token, and
 * with the order it saved (the loyalty app has no access to the POS
 * database: CallsPosApi). Everything is rolled back. 0800 numbers are
 * never a customer's.
 */
class PosLoyaltyApiTest extends TestCase
{
    use CallsPosApi;
    use CreatesLoyaltyOutlets;
    use DatabaseTransactions;

    private const TOKEN = 'test-pos-token';

    private const OTHER_TOKEN = 'test-pos-token-vokasi';

    private int $orderDay = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outlet('KEMANG', hq: true, token: self::TOKEN);
        StampCardProgram::updateRules([
            'stamps_per_card' => 10,
            'min_order_total' => 100000,
            'max_stamps_per_day' => 1,
            'card_valid_months' => 3,
        ]);
    }

    public function test_the_api_needs_an_active_outlets_token(): void
    {
        $this->getJson('/api/pos/customers/080000000201')->assertUnauthorized();
        $this->withToken('wrong')->getJson('/api/pos/customers/080000000201')->assertUnauthorized();

        $this->outlet('VOKASI', token: self::OTHER_TOKEN)->update(['is_active' => false]);
        $this->withToken(self::OTHER_TOKEN)->getJson('/api/pos/customers/080000000201')->assertUnauthorized();

        // No outlet can call at all: not set up yet.
        LoyaltyOutlet::query()->update(['is_active' => false]);
        $this->withToken(self::TOKEN)->getJson('/api/pos/customers/080000000201')->assertServiceUnavailable();
    }

    public function test_an_unknown_number_is_reported_without_registering_it(): void
    {
        $this->api('get', '/api/pos/customers/0800-0000-0201')
            ->assertOk()
            ->assertExactJson([
                'registered' => false,
                'phone' => '6280000000201',
                'program_active' => true,
                'stamp_min_order_total' => 100000,
            ]);

        $this->assertDatabaseMissing('loyalty_customers', ['phone_number' => '6280000000201']);
    }

    public function test_an_invalid_number_is_refused(): void
    {
        $this->api('get', '/api/pos/customers/abc')
            ->assertUnprocessable()
            ->assertJson(['reason' => 'invalid_phone']);
    }

    public function test_the_first_order_of_a_number_registers_it_and_gives_stamp_one(): void
    {
        $orderId = $this->posOrder(['customer_phone' => '0800-0000-0202', 'customer_name' => 'Sinta']);

        $this->api('post', '/api/pos/stamps', ['order_id' => $orderId, 'cashier_id' => 7, 'cashier_name' => 'fuad'])
            ->assertCreated()
            ->assertJson([
                'stamped' => true,
                'stamp_number' => 1,
                'customer_created' => true,
                'registered' => true,
                'customer' => ['name' => 'Sinta', 'phone' => '6280000000202'],
                'card' => ['stamps' => 1, 'slots' => 10, 'status' => 'active'],
                'ready_rewards' => [],
                'next_reward' => ['stamps' => 5, 'label' => 'Roti Kukus gratis', 'remaining' => 4],
            ]);

        $stamp = LoyaltyStamp::query()->where('order_id', $orderId)->sole();
        $this->assertSame(7, $stamp->created_by);
        $this->assertSame('fuad', $stamp->cashier_name);
        $this->assertSame($this->orders[$orderId]['order_code'], $stamp->order_code);
        $this->assertTrue($stamp->outlet->is($this->outlet('KEMANG')));

        $this->api('get', '/api/pos/customers/080000000202')
            ->assertOk()
            ->assertJson(['registered' => true, 'card' => ['stamps' => 1]]);
    }

    public function test_an_order_earns_only_one_stamp_however_often_it_is_sent(): void
    {
        $orderId = $this->posOrder(['customer_phone' => '080000000203']);

        $this->api('post', '/api/pos/stamps', ['order_id' => $orderId])->assertCreated();
        $this->api('post', '/api/pos/stamps', ['order_id' => $orderId])
            ->assertOk()
            ->assertJson(['stamped' => false, 'stamp_number' => 1, 'card' => ['stamps' => 1]]);

        $this->assertSame(1, LoyaltyStamp::query()->where('order_id', $orderId)->count());
    }

    public function test_guest_names_are_not_kept_as_the_customer_name(): void
    {
        $orderId = $this->posOrder(['customer_phone' => '080000000204', 'customer_name' => 'Guest-12']);

        $this->api('post', '/api/pos/stamps', ['order_id' => $orderId])
            ->assertCreated()
            ->assertJson(['customer' => ['name' => null]]);
    }

    public function test_orders_that_cannot_earn_a_stamp_are_refused_with_a_reason(): void
    {
        $cases = [
            'no_phone' => $this->posOrder(['customer_phone' => null]),
            'order_type' => $this->posOrder(['customer_phone' => '080000000205', 'order_type' => 'Online']),
            'below_minimum' => $this->posOrder(['customer_phone' => '080000000205', 'total' => 99999, 'total_with_tax' => 99999]),
            'invalid_phone' => $this->posOrder(['customer_phone' => '12']),
        ];

        foreach ($cases as $reason => $orderId) {
            $this->api('post', '/api/pos/stamps', ['order_id' => $orderId])
                ->assertUnprocessable()
                ->assertJson(['reason' => $reason]);
        }

        // Without the order's facts there is nothing to judge.
        $this->api('post', '/api/pos/stamps', ['order_id' => 999999999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['order_type', 'order_date', 'total_with_tax']);

        $this->assertDatabaseMissing('loyalty_customers', ['phone_number' => '6280000000205']);
    }

    public function test_an_order_earns_a_stamp_from_rp_100000(): void
    {
        $below = $this->posOrder(['customer_phone' => '080000000211', 'total' => 90909, 'total_with_tax' => 99999]);
        $exact = $this->posOrder(['customer_phone' => '080000000211', 'total' => 90910, 'total_with_tax' => 100000]);

        $this->api('post', '/api/pos/stamps', ['order_id' => $below])
            ->assertUnprocessable()
            ->assertJson(['reason' => 'below_minimum', 'message' => 'Total order di bawah minimal stamp (Rp 100.000).']);

        $this->api('post', '/api/pos/stamps', ['order_id' => $exact])
            ->assertCreated()
            ->assertJson(['stamp_number' => 1]);
    }

    public function test_bundling_earns_no_stamp_and_is_left_out_of_the_minimum(): void
    {
        $phone = '080000000212';

        $bundleOnly = $this->posOrder(['customer_phone' => $phone, 'total' => 150000, 'total_with_tax' => 150000]);
        $this->orderLine($bundleOnly, 'Paket Uji', 150000, bundle: true);

        // 140.000 paid, 90.000 of it a menu that is not bundling.
        $belowWithoutBundle = $this->posOrder(['customer_phone' => $phone, 'total' => 140000, 'total_with_tax' => 140000]);
        $this->orderLine($belowWithoutBundle, 'Paket Uji', 50000, bundle: true);
        $this->orderLine($belowWithoutBundle, 'Kopi Uji', 90000);

        // Tax follows the lines: 122.100 x 91.000 / 111.000 = 100.100.
        $enough = $this->posOrder(['customer_phone' => $phone, 'total' => 111000, 'tax' => 11100, 'total_with_tax' => 122100]);
        $this->orderLine($enough, 'Paket Uji', 20000, bundle: true);
        $this->orderLine($enough, 'Kopi Uji', 91000);

        $this->api('post', '/api/pos/stamps', ['order_id' => $bundleOnly])
            ->assertUnprocessable()
            ->assertJson(['reason' => 'bundle_only', 'message' => 'Menu bundling tidak mendapat stamp.']);

        $this->api('post', '/api/pos/stamps', ['order_id' => $belowWithoutBundle])
            ->assertUnprocessable()
            ->assertJson([
                'reason' => 'below_minimum',
                'message' => 'Total order di luar bundling di bawah minimal stamp (Rp 100.000).',
            ]);

        $this->assertDatabaseMissing('loyalty_stamps', ['order_id' => $bundleOnly]);
        $this->assertDatabaseMissing('loyalty_stamps', ['order_id' => $belowWithoutBundle]);

        $this->api('post', '/api/pos/stamps', ['order_id' => $enough])
            ->assertCreated()
            ->assertJson(['stamp_number' => 1]);
    }

    public function test_a_number_earns_one_stamp_a_day(): void
    {
        $phone = '080000000211';
        $today = now()->startOfDay();
        $morning = $this->posOrder(['customer_phone' => $phone, 'order_date' => $today->copy()->addHours(9)]);
        $afternoon = $this->posOrder(['customer_phone' => $phone, 'order_date' => $today->copy()->addHours(16)]);

        $this->api('post', '/api/pos/stamps', ['order_id' => $morning])->assertCreated();
        $this->api('post', '/api/pos/stamps', ['order_id' => $afternoon])
            ->assertUnprocessable()
            ->assertJson(['reason' => 'daily_limit', 'message' => 'Nomor ini sudah dapat stamp hari ini.']);
        $this->assertDatabaseMissing('loyalty_stamps', ['order_id' => $afternoon]);

        // The morning order is still its stamp of the day.
        $this->api('post', '/api/pos/stamps', ['order_id' => $morning])->assertOk();
        $this->api('get', "/api/pos/customers/{$phone}")
            ->assertJson(['card' => ['stamps' => 1], 'daily_limit_reached' => true]);

        // Another number the same day is not held back.
        $this->api('post', '/api/pos/stamps', [
            'order_id' => $this->posOrder(['customer_phone' => '080000000212', 'order_date' => $today->copy()->addHours(16)]),
        ])->assertCreated();
    }

    public function test_the_day_is_the_order_date_and_the_limit_can_be_lifted(): void
    {
        $phone = '080000000213';
        $this->api('post', '/api/pos/stamps', [
            'order_id' => $this->posOrder(['customer_phone' => $phone, 'order_date' => now()->subDay()]),
        ])->assertCreated();
        $this->api('get', "/api/pos/customers/{$phone}")->assertJson(['daily_limit_reached' => false]);

        $this->api('post', '/api/pos/stamps', [
            'order_id' => $this->posOrder(['customer_phone' => $phone, 'order_date' => now()]),
        ])->assertCreated()->assertJson(['stamp_number' => 2]);

        StampCardProgram::updateRules(['max_stamps_per_day' => 0]);
        $this->api('post', '/api/pos/stamps', [
            'order_id' => $this->posOrder(['customer_phone' => $phone, 'order_date' => now()]),
        ])->assertCreated()->assertJson(['stamp_number' => 3, 'daily_limit_reached' => false]);
    }

    public function test_full_card_forfeits_purchases_until_all_rewards_are_redeemed(): void
    {
        StampCardProgram::updateRules(['min_order_total' => 25000]);
        $this->travelTo('2024-11-25 10:00:00');
        $phone = '080000000206';
        $this->stampOrders($phone, 10);

        $first = LoyaltyCard::query()->whereHas('customer', fn ($q) => $q->where('phone_number', '6280000000206'))->sole();
        $this->assertSame(LoyaltyCardStatus::Completed, $first->status);
        $this->assertSame(10, $first->total_stamps);

        $this->api('get', "/api/pos/customers/{$phone}")
            ->assertJson([
                'card' => ['number' => $first->card_number, 'stamps' => 10, 'status' => 'completed'],
                'ready_rewards' => [
                    ['stamps' => 5, 'label' => 'Roti Kukus gratis', 'count' => 1],
                    ['stamps' => 10, 'label' => 'Minuman gratis', 'count' => 1],
                ],
                'next_reward' => null,
            ]);

        // A purchase a minute after whatever came before it, as at the till.
        $purchase = function () use ($phone) {
            $this->travel(1)->minutes();

            return $this->posOrder(['customer_phone' => $phone, 'total' => 25000, 'total_with_tax' => 25000]);
        };
        $stamp = fn (int $id) => $this->api('post', '/api/pos/stamps', ['order_id' => $id]);
        $blocked = $purchase();
        $stamp($blocked)->assertUnprocessable()->assertJsonPath('reason', 'card_full');
        $this->api('get', "/api/pos/customers/{$phone}")
            ->assertJsonPath('card.number', $first->card_number)->assertJsonPath('card.stamps', 10)
            ->assertJsonCount(2, 'ready_rewards');
        $this->api('post', '/api/pos/redemptions', ['phone' => $phone, 'reward_stamps' => 5])->assertCreated();
        $stamp($purchase())->assertUnprocessable()->assertJsonPath('reason', 'card_full');
        $delayed = $purchase();
        $this->travel(1)->minutes();
        $this->api('post', '/api/pos/redemptions', ['phone' => $phone, 'reward_stamps' => 10])->assertCreated();
        foreach ([$blocked, $delayed] as $id) {
            $stamp($id)->assertUnprocessable()->assertJsonPath('reason', 'card_full');
            $this->assertDatabaseMissing('loyalty_stamps', ['order_id' => $id]);
        }
        $this->assertSame(1, $first->customer->cards()->count());
        $stamp($purchase())->assertCreated()->assertJsonPath('stamp_number', 1);
    }

    public function test_only_the_checkout_that_redeems_the_last_reward_can_earn_a_stamp(): void
    {
        $phone = '080000000206';
        $this->stampOrders($phone, 10);
        $orders = [];
        foreach ([5, 10] as $reward) {
            $id = $this->posOrder(['customer_phone' => $phone]);
            $this->api('post', '/api/pos/redemptions', ['phone' => $phone, 'reward_stamps' => $reward, 'order_id' => $id])->assertCreated();
            $orders[] = $id;
        }
        $this->api('post', '/api/pos/stamps', ['order_id' => $orders[0]])->assertUnprocessable()->assertJsonPath('reason', 'card_full');
        $this->api('post', '/api/pos/stamps', ['order_id' => $orders[1]])->assertCreated()->assertJsonPath('stamp_number', 1);
    }

    public function test_expiry_does_not_restore_a_purchase_forfeited_on_a_full_card(): void
    {
        $phone = '080000000206';
        $this->travelTo('2024-11-25 10:00:00');
        $this->stampOrders($phone, 10);
        $id = $this->posOrder(['customer_phone' => $phone]);
        $this->travelTo('2025-03-01 10:00:00');
        $this->api('post', '/api/pos/stamps', ['order_id' => $id])->assertUnprocessable()->assertJsonPath('reason', 'card_full');
        $new = $this->posOrder(['customer_phone' => $phone]);
        $this->api('post', '/api/pos/stamps', ['order_id' => $new])->assertCreated()->assertJsonPath('stamp_number', 1);
    }

    public function test_the_card_is_valid_for_three_months_from_its_first_stamps_issue(): void
    {
        $phone = '080000000215';

        // An order of the 28th whose stamp is only issued on the 30th
        // (sent late): the card counts from the issue.
        $this->travelTo('2026-11-30 10:15:00');
        $this->api('post', '/api/pos/stamps', [
            'order_id' => $this->posOrder(['customer_phone' => $phone, 'order_date' => '2026-11-28 19:00:00']),
        ])->assertCreated();

        $card = LoyaltyCard::query()->whereHas('customer', fn ($q) => $q->where('phone_number', '6280000000215'))->sole();
        // February has no 30th: valid through its last day.
        $this->assertSame('2027-02-28 23:59:59', $card->expires_at->format('Y-m-d H:i:s'));

        $this->travelTo('2026-12-20 16:00:00');
        $this->api('post', '/api/pos/stamps', [
            'order_id' => $this->posOrder(['customer_phone' => $phone, 'order_date' => '2026-12-20 16:00:00']),
        ])->assertCreated();

        $this->assertSame('2027-02-28 23:59:59', $card->refresh()->expires_at->format('Y-m-d H:i:s'));
    }

    public function test_a_reward_is_redeemed_once_and_only_when_ready(): void
    {
        $phone = '080000000207';
        $this->stampOrders($phone, 4);

        $redeem = fn (int $stamps) => $this->api('post', '/api/pos/redemptions', [
            'phone' => $phone,
            'reward_stamps' => $stamps,
            'cashier_id' => 7,
            'cashier_name' => 'fuad',
        ]);

        $redeem(5)->assertUnprocessable()->assertJson(['reason' => 'reward_not_ready']);

        $this->stampOrders($phone, 1)->assertJson(['ready_rewards' => [['stamps' => 5, 'count' => 1]]]);

        $redeem(5)
            ->assertCreated()
            ->assertJson([
                'redeemed' => ['reward' => 'Roti Kukus gratis', 'reward_stamps' => 5],
                'card' => ['stamps' => 5, 'status' => 'active'],
                'ready_rewards' => [],
            ]);
        $this->assertDatabaseHas('loyalty_redemptions', [
            'redeemed_by' => 7,
            'cashier_name' => 'fuad',
            'loyalty_outlet_id' => $this->outlet('KEMANG')->id,
        ]);

        $redeem(5)->assertUnprocessable()->assertJson(['reason' => 'reward_not_ready']);
        $redeem(7)->assertUnprocessable()->assertJson(['reason' => 'unknown_reward']);
    }

    public function test_after_the_card_expires_the_stamps_start_again_from_one_on_a_new_card(): void
    {
        $phone = '080000000217';

        // First stamp 10 January: valid through 10 April.
        $this->stampAt($phone, '2026-01-10 10:00:00');
        $this->stampAt($phone, '2026-01-11 10:00:00');
        $this->stampAt($phone, '2026-01-12 10:00:00');

        // Its last day still counts on the same card.
        $this->stampAt($phone, '2026-04-10 20:00:00')
            ->assertJson(['stamp_number' => 4, 'card' => ['stamps' => 4, 'status' => 'active']]);

        $first = LoyaltyCard::query()->whereHas('customer', fn ($q) => $q->where('phone_number', '6280000000217'))->sole();
        // The day after: back to 0, so this order is stamp 1 of a new card,
        // numbered in the month it is issued.
        $next = '26040001';
        $this->stampAt($phone, '2026-04-11 09:00:00')
            ->assertJson([
                'stamp_number' => 1,
                'card_number' => $next,
                'card' => ['number' => $next, 'stamps' => 1, 'status' => 'active'],
            ]);

        $this->assertSame(LoyaltyCardStatus::Expired, $first->refresh()->status);
        $this->assertSame(4, $first->total_stamps);
        // The new card is valid 3 months from its own first stamp.
        $this->assertSame(
            '2026-07-11 23:59:59',
            LoyaltyCard::query()->where('card_number', $next)->sole()->expires_at->format('Y-m-d H:i:s'),
        );
    }

    public function test_a_reward_left_on_an_expired_card_can_no_longer_be_handed_over(): void
    {
        $phone = '080000000218';

        foreach (range(10, 14) as $day) {
            $this->stampAt($phone, "2026-01-{$day} 10:00:00");
        }

        $this->travelTo('2026-04-11 09:00:00');

        $this->api('get', "/api/pos/customers/{$phone}")
            ->assertOk()
            ->assertJson([
                'card' => ['stamps' => 5, 'status' => 'expired'],
                'ready_rewards' => [],
                'next_reward' => null,
            ]);

        $this->api('post', '/api/pos/redemptions', [
            'phone' => $phone,
            'reward_stamps' => 5,
            'cashier_id' => 7,
        ])->assertUnprocessable()->assertJson(['reason' => 'reward_not_ready']);
    }

    public function test_a_reward_claimed_with_an_order_keeps_the_order_and_the_menu(): void
    {
        $phone = '080000000216';
        $this->stampOrders($phone, 5);
        $order = $this->posOrder(['customer_phone' => $phone, 'total' => 0, 'total_with_tax' => 0]);

        $this->api('post', '/api/pos/redemptions', [
            'phone' => $phone,
            'reward_stamps' => 5,
            'order_id' => $order,
            'order_code' => $this->orders[$order]['order_code'],
            'menu_item_id' => 50,
            'menu_name' => 'Loyalty Minuman Gratis (Americano)',
        ])
            ->assertCreated()
            ->assertJson(['redeemed' => [
                'reward' => 'Roti Kukus gratis',
                'order_id' => $order,
                'menu_name' => 'Loyalty Minuman Gratis (Americano)',
            ]]);

        $this->assertDatabaseHas('loyalty_redemptions', [
            'loyalty_outlet_id' => $this->outlet('KEMANG')->id,
            'order_id' => $order,
            'order_code' => $this->orders[$order]['order_code'],
            'menu_item_id' => 50,
            'menu_name' => 'Loyalty Minuman Gratis (Americano)',
        ]);
    }

    public function test_redeeming_the_last_reward_of_a_full_card_closes_it(): void
    {
        $phone = '080000000208';
        $this->stampOrders($phone, 10);

        $this->api('post', '/api/pos/redemptions', ['phone' => $phone, 'reward_stamps' => 10])->assertCreated();
        $this->api('post', '/api/pos/redemptions', ['phone' => $phone, 'reward_stamps' => 5])
            ->assertCreated()
            ->assertJson(['card' => ['status' => 'redeemed'], 'ready_rewards' => []]);
    }

    public function test_redeeming_for_an_unknown_number_is_refused(): void
    {
        $this->api('post', '/api/pos/redemptions', ['phone' => '080000000209', 'reward_stamps' => 5])
            ->assertNotFound()
            ->assertJson(['reason' => 'not_registered']);
    }

    public function test_a_scanned_voucher_names_the_customer_and_its_reward(): void
    {
        $cardNumber = $this->stampOrders('080000000220', 5)->json('card.number');

        $this->api('get', '/api/pos/vouchers/'.RewardVoucher::code($cardNumber, 5))
            ->assertOk()
            ->assertJson([
                'status' => 'ready',
                'ready' => true,
                'message' => null,
                'customer' => ['phone' => '6280000000220'],
                'card_number' => $cardNumber,
                'reward' => ['stamps' => 5, 'label' => 'Roti Kukus gratis'],
            ]);

        // Stamp 10 of the same card: a real voucher, not reached yet.
        $this->api('get', '/api/pos/vouchers/'.RewardVoucher::code($cardNumber, 10))
            ->assertOk()
            ->assertJson(['status' => 'not_ready', 'ready' => false, 'message' => 'Hadiah ini belum bisa ditukar.']);
    }

    public function test_a_voucher_works_once(): void
    {
        $phone = '080000000221';
        $cardNumber = $this->stampOrders($phone, 5)->json('card.number');

        $this->api('post', '/api/pos/redemptions', ['phone' => $phone, 'reward_stamps' => 5])->assertCreated();

        $this->api('get', '/api/pos/vouchers/'.RewardVoucher::code($cardNumber, 5))
            ->assertOk()
            ->assertJson(['status' => 'redeemed', 'ready' => false, 'message' => 'Hadiah ini sudah ditukar.']);
    }

    public function test_a_made_up_or_changed_voucher_is_refused(): void
    {
        $cardNumber = $this->stampOrders('080000000222', 5)->json('card.number');
        $code = RewardVoucher::code($cardNumber, 5);
        [$prefix, , , $signature] = explode('.', $code);

        $refused = [
            // The signature of stamp 5 on stamp 10.
            "{$prefix}.{$cardNumber}.10.{$signature}",
            // One character of the signature changed.
            substr($code, 0, -1).(str_ends_with($code, '0') ? '1' : '0'),
            // Signed, but no such card.
            RewardVoucher::code('NSK-999999-01', 5),
            '6281234567890',
            'bukan-voucher',
        ];

        foreach ($refused as $voucher) {
            $this->api('get', '/api/pos/vouchers/'.$voucher)
                ->assertNotFound()
                ->assertJson(['reason' => 'invalid_voucher']);
        }
    }

    public function test_a_customer_qr_only_names_the_customer(): void
    {
        $cardNumber = $this->stampOrders('080000000226', 1)->json('card.number');
        $code = RewardVoucher::code($cardNumber, RewardVoucher::MEMBER);

        // One stamp, no reward ready: still the customer's name and number.
        $this->api('get', '/api/pos/vouchers/'.$code)
            ->assertOk()
            ->assertJson([
                'status' => 'member',
                'ready' => false,
                'message' => null,
                'customer' => ['phone' => '6280000000226'],
                'card_number' => $cardNumber,
                'reward' => null,
            ]);
    }

    public function test_a_voucher_qr_stays_the_same_and_still_scans_later(): void
    {
        $cardNumber = $this->stampOrders('080000000224', 5)->json('card.number');
        $shown = RewardVoucher::code($cardNumber, 5);

        $this->travel(1)->weeks();

        $this->assertSame($shown, RewardVoucher::code($cardNumber, 5));
        $this->api('get', '/api/pos/vouchers/'.$shown)
            ->assertOk()
            ->assertJson(['status' => 'ready', 'customer' => ['phone' => '6280000000224']]);
    }

    public function test_a_voucher_is_not_ready_while_the_stamp_card_is_off(): void
    {
        $cardNumber = $this->stampOrders('080000000223', 5)->json('card.number');
        StampCardProgram::setActive(false);

        $this->api('get', '/api/pos/vouchers/'.RewardVoucher::code($cardNumber, 5))
            ->assertOk()
            ->assertJson(['status' => 'program_inactive', 'ready' => false]);
    }

    public function test_stamps_from_every_outlet_go_on_one_card_and_each_outlet_numbers_its_own_orders(): void
    {
        $phone = '080000000227';
        $this->outlet('VOKASI', token: self::OTHER_TOKEN);
        $kemang = $this->posOrder(['customer_phone' => $phone, 'order_date' => now()->subDays(2)]);

        $this->api('post', '/api/pos/stamps', ['order_id' => $kemang])->assertCreated();
        // Vokasi's order with the same number is an order of its own.
        $this->apiAs(self::OTHER_TOKEN, 'post', '/api/pos/stamps', ['order_id' => $kemang, 'order_date' => now()->subDay()->toDateTimeString()])
            ->assertCreated()
            ->assertJson(['stamp_number' => 2, 'card' => ['stamps' => 2]]);
        // Kemang sending its order again gives nothing twice.
        $this->api('post', '/api/pos/stamps', ['order_id' => $kemang])
            ->assertOk()
            ->assertJson(['stamped' => false, 'stamp_number' => 1]);

        $this->assertSame(
            ['KEMANG', 'VOKASI'],
            LoyaltyStamp::query()->where('order_id', $kemang)->with('outlet')->orderBy('stamp_number')->get()->pluck('outlet.code')->all(),
        );
        $this->apiAs(self::OTHER_TOKEN, 'get', "/api/pos/customers/{$phone}")->assertJson(['card' => ['stamps' => 2]]);
    }

    public function test_one_stamp_a_day_counts_every_outlet(): void
    {
        $phone = '080000000228';
        $this->outlet('VOKASI', token: self::OTHER_TOKEN);

        $this->api('post', '/api/pos/stamps', [
            'order_id' => $this->posOrder(['customer_phone' => $phone, 'order_date' => now()->startOfDay()->addHours(9)]),
        ])->assertCreated();

        $this->apiAs(self::OTHER_TOKEN, 'post', '/api/pos/stamps', [
            'order_id' => $this->posOrder(['customer_phone' => $phone, 'order_date' => now()->startOfDay()->addHours(15)]),
        ])->assertUnprocessable()->assertJson(['reason' => 'daily_limit']);
    }

    public function test_a_reward_earned_at_one_outlet_is_handed_over_at_another_by_its_id(): void
    {
        $phone = '080000000229';
        $this->outlet('VOKASI', token: self::OTHER_TOKEN);
        $rewardId = $this->stampOrders($phone, 5)->json('ready_rewards.0.id');

        $this->apiAs(self::OTHER_TOKEN, 'post', '/api/pos/redemptions', [
            'phone' => $phone,
            'reward_id' => $rewardId,
            'cashier_name' => 'Rosyid',
        ])
            ->assertCreated()
            ->assertJson(['redeemed' => ['reward_id' => $rewardId, 'reward' => 'Roti Kukus gratis', 'reward_stamps' => 5], 'ready_rewards' => []]);

        $redemption = LoyaltyRedemption::query()->whereRelation('customer', 'phone_number', '6280000000229')->sole();
        $this->assertSame('VOKASI', $redemption->outlet->code);
        $this->assertSame('Rosyid', $redemption->cashier_name);
        $this->api('get', "/api/pos/customers/{$phone}")->assertJson(['ready_rewards' => []]);

        $this->api('post', '/api/pos/redemptions', ['phone' => $phone, 'reward_id' => 999999])
            ->assertUnprocessable()
            ->assertJson(['reason' => 'unknown_reward']);
    }

    private function api(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->apiAs(self::TOKEN, $method, $uri, $data);
    }

    /**
     * Stamps $count new orders of $phone, each on a day of its own (one
     * stamp a day); returns the last response.
     */
    private function stampOrders(string $phone, int $count): TestResponse
    {
        $response = null;
        for ($i = 0; $i < $count; $i++) {
            $response = $this->api('post', '/api/pos/stamps', [
                'order_id' => $this->posOrder([
                    'customer_phone' => $phone,
                    'order_date' => now()->subDays(365)->addDays($this->orderDay++),
                ]),
            ])->assertCreated();
        }

        return $response;
    }

    /**
     * An order of $phone stamped at $at (the clock set to it, so the stamp
     * is issued then too).
     */
    private function stampAt(string $phone, string $at): TestResponse
    {
        $this->travelTo($at);

        return $this->api('post', '/api/pos/stamps', [
            'order_id' => $this->posOrder(['customer_phone' => $phone, 'order_date' => $at]),
        ])->assertCreated();
    }
}
