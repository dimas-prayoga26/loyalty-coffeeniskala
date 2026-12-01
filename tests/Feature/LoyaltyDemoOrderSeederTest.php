<?php

namespace Tests\Feature;

use App\Models\LoyaltyCard;
use App\Models\LoyaltyRedemption;
use App\Models\LoyaltyReward;
use App\Models\LoyaltyStamp;
use App\Services\Loyalty\LoyaltyRegistrationService;
use Database\Seeders\LoyaltyDemoOrderSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The local demo notas. Runs on pos_live_raw, rolled back.
 */
class LoyaltyDemoOrderSeederTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = '0800-0000-0981';

    private const POS_PHONE = '080000000981';

    public function test_demo_stamps_and_rewards_get_the_pos_orders_they_came_from_once_however_often_it_runs(): void
    {
        $card = $this->memberCard();
        $first = $this->stamp($card, 1, '2020-01-06 10:00:00');
        $second = $this->stamp($card, 2, '2020-01-07 10:00:00');
        $promoId = $this->promoMenuWithChoice('Roti Kukus Uji', 12000);
        $reward = LoyaltyReward::query()->where('stamps_required', 5)->sole();
        $reward->update(['promo_menu_item_id' => $promoId]);
        $redemption = $this->redemption($card, $reward, '2020-01-07 11:00:00');
        $cashierIds = DB::table('users')->where('role', 'Cashier')->pluck('id')->all();

        $this->seed(LoyaltyDemoOrderSeeder::class);
        $this->seed(LoyaltyDemoOrderSeeder::class);

        $this->assertSame(3, DB::table('orders')->where('customer_phone', self::POS_PHONE)->count());

        foreach ([[$first, '2001-0001', '2020-01-06 10:00:00'], [$second, '2001-0002', '2020-01-07 10:00:00']] as [$stamp, $code, $at]) {
            $stamp->refresh();
            $order = DB::table('orders')->find($stamp->order_id);
            $this->assertSame($code, $stamp->order_code);
            $this->assertSame($code, $order->order_code);
            $this->assertSame([self::POS_PHONE, 'Member Nota', 'Offline', $at, LoyaltyDemoOrderSeeder::NOTE],
                [$order->customer_phone, $order->customer_name, $order->order_type, $order->order_date, $order->note]);
            $this->assertGreaterThanOrEqual(25000, (float) $order->total_with_tax);
            $this->assertSame((float) $order->total, (float) DB::table('order_items')->where('order_id', $order->id)->sum('price'));
            $this->assertContains($stamp->created_by, $cashierIds);
        }

        $redemption->refresh();
        $order = DB::table('orders')->find($redemption->order_id);
        $this->assertSame(['2001-0003', '2020-01-07 11:00:00', 0.0], [$order->order_code, $order->order_date, (float) $order->total_with_tax]);
        $line = DB::table('order_items')->where('order_id', $order->id)->sole();
        $this->assertSame([$promoId, 'Promo Uji 5 stamp', $reward->reward_name, 0.0, 100.0, 12000.0],
            [$line->menu_item_id, $line->name, $line->variant, (float) $line->price, (float) $line->discount_percent, (float) $line->discount_amount]);
        $this->assertSame('Roti Kukus Uji', DB::table('order_item_bundle_choices')->where('order_item_id', $line->id)->sole()->menu_item_name);
        $this->assertSame([$promoId, 'Promo Uji 5 stamp (Roti Kukus Uji)'], [$redemption->menu_item_id, $redemption->menu_name]);
        $this->assertContains($redemption->redeemed_by, $cashierIds);
    }

    public function test_a_reward_without_a_promo_menu_goes_out_as_a_free_line_named_after_it(): void
    {
        $card = $this->memberCard();
        $reward = LoyaltyReward::query()->where('stamps_required', 5)->sole();
        $reward->update(['promo_menu_item_id' => null]);
        $redemption = $this->redemption($card, $reward, '2020-01-07 11:00:00');

        $this->seed(LoyaltyDemoOrderSeeder::class);

        $redemption->refresh();
        $line = DB::table('order_items')->where('order_id', $redemption->order_id)->sole();
        $this->assertSame([null, $reward->reward_name, 0.0], [$line->menu_item_id, $line->name, (float) $line->price]);
        $this->assertSame([null, $reward->reward_name], [$redemption->menu_item_id, $redemption->menu_name]);
        $this->assertSame(0, DB::table('order_item_bundle_choices')->where('order_item_id', $line->id)->count());
    }

    public function test_the_next_run_deletes_the_order_of_a_reward_that_was_deleted(): void
    {
        $card = $this->memberCard();
        $stamp = $this->stamp($card, 1, '2020-01-06 10:00:00');
        $redemption = $this->redemption($card, LoyaltyReward::query()->where('stamps_required', 5)->sole(), '2020-01-06 11:00:00');
        $this->seed(LoyaltyDemoOrderSeeder::class);
        $claimOrderId = $redemption->refresh()->order_id;
        $redemption->delete();

        $this->seed(LoyaltyDemoOrderSeeder::class);

        $this->assertDatabaseMissing('orders', ['id' => $claimOrderId]);
        $this->assertDatabaseMissing('order_items', ['order_id' => $claimOrderId]);
        $this->assertDatabaseHas('orders', ['id' => $stamp->refresh()->order_id]);
        $this->assertSame(1, DB::table('orders')->where('customer_phone', self::POS_PHONE)->count());
    }

    private function memberCard(): LoyaltyCard
    {
        return app(LoyaltyRegistrationService::class)->registerOrRetrieve(self::PHONE, 'Member Nota')->card;
    }

    /**
     * A demo stamp: no POS order, like the other demo seeders write them.
     */
    private function stamp(LoyaltyCard $card, int $number, string $at): LoyaltyStamp
    {
        return $card->stamps()->forceCreate(['stamp_number' => $number, 'stamped_at' => $at]);
    }

    private function redemption(LoyaltyCard $card, LoyaltyReward $reward, string $at): LoyaltyRedemption
    {
        return $card->redemptions()->forceCreate([
            'loyalty_customer_id' => $card->loyalty_customer_id,
            'reward_id' => $reward->id,
            'redeemed_at' => $at,
        ]);
    }

    /**
     * A Kategori Promo menu whose one choice is $choiceName.
     */
    private function promoMenuWithChoice(string $choiceName, int $choicePrice): int
    {
        $promoCategoryId = DB::table('categories')->insertGetId(['name' => 'Promo Uji '.uniqid('', true), 'is_bundle' => true]);
        $promoId = DB::table('menu_items')->insertGetId(['category_id' => $promoCategoryId, 'name' => 'Promo Uji 5 stamp']);
        $choiceCategoryId = DB::table('categories')->insertGetId(['name' => 'Uji '.uniqid('', true)]);
        $choiceId = DB::table('menu_items')->insertGetId(['category_id' => $choiceCategoryId, 'name' => $choiceName]);
        DB::table('menu_item_prices')->insert(['menu_item_id' => $choiceId, 'regular_price' => $choicePrice]);
        $choiceSetId = DB::table('menu_item_bundle_choices')->insertGetId(['bundle_menu_item_id' => $promoId, 'category_id' => $choiceCategoryId]);
        DB::table('menu_item_bundle_choice_menus')->insert(['bundle_choice_id' => $choiceSetId, 'menu_item_id' => $choiceId]);

        return $promoId;
    }
}
