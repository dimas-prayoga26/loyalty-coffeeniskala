<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The stamp card's rules move from .env into the program, so the HQ POS
 * can change them (Program Promo). The program there is keeps the values
 * it ran with until now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_programs', function (Blueprint $table) {
            $table->unsignedTinyInteger('stamps_per_card')->default(10)->after('is_active');
            $table->unsignedInteger('min_order_total')->default(25000)->after('stamps_per_card');
            $table->unsignedTinyInteger('max_stamps_per_day')->default(1)->after('min_order_total');
            $table->unsignedTinyInteger('card_valid_months')->default(3)->after('max_stamps_per_day');
        });

        DB::table('loyalty_programs')->update([
            'stamps_per_card' => (int) config('loyalty.stamps_per_card'),
            'min_order_total' => (int) config('loyalty.stamp_min_order_total'),
            'max_stamps_per_day' => (int) config('loyalty.max_stamps_per_day'),
            'card_valid_months' => (int) config('loyalty.card_valid_months'),
        ]);
    }

    public function down(): void
    {
        Schema::table('loyalty_programs', function (Blueprint $table) {
            $table->dropColumn(['stamps_per_card', 'min_order_total', 'max_stamps_per_day', 'card_valid_months']);
        });
    }
};
