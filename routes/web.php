<?php

use App\Enums\LoyaltyCardStatus;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\LoginController;
use App\Http\Controllers\Admin\OutletController;
use App\Http\Controllers\Admin\OutletTokenController;
use App\Http\Controllers\CustomerVerificationController;
use Illuminate\Support\Facades\Route;

// Not Route::redirect: its relative URL drops the folder the app is served
// from (production: coffeeniskala.com/loyalty), sending / to the site's /verify.
Route::get('/', fn () => redirect()->route('verify.create'));

Route::controller(CustomerVerificationController::class)->group(function () {
    Route::get('/verify', 'create')->name('verify.create');
    Route::post('/verify', 'store')->middleware('throttle:10,1')->name('verify.store');
    Route::get('/verify/pin', 'pinForm')->name('verify.pin.create');
    Route::post('/verify/pin', 'confirmPin')->middleware('throttle:10,1')->name('verify.pin.store');
    Route::get('/verify-success/{customerCode}', 'success')->name('verify.success');
    Route::post('/verify-success/{customerCode}/pin', 'updatePin')->middleware('throttle:10,1')->name('verify.pin');
    Route::get('/verify-success/{customerCode}/pin', 'editPin')->name('verify.pin.edit');
    Route::put('/verify-success/{customerCode}/pin', 'replacePin')->middleware('throttle:10,1')->name('verify.pin.update');
});

// The loyalty dashboard: the outlets, which one is the pusat (its POS sets
// the Stamp Card), their POS tokens, and the activity log. Admins:
// php artisan loyalty:admin. Signing in is at /auth/admin/login.
Route::prefix('auth/admin')->name('admin.')->middleware('guest')->controller(LoginController::class)->group(function () {
    Route::get('/login', 'create')->name('login');
    Route::post('/login', 'store')->middleware('throttle:5,1')->name('login.store');
});

Route::prefix('admin')->name('admin.')->group(function () {
    Route::middleware('auth')->group(function () {
        Route::get('/', fn () => redirect()->route('admin.outlets.index'))->name('home');
        Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

        Route::controller(OutletController::class)->group(function () {
            Route::get('/outlets', 'index')->name('outlets.index');
            Route::post('/outlets', 'store')->name('outlets.store');
            Route::patch('/outlets/{outlet}', 'update')->whereNumber('outlet')->name('outlets.update');
        });
        Route::post('/outlets/{outlet}/token', [OutletTokenController::class, 'store'])
            ->whereNumber('outlet')
            ->name('outlets.token.store');

        Route::get('/activity', [ActivityLogController::class, 'index'])->name('activity.index');
    });
});

// Design preview of the stamp card with sample data. Local only.
if (app()->isLocal()) {
    Route::get('/preview/stamp-card', function () {
        $daysAgo = fn (int ...$days) => array_map(fn ($d) => now()->subDays($d), $days);
        $firstExpiredStamp = now()->subMonthsNoOverflow((int) config('loyalty.card_valid_months') + 1);

        return view('loyalty.stamp-card-preview', ['samples' => [
            [
                'title' => 'Kartu baru',
                'description' => 'Pelanggan baru terdaftar, belum ada stamp.',
                'customerName' => 'Rina Maharani',
                'customerCode' => '26110003',
                'cardNumber' => '26110003',
                'phone' => '6285711122233',
                'stamps' => [],
                'status' => LoyaltyCardStatus::Active,
            ],
            [
                'title' => 'Hampir dapat roti kukus',
                'description' => '4 stamp: tinggal 1 stamp lagi untuk roti kukus gratis.',
                'customerName' => 'Andi Pratama',
                'customerCode' => '26110005',
                'cardNumber' => '26110005',
                'phone' => '6282233344455',
                'stamps' => $daysAgo(26, 19, 12, 5),
                'status' => LoyaltyCardStatus::Active,
            ],
            [
                'title' => 'Roti kukus gratis terbuka',
                'description' => 'Stamp ke-5 baru saja ditambahkan: roti kukus gratis siap ditukar.',
                'customerName' => 'Budi Santoso',
                'customerCode' => '26110001',
                'cardNumber' => '26110001',
                'phone' => '6281234567890',
                'stamps' => $daysAgo(40, 31, 24, 15, 0),
                'status' => LoyaltyCardStatus::Active,
                'freshStamp' => true,
            ],
            [
                'title' => 'Roti kukus sudah ditukar',
                'description' => 'Roti kukus gratis sudah diambil, stamp lanjut menuju minuman gratis.',
                'customerName' => 'Dewi Lestari',
                'customerCode' => '26110004',
                'cardNumber' => '26110004',
                'phone' => '6281399988877',
                'stamps' => $daysAgo(50, 43, 36, 29, 22, 12, 4),
                'status' => LoyaltyCardStatus::Active,
                'redeemedRewards' => [5],
                'redeemedAt' => [5 => now()->subDays(20)->setTime(14, 35)],
            ],
            [
                'title' => 'Kartu penuh',
                'description' => 'Stamp ke-10 terkumpul: minuman gratis siap ditukar.',
                'customerName' => 'Sista Ayu',
                'customerCode' => '26110002',
                'cardNumber' => '26110006',
                'phone' => '6289876543210',
                'stamps' => $daysAgo(62, 55, 48, 41, 33, 27, 20, 13, 7, 1),
                'status' => LoyaltyCardStatus::Active,
                'redeemedRewards' => [5],
                'redeemedAt' => [5 => now()->subDays(30)->setTime(9, 12)],
            ],
            [
                'title' => 'Sudah ditukar',
                'description' => 'Kartu lama yang kedua hadiahnya sudah diambil.',
                'customerName' => 'Sista Ayu',
                'customerCode' => '26110002',
                'cardNumber' => '26110002',
                'phone' => '6289876543210',
                'stamps' => $daysAgo(140, 128, 119, 110, 101, 95, 88, 80, 71, 66),
                'status' => LoyaltyCardStatus::Redeemed,
                'redeemedAt' => [5 => now()->subDays(98)->setTime(16, 5), 10 => now()->subDays(64)->setTime(11, 48)],
            ],
            [
                'anchor' => 'kedaluwarsa',
                'title' => 'Kartu kedaluwarsa',
                'description' => 'Masa berlaku berakhir saat kartu berisi 3 dari 10 stamp.',
                'customerName' => 'Rina Maharani',
                'customerCode' => '26110003',
                'cardNumber' => $firstExpiredStamp->format('ym').'0007',
                'phone' => '6285711122233',
                'stamps' => [$firstExpiredStamp, $firstExpiredStamp->copy()->addWeek(), $firstExpiredStamp->copy()->addWeeks(2)],
                'status' => LoyaltyCardStatus::Expired,
            ],
        ]]);
    })->name('preview.stamp-card');
}
