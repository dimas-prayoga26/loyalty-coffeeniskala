<?php

namespace App\Http\Middleware;

use App\Models\LoyaltyOutlet;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /api/pos/* is called by the outlets' pos-backend only, server to server,
 * each with its own outlet token as a Bearer token (loyalty_outlets,
 * php artisan loyalty:outlet). The outlet is put on the request
 * (attribute "outlet") for what it stamps, redeems and may change.
 */
class AuthenticatePosApi
{
    public const OUTLET = 'outlet';

    public function handle(Request $request, Closure $next): Response
    {
        $outlet = LoyaltyOutlet::findByToken((string) $request->bearerToken());

        if ($outlet === null) {
            // No outlet can call yet: a setup problem, not a wrong token.
            $configured = LoyaltyOutlet::query()->where('is_active', true)->whereNotNull('api_token_hash')->exists();

            return $configured
                ? response()->json(['message' => 'Token tidak valid.'], 401)
                : response()->json(['message' => 'API loyalty belum dikonfigurasi.'], 503);
        }

        $outlet->markTokenUsed();
        $request->attributes->set(self::OUTLET, $outlet);

        return $next($request);
    }

    /**
     * The outlet whose POS made $request (behind this middleware).
     */
    public static function outlet(Request $request): LoyaltyOutlet
    {
        return $request->attributes->get(self::OUTLET);
    }
}
