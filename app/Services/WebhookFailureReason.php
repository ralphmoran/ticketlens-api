<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use InvalidArgumentException;
use Throwable;

/**
 * Reduces a failed send to a short code that is safe to store and show. Exception messages
 * are read for classification only; none of their text reaches the code or label.
 */
final class WebhookFailureReason
{
    private const LABELS = [
        'timeout'     => 'Timed out',
        'tls'         => 'TLS certificate or handshake error',
        'unreachable' => 'Could not connect',
        'url_refused' => 'URL refused: host must resolve to a public address',
        'too_large'   => 'Response too large',
        'error'       => 'Unexpected error',
    ];

    /** cURL error numbers for TLS connect, peer verification and certificate problems. */
    private const CURL_TLS_ERRORS = [35, 51, 53, 54, 58, 59, 60, 77, 80, 83, 90, 91];

    private const CURL_TIMEOUT_ERROR = 28;

    public static function fromStatus(int $status): string
    {
        return "http_{$status}";
    }

    public static function fromThrowable(Throwable $e): string
    {
        for ($cause = $e; $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof WebhookResponseTooLarge) {
                return 'too_large';
            }
        }

        return match (true) {
            $e instanceof InvalidArgumentException => 'url_refused',
            $e instanceof RequestException         => self::fromStatus($e->response->status()),
            $e instanceof ConnectionException      => self::fromCurlMessage($e->getMessage()),
            default                                => 'error',
        };
    }

    public static function label(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }

        return str_starts_with($code, 'http_')
            ? 'HTTP ' . substr($code, 5)
            : self::LABELS[$code] ?? self::LABELS['error'];
    }

    private static function fromCurlMessage(string $message): string
    {
        $errno = preg_match('/cURL error (\d+)/', $message, $match) ? (int) $match[1] : 0;

        return match (true) {
            $errno === self::CURL_TIMEOUT_ERROR           => 'timeout',
            in_array($errno, self::CURL_TLS_ERRORS, true) => 'tls',
            default                                       => 'unreachable',
        };
    }
}
