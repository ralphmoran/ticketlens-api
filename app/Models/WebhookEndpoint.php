<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Outbound webhook target for the public API. Payloads are signed with `secret`
 * and carry metadata only; integrators read ticket data through /v1/public.
 */
class WebhookEndpoint extends Model
{
    public const MAX_PER_USER = 5;

    /** Consecutive exhausted deliveries before the endpoint is switched off. */
    public const DISABLE_AFTER_FAILURES = 10;

    protected $fillable = ['user_id', 'url', 'secret', 'failure_count', 'last_failure_reason', 'last_delivered_at', 'disabled_at'];

    protected $casts = [
        'secret'            => 'encrypted',
        'last_delivered_at' => 'datetime',
        'disabled_at'       => 'datetime',
    ];

    protected $hidden = ['secret'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('disabled_at');
    }

    /** Whether the owner may still receive events: not suspended and on a tier with webhooks. */
    public function ownerEntitled(): bool
    {
        $user = $this->user;

        return $user && ! $user->suspended_at && ApiKey::entitles($user);
    }

    /** Queries the row directly: a stale model would skip columns it believes are unchanged. */
    public function recordSuccess(): void
    {
        static::whereKey($this->id)->update(['failure_count' => 0, 'last_failure_reason' => null, 'last_delivered_at' => now()]);
    }

    /** Also queried directly: the model was loaded before the handshake, and attempts may have written since. */
    public function reEnable(): void
    {
        static::whereKey($this->id)->update(['disabled_at' => null, 'failure_count' => 0, 'last_failure_reason' => null]);
    }

    /** Stored on every attempt; `failure_count` only rises once all retries are exhausted. */
    public function recordAttemptFailure(string $reason): void
    {
        static::whereKey($this->id)->update(['last_failure_reason' => $reason]);
    }

    /** Atomic: concurrent failed deliveries must not undercount, and a stale model must not re-enable. */
    public function recordFailure(): void
    {
        $query = static::whereKey($this->id);
        $query->increment('failure_count');

        static::whereKey($this->id)
            ->where('failure_count', '>=', self::DISABLE_AFTER_FAILURES)
            ->whereNull('disabled_at')
            ->update(['disabled_at' => now()]);

        $this->refresh();
    }
}
