<?php

namespace Tests\Feature;

use App\Enums\LoyaltyCardStatus;
use App\Models\LoyaltyCustomer;
use App\Services\Loyalty\LoyaltyCustomerSummary;
use App\Services\Loyalty\LoyaltyRegistrationService;
use Database\Seeders\LoyaltyCardHistorySeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use RuntimeException;
use Tests\Concerns\CreatesLoyaltyOutlets;
use Tests\TestCase;

class LoyaltyCardHistorySeederTest extends TestCase
{
    use CreatesLoyaltyOutlets;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outlet();
    }

    public function test_existing_customer_keeps_their_current_card_and_can_view_both_past_cards_after_seeding_twice(): void
    {
        $phone = '0800-0000-0971';
        $member = app(LoyaltyRegistrationService::class)->registerOrRetrieve($phone, 'Member Lama');
        $customer = $member->customer;
        $customer->changePin('1379');
        $active = $member->card;
        $stamp = $active->stamps()->create(['loyalty_outlet_id' => $this->outlet()->id, 'stamp_number' => 1, 'stamped_at' => now()->subDay()]);
        $active->update(['total_stamps' => 1]);
        $seeder = app(LoyaltyCardHistorySeeder::class);
        $seeder->run($phone);
        $cards = $customer->cards()->oldest('created_at')->withCount('stamps')->get();

        $seeder->run($phone);

        $this->assertSame($cards->modelKeys(), $customer->cards()->oldest('created_at')->pluck('id')->all());
        $this->assertSame([3, 10, 1], $cards->pluck('stamps_count')->all());
        [$expired, $redeemed] = $cards->all();
        $this->assertTrue($expired->expires_at->isPast());
        $this->assertTrue($customer->activeCard()->sole()->is($active));
        $this->assertTrue($active->stamps()->sole()->is($stamp));
        $this->assertSame(1, $active->refresh()->total_stamps);
        $this->assertSame([5, 10], $redeemed->redemptions()->with('reward')->orderBy('redeemed_at')
            ->get()->pluck('reward.stamps_required')->all());

        $this->assertTrue($customer->refresh()->checkPin('1379'));
        $this->assertSame('Member Lama', $customer->customer_name);
        $this->withSession(['loyalty.verified_customer_code' => $customer->customer_code])
            ->get(route('verify.success', $customer->customer_code))->assertOk()
            ->assertSeeTextInOrder(['1 / 3', $active->card_number]);
        $this->get(route('verify.success', ['customerCode' => $customer->customer_code, 'kartu' => $redeemed->card_number]))
            ->assertSeeTextInOrder(['2 / 3', $redeemed->card_number, 'Semua hadiah ditukar']);
        $this->get(route('verify.success', ['customerCode' => $customer->customer_code, 'kartu' => $expired->card_number]))
            ->assertSeeTextInOrder(['3 / 3', $expired->card_number, 'Kartu kedaluwarsa']);
    }

    public function test_backfilling_a_redeemed_card_keeps_the_existing_expired_card_as_the_latest(): void
    {
        $phone = '0800-0000-0972';
        $member = app(LoyaltyRegistrationService::class)->registerOrRetrieve($phone);
        $member->card->update(['status' => LoyaltyCardStatus::Expired]);

        app(LoyaltyCardHistorySeeder::class)->run($phone);

        $this->assertSame(2, $member->customer->cards()->count());
        $summary = LoyaltyCustomerSummary::toArray($member->customer);
        $this->assertSame($member->card->card_number, $summary['card']['number']);
        $this->assertSame(['expired', 'redeemed'], LoyaltyCustomerSummary::cardHistory($member->customer)->pluck('status')->all());
    }

    public function test_an_unknown_number_is_not_registered(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Nomor belum terdaftar sebagai member.');

        try {
            app(LoyaltyCardHistorySeeder::class)->run('0800-0000-0973');
        } finally {
            $this->assertFalse(LoyaltyCustomer::query()->where('phone_number', '6280000000973')->exists());
        }
    }
}
