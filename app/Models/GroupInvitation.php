<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A team invitation to an existing account. Membership starts only when it is accepted. */
class GroupInvitation extends Model
{
    public const VALID_DAYS = 7;

    protected $fillable = ['group_id', 'user_id', 'expires_at'];

    protected $casts = ['expires_at' => 'datetime'];

    public function scopeActive(Builder $query): void
    {
        $query->where('expires_at', '>', now());
    }

    public function isActive(): bool
    {
        return $this->expires_at->isFuture();
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
