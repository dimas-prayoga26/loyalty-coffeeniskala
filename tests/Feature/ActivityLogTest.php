<?php

namespace Tests\Feature;

use App\Models\LoyaltyActivityLog;
use App\Models\LoyaltyAdmin;
use App\Models\LoyaltyOutlet;
use App\Models\LoyaltyReward;
use App\Services\Loyalty\ActivityLog;
use App\Services\Loyalty\LoyaltyRegistrationService;
use App\Services\Loyalty\StampCardProgram;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CallsPosApi;
use Tests\Concerns\CreatesLoyaltyOutlets;
use Tests\TestCase;

/**
 * Dashboard → Log aktivitas: the pusat's POS changing the Stamp Card, an
 * outlet's reward menu and a member's PIN (with the POS user pos-backend
 * names), the dashboard's outlet changes and the terminal's, each logged
 * once with what it changed. Also whether an outlet's POS is connected
 * (its token used). Rolled back.
 */
class ActivityLogTest extends TestCase
{
    use CallsPosApi;
    use CreatesLoyaltyOutlets;
    use DatabaseTransactions;

    private const TOKEN = 'test-pos-token-log';

    private const BRANCH_TOKEN = 'test-pos-token-log-cabang';

    private int $firstLogId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outlet('KEMANG', hq: true, token: self::TOKEN);
        $this->outlet('VOKASI', hq: false, token: self::BRANCH_TOKEN);
        StampCardProgram::setActive(true);
        StampCardProgram::updateRules([
            'stamps_per_card' => 10,
            'min_order_total' => 100000,
            'max_stamps_per_day' => 1,
            'card_valid_months' => 3,
        ]);
        $this->firstLogId = (int) LoyaltyActivityLog::query()->max('id') + 1;
    }

    public function test_the_pusat_pos_changing_the_stamp_card_is_logged_with_its_user(): void
    {
        $this->pos('put', '/api/pos/program', [
            'active' => false,
            'stamps_per_card' => 12,
            'min_order_total' => 50000,
            'max_stamps_per_day' => 0,
        ])->assertOk();

        $logs = $this->logs();
        $this->assertSame(['stamp_card.switched', 'stamp_card.rules'], $logs->pluck('action')->all());
        $this->assertSame('Stamp Card dimatikan', $logs[0]->description);
        $this->assertSame('Aturan Stamp Card diubah', $logs[1]->description);
        $this->assertSame([
            ['Stamp per kartu', '10', '12'],
            ['Minimal belanja', 'Rp100.000', 'Rp50.000'],
            ['Maksimal stamp per hari', '1', 'Tanpa batas'],
        ], $logs[1]->changes);
        $this->assertSame(LoyaltyActivityLog::SOURCE_POS, $logs[1]->source);
        $this->assertSame('KEMANG', $logs[1]->outlet->code);
        $this->assertSame('Sita Ayu · Kasir', $logs[1]->actor_name);

        // Saved again unchanged: nothing new.
        $this->pos('put', '/api/pos/program', ['stamps_per_card' => 12])->assertOk();
        $this->assertCount(2, $this->logs());
    }

    public function test_a_reward_added_changed_switched_and_deleted_is_logged(): void
    {
        // Room on the card for one more reward.
        StampCardProgram::updateRules(['stamps_per_card' => 12]);
        $this->firstLogId = (int) LoyaltyActivityLog::query()->max('id') + 1;

        $this->pos('post', '/api/pos/rewards', ['stamps' => 3, 'label' => 'Kue Lapis gratis', 'kind' => 'bun'])->assertCreated();
        $reward = LoyaltyReward::query()->where('reward_name', 'Kue Lapis gratis')->firstOrFail();

        $this->pos('put', "/api/pos/rewards/{$reward->id}", ['label' => 'Kue Lapis', 'stamps' => 4, 'kind' => 'other'])->assertOk();
        $this->pos('put', "/api/pos/rewards/{$reward->id}", ['active' => false])->assertOk();
        $this->pos('put', "/api/pos/rewards/{$reward->id}", ['promo_menu_item_id' => 77, 'promo_menu_name' => 'Kue Lapis Legit'])->assertOk();
        $this->pos('put', "/api/pos/rewards/{$reward->id}", ['promo_menu_item_id' => 77, 'promo_menu_name' => 'Kue Lapis Legit'])->assertOk();
        $this->pos('put', "/api/pos/rewards/{$reward->id}", ['promo_menu_item_id' => null])->assertOk();
        $this->pos('delete', "/api/pos/rewards/{$reward->id}")->assertOk();

        $logs = $this->logs();
        $this->assertSame([
            'Hadiah Kue Lapis gratis ditambahkan di stamp ke-3',
            'Hadiah Kue Lapis gratis diubah',
            'Hadiah Kue Lapis dinonaktifkan',
            'Menu hadiah Kue Lapis diganti ke Kue Lapis Legit',
            'Menu hadiah Kue Lapis dilepas',
            'Hadiah Kue Lapis dihapus (stamp ke-4)',
        ], $logs->pluck('description')->all());
        $this->assertSame([
            ['Nama', 'Kue Lapis gratis', 'Kue Lapis'],
            ['Gambar', 'Roti', 'Lainnya'],
            ['Stamp ke-', '3', '4'],
        ], $logs[1]->changes);
    }

    public function test_a_cabang_refused_logs_nothing_but_its_own_reward_menu_is_logged(): void
    {
        $reward = LoyaltyReward::query()->where('is_active', true)->whereNotNull('stamps_required')->firstOrFail();

        $this->pos('put', '/api/pos/program', ['stamps_per_card' => 12], self::BRANCH_TOKEN)->assertForbidden();
        $this->pos('put', "/api/pos/rewards/{$reward->id}", ['label' => 'Ganti'], self::BRANCH_TOKEN)->assertForbidden();
        $this->assertCount(0, $this->logs());

        $this->pos('put', "/api/pos/rewards/{$reward->id}", ['promo_menu_item_id' => 91, 'promo_menu_name' => 'Es Kopi Susu'], self::BRANCH_TOKEN)
            ->assertOk();

        $log = $this->logs()->sole();
        $this->assertSame("Menu hadiah {$reward->reward_name} diganti ke Es Kopi Susu", $log->description);
        $this->assertSame('VOKASI', $log->outlet->code);
    }

    public function test_a_member_pin_reset_is_logged(): void
    {
        $customer = app(LoyaltyRegistrationService::class)->registerOrRetrieve('081200000991', 'Rina Uji')->card->customer;

        $this->pos('post', "/api/pos/members/{$customer->id}/reset-pin")->assertOk();

        $this->assertSame("PIN member Rina Uji ({$customer->customer_code}) direset", $this->logs()->sole()->description);
    }

    public function test_the_dashboard_outlet_changes_are_logged_with_the_admin(): void
    {
        $admin = LoyaltyAdmin::factory()->create(['name' => 'Owner Niskala']);
        $vokasi = LoyaltyOutlet::query()->where('code', 'VOKASI')->firstOrFail();
        $this->actingAs($admin);

        $this->post('/admin/outlets', ['code' => 'BSD', 'name' => 'Niskala BSD']);
        $this->patch("/admin/outlets/{$vokasi->id}", ['name' => 'Niskala Vokasi']);
        $this->patch("/admin/outlets/{$vokasi->id}", ['hq' => '1']);
        $this->post("/admin/outlets/{$vokasi->id}/token");

        $logs = $this->logs();
        $this->assertSame([
            'Outlet Niskala BSD (BSD) ditambahkan sebagai cabang',
            'Nama outlet VOKASI diubah',
            'Niskala Vokasi dijadikan outlet pusat',
            'Token API Niskala Vokasi diganti',
        ], $logs->pluck('description')->all());
        $this->assertSame([['Nama', 'Outlet Vokasi', 'Niskala Vokasi']], $logs[1]->changes);
        $this->assertSame([['Pusat', 'Outlet Kemang', 'Niskala Vokasi']], $logs[2]->changes);
        $this->assertSame([LoyaltyActivityLog::SOURCE_DASHBOARD], $logs->pluck('source')->unique()->values()->all());
        $this->assertSame(['Owner Niskala'], $logs->pluck('actor_name')->unique()->values()->all());
    }

    public function test_the_terminal_commands_are_logged(): void
    {
        $this->artisan('loyalty:outlet', ['code' => 'VOKASI', '--deactivate' => true])->assertSuccessful();
        $this->artisan('loyalty:admin', ['email' => 'kasir.uji@niskala.test', '--name' => 'Kasir Uji', '--password' => 'rahasia-kasir'])
            ->assertSuccessful();
        $this->artisan('loyalty:admin', ['email' => 'kasir.uji@niskala.test', '--remove' => true])->assertSuccessful();

        $logs = $this->logs();
        $this->assertSame([
            'Outlet Outlet Vokasi dinonaktifkan',
            'Admin Kasir Uji (kasir.uji@niskala.test) ditambahkan',
            'Admin Kasir Uji (kasir.uji@niskala.test) dihapus',
        ], $logs->pluck('description')->all());
        $this->assertSame([LoyaltyActivityLog::SOURCE_TERMINAL], $logs->pluck('source')->unique()->values()->all());
    }

    public function test_the_log_page_lists_the_newest_first_and_filters_by_source(): void
    {
        $this->pos('put', '/api/pos/program', ['stamps_per_card' => 12])->assertOk();
        $this->actingAs(LoyaltyAdmin::factory()->create(['name' => 'Owner Niskala']))
            ->post('/admin/outlets', ['code' => 'BSD', 'name' => 'Niskala BSD']);

        $this->get('/admin/activity')
            ->assertOk()
            ->assertSeeInOrder(['Owner Niskala', 'Outlet Niskala BSD (BSD) ditambahkan sebagai cabang', 'Sita Ayu · Kasir', 'POS Outlet Kemang', 'Aturan Stamp Card diubah', 'Stamp per kartu', '10', '12']);

        $this->get('/admin/activity?source=KEMANG')
            ->assertOk()
            ->assertSee('Aturan Stamp Card diubah')
            ->assertDontSee('Outlet Niskala BSD (BSD) ditambahkan sebagai cabang');
        $this->get('/admin/activity?source=dashboard')
            ->assertSee('Outlet Niskala BSD (BSD) ditambahkan sebagai cabang')
            ->assertDontSee('Aturan Stamp Card diubah');
        $this->get('/admin/activity?source=TIDAKADA')->assertSessionHasErrors('source');

        auth()->logout();
        $this->get('/admin/activity')->assertRedirect(route('admin.login'));
    }

    public function test_an_outlet_is_connected_once_its_pos_used_its_token(): void
    {
        $vokasi = LoyaltyOutlet::query()->where('code', 'VOKASI')->firstOrFail();
        $this->assertNull($vokasi->token_last_used_at);
        $this->actingAs(LoyaltyAdmin::factory()->create());

        $this->get('/admin/outlets')->assertSeeInOrder(['Outlet Vokasi', 'Aktif - ', '>Belum terhubung</span>'], false);

        $this->pos('get', '/api/pos/program', token: self::BRANCH_TOKEN)->assertOk();
        $usedAt = $vokasi->refresh()->token_last_used_at;
        $this->assertNotNull($usedAt);
        $this->get('/admin/outlets')->assertSeeInOrder(['Outlet Vokasi', 'Aktif - ', '>Terhubung</span>'], false);

        // Noted at most once a minute.
        $this->travel(30)->seconds();
        $this->pos('get', '/api/pos/program', token: self::BRANCH_TOKEN)->assertOk();
        $this->assertTrue($vokasi->refresh()->token_last_used_at->equalTo($usedAt));

        // No call for longer than the window: disconnected, until its POS calls again.
        $this->travel(LoyaltyOutlet::CONNECTED_WITHIN_MINUTES + 1)->minutes();
        $this->get('/admin/outlets')->assertSeeInOrder(['Outlet Vokasi', 'Aktif - ', '>Terputus</span>', 'Terakhir'], false);
        $this->pos('get', '/api/pos/program', token: self::BRANCH_TOKEN)->assertOk();
        $this->get('/admin/outlets')->assertSeeInOrder(['Outlet Vokasi', 'Aktif - ', '>Terhubung</span>'], false);

        // A new token: not connected until that POS uses it.
        $this->post("/admin/outlets/{$vokasi->id}/token");
        $this->assertNull($vokasi->refresh()->token_last_used_at);
        $this->get('/admin/outlets')->assertSeeInOrder(['Outlet Vokasi', 'Aktif - ', '>Belum terhubung</span>'], false);
    }

    public function test_the_pos_user_header_is_cleaned_and_optional(): void
    {
        $this->withToken(self::TOKEN)
            ->withHeader(ActivityLog::POS_USER_HEADER, rawurlencode("  Rina\nUji  "))
            ->putJson('/api/pos/program', ['stamps_per_card' => 11])
            ->assertOk();
        $this->flushHeaders()->withToken(self::TOKEN)->putJson('/api/pos/program', ['stamps_per_card' => 12])->assertOk();

        $this->assertSame(['RinaUji', null], $this->logs()->pluck('actor_name')->all());
    }

    /**
     * A call of the pusat's POS (or the one with $token) by the POS user
     * "Sita Ayu · Kasir", as pos-backend names them.
     */
    private function pos(string $method, string $uri, array $data = [], string $token = self::TOKEN): TestResponse
    {
        return $this->withHeader(ActivityLog::POS_USER_HEADER, rawurlencode('Sita Ayu · Kasir'))->apiAs($token, $method, $uri, $data);
    }

    /**
     * @return Collection<int, LoyaltyActivityLog>
     */
    private function logs()
    {
        return LoyaltyActivityLog::query()->with('outlet')->where('id', '>=', $this->firstLogId)->orderBy('id')->get();
    }
}
