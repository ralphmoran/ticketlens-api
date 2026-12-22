<?php

namespace App\Services;

use RuntimeException;

class WebhookResponseTooLarge extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Webhook response too large.');
    }
}
