<?php

namespace App\Providers;

use App\Support\WhatsAppNumber;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\WipeCommand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->protectPosDatabase();

        WhatsAppNumber::allowTestNumbers(config('loyalty.test_numbers', []));
    }

    /**
     * The app has a database of its own now, but it shared the POS's until
     * the loyalty_* tables were moved out (README: Pindah database), and an
     * install not moved yet still does.
     *
     * migrate:rollback/reset/refresh only run the down() of loyalty
     * migrations, so they only drop loyalty_* tables: allowed outside
     * production. migrate:fresh and db:wipe drop EVERY table in the
     * database, so they stay blocked in case it is still the POS's. The
     * fresh command is also what RefreshDatabase / DatabaseMigrations run in
     * tests.
     */
    private function protectPosDatabase(): void
    {
        DB::prohibitDestructiveCommands($this->app->isProduction());

        FreshCommand::prohibit();
        WipeCommand::prohibit();
    }
}
