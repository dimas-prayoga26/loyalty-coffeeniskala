<?php

namespace App\Services\Loyalty;

use App\Enums\LoyaltyRewardKind;
use App\Http\Middleware\AuthenticatePosApi;
use App\Models\LoyaltyActivityLog;
use App\Models\LoyaltyAdmin;
use App\Models\LoyaltyOutlet;
use App\Models\LoyaltyReward;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Dashboard → Log aktivitas: who changed what. Whoever made the current
 * request: an outlet's POS (behind pos.api; its user from the X-POS-User
 * header pos-backend sends), an admin signed in to the dashboard, else the
 * terminal (php artisan loyalty:*). Changed values are kept as the log
 * shows them, in order: [["Minimal belanja", "Rp100.000", "Rp50.000"]] (a
 * list: MySQL reorders a JSON object's keys).
 */
class ActivityLog
{
    /**
     * The POS user who made the change, URL-encoded (pos-backend: req.user.name).
     */
    public const POS_USER_HEADER = 'X-POS-User';

    private const RULE_LABELS = [
        'stamps_per_card' => 'Stamp per kartu',
        'min_order_total' => 'Minimal belanja',
        'max_stamps_per_day' => 'Maksimal stamp per hari',
        'card_valid_months' => 'Masa berlaku kartu',
    ];

    private const REWARD_LABELS = [
        'reward_name' => 'Nama',
        'short_name' => 'Nama di kartu',
        'kind' => 'Gambar',
        'stamps_required' => 'Stamp ke-',
    ];

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $changes  [label, before, after]
     */
    public static function record(string $action, string $description, array $changes = []): LoyaltyActivityLog
    {
        return LoyaltyActivityLog::create([
            ...self::actor(),
            'action' => $action,
            'description' => Str::limit($description, 250),
            'changes' => $changes !== [] ? $changes : null,
        ]);
    }

    /**
     * After PUT /api/pos/program: the Stamp Card switched on or off, and/or
     * its rules changed.
     *
     * @param  array<string, int>  $rulesBefore  StampCardProgram::rules() before
     */
    public static function programChanged(bool $wasActive, array $rulesBefore): void
    {
        $program = StampCardProgram::program();
        if ($program->is_active !== $wasActive) {
            self::record(
                'stamp_card.switched',
                $program->is_active ? 'Stamp Card dinyalakan' : 'Stamp Card dimatikan',
            );
        }

        $changes = self::diff($rulesBefore, StampCardProgram::rules($program), self::RULE_LABELS, self::ruleValue(...));
        if ($changes !== []) {
            self::record('stamp_card.rules', 'Aturan Stamp Card diubah', $changes);
        }
    }

    public static function rewardAdded(LoyaltyReward $reward): void
    {
        self::record('reward.added', "Hadiah {$reward->reward_name} ditambahkan di stamp ke-{$reward->stamps_required}");
    }

    /**
     * After the reward itself changed (switched, renamed, moved).
     *
     * @param  array<string, mixed>  $before  its attributes before
     */
    public static function rewardChanged(LoyaltyReward $reward, array $before): void
    {
        $after = $reward->only(array_keys(self::REWARD_LABELS));
        $changes = self::diff($before, $after, self::REWARD_LABELS, self::rewardValue(...));
        $switched = (bool) $before['is_active'] !== $reward->is_active;

        if (! $switched && $changes === []) {
            return;
        }

        $name = $before['reward_name'];
        self::record(
            $switched ? 'reward.switched' : 'reward.updated',
            match (true) {
                $switched && $reward->is_active => "Hadiah {$name} diaktifkan lagi",
                $switched => "Hadiah {$name} dinonaktifkan",
                default => "Hadiah {$name} diubah",
            },
            $changes,
        );
    }

    /**
     * The menu the calling outlet's Tukar gives for $reward; null: none.
     */
    public static function rewardMenuChanged(LoyaltyReward $reward, ?int $menuItemId, ?string $menuName): void
    {
        $menu = $menuName !== null && trim($menuName) !== '' ? trim($menuName) : "menu #{$menuItemId}";

        self::record(
            'reward.menu',
            $menuItemId === null
                ? "Menu hadiah {$reward->reward_name} dilepas"
                : "Menu hadiah {$reward->reward_name} diganti ke {$menu}",
        );
    }

    public static function rewardDeleted(LoyaltyReward $reward): void
    {
        $stamp = $reward->stamps_required !== null ? " (stamp ke-{$reward->stamps_required})" : '';

        self::record('reward.deleted', "Hadiah {$reward->reward_name} dihapus{$stamp}");
    }

    public static function outletAdded(LoyaltyOutlet $outlet): void
    {
        self::record(
            'outlet.added',
            "Outlet {$outlet->name} ({$outlet->code}) ditambahkan sebagai ".($outlet->is_hq ? 'pusat' : 'cabang'),
        );
    }

    /**
     * After an outlet was renamed, made the pusat ($previousHq: the pusat
     * before), or switched off or on.
     *
     * @param  array{name: string, is_active: bool, is_hq: bool}  $before
     */
    public static function outletChanged(LoyaltyOutlet $outlet, array $before, ?string $previousHq = null): void
    {
        if ($before['name'] !== $outlet->name) {
            self::record('outlet.renamed', "Nama outlet {$outlet->code} diubah", [['Nama', $before['name'], $outlet->name]]);
        }
        if (! $before['is_hq'] && $outlet->is_hq) {
            self::record(
                'outlet.hq',
                "{$outlet->name} dijadikan outlet pusat",
                $previousHq !== null ? [['Pusat', $previousHq, $outlet->name]] : [],
            );
        }
        if ($before['is_active'] !== $outlet->is_active) {
            self::record(
                'outlet.switched',
                $outlet->is_active ? "Outlet {$outlet->name} diaktifkan lagi" : "Outlet {$outlet->name} dinonaktifkan",
            );
        }
    }

    public static function outletTokenIssued(LoyaltyOutlet $outlet): void
    {
        self::record('outlet.token', "Token API {$outlet->name} diganti");
    }

    /**
     * Who made the current request.
     *
     * @return array{source: string, loyalty_outlet_id: int|null, loyalty_admin_id: int|null, actor_name: string|null}
     */
    private static function actor(): array
    {
        $request = request();
        $outlet = $request->attributes->get(AuthenticatePosApi::OUTLET);
        if ($outlet instanceof LoyaltyOutlet) {
            $user = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', rawurldecode((string) $request->header(self::POS_USER_HEADER))) ?? '');

            return [
                'source' => LoyaltyActivityLog::SOURCE_POS,
                'loyalty_outlet_id' => $outlet->id,
                'loyalty_admin_id' => null,
                'actor_name' => $user !== '' ? Str::limit($user, 100, '') : null,
            ];
        }

        $admin = Auth::user();
        if ($admin instanceof LoyaltyAdmin) {
            return [
                'source' => LoyaltyActivityLog::SOURCE_DASHBOARD,
                'loyalty_outlet_id' => null,
                'loyalty_admin_id' => $admin->id,
                'actor_name' => $admin->name,
            ];
        }

        return [
            'source' => LoyaltyActivityLog::SOURCE_TERMINAL,
            'loyalty_outlet_id' => null,
            'loyalty_admin_id' => null,
            'actor_name' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, string>  $labels  key => label
     * @param  callable(string, mixed): string  $format
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function diff(array $before, array $after, array $labels, callable $format): array
    {
        $changes = [];
        foreach ($labels as $key => $label) {
            $old = $format($key, $before[$key] ?? null);
            $new = $format($key, $after[$key] ?? null);
            if ($old !== $new) {
                $changes[] = [$label, $old, $new];
            }
        }

        return $changes;
    }

    private static function ruleValue(string $rule, mixed $value): string
    {
        $value = (int) $value;

        return match ($rule) {
            'min_order_total' => 'Rp'.number_format($value, 0, ',', '.'),
            'max_stamps_per_day' => $value === 0 ? 'Tanpa batas' : (string) $value,
            'card_valid_months' => "{$value} bulan",
            default => (string) $value,
        };
    }

    private static function rewardValue(string $field, mixed $value): string
    {
        if ($value instanceof LoyaltyRewardKind) {
            return $value->label();
        }

        return match (true) {
            $field === 'kind' && is_string($value) => LoyaltyRewardKind::tryFrom($value)?->label() ?? $value,
            $field === 'stamps_required' && $value === null => 'lepas dari kartu',
            $value === null || $value === '' => '-',
            default => (string) $value,
        };
    }
}
