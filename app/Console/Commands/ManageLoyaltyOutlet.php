<?php

namespace App\Console\Commands;

use App\Models\LoyaltyOutlet;
use App\Services\Loyalty\ActivityLog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The outlets whose POS may call /api/pos/*:
 *
 *     php artisan loyalty:outlet                          list them
 *     php artisan loyalty:outlet VOKASI --name="Vokasi"   add one, print its token
 *     php artisan loyalty:outlet VOKASI --new-token       a new token (the old one stops)
 *     php artisan loyalty:outlet KEMANG --hq              make it the HQ outlet
 *     php artisan loyalty:outlet VOKASI --deactivate      its POS can't call any more
 *
 * A token is shown once, when it is made; only its hash is kept. It goes in
 * that outlet's POS: Pengaturan → API → Loyalty (API key). There is one HQ
 * outlet: its admins set the stamp card's rules and rewards; the first
 * outlet added becomes HQ.
 */
#[Signature('loyalty:outlet {code? : Kode outlet, mis. KEMANG}
    {--name= : Nama outlet}
    {--hq : Jadikan outlet pusat (pengatur aturan Stamp Card)}
    {--new-token : Buat token API baru, token lama berhenti berlaku}
    {--deactivate : Matikan outlet (POS-nya tidak bisa memanggil API)}
    {--activate : Aktifkan lagi outlet yang dimatikan}')]
#[Description('Daftar, tambah, atau ubah outlet yang memakai Stamp Card (dan token API-nya)')]
class ManageLoyaltyOutlet extends Command
{
    public function handle(): int
    {
        $code = $this->argument('code');

        if ($code === null) {
            $this->listOutlets();

            return self::SUCCESS;
        }

        $code = strtoupper(trim((string) $code));
        if (! preg_match('/^[A-Z0-9_-]{2,20}$/', $code)) {
            $this->error('Kode outlet 2-20 karakter: huruf, angka, - atau _.');

            return self::FAILURE;
        }

        $outlet = LoyaltyOutlet::query()->where('code', $code)->first();
        $created = $outlet === null;
        $token = null;
        $before = $outlet?->only(['name', 'is_active', 'is_hq']);
        $previousHq = LoyaltyOutlet::query()->where('is_hq', true)->where('code', '<>', $code)->value('name');

        DB::transaction(function () use (&$outlet, &$token, $code, $created): void {
            $outlet ??= new LoyaltyOutlet(['code' => $code, 'name' => $code]);

            if (filled($this->option('name'))) {
                $outlet->name = trim((string) $this->option('name'));
            }
            if ($this->option('deactivate')) {
                $outlet->is_active = false;
            }
            if ($this->option('activate')) {
                $outlet->is_active = true;
            }
            if ($this->option('hq') || ($created && ! LoyaltyOutlet::query()->where('is_hq', true)->exists())) {
                LoyaltyOutlet::query()->where('code', '<>', $code)->update(['is_hq' => false]);
                $outlet->is_hq = true;
            }
            $outlet->save();

            if ($created || $this->option('new-token')) {
                $token = $outlet->issueToken();
            }
        });

        if ($created) {
            ActivityLog::outletAdded($outlet);
        } else {
            ActivityLog::outletChanged($outlet, $before, $previousHq);
            if ($token !== null) {
                ActivityLog::outletTokenIssued($outlet);
            }
        }

        $this->info(sprintf(
            '%s %s (%s)%s%s.',
            $created ? 'Outlet ditambahkan:' : 'Outlet diperbarui:',
            $outlet->name,
            $outlet->code,
            $outlet->is_hq ? ', outlet pusat' : '',
            $outlet->is_active ? '' : ', nonaktif',
        ));

        if ($token !== null) {
            $this->newLine();
            $this->line('Token API (hanya ditampilkan sekali, simpan sekarang):');
            $this->line($token);
            $this->newLine();
            $this->line('Isi di POS outlet ini: Pengaturan → API → Loyalty, atau LOYALTY_API_TOKEN di .env pos-backend.');
        }

        return self::SUCCESS;
    }

    private function listOutlets(): void
    {
        $outlets = LoyaltyOutlet::query()->withCount(['stamps', 'redemptions'])->orderBy('id')->get();

        if ($outlets->isEmpty()) {
            $this->warn('Belum ada outlet. Tambah dengan: php artisan loyalty:outlet KODE --name="Nama Outlet"');

            return;
        }

        $this->table(
            ['Kode', 'Nama', 'Pusat', 'Aktif', 'Token', 'Stamp', 'Penukaran'],
            $outlets->map(fn (LoyaltyOutlet $outlet) => [
                $outlet->code,
                $outlet->name,
                $outlet->is_hq ? 'ya' : '',
                $outlet->is_active ? 'ya' : 'tidak',
                $outlet->api_token_hash ? 'ada' : 'belum',
                $outlet->stamps_count,
                $outlet->redemptions_count,
            ])->all(),
        );
    }
}
