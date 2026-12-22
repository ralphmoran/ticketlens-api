<?php

use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Deploys run `migrate` only, so the rows the app cannot work without are
 * inserted here: features, tier mappings and system brief templates.
 * The owner account stays a manual step; it needs a secret.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ReferenceDataSeeder)->run();
    }

    public function down(): void
    {
        // Irreversible: deleting these rows would cascade into user feature grants.
    }
};
