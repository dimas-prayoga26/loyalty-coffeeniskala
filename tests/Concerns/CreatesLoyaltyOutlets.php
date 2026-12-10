<?php

namespace Tests\Concerns;

use App\Models\LoyaltyOutlet;

/**
 * Outlets for tests: every stamp and redemption comes from one. Created
 * inside the test's transaction, rolled back with it.
 */
trait CreatesLoyaltyOutlets
{
    /**
     * The outlet with $code (made on first use; the first is HQ unless
     * $hq says otherwise), whose POS calls with $token when given.
     */
    protected function outlet(string $code = 'UJI', ?bool $hq = null, ?string $token = null): LoyaltyOutlet
    {
        $outlet = LoyaltyOutlet::query()->firstOrCreate(['code' => $code], [
            'name' => 'Outlet '.ucfirst(strtolower($code)),
            'is_hq' => $hq ?? ! LoyaltyOutlet::query()->where('is_hq', true)->exists(),
        ]);

        if ($hq !== null && $outlet->is_hq !== $hq) {
            $outlet->update(['is_hq' => $hq]);
        }
        if ($token !== null) {
            $outlet->forceFill(['api_token_hash' => LoyaltyOutlet::hashToken($token)])->save();
        }

        return $outlet;
    }
}
