<?php

namespace App\Console\Commands;

use App\Models\LoyaltyAdmin;
use App\Services\Loyalty\ActivityLog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The people who sign in to the loyalty dashboard (/admin):
 *
 *     php artisan loyalty:admin                                   list them
 *     php artisan loyalty:admin owner@niskala.id --name="Owner"   add one, print a password
 *     php artisan loyalty:admin owner@niskala.id --new-password   a new password (printed)
 *     php artisan loyalty:admin owner@niskala.id --remove         take one away
 *
 * A password made here is printed once; --password=... sets one instead.
 */
#[Signature('loyalty:admin {email? : Email admin}
    {--name= : Nama admin}
    {--password= : Password (tanpa ini dibuatkan acak)}
    {--new-password : Buat password baru}
    {--remove : Hapus admin ini}')]
#[Description('Daftar, tambah, atau ubah admin dashboard loyalty')]
class ManageLoyaltyAdmin extends Command
{
    public function handle(): int
    {
        $email = $this->argument('email');

        if ($email === null) {
            $this->listAdmins();

            return self::SUCCESS;
        }

        $email = Str::lower(trim((string) $email));
        if (Validator::make(['email' => $email], ['email' => ['required', 'email']])->fails()) {
            $this->error('Email tidak valid.');

            return self::FAILURE;
        }

        $admin = LoyaltyAdmin::query()->where('email', $email)->first();

        if ($this->option('remove')) {
            if ($admin === null) {
                $this->error("Admin {$email} tidak ada.");

                return self::FAILURE;
            }
            $admin->delete();
            ActivityLog::record('admin.removed', "Admin {$admin->name} ({$email}) dihapus");
            $this->info("Admin dihapus: {$email}.");

            return self::SUCCESS;
        }

        $created = $admin === null;
        $admin ??= new LoyaltyAdmin(['email' => $email, 'name' => Str::before($email, '@')]);
        $nameBefore = $admin->name;
        if (filled($this->option('name'))) {
            $admin->name = trim((string) $this->option('name'));
        }

        $password = filled($this->option('password')) ? (string) $this->option('password') : null;
        $printed = null;
        if ($password === null && ($created || $this->option('new-password'))) {
            $password = $printed = Str::password(16, symbols: false);
        }
        if ($password !== null) {
            if (Str::length($password) < 8) {
                $this->error('Password minimal 8 karakter.');

                return self::FAILURE;
            }
            $admin->password = $password;
        }
        $admin->save();

        if ($created) {
            ActivityLog::record('admin.added', "Admin {$admin->name} ({$admin->email}) ditambahkan");
        } else {
            if ($nameBefore !== $admin->name) {
                ActivityLog::record('admin.renamed', "Nama admin {$admin->email} diubah", [['Nama', $nameBefore, $admin->name]]);
            }
            if ($password !== null) {
                ActivityLog::record('admin.password', "Password admin {$admin->name} ({$admin->email}) diganti");
            }
        }

        $this->info(($created ? 'Admin ditambahkan: ' : 'Admin diperbarui: ')."{$admin->name} ({$admin->email}).");
        if ($printed !== null) {
            $this->newLine();
            $this->line('Password (hanya ditampilkan sekali, simpan sekarang):');
            $this->line($printed);
        }
        $this->line('Masuk di: '.route('admin.login'));

        return self::SUCCESS;
    }

    private function listAdmins(): void
    {
        $admins = LoyaltyAdmin::query()->orderBy('id')->get();

        if ($admins->isEmpty()) {
            $this->warn('Belum ada admin. Tambah dengan: php artisan loyalty:admin email@contoh.com --name="Nama"');

            return;
        }

        $this->table(
            ['Nama', 'Email', 'Dibuat'],
            $admins->map(fn (LoyaltyAdmin $admin) => [$admin->name, $admin->email, $admin->created_at?->format('d M Y')])->all(),
        );
    }
}
