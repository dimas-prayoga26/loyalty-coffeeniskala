<?php

use App\Http\Controllers\Api\PosLoyaltyController;
use App\Http\Controllers\Api\PosProgramController;
use Illuminate\Support\Facades\Route;

// Server to server, from the outlets' pos-backend only, each with its own
// outlet token (Bearer, loyalty_outlets: php artisan loyalty:outlet).
// Behind Cloudflare, /api/pos/* needs a WAF skip rule: a server can't pass
// a bot challenge.
Route::prefix('pos')
    ->middleware(['pos.api', 'throttle:300,1'])
    ->controller(PosLoyaltyController::class)
    ->group(function () {
        Route::get('/customers/{phone}', 'customer')->where('phone', '[^/]+');
        // The QR on the back of a stamp card, scanned at the till.
        Route::get('/vouchers/{code}', 'voucher')->where('code', '[^/]+');
        Route::post('/stamps', 'stamp');
        Route::post('/redemptions', 'redeem');
    });

// Program Promo (pos-backend lets admins only). Rules and rewards change
// from the HQ outlet only; a reward's menu is every outlet's own.
Route::prefix('pos')
    ->middleware(['pos.api', 'throttle:300,1'])
    ->controller(PosProgramController::class)
    ->group(function () {
        Route::get('/program', 'show');
        Route::put('/program', 'update');
        Route::post('/rewards', 'storeReward');
        Route::put('/rewards/{reward}', 'updateReward')->whereNumber('reward');
        Route::delete('/rewards/{reward}', 'destroyReward')->whereNumber('reward');
        // The histories: stamps given (POST /stamps gives one) and rewards
        // handed over (POST /redemptions hands one over).
        Route::get('/stamps', 'stamps');
        Route::get('/redemptions', 'redemptions');
        // The members, with all the stamps each has earned.
        Route::get('/members', 'members');
        // A forgotten PIN: back to the last 4 digits of the number.
        Route::post('/members/{customer}/reset-pin', 'resetMemberPin')->whereNumber('customer');
    });
