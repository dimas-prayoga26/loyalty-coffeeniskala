<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard → Log aktivitas: who changed what. source: pos (an outlet's POS:
 * the pusat's Stamp Card rules and rewards, a reward's menu, a member's
 * PIN), dashboard (the outlets) or terminal (php artisan loyalty:*).
 * actor_name: the POS user or admin as they were named then. changes:
 * [["Stamp per kartu", "10", "8"], ...]. Stamps and redemptions have their own
 * history and are not logged here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_activity_logs', function (Blueprint $table) {
            $table->id();
            $table->string('source', 20);
            $table->foreignId('loyalty_outlet_id')->nullable()->constrained('loyalty_outlets')->nullOnDelete();
            $table->foreignId('loyalty_admin_id')->nullable()->constrained('loyalty_admins')->nullOnDelete();
            $table->string('actor_name', 100)->nullable();
            $table->string('action', 50)->index();
            $table->string('description');
            $table->json('changes')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_activity_logs');
    }
};
