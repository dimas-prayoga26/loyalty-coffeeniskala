<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The people who sign in to the loyalty dashboard (/admin): the outlets
 * whose POS may call /api/pos/* and the activity log. Added with
 * php artisan loyalty:admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_admins', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_admins');
    }
};
