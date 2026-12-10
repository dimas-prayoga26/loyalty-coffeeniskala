<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_stamps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loyalty_card_id')
                ->constrained('loyalty_cards')
                ->restrictOnDelete();
            // The POS's orders.id and users.id (INT UNSIGNED). No foreign
            // key: the POS tables are in each outlet's own database.
            // Unique: one POS order can earn at most one stamp, ever.
            $table->unsignedInteger('order_id')->nullable()->unique();
            // Copy of orders.order_code, the trace left if the POS deletes
            // the order.
            $table->string('order_code', 40)->nullable();
            $table->unsignedTinyInteger('stamp_number');
            $table->unsignedInteger('created_by')->nullable();
            $table->dateTime('stamped_at');
            $table->timestamps();

            $table->unique(['loyalty_card_id', 'stamp_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_stamps');
    }
};
