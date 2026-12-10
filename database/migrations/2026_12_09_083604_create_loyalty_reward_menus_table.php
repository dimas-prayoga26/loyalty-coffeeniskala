<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The POS menu Tukar gives for a reward is now per outlet: every outlet
 * has menus of its own (menu_item_id is that outlet's menu_items.id, no
 * key). loyalty_rewards.promo_menu_item_id becomes the first outlet's row.
 *
 * kind: what the reward is, for the card's pictures: bun (roti kukus),
 * drink, or other. Set from the name for the rewards there are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_reward_menus', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loyalty_reward_id')->constrained('loyalty_rewards')->cascadeOnDelete();
            $table->foreignId('loyalty_outlet_id')->constrained('loyalty_outlets')->cascadeOnDelete();
            $table->unsignedInteger('menu_item_id');
            $table->timestamps();

            $table->unique(['loyalty_reward_id', 'loyalty_outlet_id']);
        });

        Schema::table('loyalty_rewards', function (Blueprint $table) {
            $table->string('kind', 20)->default('other')->after('short_name');
        });

        $outletId = DB::table('loyalty_outlets')->where('is_hq', true)->orderBy('id')->value('id');

        foreach (DB::table('loyalty_rewards')->get() as $reward) {
            DB::table('loyalty_rewards')->where('id', $reward->id)->update([
                'kind' => $this->kindOf($reward->reward_name.' '.$reward->short_name),
            ]);

            if ($outletId !== null && $reward->promo_menu_item_id !== null) {
                DB::table('loyalty_reward_menus')->insert([
                    'loyalty_reward_id' => $reward->id,
                    'loyalty_outlet_id' => $outletId,
                    'menu_item_id' => $reward->promo_menu_item_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $menuKey = collect(Schema::getForeignKeys('loyalty_rewards'))
            ->first(fn (array $key) => $key['columns'] === ['promo_menu_item_id']);

        Schema::table('loyalty_rewards', function (Blueprint $table) use ($menuKey) {
            if ($menuKey !== null) {
                $table->dropForeign($menuKey['name']);
            }
            $table->dropColumn('promo_menu_item_id');
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_rewards', function (Blueprint $table) {
            $table->unsignedInteger('promo_menu_item_id')->nullable()->after('short_name');
        });

        $outletId = DB::table('loyalty_outlets')->where('is_hq', true)->orderBy('id')->value('id');
        foreach (DB::table('loyalty_reward_menus')->where('loyalty_outlet_id', $outletId)->get() as $menu) {
            DB::table('loyalty_rewards')->where('id', $menu->loyalty_reward_id)->update(['promo_menu_item_id' => $menu->menu_item_id]);
        }

        Schema::table('loyalty_rewards', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
        Schema::dropIfExists('loyalty_reward_menus');
    }

    private function kindOf(string $name): string
    {
        $name = Str::lower($name);

        return match (true) {
            Str::contains($name, ['minum', 'kopi', 'coffee', 'latte', 'drink']) => 'drink',
            Str::contains($name, ['roti', 'kue', 'bread', 'bun']) => 'bun',
            default => 'other',
        };
    }
};
