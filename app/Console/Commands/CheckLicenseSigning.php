<?php

namespace App\Console\Commands;

use App\Services\LicenseTokenSigner;
use Illuminate\Console\Command;

class CheckLicenseSigning extends Command
{
    protected $signature   = 'license:check-signing';
    protected $description = 'Fail unless the license signing key is set and usable';

    public function handle(LicenseTokenSigner $signer): int
    {
        $anchor = $signer->publicAnchor();

        if ($anchor === null) {
            $this->error('License signing is OFF: set LICENSE_SIGNING_KID and LICENSE_SIGNING_SECRET_KEY to a valid pair.');

            return self::FAILURE;
        }

        $this->info('License signing is ON. The CLI release must embed this public key:');
        $this->line($anchor);

        return self::SUCCESS;
    }
}
