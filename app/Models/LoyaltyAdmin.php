<?php

namespace App\Models;

use Database\Factories\LoyaltyAdminFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Someone who signs in to the loyalty dashboard (/admin): the outlets
 * (which is the pusat, whose POS sets the Stamp Card), their POS tokens and
 * the activity log.
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class LoyaltyAdmin extends Authenticatable
{
    /** @use HasFactory<LoyaltyAdminFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
        ];
    }
}
