<?php

namespace Tests\Feature;

use App\Models\LoyaltyCard;
use App\Models\LoyaltyCustomer;
use App\Models\LoyaltyReward;
use App\Services\Loyalty\StampCardProgram;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CallsPosApi;
use Tests\Concerns\CreatesLoyaltyOutlets;
use Tests\TestCase;

/**
 * Program Promo, as an outlet's pos-backend calls it: the stamp card on or
 * off, its rules, and its rewards (loyalty_rewards) added, moved, switched,
 * renamed and deleted, from the HQ outlet (KEMANG here) only; the menu a
 * reward gives, every outlet's own. Rolled back.
 */
class PosProgramApiTest extends TestCase
{
    use CallsPosApi;
    use CreatesLoyaltyOutlets;
    use DatabaseTransactions;

    private const TOKEN = 'test-pos-token';

    private const OTHER_TOKEN = 'test-pos-token-vokasi';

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

    public function test_the_program_lists_its_rules_and_rewards(): void
    {
        $this->getJson('/api/pos/program')->assertUnauthorized();

        $this->api('get', '/api/pos/program')
            ->assertOk()
            ->assertJson([
                'code' => 'stamp_card',
                'name' => 'Stamp Card',
                'active' => true,
                'rules' => ['min_order_total' => 100000, 'stamps_per_card' => 10, 'max_stamps_per_day' => 1, 'card_valid_months' => 3],
                'limits' => ['stamps_per_card' => ['min' => 2, 'max' => 20]],
                'reward_kinds' => [['value' => 'bun', 'label' => 'Roti'], ['value' => 'drink', 'label' => 'Minuman'], ['value' => 'other', 'label' => 'Lainnya']],
                'rewards' => [
                    ['stamps' => 5, 'label' => 'Roti Kukus gratis', 'short' => 'Roti Kukus', 'kind' => 'bun', 'active' => true, 'deletable' => true],
                    ['stamps' => 10, 'label' => 'Minuman gratis', 'short' => 'Minuman', 'kind' => 'drink', 'active' => true, 'deletable' => true],
                ],
                'outlet' => ['code' => 'KEMANG', 'is_hq' => true],
                'can_manage' => true,
            ]);

        $this->outlet('VOKASI', token: self::OTHER_TOKEN);
        $this->apiAs(self::OTHER_TOKEN, 'get', '/api/pos/program')
            ->assertOk()
            ->assertJson(['outlet' => ['code' => 'VOKASI', 'is_hq' => false], 'can_manage' => false]);
    }

    public function test_only_the_hq_outlet_changes_the_rules_and_rewards(): void
    {
        $this->outlet('VOKASI', token: self::OTHER_TOKEN);
        $rotiKukus = LoyaltyReward::query()->where('stamps_required', 5)->sole();
        $refused = ['reason' => 'not_hq', 'message' => 'Hanya outlet pusat yang bisa mengubah aturan Stamp Card.'];

        $this->apiAs(self::OTHER_TOKEN, 'put', '/api/pos/program', ['active' => false])->assertForbidden()->assertJson($refused);
        $this->apiAs(self::OTHER_TOKEN, 'put', '/api/pos/program', ['stamps_per_card' => 8])->assertForbidden();
        $this->apiAs(self::OTHER_TOKEN, 'post', '/api/pos/rewards', ['stamps' => 3, 'label' => 'Snack'])->assertForbidden();
        $this->apiAs(self::OTHER_TOKEN, 'put', "/api/pos/rewards/{$rotiKukus->id}", ['label' => 'Diganti'])->assertForbidden();
        $this->apiAs(self::OTHER_TOKEN, 'delete', "/api/pos/rewards/{$rotiKukus->id}")->assertForbidden();

        $this->assertTrue(StampCardProgram::isActive());
        $this->assertSame(10, StampCardProgram::stampsPerCard());
        $this->assertSame('Roti Kukus gratis', $rotiKukus->refresh()->reward_name);
        $this->assertSame(2, LoyaltyReward::query()->count());
    }

