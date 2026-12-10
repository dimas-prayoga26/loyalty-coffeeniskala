<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LoyaltyOutlet;
use App\Services\Loyalty\ActivityLog;
use Illuminate\Http\RedirectResponse;

/**
 * Dashboard → Outlet → Token baru: the outlet's old token stops working at
 * once; the new one is shown once, to put in that outlet's POS.
 */
class OutletTokenController extends Controller
{
    public function store(LoyaltyOutlet $outlet): RedirectResponse
    {
        $token = $outlet->issueToken();
        ActivityLog::outletTokenIssued($outlet);

        return to_route('admin.outlets.index')
            ->with('status', "Token baru untuk {$outlet->name} dibuat. Token lama tidak berlaku lagi.")
            ->with('newToken', ['outlet' => $outlet->name, 'token' => $token]);
    }
}
