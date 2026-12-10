<?php

namespace Tests\Feature;

use App\Enums\LoyaltyCardStatus;
use App\Services\Loyalty\LoyaltyRegistrationService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesLoyaltyOutlets;
use Tests\TestCase;

/**
 * The guarantees the database itself enforces. Every write is rolled back.
 */
class LoyaltyDatabaseIntegrityTest extends TestCase
{
    use CreatesLoyaltyOutlets;
    use DatabaseTransactions;

    public function test_an_outlets_order_can_earn_only_one_stamp_and_another_outlet_has_its_own_orders(): void
    {
        $card = app(LoyaltyRegistrationService::class)->registerOrRetrieve('0800-0000-0101')->card;
        $stamp = fn (string $outlet, int $number) => $card->stamps()->create([
            'loyalty_outlet_id' => $this->outlet($outlet)->id,
            'order_id' => 4242,
            'stamp_number' => $number,
            'stamped_at' => now(),
        ]);

        $stamp('KEMANG', 1);
        // Order 4242 of another outlet is another order.
        $stamp('VOKASI', 2);

        $this->expectException(UniqueConstraintViolationException::class);

        $stamp('KEMANG', 3);
    }

    public function test_a_customer_can_hold_only_one_active_card(): void
    {
        $customer = app(LoyaltyRegistrationService::class)->registerOrRetrieve('0800-0000-0102')->customer;

        $this->expectException(UniqueConstraintViolationException::class);

        $customer->cards()->create([
            'card_number' => $customer->customer_code.'-99',
            'status' => LoyaltyCardStatus::Active,
        ]);
    }

    public function test_no_loyalty_table_points_at_a_pos_table(): void
    {
        // The POS tables are in each outlet's own database: a key to one
        // would tie this database to a single POS again.
        $referenced = collect(Schema::getTables())
            ->pluck('name')
            ->filter(fn (string $table) => str_starts_with($table, 'loyalty_'))
            ->flatMap(fn (string $table) => array_column(Schema::getForeignKeys($table), 'foreign_table'))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            ['loyalty_admins', 'loyalty_cards', 'loyalty_customers', 'loyalty_outlets', 'loyalty_rewards'],
            $referenced,
        );
    }
}
