<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * An outlet whose POS calls /api/pos/* with a token of its own. Only the
 * token's SHA-256 is kept (api_token_hash): issueToken() gives the token
 * once. is_hq: its admins set the stamp card's rules and rewards; every
 * outlet hands out stamps and rewards on the same cards.
 * token_last_used_at: its POS last called with that token (null: never).
 */
#[Fillable(['code', 'name', 'is_hq', 'is_active'])]
#[Hidden(['api_token_hash'])]
class LoyaltyOutlet extends Model
{
    protected $attributes = [
        'is_hq' => false,
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'is_hq' => 'boolean',
            'is_active' => 'boolean',
            'token_last_used_at' => 'datetime',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The active outlet a POS token belongs to.
     */
    public static function findByToken(string $token): ?self
    {
        if ($token === '') {
            return null;
        }

        return static::query()
            ->where('api_token_hash', self::hashToken($token))
            ->where('is_active', true)
            ->first();
    }

    /**
     * The HQ outlet: whose stamps the demo commands and seeders give.
     */
    public static function hq(): ?self
    {
        return static::query()->where('is_hq', true)->where('is_active', true)->orderBy('id')->first();
    }

    /**
     * A new token for this outlet; the one before stops working. Saved here,
     * returned only this once.
     */
    public function issueToken(): string
    {
        $token = Str::random(64);

        $this->api_token_hash = self::hashToken($token);
        // Not used by any POS yet.
        $this->token_last_used_at = null;
        $this->save();

        return $token;
    }

    /**
     * A running POS calls at least every 5 minutes (its stamp resend loop reads
     * the program), so three missed calls count as disconnected.
     */
    public const CONNECTED_WITHIN_MINUTES = 15;

    /**
     * Its POS called with the token it has now within CONNECTED_WITHIN_MINUTES.
     */
    public function isConnected(): bool
    {
        return $this->token_last_used_at !== null
            && $this->token_last_used_at->gt(now()->subMinutes(self::CONNECTED_WITHIN_MINUTES));
    }

    /**
     * Its POS just called with its token: noted at most once a minute, and
     * without touching updated_at.
     */
    public function markTokenUsed(): void
    {
        if ($this->token_last_used_at !== null && $this->token_last_used_at->gt(now()->subMinute())) {
            return;
        }

        $this->token_last_used_at = now();
        static::query()->whereKey($this->id)->toBase()->update(['token_last_used_at' => $this->token_last_used_at]);
        $this->syncOriginalAttribute('token_last_used_at');
    }

    /**
     * @return array{code: string, name: string}
     */
    public function toSummary(): array
    {
        return ['code' => $this->code, 'name' => $this->name];
    }

    /**
     * @return HasMany<LoyaltyStamp, $this>
     */
    public function stamps(): HasMany
    {
        return $this->hasMany(LoyaltyStamp::class);
    }

    /**
     * @return HasMany<LoyaltyRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(LoyaltyRedemption::class);
    }
}
