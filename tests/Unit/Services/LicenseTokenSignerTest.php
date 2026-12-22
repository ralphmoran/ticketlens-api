<?php

namespace Tests\Unit\Services;

use App\Services\LicenseTokenSigner;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class LicenseTokenSignerTest extends TestCase
{
    private string $publicKey;
    private string $secretB64;

    protected function setUp(): void
    {
        $pair            = sodium_crypto_sign_keypair();
        $this->publicKey = sodium_crypto_sign_publickey($pair);
        $this->secretB64 = base64_encode(sodium_crypto_sign_secretkey($pair));
        Carbon::setTestNow('2026-12-12T00:00:00Z');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    private function signer(?string $kid = 'k1', ?string $secret = 'default'): LicenseTokenSigner
    {
        return new LicenseTokenSigner($kid, $secret === 'default' ? $this->secretB64 : $secret);
    }

    private function b64u(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private function unb64u(string $s): string
    {
        return base64_decode(strtr($s, '-_', '+/'));
    }

    /** @return array{0: array, 1: bool} claims and signature validity */
    private function open(string $token): array
    {
        [$payload, $sig] = explode('.', $token);
        $ok = sodium_crypto_sign_verify_detached($this->unb64u($sig), $payload, $this->publicKey);

        return [json_decode($this->unb64u($payload), true), $ok];
    }

    public function test_license_token_verifies_with_the_public_key(): void   // B1
    {
        $token = $this->signer()->licenseToken('TL-FIXTURE-KEY', 'pro', null);

        [$claims, $ok] = $this->open($token);
        $this->assertTrue($ok);
        $this->assertSame(1, $claims['v']);
        $this->assertSame('license', $claims['typ']);
        $this->assertSame('k1', $claims['kid']);
        $this->assertSame('pro', $claims['tier']);
        $this->assertSame(hash('sha256', 'TL-FIXTURE-KEY'), $claims['sub']);
    }

    public function test_license_token_not_after_is_thirty_days_out(): void
    {
        [$claims] = $this->open($this->signer()->licenseToken('TL-X', 'team', null));

        $this->assertSame(Carbon::now()->addDays(30)->toIso8601String(), $claims['notAfter']);
        $this->assertArrayNotHasKey('expiresAt', $claims);
    }

    public function test_license_token_not_after_never_exceeds_expiry(): void   // B3
    {
        $expires = Carbon::now()->addDays(5);

        [$claims] = $this->open($this->signer()->licenseToken('TL-X', 'pro', $expires));

        $this->assertSame($expires->toIso8601String(), $claims['notAfter']);
        $this->assertSame($expires->toIso8601String(), $claims['expiresAt']);
    }

    public function test_tier_token_is_typed_and_lasts_seven_days(): void
    {
        [$claims, $ok] = $this->open($this->signer()->tierToken('team', hash('sha256', 'cli-token')));

        $this->assertTrue($ok);
        $this->assertSame('tier', $claims['typ']);
        $this->assertSame('team', $claims['tier']);
        $this->assertSame(hash('sha256', 'cli-token'), $claims['sub']);
        $this->assertSame(Carbon::now()->addDays(7)->toIso8601String(), $claims['notAfter']);
    }

    public function test_tampered_payload_fails_verification(): void
    {
        [$payload, $sig] = explode('.', $this->signer()->licenseToken('TL-X', 'pro', null));
        $forged = $this->b64u(str_replace('"pro"', '"team"', $this->unb64u($payload))) . '.' . $sig;

        [, $ok] = $this->open($forged);
        $this->assertFalse($ok);
    }

    public function test_disabled_without_key_and_returns_no_token(): void   // B4
    {
        foreach ([[null, null], ['k1', null], [null, $this->secretB64], ['k1', ''], ['k1', 'not-base64!!'], ['k1', base64_encode('short')]] as [$kid, $secret]) {
            $signer = new LicenseTokenSigner($kid, $secret);
            $this->assertFalse($signer->enabled());
            $this->assertNull($signer->licenseToken('TL-X', 'pro', null));
            $this->assertNull($signer->tierToken('pro', 'abc'));
        }
    }

    public function test_a_64_byte_blob_that_is_not_a_real_secret_key_is_rejected(): void
    {
        $signer = new LicenseTokenSigner('k1', base64_encode(random_bytes(SODIUM_CRYPTO_SIGN_SECRETKEYBYTES)));

        $this->assertFalse($signer->enabled());
        $this->assertNull($signer->licenseToken('TL-X', 'pro', null));
    }

    public function test_an_unencodable_kid_returns_no_token_instead_of_throwing(): void
    {
        $signer = new LicenseTokenSigner("bad\xB1\x31", $this->secretB64);

        $this->assertNull($signer->licenseToken('TL-X', 'pro', null));
        $this->assertNull($signer->tierToken('team', 'abc'));
    }

    public function test_free_tier_gets_no_token(): void
    {
        $this->assertNull($this->signer()->tierToken('free', 'abc'));
        $this->assertNull($this->signer()->licenseToken('TL-X', 'free', null));
    }

    public function test_a_kid_the_cli_cannot_read_disables_signing(): void
    {
        foreach (['a:b', 'a b', "a\n", "a\xB1"] as $kid) {
            $this->assertFalse($this->signer($kid)->enabled(), bin2hex($kid));
            $this->assertNull($this->signer($kid)->tierToken('pro', 'subject'));
        }

        $this->assertTrue($this->signer('2027a.b_c-d')->enabled());
    }
}
