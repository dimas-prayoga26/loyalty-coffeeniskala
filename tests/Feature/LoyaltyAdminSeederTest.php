<?php

namespace Tests\Feature;

use App\Models\LoyaltyAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * php artisan db:seed on a fresh install: the dashboard's first admin
 * (config loyalty.admin), who can sign in at /auth/admin/login. Rolled back.
 */
class LoyaltyAdminSeederTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'pemilik@niskala.test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['loyalty.admin.email' => self::EMAIL, 'loyalty.admin.name' => 'Pemilik']);
    }

    public function test_a_fresh_install_gets_an_admin_who_can_sign_in(): void
    {
        config(['loyalty.admin.password' => 'rahasia-pemilik']);

        $this->seed();

        $this->assertDatabaseHas('loyalty_admins', ['email' => self::EMAIL, 'name' => 'Pemilik']);
        $this->assertDatabaseHas('loyalty_activity_logs', ['action' => 'admin.added']);
        $this->post('/auth/admin/login', ['email' => self::EMAIL, 'password' => 'rahasia-pemilik'])
            ->assertRedirect(route('admin.outlets.index'));
    }

    public function test_seeding_again_keeps_the_admins_password(): void
    {
        LoyaltyAdmin::factory()->create(['email' => self::EMAIL, 'password' => 'password-sendiri']);
        config(['loyalty.admin.password' => 'password-dari-env']);

        $this->seed();

        $this->assertSame(1, LoyaltyAdmin::query()->where('email', self::EMAIL)->count());
        $this->post('/auth/admin/login', ['email' => self::EMAIL, 'password' => 'password-dari-env'])
            ->assertSessionHasErrors('email');
        $this->post('/auth/admin/login', ['email' => self::EMAIL, 'password' => 'password-sendiri'])
            ->assertRedirect(route('admin.outlets.index'));
    }

    public function test_without_a_password_only_a_local_install_gets_password(): void
    {
        $this->seed();
        $this->post('/auth/admin/login', ['email' => self::EMAIL, 'password' => 'password'])
            ->assertSessionHasErrors('email');

        LoyaltyAdmin::query()->where('email', self::EMAIL)->delete();
        $this->app->detectEnvironment(fn () => 'local');
        $this->seed();
        $this->app->detectEnvironment(fn () => 'testing');

        $this->post('/auth/admin/login', ['email' => self::EMAIL, 'password' => 'password'])
            ->assertRedirect(route('admin.outlets.index'));
    }
}
