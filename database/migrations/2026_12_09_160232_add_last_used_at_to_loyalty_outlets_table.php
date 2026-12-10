<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the outlet's POS last called /api/pos/* with its token (Dashboard →
 * Outlet: Terhubung / Belum terhubung). Null: the token it has now was
 * never used, e.g. not put in that POS yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_outlets', function (Blueprint $table) {
            $table->timestamp('token_last_used_at')->nullable()->after('api_token_hash');
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_outlets', function (Blueprint $table) {
            $table->dropColumn('token_last_used_at');
        });
    }
};
