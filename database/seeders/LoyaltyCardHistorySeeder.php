<?php

namespace Database\Seeders;

use App\Enums\LoyaltyCardStatus;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyCustomer;
use App\Models\LoyaltyOutlet;
use App\Services\Loyalty\StampCardProgram;
use App\Support\WhatsAppNumber;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LoyaltyCardHistorySeeder extends Seeder
{
    public const PHONE = '1234567890';

    public function run(string $phone = self::PHONE): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->error('Seeder demo ini hanya untuk lokal.');

            return;
        }

        $number = WhatsAppNumber::normalize($phone);
        $outlet = LoyaltyOutlet::hq() ?? throw new RuntimeException('Belum ada outlet pusat: buat dulu dengan php artisan loyalty:outlet.');
        DB::transaction(function () use ($number, $outlet): void {
            $customer = LoyaltyCustomer::query()->where('phone_number', $number)->lockForUpdate()->first();
            if ($customer === null) {
                throw new RuntimeException('Nomor belum terdaftar sebagai member.');
            }

            $statuses = $customer->cards()->pluck('status');
            $slots = StampCardProgram::stampsPerCard();
            $firstVisit = Carbon::parse($customer->stamps()->min('stamped_at') ?? now());
            $firstCard = Carbon::parse($customer->cards()->min('created_at') ?? now());
            $redeemedSince = $firstCard->min($firstVisit)->min(now())->copy()->subDays($slots)->setTime(10, 0);
            if (! $statuses->contains(LoyaltyCardStatus::Expired)) {
                $expiredSince = $redeemedSince->copy()->subMonthsNoOverflow(StampCardProgram::cardValidMonths())->subWeek();
                $this->createCard($customer, $outlet, LoyaltyCardStatus::Expired, min(3, $slots), $expiredSince);
            }
            if ($statuses->contains(LoyaltyCardStatus::Redeemed)) {
                return;
            }

            $rewards = StampCardProgram::rewards()->whereBetween('stamps', [1, $slots]);
            if ($rewards->isEmpty()) {
                throw new RuntimeException('Riwayat penukaran memerlukan hadiah aktif yang bisa ditukar pada kartu.');
            }

            $redeemed = $this->createCard($customer, $outlet, LoyaltyCardStatus::Redeemed, $slots, $redeemedSince);
            foreach ($rewards as $reward) {
                $redeemedAt = $redeemedSince->copy()->addDays($reward['stamps'] - 1)->addHour();
                $redeemed->redemptions()->forceCreate([
                    'loyalty_customer_id' => $customer->id,
                    'reward_id' => $reward['id'],
                    'loyalty_outlet_id' => $outlet->id,
                    'redeemed_at' => $redeemedAt,
                    'created_at' => $redeemedAt,
                    'updated_at' => $redeemedAt,
                ]);
            }
        }, 3);

        $this->command?->info("Riwayat kartu kedaluwarsa dan kartu yang sudah ditukar tersedia untuk member {$phone}.");
    }

    private function createCard(LoyaltyCustomer $customer, LoyaltyOutlet $outlet, LoyaltyCardStatus $status, int $stamps, Carbon $firstStampAt): LoyaltyCard
    {
        $card = $customer->cards()->make([
            'card_number' => LoyaltyCard::nextCardNumber($firstStampAt),
            'status' => $status,
            'total_stamps' => $stamps,
        ]);
        $card->created_at = $firstStampAt;
        $card->startRules($firstStampAt);
        $card->save();

        for ($number = 1; $number <= $stamps; $number++) {
            $stampedAt = $firstStampAt->copy()->addDays($number - 1);
            $card->stamps()->forceCreate([
                'loyalty_outlet_id' => $outlet->id,
                'stamp_number' => $number,
                'stamped_at' => $stampedAt,
                'created_at' => $stampedAt,
                'updated_at' => $stampedAt,
            ]);
        }

        return $card;
    }
}
