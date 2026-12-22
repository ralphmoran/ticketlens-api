<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class License extends Model
{
    protected $fillable = ['user_id', 'issued_by_user_id', 'lemon_key_hash', 'status', 'tier', 'seats', 'expires_at', 'granted_by_owner_as_addon'];

    protected $casts = ['expires_at' => 'datetime', 'granted_by_owner_as_addon' => 'boolean'];

    /** Active status and not past expiry — the query form of isActive(). */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', 'active')
              ->where(function (Builder $q): void {
                  $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
              });
    }

    /** Licenses that grant a plan. Team Access add-on rows carry seats only. */
    public function scopePurchased(Builder $query): void
    {
        $query->where('granted_by_owner_as_addon', false);
    }

    /**
     * The license that sets a manager's seat limit. A manager can hold a paid
     * license (Free/Pro: 1 seat) and a Team Access addon (2+) at once, so the
     * one with the most seats wins.
     */
    public static function seatLicenseFor(User $manager): ?self
    {
        return self::where('user_id', $manager->id)->active()->orderByDesc('seats')->latest()->first();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    public function isOwnerIssued(): bool
    {
        return $this->issued_by_user_id !== null;
    }

    public function isActive(): bool
    {
        if ($this->status !== 'active') {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->isFuture();
    }
}
