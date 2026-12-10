<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The outlets whose POS calls /api/pos/*. Each has its own Bearer token,
 * kept as its SHA-256 (api_token_hash): the token tells which outlet a
 * stamp or a redemption comes from. is_hq: the outlet whose admins set the
 * stamp card's rules and rewards (Program Promo); the others only read them.
 *
 * Loyalty data from before outlets came from the one POS there was: it
 * goes to a first outlet (config loyalty.default_outlet), HQ, which keeps
 * the token that POS already sends (LOYALTY_POS_API_TOKEN).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_outlets', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 100);
            $table->char('api_token_hash', 64)->nullable()->unique();
            $table->boolean('is_hq')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        if (! DB::table('loyalty_customers')->exists()) {
            return;
        }

        $token = (string) config('loyalty.pos_api_token');

        DB::table('loyalty_outlets')->insert([
            'code' => config('loyalty.default_outlet.code'),
            'name' => config('loyalty.default_outlet.name'),
            'api_token_hash' => $token !== '' ? hash('sha256', $token) : null,
            'is_hq' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_outlets');
    }
};
