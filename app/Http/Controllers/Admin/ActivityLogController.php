<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LoyaltyActivityLog;
use App\Models\LoyaltyOutlet;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Dashboard → Log aktivitas: who changed what, newest first, from every
 * outlet's POS, the dashboard and the terminal, or one of them
 * (?source=dashboard, terminal or an outlet's code).
 */
class ActivityLogController extends Controller
{
    public function index(Request $request): View
    {
        $outlets = LoyaltyOutlet::query()->orderByDesc('is_hq')->orderBy('id')->get(['id', 'code', 'name']);
        $source = (string) ($request->validate([
            'source' => ['nullable', 'string', Rule::in(['dashboard', 'terminal', ...$outlets->pluck('code')])],
        ])['source'] ?? '');

        $logs = LoyaltyActivityLog::query()
            ->with('outlet:id,name')
            ->when($source === 'dashboard', fn ($query) => $query->where('source', LoyaltyActivityLog::SOURCE_DASHBOARD))
            ->when($source === 'terminal', fn ($query) => $query->where('source', LoyaltyActivityLog::SOURCE_TERMINAL))
            ->when(
                ! in_array($source, ['', 'dashboard', 'terminal'], true),
                fn ($query) => $query->where('source', LoyaltyActivityLog::SOURCE_POS)
                    ->where('loyalty_outlet_id', $outlets->firstWhere('code', $source)?->id),
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        return view('admin.activity', [
            'logs' => $logs,
            'outlets' => $outlets,
            'source' => $source,
        ]);
    }
}
