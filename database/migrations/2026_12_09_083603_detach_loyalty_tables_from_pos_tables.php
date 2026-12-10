<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The loyalty tables leave the POS database: no foreign key points at a
 * POS table any more (orders, users, menu_items live in each outlet's own
 * database). What the app read through them is kept on its own rows:
 *
 * - loyalty_outlet_id on stamps and redemptions: the outlet whose POS sent
 *   them. order_id is that outlet's orders.id, so it is unique per outlet,
 *   not overall: order 100 of one outlet is not order 100 of another.
 * - cashier_name: the cashier's name as the POS sent it (created_by /
 *   redeemed_by stay as that POS's users.id, without a key).
 * - loyalty_redemptions.order_code, as loyalty_stamps already has.
 *
 * Run while the tables are still in the POS database, rows from before
 * get the first outlet (created by the loyalty_outlets migration), and
 * the cashier names and order codes from the POS tables next to them.
 */
return new class extends Migration
{
    /**
     * @var array<string, list<string>>
     */
    private const POS_KEYS = [
        'loyalty_stamps' => ['order_id', 'created_by'],
        'loyalty_redemptions' => ['order_id', 'redeemed_by'],
    ];

    public function up(): void
    {
        foreach (self::POS_KEYS as $table => $columns) {
            $this->dropForeignKeysOn($table, $columns);
        }

        Schema::table('loyalty_stamps', function (Blueprint $table) {
            $table->unsignedBigInteger('loyalty_outlet_id')->nullable()->after('loyalty_card_id');
            $table->string('cashier_name', 100)->nullable()->after('created_by');
        });
        Schema::table('loyalty_redemptions', function (Blueprint $table) {
            $table->unsignedBigInteger('loyalty_outlet_id')->nullable()->after('reward_id');
            $table->string('order_code', 40)->nullable()->after('order_id');
            $table->string('cashier_name', 100)->nullable()->after('redeemed_by');
        });

        $this->backfill();

        Schema::table('loyalty_stamps', function (Blueprint $table) {
            $table->unsignedBigInteger('loyalty_outlet_id')->nullable(false)->change();
            $table->dropUnique(['order_id']);
            $table->unique(['loyalty_outlet_id', 'order_id']);
            $table->foreign('loyalty_outlet_id')->references('id')->on('loyalty_outlets')->restrictOnDelete();
        });
        Schema::table('loyalty_redemptions', function (Blueprint $table) {
            $table->unsignedBigInteger('loyalty_outlet_id')->nullable(false)->change();
            $table->dropIndex(['order_id']);
            $table->index(['loyalty_outlet_id', 'order_id']);
            $table->foreign('loyalty_outlet_id')->references('id')->on('loyalty_outlets')->restrictOnDelete();
        });
    }

    /**
     * Back to one POS: the outlet columns go, the keys to the POS tables do
     * not come back (they would fail outside the POS database).
     */
    public function down(): void
    {
        Schema::table('loyalty_stamps', function (Blueprint $table) {
            $table->dropForeign(['loyalty_outlet_id']);
            $table->dropUnique(['loyalty_outlet_id', 'order_id']);
            $table->unique('order_id');
            $table->dropColumn(['loyalty_outlet_id', 'cashier_name']);
        });
        Schema::table('loyalty_redemptions', function (Blueprint $table) {
            $table->dropForeign(['loyalty_outlet_id']);
            $table->dropIndex(['loyalty_outlet_id', 'order_id']);
            $table->index('order_id');
            $table->dropColumn(['loyalty_outlet_id', 'order_code', 'cashier_name']);
        });
    }

    private function backfill(): void
    {
        $outletId = DB::table('loyalty_outlets')->where('is_hq', true)->orderBy('id')->value('id');
        if ($outletId === null) {
            return;
        }

        DB::table('loyalty_stamps')->update(['loyalty_outlet_id' => $outletId]);
        DB::table('loyalty_redemptions')->update(['loyalty_outlet_id' => $outletId]);

        if (Schema::hasColumns('users', ['id', 'name'])) {
            DB::statement('UPDATE loyalty_stamps s JOIN users u ON u.id = s.created_by SET s.cashier_name = u.name');
            DB::statement('UPDATE loyalty_redemptions r JOIN users u ON u.id = r.redeemed_by SET r.cashier_name = u.name');
        }
        if (Schema::hasColumns('orders', ['id', 'order_code'])) {
            DB::statement('UPDATE loyalty_redemptions r JOIN orders o ON o.id = r.order_id SET r.order_code = o.order_code');
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function dropForeignKeysOn(string $table, array $columns): void
    {
        $keys = collect(Schema::getForeignKeys($table))
            ->filter(fn (array $key) => array_intersect($key['columns'], $columns) !== []);

        if ($keys->isEmpty()) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($keys) {
            foreach ($keys as $key) {
                $blueprint->dropForeign($key['name']);
            }
        });
    }
};
