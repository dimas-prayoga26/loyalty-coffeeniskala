<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of Dashboard → Log aktivitas (ActivityLog::record): who (an
 * outlet's POS and its user, an admin, or the terminal), what (action,
 * description) and the values it changed, in order (changes:
 * [["Stamp per kartu", "10", "8"]]).
 */
#[Fillable(['source', 'loyalty_outlet_id', 'loyalty_admin_id', 'actor_name', 'action', 'description', 'changes'])]
class LoyaltyActivityLog extends Model
{
    public const UPDATED_AT = null;

    public const SOURCE_POS = 'pos';

    public const SOURCE_DASHBOARD = 'dashboard';

    public const SOURCE_TERMINAL = 'terminal';

    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LoyaltyOutlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(LoyaltyOutlet::class, 'loyalty_outlet_id');
    }

    /**
     * @return BelongsTo<LoyaltyAdmin, $this>
     */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(LoyaltyAdmin::class, 'loyalty_admin_id');
    }

    /**
     * Where it was done, as the log shows it: the outlet's name for its POS,
     * "Dashboard" or "Terminal".
     */
    public function sourceLabel(): string
    {
        return match ($this->source) {
            self::SOURCE_POS => 'POS '.($this->outlet?->name ?? 'outlet terhapus'),
            self::SOURCE_DASHBOARD => 'Dashboard',
            default => 'Terminal',
        };
    }
}
