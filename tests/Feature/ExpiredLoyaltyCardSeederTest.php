<?php

namespace Tests\Feature;

use App\Enums\LoyaltyCardStatus;
use App\Models\LoyaltyCustomer;
use Database\Seeders\ExpiredLoyaltyCardSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\CreatesLoyaltyOutlets;
use Tests\TestCase;

/**
 * The local demo of an expired card, its stamps from the HQ outlet.
 * Rolled back.
 */
class ExpiredLoyaltyCardSeederTest extends TestCase
{
    use CreatesLoyaltyOutlets;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outlet();
    }

    public function test_it_seeds_one_expired_card_with_nine_stamps_however_often_it_runs(): void
    {
        $this->seed(ExpiredLoyaltyCardSeeder::class);
        $this->seed(ExpiredLoyaltyCardSeeder::class);

        $customer = LoyaltyCustomer::query()->where('phone_number', '6280012345678')->sole();
        $card = $customer->cards()->sole();

        $this->assertSame('Demo Kedaluwarsa', $customer->customer_name);
        $this->assertTrue($customer->checkPin(ExpiredLoyaltyCardSeeder::PIN));
        $this->assertSame(LoyaltyCardStatus::Expired, $card->status);
        $this->assertSame(9, $card->total_stamps);
        $this->assertSame(9, $card->stamps()->count());
        $this->assertTrue($card->expires_at->isPast());
        $this->assertSame(0, $card->redemptions()->count());
    }
}
