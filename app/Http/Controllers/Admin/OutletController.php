<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LoyaltyOutlet;
use App\Services\Loyalty\ActivityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Dashboard → Outlet: the outlets whose POS may call /api/pos/*, each with
 * a token of its own (shown once, when made: it goes in that POS under
 * Pengaturan → API → Loyalty). One is the pusat: its POS sets the stamp
 * card's rules and rewards (Menu → Promo); the cabang POS only read them.
 * Every outlet gives stamps and rewards on the same cards.
 */
class OutletController extends Controller
{
    public function index(): View
    {
        return view('admin.outlets', [
            'outlets' => LoyaltyOutlet::query()
                ->withCount(['stamps', 'redemptions'])
                ->orderByDesc('is_hq')
                ->orderBy('id')
                ->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['code' => Str::upper(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[A-Z0-9_-]{2,20}$/', Rule::unique('loyalty_outlets', 'code')],
            'name' => ['required', 'string', 'max:100'],
        ], [
            'code.required' => 'Isi kode outlet.',
            'code.regex' => 'Kode outlet 2-20 karakter: huruf, angka, - atau _.',
            'code.unique' => 'Kode :input sudah dipakai outlet lain.',
            'name.required' => 'Isi nama outlet.',
            'name.max' => 'Nama outlet maksimal :max karakter.',
        ]);

        [$outlet, $token] = DB::transaction(function () use ($data): array {
            $outlet = LoyaltyOutlet::create([
                'code' => $data['code'],
                'name' => trim($data['name']),
                // The first outlet is the pusat; the ones after it, cabang.
                'is_hq' => ! LoyaltyOutlet::query()->where('is_hq', true)->exists(),
            ]);

            return [$outlet, $outlet->issueToken()];
        });
        ActivityLog::outletAdded($outlet);

        return to_route('admin.outlets.index')
            ->with('status', "{$outlet->name} ditambahkan sebagai ".($outlet->is_hq ? 'pusat.' : 'cabang.'))
            ->with('newToken', ['outlet' => $outlet->name, 'token' => $token]);
    }

    /**
     * Renamed; made the pusat (the pusat before becomes a cabang); or
     * switched off (its POS can't call any more) and back on. The pusat
     * stays on: another outlet is made the pusat first.
     */
    public function update(Request $request, LoyaltyOutlet $outlet): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'active' => ['sometimes', 'boolean'],
            'hq' => ['sometimes', 'accepted'],
        ], [
            'name.required' => 'Isi nama outlet.',
            'name.max' => 'Nama outlet maksimal :max karakter.',
        ]);

        if (isset($data['active']) && ! $data['active'] && $outlet->is_hq) {
            throw ValidationException::withMessages([
                'outlet' => "{$outlet->name} adalah outlet pusat. Jadikan outlet lain pusat dulu.",
            ]);
        }
        if (isset($data['hq']) && ! $outlet->is_active) {
            throw ValidationException::withMessages([
                'outlet' => "{$outlet->name} nonaktif. Aktifkan dulu sebelum dijadikan pusat.",
            ]);
        }

        $before = $outlet->only(['name', 'is_active', 'is_hq']);
        $previousHq = LoyaltyOutlet::query()->where('is_hq', true)->whereKeyNot($outlet->id)->value('name');

        DB::transaction(function () use ($outlet, $data): void {
            if (isset($data['name'])) {
                $outlet->name = trim($data['name']);
            }
            if (isset($data['active'])) {
                $outlet->is_active = (bool) $data['active'];
            }
            if (isset($data['hq'])) {
                LoyaltyOutlet::query()->whereKeyNot($outlet->id)->update(['is_hq' => false]);
                $outlet->is_hq = true;
            }
            $outlet->save();
        });
        ActivityLog::outletChanged($outlet, $before, $previousHq);

        $status = match (true) {
            isset($data['hq']) => "{$outlet->name} sekarang outlet pusat: POS-nya yang mengatur Stamp Card.",
            isset($data['active']) && ! $outlet->is_active => "{$outlet->name} dinonaktifkan: POS-nya tidak bisa memakai loyalty.",
            isset($data['active']) => "{$outlet->name} diaktifkan lagi.",
            default => "{$outlet->name} disimpan.",
        };

        return to_route('admin.outlets.index')->with('status', $status);
    }
}
