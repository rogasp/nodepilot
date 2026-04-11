<?php

namespace App\Domain\Ssh;

use Throwable;

final class TransientSshFailureDetector
{
    /**
     * @var list<string>
     */
    private const TRANSIENT_PATTERNS = [
        'kex_exchange_identification',
        'connection refused',
        'connection reset by peer',
        'connection timed out',
        'operation timed out',
        'connection closed by ',
        'connection closed by remote host',
        'client_loop: send disconnect: broken pipe',
        'broken pipe',
        'banner exchange',
    ];

    public static function isTransient(Throwable|string $failure): bool
    {
        $message = $failure instanceof Throwable
            ? $failure->getMessage()
            : $failure;

        $normalized = strtolower(trim($message));

        if ($normalized === '') {
            return false;
        }

        foreach (self::TRANSIENT_PATTERNS as $pattern) {
            if (str_contains($normalized, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