    public function test_the_hq_outlet_sets_the_rules(): void
    {
        $this->api('put', '/api/pos/program', [
            'stamps_per_card' => 12,
            'min_order_total' => 50000,
            'max_stamps_per_day' => 0,
            'card_valid_months' => 6,
        ])
            ->assertOk()
            ->assertJsonPath('rules', ['stamps_per_card' => 12, 'min_order_total' => 50000, 'max_stamps_per_day' => 0, 'card_valid_months' => 6]);

        // The new minimum and no daily limit count at once.
        $phone = '080000000306';
        foreach ([1, 2] as $number) {
            $this->api('post', '/api/pos/stamps', [
                'order_id' => $this->posOrder(['customer_phone' => $phone, 'total_with_tax' => 50000]),
            ])->assertCreated()->assertJsonPath('stamp_number', $number);
        }
        $this->api('get', "/api/pos/customers/{$phone}")->assertJsonPath('card.slots', 12)->assertJsonPath('stamp_min_order_total', 50000);

        $this->api('put', '/api/pos/program', ['stamps_per_card' => 21, 'card_valid_months' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'stamps_per_card' => 'Stamp per kartu harus 2 sampai 20.',
                'card_valid_months' => 'Masa berlaku kartu harus 1 sampai 24 bulan.',
            ]);
        // A card can't be shorter than the stamp a reward is on.
        $this->api('put', '/api/pos/program', ['stamps_per_card' => 8])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'stamps_per_card' => 'Minuman gratis ada di stamp ke-10. Pindahkan atau hapus hadiah itu dulu.',
            ]);
        $this->assertSame(12, StampCardProgram::stampsPerCard());
    }

    public function test_a_card_keeps_the_rules_it_started_with(): void
    {
        $before = '080000000307';
        $this->stampOrders($before, 4);
        $rotiKukus = LoyaltyReward::query()->where('stamps_required', 5)->sole();
        $minuman = LoyaltyReward::query()->where('stamps_required', 10)->sole();

        // HQ: 6 stamps a card, the roti kukus on 3 and the drink on 6.
        $this->api('put', "/api/pos/rewards/{$minuman->id}", ['stamps' => 6])->assertOk();
        $this->api('put', "/api/pos/rewards/{$rotiKukus->id}", ['stamps' => 3])->assertOk();
        $this->api('put', '/api/pos/program', ['stamps_per_card' => 6])
            ->assertOk()
            ->assertJsonPath('rewards.0.stamps', 3)
            ->assertJsonPath('rewards.1.stamps', 6);

        // The card started before: still 10 slots, roti kukus on 5.
        $this->api('get', "/api/pos/customers/{$before}")
            ->assertJsonPath('card.slots', 10)
            ->assertJsonPath('next_reward', ['id' => $rotiKukus->id, 'stamps' => 5, 'label' => 'Roti Kukus gratis', 'remaining' => 1]);
        $this->stampOrders($before, 1, startDay: 4)
            ->assertJsonPath('ready_rewards', [['id' => $rotiKukus->id, 'stamps' => 5, 'label' => 'Roti Kukus gratis', 'count' => 1, 'promo_menu_item_id' => null]]);

        // A card started now: 6 slots, roti kukus on 3, full at 6.
        $after = '080000000308';
        $this->stampOrders($after, 3)
            ->assertJsonPath('card.slots', 6)
            ->assertJsonPath('ready_rewards.0.stamps', 3);
        $this->stampOrders($after, 3, startDay: 3)
            ->assertJsonPath('card.status', 'completed')
            ->assertJsonPath('ready_rewards.1', ['id' => $minuman->id, 'stamps' => 6, 'label' => 'Minuman gratis', 'count' => 1, 'promo_menu_item_id' => null]);

        // Each card's reward goes by the stamp it is on for that card.
        $this->api('post', '/api/pos/redemptions', ['phone' => $before, 'reward_id' => $rotiKukus->id])
            ->assertCreated()
            ->assertJsonPath('redeemed.reward_stamps', 5);
        $this->api('post', '/api/pos/redemptions', ['phone' => $after, 'reward_id' => $rotiKukus->id])
            ->assertCreated()
            ->assertJsonPath('redeemed.reward_stamps', 3);
        $this->api('post', '/api/pos/redemptions', ['phone' => $after, 'reward_id' => $minuman->id])->assertCreated();
        $this->assertSame(
            'redeemed',
            LoyaltyCard::query()->whereRelation('customer', 'phone_number', '6280000000308')->sole()->status->value,
        );
    }

    public function test_a_reward_never_handed_over_can_be_deleted(): void
    {
        // Room for one more past stamp ke-10.
        $this->api('put', '/api/pos/program', ['stamps_per_card' => 12])->assertOk();
        $this->api('post', '/api/pos/rewards', ['stamps' => 3, 'label' => 'Snack gratis', 'kind' => 'other'])->assertCreated();
        $snack = LoyaltyReward::query()->where('stamps_required', 3)->sole();
        $rotiKukus = LoyaltyReward::query()->where('stamps_required', 5)->sole();

        $phone = '080000000309';
        $this->stampOrders($phone, 5);
        $this->api('post', '/api/pos/redemptions', ['phone' => $phone, 'reward_id' => $rotiKukus->id])->assertCreated();

        $this->api('get', '/api/pos/program')
            ->assertJsonPath('rewards.0.deletable', true)
            ->assertJsonPath('rewards.1.deletable', false);
        $this->api('delete', "/api/pos/rewards/{$rotiKukus->id}")
            ->assertUnprocessable()
            ->assertJson(['reason' => 'reward_in_use', 'message' => 'Roti Kukus gratis sudah pernah ditukar, jadi tidak bisa dihapus. Matikan saja.']);
        $this->api('delete', "/api/pos/rewards/{$snack->id}")
            ->assertOk()
            ->assertJsonCount(2, 'rewards');

        $this->assertModelMissing($snack);
        $this->assertModelExists($rotiKukus);
        // Gone from the cards that had it, too.
        $this->api('get', "/api/pos/customers/{$phone}")->assertJsonPath('ready_rewards', []);
    }

    public function test_switched_off_no_order_earns_a_stamp_and_no_reward_is_handed_over(): void
    {
        $phone = '080000000301';
        $this->stampOrders($phone, 5);

        $this->api('put', '/api/pos/program', ['active' => false])->assertOk()->assertJson(['active' => false]);

        $this->api('post', '/api/pos/stamps', ['order_id' => $this->posOrder(['customer_phone' => $phone])])
            ->assertUnprocessable()
            ->assertJson(['reason' => 'program_inactive', 'message' => 'Program Stamp Card sedang tidak aktif.']);
        $this->api('get', "/api/pos/customers/{$phone}")
            ->assertJson(['program_active' => false, 'ready_rewards' => [], 'card' => ['stamps' => 5]]);
        $this->api('get', '/api/pos/customers/080000000399')
            ->assertJson(['registered' => false, 'program_active' => false]);
        $this->api('post', '/api/pos/redemptions', ['phone' => $phone, 'reward_stamps' => 5])
            ->assertUnprocessable()
            ->assertJson(['reason' => 'program_inactive']);

        // The stamps stay: switched back on, the reward is ready again.
        $this->api('put', '/api/pos/program', ['active' => true])->assertOk()->assertJson(['active' => true]);
        $this->api('get', "/api/pos/customers/{$phone}")
            ->assertJson(['program_active' => true, 'ready_rewards' => [['stamps' => 5, 'count' => 1]]]);
    }

    public function test_switched_back_on_only_orders_from_then_on_count(): void
    {
        $phone = '080000000302';
        $this->api('put', '/api/pos/program', ['active' => false]);
        $whileOff = $this->posOrder(['customer_phone' => $phone, 'order_date' => now()->subMinutes(5)]);

        $this->api('put', '/api/pos/program', ['active' => true]);

        $this->api('post', '/api/pos/stamps', ['order_id' => $whileOff])
            ->assertUnprocessable()
            ->assertJson(['reason' => 'before_program']);
        $this->assertDatabaseMissing('loyalty_stamps', ['order_id' => $whileOff]);

        $this->api('post', '/api/pos/stamps', [
            'order_id' => $this->posOrder(['customer_phone' => $phone, 'order_date' => now()->addMinute()]),
        ])->assertCreated();
    }

    public function test_a_reward_switched_off_is_neither_ready_nor_next_nor_redeemable(): void
    {
        $phone = '080000000303';
        $this->stampOrders($phone, 5);
        $rotiKukus = LoyaltyReward::query()->where('stamps_required', 5)->sole();

        $this->api('put', "/api/pos/rewards/{$rotiKukus->id}", ['active' => false])
            ->assertOk()
            ->assertJsonPath('rewards.0.active', false);

        $this->api('get', "/api/pos/customers/{$phone}")
            ->assertJson(['ready_rewards' => [], 'next_reward' => ['stamps' => 10, 'label' => 'Minuman gratis']]);
        $this->api('post', '/api/pos/redemptions', ['phone' => $phone, 'reward_stamps' => 5])
            ->assertUnprocessable()
            ->assertJson(['reason' => 'unknown_reward']);
    }

    public function test_every_outlet_links_a_reward_to_a_promo_menu_of_its_own(): void
    {
        $this->outlet('VOKASI', token: self::OTHER_TOKEN);
        $rotiKukus = LoyaltyReward::query()->where('stamps_required', 5)->sole();

        $this->api('put', "/api/pos/rewards/{$rotiKukus->id}", ['promo_menu_item_id' => 160])
            ->assertOk()
            ->assertJsonPath('rewards.0.promo_menu_item_id', 160);
        // Not HQ, but the menu is Vokasi's own to pick.
        $this->apiAs(self::OTHER_TOKEN, 'put', "/api/pos/rewards/{$rotiKukus->id}", ['promo_menu_item_id' => 77])
            ->assertOk()
            ->assertJsonPath('rewards.0.promo_menu_item_id', 77);

        // The cashier's Tukar knows which menu to put in the order, at each outlet.
        $phone = '080000000305';
        $this->stampOrders($phone, 5)
            ->assertJson(['ready_rewards' => [['stamps' => 5, 'promo_menu_item_id' => 160]]]);
        $this->apiAs(self::OTHER_TOKEN, 'get', "/api/pos/customers/{$phone}")
            ->assertJson(['ready_rewards' => [['stamps' => 5, 'promo_menu_item_id' => 77]]]);

        $this->api('put', "/api/pos/rewards/{$rotiKukus->id}", ['promo_menu_item_id' => null])
            ->assertOk()
            ->assertJsonPath('rewards.0.promo_menu_item_id', null);
        $this->apiAs(self::OTHER_TOKEN, 'get', '/api/pos/program')->assertJsonPath('rewards.0.promo_menu_item_id', 77);
    }

    public function test_no_reward_is_added_once_the_last_stamp_has_one(): void
    {
        // Stamp ke-10 of 10 has a reward (setUp): the card is full.
        $this->assertTrue(LoyaltyReward::query()->where('stamps_required', 10)->exists());
        $this->api('post', '/api/pos/rewards', ['stamps' => 3, 'label' => 'Snack gratis'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stamps' => 'Kartu sudah penuh: stamp ke-10 sudah ada hadiahnya.']);
        $this->assertFalse(LoyaltyReward::query()->where('stamps_required', 3)->exists());

        // With room past it (12 per card), one is added again.
        $this->api('put', '/api/pos/program', ['stamps_per_card' => 12])->assertOk();
        $this->api('post', '/api/pos/rewards', ['stamps' => 3, 'label' => 'Snack gratis'])->assertCreated();
        $this->api('post', '/api/pos/rewards', ['stamps' => 12, 'label' => 'Kopi gratis'])->assertCreated();
        $this->api('post', '/api/pos/rewards', ['stamps' => 7, 'label' => 'Lagi'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stamps' => 'Kartu sudah penuh: stamp ke-12 sudah ada hadiahnya.']);
    }

    public function test_a_switched_off_reward_gives_its_stamp_to_a_new_one_and_keeps_its_history(): void
    {
        $before = '080000000312';
        $this->stampOrders($before, 5);
        $rotiKukus = LoyaltyReward::query()->where('stamps_required', 5)->sole();
        $minuman = LoyaltyReward::query()->where('stamps_required', 10)->sole();
        $this->api('post', '/api/pos/redemptions', ['phone' => $before, 'reward_id' => $rotiKukus->id])->assertCreated();

        // Both switched off: they keep their stamps, the card is no longer full.
        $this->api('put', "/api/pos/rewards/{$rotiKukus->id}", ['active' => false])->assertOk();
        $this->api('put', "/api/pos/rewards/{$minuman->id}", ['active' => false])
            ->assertOk()
            ->assertJsonPath('rewards.1', fn (array $reward) => $reward['stamps'] === 10 && $reward['active'] === false);

        // New rewards on their stamps: the switched-off ones leave the card.
        $this->api('post', '/api/pos/rewards', ['stamps' => 5, 'label' => 'Es Teh gratis'])->assertCreated();
        $this->api('post', '/api/pos/rewards', ['stamps' => 10, 'label' => 'Kopi gratis'])
            ->assertCreated()
            ->assertJsonPath('rewards', fn (array $rewards) => collect($rewards)
                ->map(fn (array $reward) => [$reward['label'], $reward['stamps'], $reward['active'], $reward['deletable']])
                ->all() === [
                    ['Es Teh gratis', 5, true, true],
                    ['Kopi gratis', 10, true, true],
                    ['Roti Kukus gratis', null, false, false],
                    ['Minuman gratis', null, false, true],
                ]);
        $this->assertNull($rotiKukus->refresh()->stamps_required);

        // The card that had it still says where it was claimed.
        $this->api('get', '/api/pos/redemptions?q=080000000312')
            ->assertJsonPath('data.0.reward', ['id' => $rotiKukus->id, 'stamps' => 5, 'label' => 'Roti Kukus gratis']);
        // A card started now gets the new one.
        $this->stampOrders('080000000313', 5)->assertJson(['ready_rewards' => [['stamps' => 5, 'label' => 'Es Teh gratis']]]);

        // Back on: a free stamp, on a card with room.
        $this->api('put', "/api/pos/rewards/{$rotiKukus->id}", ['active' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stamps' => 'Pilih stamp untuk hadiah ini.']);
        $this->api('put', "/api/pos/rewards/{$rotiKukus->id}", ['active' => true, 'stamps' => 5])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stamps' => 'Sudah ada hadiah untuk stamp ke-5.']);
        $this->api('put', "/api/pos/rewards/{$rotiKukus->id}", ['active' => true, 'stamps' => 3])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stamps' => 'Kartu sudah penuh: stamp ke-10 sudah ada hadiahnya.']);
        $this->api('put', '/api/pos/program', ['stamps_per_card' => 12])->assertOk();
        $this->api('put', "/api/pos/rewards/{$rotiKukus->id}", ['active' => true, 'stamps' => 3])
            ->assertOk()
            ->assertJsonPath('rewards.0', fn (array $reward) => $reward['label'] === 'Roti Kukus gratis'
                && $reward['stamps'] === 3 && $reward['active'] === true);
    }

    public function test_a_shorter_card_leaves_out_the_switched_off_rewards_past_it(): void
    {
        $minuman = LoyaltyReward::query()->where('stamps_required', 10)->sole();
        $this->api('put', "/api/pos/rewards/{$minuman->id}", ['active' => false])->assertOk();

        $this->api('put', '/api/pos/program', ['stamps_per_card' => 8])
            ->assertOk()
            ->assertJsonPath('rules.stamps_per_card', 8)
            ->assertJsonPath('rewards.1', fn (array $reward) => $reward['label'] === 'Minuman gratis' && $reward['stamps'] === null);
    }

    public function test_a_reward_is_added_and_renamed_from_the_pos(): void
    {
        // Room for one: the card's last stamp (10) free.
        LoyaltyReward::query()->where('stamps_required', 10)->update(['stamps_required' => 9]);

        $this->api('post', '/api/pos/rewards', ['stamps' => 3, 'label' => 'Snack gratis', 'short' => 'Snack'])
            ->assertCreated()
            ->assertJsonPath('rewards.0', fn (array $reward) => $reward['stamps'] === 3
                && $reward['label'] === 'Snack gratis' && $reward['active'] === true && $reward['kind'] === 'other');

        $this->api('post', '/api/pos/rewards', ['stamps' => 5, 'label' => 'Lagi'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stamps' => 'Sudah ada hadiah untuk stamp ke-5.']);
        $this->api('post', '/api/pos/rewards', ['stamps' => 11, 'label' => 'Terlalu jauh'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stamps');

        $snack = LoyaltyReward::query()->where('stamps_required', 3)->sole();
        $this->api('put', "/api/pos/rewards/{$snack->id}", ['label' => 'Roti gratis', 'short' => 'Roti', 'kind' => 'bun'])
            ->assertOk()
            ->assertJsonPath('rewards.0.label', 'Roti gratis')
            ->assertJsonPath('rewards.0.kind', 'bun');
        $this->api('put', "/api/pos/rewards/{$snack->id}", ['stamps' => 9])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stamps' => 'Sudah ada hadiah untuk stamp ke-9.']);

        // A new card at stamp 3 now has it ready.
        $phone = '080000000304';
        $this->stampOrders($phone, 3)->assertJson(['ready_rewards' => [['stamps' => 3, 'label' => 'Roti gratis']]]);
    }

    public function test_the_history_lists_the_rewards_handed_over_newest_first(): void
    {
        $this->getJson('/api/pos/redemptions')->assertUnauthorized();

        $phone = '080000000311';
        $this->outlet('VOKASI', token: self::OTHER_TOKEN);
        $this->stampOrders($phone, 10);
        $orderId = $this->posOrder(['customer_phone' => $phone]);
        $orderCode = $this->orders[$orderId]['order_code'];
        $this->api('post', '/api/pos/redemptions', [
            'phone' => $phone,
            'reward_stamps' => 5,
            'cashier_id' => 7,
            'cashier_name' => 'fuad',
            'order_id' => $orderId,
            'order_code' => $orderCode,
            'menu_name' => 'Loyalty Minuman (Americano)',
        ])->assertCreated();
        $this->travel(1)->minutes();
        $this->apiAs(self::OTHER_TOKEN, 'post', '/api/pos/redemptions', ['phone' => $phone, 'reward_stamps' => 10])->assertCreated();

        // Typed as the cashier types it; stored as 628...
        $response = $this->api('get', '/api/pos/redemptions?q=0800-0000-0311&per_page=1')->assertOk();

        $response->assertJsonPath('meta', ['page' => 1, 'per_page' => 1, 'total' => 2, 'last_page' => 2])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reward.stamps', 10)
            ->assertJsonPath('data.0.reward.label', 'Minuman gratis')
            ->assertJsonPath('data.0.order', null)
            ->assertJsonPath('data.0.cashier', null)
            ->assertJsonPath('data.0.outlet', ['code' => 'VOKASI', 'name' => 'Outlet Vokasi'])
            ->assertJsonPath('data.0.customer.phone', '6280000000311');

        $this->api('get', '/api/pos/redemptions?q=080000000311&per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data.0.reward.stamps', 5)
            ->assertJsonPath('data.0.reward.label', 'Roti Kukus gratis')
            ->assertJsonPath('data.0.menu_name', 'Loyalty Minuman (Americano)')
            ->assertJsonPath('data.0.order', ['id' => $orderId, 'code' => $orderCode])
            ->assertJsonPath('data.0.cashier', 'fuad')
            ->assertJsonPath('data.0.outlet.code', 'KEMANG');

        // One outlet's only.
        $this->api('get', '/api/pos/redemptions?q=080000000311&outlet=VOKASI')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.reward.label', 'Minuman gratis');

        $code = $response->json('data.0.customer.code');
        $this->api('get', '/api/pos/redemptions?q='.$code)->assertJsonPath('meta.total', 2);
        $this->api('get', '/api/pos/redemptions?q=089999999999')->assertJsonPath('meta.total', 0);
    }

    public function test_the_stamp_history_lists_the_stamps_given_newest_first(): void
    {
        $this->getJson('/api/pos/stamps')->assertUnauthorized();

        $phone = '080000000321';
        $this->outlet('VOKASI', token: self::OTHER_TOKEN);
        $this->stampOrders($phone, 2);
        $orderId = $this->posOrder(['customer_phone' => $phone]);
        $orderCode = $this->orders[$orderId]['order_code'];
        $this->apiAs(self::OTHER_TOKEN, 'post', '/api/pos/stamps', ['order_id' => $orderId, 'cashier_id' => 8, 'cashier_name' => 'Rosyid'])
            ->assertCreated();

        // Typed as the cashier types it; stored as 628...
        $response = $this->api('get', '/api/pos/stamps?q=0800-0000-0321&per_page=2')->assertOk();

        $response->assertJsonPath('meta', ['page' => 1, 'per_page' => 2, 'total' => 3, 'last_page' => 2])
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.stamp_number', 3)
            ->assertJsonPath('data.0.order', ['id' => $orderId, 'code' => $orderCode])
            ->assertJsonPath('data.0.cashier', 'Rosyid')
            ->assertJsonPath('data.0.outlet', ['code' => 'VOKASI', 'name' => 'Outlet Vokasi'])
            ->assertJsonPath('data.0.customer.phone', '6280000000321')
            ->assertJsonPath('data.1.stamp_number', 2)
            ->assertJsonPath('data.1.cashier', null)
            ->assertJsonPath('data.1.outlet.code', 'KEMANG');
        $this->assertMatchesRegularExpression('/^\d{8}$/', $response->json('data.0.card_number'));

        $this->api('get', '/api/pos/stamps?q=080000000321&outlet=KEMANG')->assertJsonPath('meta.total', 2);

        $code = $response->json('data.0.customer.code');
        $this->api('get', '/api/pos/stamps?q='.$code)->assertJsonPath('meta.total', 3);
        $this->api('get', '/api/pos/stamps?q=089999999999')->assertJsonPath('meta.total', 0);
    }

    public function test_the_member_list_shows_every_stamp_each_member_has_earned(): void
    {
        $this->travelTo('2024-11-25 10:00:00');
        $this->getJson('/api/pos/members')->assertUnauthorized();

        $this->stampOrders('080000000331', 10);
        $this->api('post', '/api/pos/redemptions', ['phone' => '080000000331', 'reward_stamps' => 5])->assertCreated();
        $this->api('post', '/api/pos/redemptions', ['phone' => '080000000331', 'reward_stamps' => 10])->assertCreated();
        // Bought after the full card was handed over: a new card.
        foreach ([1, 2] as $purchase) {
            $this->travel(1)->days();
            $this->api('post', '/api/pos/stamps', ['order_id' => $this->posOrder(['customer_phone' => '080000000331'])])->assertCreated();
        }
        $this->stampOrders('080000000332', 3);

        // Typed as the cashier types it; stored as 628...; most stamps first.
        $response = $this->api('get', '/api/pos/members?q=08000000033')->assertOk();

        $response->assertJsonPath('meta', ['page' => 1, 'per_page' => 20, 'total' => 2, 'last_page' => 1])
            ->assertJsonPath('data.0.customer.phone', '6280000000331')
            ->assertJsonPath('data.0.total_stamps', 12)
            ->assertJsonPath('data.0.cards', 2)
            ->assertJsonCount(1, 'data.0.card_history')
            ->assertJsonPath('data.0.card_history.0.number', now()->format('ym').'0001')
            ->assertJsonPath('data.0.card_history.0.status', 'redeemed')
            ->assertJsonPath('data.0.card_history.0.stamps', 10)
            ->assertJsonCount(2, 'data.0.card_history.0.redemptions')
            ->assertJsonPath('data.0.card.stamps', 2)
            ->assertJsonPath('data.0.card.status', 'active')
            ->assertJsonPath('data.0.rewards_redeemed', 2)
            ->assertJsonPath('data.0.rewards_ready', 0)
            ->assertJsonPath('data.1.customer.phone', '6280000000332')
            ->assertJsonPath('data.1.total_stamps', 3)
            ->assertJsonPath('data.1.card_history', [])
            // Issued after the first member's two cards: the third of the month.
            ->assertJsonPath('data.1.card.number', now()->format('ym').'0003')
            ->assertJsonPath('data.1.card.stamps', 3)
            ->assertJsonPath('data.1.card.slots', 10)
            ->assertJsonPath('data.1.card.status', 'active')
            ->assertJsonPath('data.1.rewards_redeemed', 0)
            ->assertJsonPath('data.1.rewards_ready', 0);
        $this->assertSame(now()->format('ym').'0002', $response->json('data.0.card.number'));
        // Valid until 3 months after its first stamp (end of that day).
        $this->assertSame(
            now()->addMonthsNoOverflow(3)->endOfDay()->toIso8601String(),
            $response->json('data.1.card.expires_at'),
        );
        $this->assertNotNull($response->json('data.0.last_stamp_at'));

        $this->api('get', '/api/pos/members?q='.$response->json('data.1.customer.code'))
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.total_stamps', 3);
        $this->api('get', '/api/pos/members?q=08000000033&per_page=1&page=2')
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.0.customer.phone', '6280000000332');
        $this->api('get', '/api/pos/members?q=089999999999')->assertJsonPath('meta.total', 0);
    }

    public function test_a_member_pin_is_reset_to_the_last_four_digits_of_the_number(): void
    {
        $this->stampOrders('080000000341', 1);
        $customer = LoyaltyCustomer::query()->where('phone_number', '6280000000341')->firstOrFail();
        $this->api('get', '/api/pos/members?q=080000000341')->assertJsonPath('data.0.own_pin', false);

        $customer->changePin('2468');
        RateLimiter::hit($customer->pinAttemptsKey(), 900);
        $this->api('get', '/api/pos/members?q=080000000341')->assertJsonPath('data.0.own_pin', true);

        $this->flushHeaders()->postJson("/api/pos/members/{$customer->id}/reset-pin")->assertUnauthorized();
        $this->assertFalse($customer->refresh()->hasDefaultPin());
        $this->api('post', "/api/pos/members/{$customer->id}/reset-pin")
            ->assertOk()
            ->assertExactJson(['id' => $customer->id, 'own_pin' => false]);

        $customer->refresh();
        $this->assertTrue($customer->hasDefaultPin());
        $this->assertTrue($customer->checkPin('0341'));
        $this->assertFalse($customer->checkPin('2468'));
        // Locked out by wrong PINs before: free to try again.
        $this->assertSame(0, RateLimiter::attempts($customer->pinAttemptsKey()));
        $this->api('get', '/api/pos/members?q=080000000341')->assertJsonPath('data.0.own_pin', false);

        $this->api('post', '/api/pos/members/999999999/reset-pin')->assertNotFound();
    }

    private function api(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->apiAs(self::TOKEN, $method, $uri, $data);
    }

    /**
     * Stamps $count orders of $phone, each on a day of its own; returns the last response.
     */
    private function stampOrders(string $phone, int $count, int $startDay = 0): TestResponse
    {
        $response = null;
        for ($i = 0; $i < $count; $i++) {
            $response = $this->api('post', '/api/pos/stamps', [
                'order_id' => $this->posOrder([
                    'customer_phone' => $phone,
                    'order_date' => now()->subDays(100)->addDays($startDay + $i),
                ]),
            ])->assertCreated();
        }

        return $response;
    }
}
