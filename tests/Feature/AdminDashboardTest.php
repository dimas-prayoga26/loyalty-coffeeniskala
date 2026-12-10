<?php

namespace Tests\Feature;

use App\Models\LoyaltyAdmin;
use App\Models\LoyaltyOutlet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\CreatesLoyaltyOutlets;
use Tests\TestCase;

/**
 * The loyalty dashboard (/admin): an admin signs in and manages the
 * outlets: which one is the pusat (its POS sets the Stamp Card), the
 * cabang, their POS tokens. Rolled back.
 */
class AdminDashboardTest extends TestCase
{
    use CreatesLoyaltyOutlets;
    use DatabaseTransactions;

    public function test_guests_are_sent_to_the_login(): void
    {
        $this->get('/admin')->assertRedirect(route('admin.login'));
        $this->get('/admin/outlets')->assertRedirect(route('admin.login'));
        $this->post('/admin/outlets', ['code' => 'VOKASI', 'name' => 'Vokasi'])->assertRedirect(route('admin.login'));

        $this->get('/auth/admin/login')->assertOk()->assertSee('Dashboard Loyalty');
    }

    public function test_an_admin_signs_in_and_out(): void
    {
        $admin = LoyaltyAdmin::factory()->create(['email' => 'admin@niskala.test']);

        $this->from('/auth/admin/login')
            ->post('/auth/admin/login', ['email' => 'admin@niskala.test', 'password' => 'salah-password'])
            ->assertRedirect('/auth/admin/login')
            ->assertSessionHasErrors(['email' => 'Email atau password salah.']);
        $this->assertGuest();

        $this->post('/auth/admin/login', ['email' => 'Admin@Niskala.test', 'password' => 'rahasia-admin'])
            ->assertRedirect(route('admin.outlets.index'));
        $this->assertAuthenticatedAs($admin);

        $this->get('/auth/admin/login')->assertRedirect(route('admin.outlets.index'));

        $this->post('/admin/logout')->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    public function test_the_outlets_page_lists_the_pusat_and_cabang(): void
    {
        $this->outlet('KEMANG', hq: true);
        $this->outlet('VOKASI', hq: false);

        $this->actingAs(LoyaltyAdmin::factory()->create())
            ->get('/admin/outlets')
            ->assertOk()
            ->assertSeeInOrder(['Outlet Kemang', 'Pusat', 'Outlet Vokasi', 'Cabang', 'Jadikan pusat'])
            ->assertSee('Tambah outlet');
    }

    public function test_an_added_outlet_is_a_cabang_with_a_token_shown_once(): void
    {
        $this->outlet('KEMANG', hq: true);
        $admin = LoyaltyAdmin::factory()->create();

        $response = $this->actingAs($admin)
            ->post('/admin/outlets', ['code' => ' vokasi ', 'name' => 'Niskala Vokasi'])
            ->assertRedirect(route('admin.outlets.index'))
            ->assertSessionHas('status', 'Niskala Vokasi ditambahkan sebagai cabang.');

        $token = $response->getSession()->get('newToken')['token'];
        $outlet = LoyaltyOutlet::query()->where('code', 'VOKASI')->firstOrFail();
        $this->assertFalse($outlet->is_hq);
        $this->assertTrue($outlet->is_active);
        $this->assertSame(64, strlen($token));
        $this->assertTrue(LoyaltyOutlet::findByToken($token)->is($outlet));

        $this->get('/admin/outlets')->assertSee($token);
        $this->get('/admin/outlets')->assertDontSee($token);

        $this->post('/admin/outlets', ['code' => 'VOKASI', 'name' => 'Lagi'])
            ->assertSessionHasErrors(['code' => 'Kode VOKASI sudah dipakai outlet lain.']);
        $this->post('/admin/outlets', ['code' => 'A', 'name' => ''])
            ->assertSessionHasErrors(['code' => 'Kode outlet 2-20 karakter: huruf, angka, - atau _.', 'name' => 'Isi nama outlet.']);
    }

    public function test_the_first_outlet_is_the_pusat(): void
    {
        LoyaltyOutlet::query()->update(['is_hq' => false]);

        $this->actingAs(LoyaltyAdmin::factory()->create())
            ->post('/admin/outlets', ['code' => 'PUSATBARU', 'name' => 'Pusat Baru'])
            ->assertSessionHas('status', 'Pusat Baru ditambahkan sebagai pusat.');

        $this->assertTrue(LoyaltyOutlet::query()->where('code', 'PUSATBARU')->value('is_hq'));
    }

    public function test_a_cabang_is_made_the_pusat_and_the_old_pusat_a_cabang(): void
    {
        $kemang = $this->outlet('KEMANG', hq: true);
        $vokasi = $this->outlet('VOKASI', hq: false);

        $this->actingAs(LoyaltyAdmin::factory()->create())
            ->patch("/admin/outlets/{$vokasi->id}", ['hq' => '1'])
            ->assertRedirect(route('admin.outlets.index'))
            ->assertSessionHas('status', 'Outlet Vokasi sekarang outlet pusat: POS-nya yang mengatur Stamp Card.');

        $this->assertTrue($vokasi->fresh()->is_hq);
        $this->assertFalse($kemang->fresh()->is_hq);
        $this->assertSame(1, LoyaltyOutlet::query()->where('is_hq', true)->count());
    }

    public function test_a_cabang_is_switched_off_and_on_but_the_pusat_stays_on(): void
    {
        $kemang = $this->outlet('KEMANG', hq: true, token: 'token-kemang');
        $vokasi = $this->outlet('VOKASI', hq: false, token: 'token-vokasi');
        $this->actingAs(LoyaltyAdmin::factory()->create());

        $this->patch("/admin/outlets/{$vokasi->id}", ['active' => '0'])
            ->assertSessionHas('status', 'Outlet Vokasi dinonaktifkan: POS-nya tidak bisa memakai loyalty.');
        $this->assertNull(LoyaltyOutlet::findByToken('token-vokasi'));

        $this->patch("/admin/outlets/{$vokasi->id}", ['hq' => '1'])
            ->assertSessionHasErrors(['outlet' => 'Outlet Vokasi nonaktif. Aktifkan dulu sebelum dijadikan pusat.']);

        $this->patch("/admin/outlets/{$vokasi->id}", ['active' => '1'])
            ->assertSessionHas('status', 'Outlet Vokasi diaktifkan lagi.');
        $this->assertTrue(LoyaltyOutlet::findByToken('token-vokasi')->is($vokasi));

        $this->patch("/admin/outlets/{$kemang->id}", ['active' => '0'])
            ->assertSessionHasErrors(['outlet' => 'Outlet Kemang adalah outlet pusat. Jadikan outlet lain pusat dulu.']);
        $this->assertTrue($kemang->fresh()->is_active);
    }

    public function test_an_outlet_is_renamed(): void
    {
        $vokasi = $this->outlet('VOKASI', hq: false);

        $this->actingAs(LoyaltyAdmin::factory()->create())
            ->patch("/admin/outlets/{$vokasi->id}", ['name' => '  Niskala Vokasi '])
            ->assertSessionHas('status', 'Niskala Vokasi disimpan.');

        $this->assertSame('Niskala Vokasi', $vokasi->fresh()->name);
        $this->assertSame('VOKASI', $vokasi->fresh()->code);
    }

    public function test_a_new_token_replaces_the_old_one(): void
    {
        $vokasi = $this->outlet('VOKASI', hq: false, token: 'token-lama');

        $response = $this->actingAs(LoyaltyAdmin::factory()->create())
            ->post("/admin/outlets/{$vokasi->id}/token")
            ->assertRedirect(route('admin.outlets.index'))
            ->assertSessionHas('status', 'Token baru untuk Outlet Vokasi dibuat. Token lama tidak berlaku lagi.');

        $this->assertNull(LoyaltyOutlet::findByToken('token-lama'));
        $this->assertTrue(LoyaltyOutlet::findByToken($response->getSession()->get('newToken')['token'])->is($vokasi));
    }

    public function test_the_admin_command_creates_an_admin_who_can_sign_in(): void
    {
        $this->artisan('loyalty:admin', ['email' => 'owner@niskala.test', '--name' => 'Owner', '--password' => 'rahasia-owner'])
            ->assertSuccessful();

        $this->post('/auth/admin/login', ['email' => 'owner@niskala.test', 'password' => 'rahasia-owner'])
            ->assertRedirect(route('admin.outlets.index'));
        $this->assertAuthenticated();
    }
}
