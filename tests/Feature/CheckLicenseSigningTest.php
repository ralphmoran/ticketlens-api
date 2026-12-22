<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CheckLicenseSigningTest extends TestCase
{
    private function check(?string $kid, ?string $secret): array
    {
        config(['services.license_signing' => ['kid' => $kid, 'secret_key' => $secret]]);

        $exit = Artisan::call('license:check-signing');

        return [$exit, Artisan::output()];
    }

    public function test_a_valid_key_passes_and_prints_only_public_values(): void
    {
        $pair   = sodium_crypto_sign_keypair();
        $secret = base64_encode(sodium_crypto_sign_secretkey($pair));

        [$exit, $output] = $this->check('2027a', $secret);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('2027a:' . base64_encode(sodium_crypto_sign_publickey($pair)), $output);
        $this->assertStringNotContainsString($secret, $output);
    }

    public static function unusableSettings(): array
    {
        $valid = base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));

        return [
            'nothing set'          => [null, null],
            'empty strings'        => ['', ''],
            'no kid'               => ['', $valid],
            'no secret'            => ['2027a', ''],
            'not base64'           => ['2027a', 'not a key!'],
            'public key pasted in' => ['2027a', base64_encode(random_bytes(32))],
            'half a paste'         => ['2027a', substr($valid, 0, 44)],
            'mismatched halves'    => ['2027a', base64_encode(random_bytes(64))],
            'kid with a colon'     => ['2027:a', $valid],
            'kid with a space'     => ['2027 a', $valid],
            'kid not UTF-8'        => ["2027\xB1", $valid],
        ];
    }

    #[DataProvider('unusableSettings')]
    public function test_an_unusable_setting_fails(?string $kid, ?string $secret): void
    {
        [$exit, $output] = $this->check($kid, $secret);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('LICENSE_SIGNING_KID', $output);
        if ($secret !== null && $secret !== '') {
            $this->assertStringNotContainsString($secret, $output);
        }
    }
}
