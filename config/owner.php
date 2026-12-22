<?php

use Database\Seeders\OwnerRecoverySeeder;

return [
    'email'    => env('OWNER_EMAIL', OwnerRecoverySeeder::DEFAULT_EMAIL),
    'password' => env('OWNER_PASSWORD', OwnerRecoverySeeder::DEFAULT_PASSWORD),
    'name'     => env('OWNER_NAME', 'Platform Owner'),
];
