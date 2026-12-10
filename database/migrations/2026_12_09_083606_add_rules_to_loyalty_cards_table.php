<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A card keeps the rules it started with (its first stamp): slots (stamps
 * per card) and reward_slots, the stamp each reward is on
 * ([{"id": 1, "stamps": 5}, ...]). Changing the rules in Program Promo then
 * only changes the cards started afterwards. NULL on a card without stamps
 * yet: it follows the program's rules of the day.
 *
 * last_blocked_at replaces last_blocked_order_id: with several outlets an
 * order id says nothing about when the order was placed, its order_date
 * does. A card that had the id gets the moment its last reward went out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_cards', function (Blueprint $table) {
            $table->unsignedTinyInteger('slots')->nullable()->after('total_stamps');
            $table->json('reward_slots')->nullable()->after('slots');
            $table->dateTime('last_blocked_at')->nullable()->after('expires_at');
        });

        $slots = (int) config('loyalty.stamps_per_card');
        $rewardSlots = DB::table('loyalty_rewards')
            ->whereNotNull('stamps_required')
            ->where('stamps_required', '<=', $slots)
            ->orderBy('stamps_required')
            ->get(['id', 'stamps_required'])
            ->map(fn (object $reward) => ['id' => (int) $reward->id, 'stamps' => (int) $reward->stamps_required])
            ->values()
            ->all();

        DB::table('loyalty_cards')->where('total_stamps', '>', 0)->update([
            'slots' => $slots,
            'reward_slots' => json_encode($rewardSlots),
        ]);

        DB::statement('UPDATE loyalty_cards c
            SET c.last_blocked_at = COALESCE(
                (SELECT MAX(r.redeemed_at) FROM loyalty_redemptions r WHERE r.loyalty_card_id = c.id),
                c.updated_at)
            WHERE c.last_blocked_order_id IS NOT NULL');

        Schema::table('loyalty_cards', function (Blueprint $table) {
            $table->dropColumn('last_blocked_order_id');
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_cards', function (Blueprint $table) {
            $table->unsignedBigInteger('last_blocked_order_id')->nullable();
            $table->dropColumn(['slots', 'reward_slots', 'last_blocked_at']);
        });
    }
};
