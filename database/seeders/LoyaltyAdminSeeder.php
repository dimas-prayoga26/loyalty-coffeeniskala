<?php

namespace Database\Seeders;

use App\Models\LoyaltyAdmin;
use App\Services\Loyalty\ActivityLog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * The dashboard's first admin, so a fresh install can sign in at
 * /auth/admin/login: php artisan db:seed (config loyalty.admin).
 *
 * Without LOYALTY_ADMIN_PASSWORD the password is "password" locally and a
 * random one elsewhere, printed once. An admin that already exists keeps
 * its password: change it with php artisan loyalty:admin <email> --new-password.
 */
class LoyaltyAdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = Str::lower(trim((string) config('loyalty.admin.email')));

        if (LoyaltyAdmin::query()->where('email', $email)->exists()) {
            $this->command?->info("Admin {$email} sudah ada, password tidak diubah.");

            return;
        }

        $password = (string) config('loyalty.admin.password');
        $printed = null;
        if ($password === '') {
            $password = app()->isLocal() ? 'password' : ($printed = Str::password(16, symbols: false));
        }

        $admin = LoyaltyAdmin::query()->create([
            'name' => (string) config('loyalty.admin.name'),
            'email' => $email,
            'password' => $password,
        ]);
        ActivityLog::record('admin.added', "Admin {$admin->name} ({$admin->email}) ditambahkan");

        $this->command?->info("Admin ditambahkan: {$admin->email}.");
        if ($printed !== null) {
            $this->command?->line('Password (hanya ditampilkan sekali, simpan sekarang): '.$printed);
        }
    }
}
