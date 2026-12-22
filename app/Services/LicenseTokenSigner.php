<?php

namespace App\Services;

use Illuminate\Support\Carbon;

/**
 * Signs short-lived entitlement claims with Ed25519 so the CLI can verify them
 * offline against an embedded public key. A client cannot forge one.
 *
 * Wire format: base64url(json claims) "." base64url(signature over the first part).
 * The private key lives in env only. A missing or malformed key disables signing:
 * callers get null and omit the token, never an error.
 */
final class LicenseTokenSigner
{
    public const TYPE_LICENSE = 'license';
    public const TYPE_TIER    = 'tier';

    private const VERSION          = 1;
    private const LICENSE_TTL_DAYS = 30;
    private const TIER_TTL_DAYS    = 7;
    private const PAID_TIERS       = ['pro', 'team', 'enterprise'];
    // The CLI reads `kid:public`; other characters break that pair or the token's JSON.
    private const KID_PATTERN      = '/^[A-Za-z0-9._-]+$/D';

    private readonly ?string $secretKey;

    public function __construct(private readonly ?string $kid, #[\SensitiveParameter] ?string $secretKeyBase64)
    {
        $this->secretKey = $this->decodeSecretKey($secretKeyBase64);
    }

    public function enabled(): bool
    {
        return preg_match(self::KID_PATTERN, (string) $this->kid) === 1 && $this->secretKey !== null;
    }

    /** The `kid:public` pair the CLI must embed, or null when signing is off. Safe to print. */
    public function publicAnchor(): ?string
    {
        return $this->enabled()
            ? $this->kid . ':' . base64_encode(sodium_crypto_sign_publickey_from_secretkey($this->secretKey))
            : null;
    }

    public function licenseToken(string $rawKey, string $tier, ?Carbon $expiresAt): ?string
    {
        $claims = $this->claims(self::TYPE_LICENSE, hash('sha256', $rawKey), $tier, self::LICENSE_TTL_DAYS, $expiresAt);

        return $this->signOrNull($claims);
    }

    public function tierToken(string $tier, string $subjectHash): ?string
    {
        $claims = $this->claims(self::TYPE_TIER, $subjectHash, $tier, self::TIER_TTL_DAYS, null);

        return $this->signOrNull($claims);
    }

    private function claims(string $type, string $subject, string $tier, int $ttlDays, ?Carbon $expiresAt): ?array
    {
        if (! $this->enabled() || ! in_array($tier, self::PAID_TIERS, true)) {
            return null;
        }

        $now      = Carbon::now();
        $notAfter = $now->copy()->addDays($ttlDays);
        if ($expiresAt !== null && $expiresAt->lt($notAfter)) {
            $notAfter = $expiresAt;
        }
        $claims   = [
            'v'        => self::VERSION,
            'typ'      => $type,
            'kid'      => $this->kid,
            'sub'      => $subject,
            'tier'     => $tier,
            'iat'      => $now->toIso8601String(),
            'notAfter' => $notAfter->toIso8601String(),
        ];

        if ($expiresAt !== null) {
            $claims['expiresAt'] = $expiresAt->toIso8601String();
        }

        return $claims;
    }

    /** Signing must never take an endpoint down: any failure means "no token". */
    private function signOrNull(?array $claims): ?string
    {
        if ($claims === null) {
            return null;
        }

        try {
            return $this->sign($claims);
        } catch (\Throwable) {
            return null;
        }
    }

    private function sign(array $claims): string
    {
        $payload   = $this->base64Url(json_encode($claims, JSON_THROW_ON_ERROR));
        $signature = sodium_crypto_sign_detached($payload, $this->secretKey);

        return $payload . '.' . $this->base64Url($signature);
    }

    private function decodeSecretKey(?string $base64): ?string
    {
        if ($base64 === null || $base64 === '' || ! extension_loaded('sodium')) {
            return null;
        }
        $raw = base64_decode($base64, true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            return null;
        }

        // A secret key is seed (32) plus public key (32). Re-derive it from the seed so a
        // wrong or half-pasted value is rejected here, not shipped as tokens nothing verifies.
        $derived = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(substr($raw, 0, 32)));

        return hash_equals($derived, $raw) ? $raw : null;
    }

    private function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
