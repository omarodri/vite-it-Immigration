<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Spec 76 F0 — typed error from a calendar provider API (Graph / Google) carrying
 * the HTTP status, so callers classify it without parsing messages.
 * The message never contains the provider's response body (SEC-15).
 */
class CalendarProviderException extends \RuntimeException
{
    public function __construct(string $provider, public readonly int $status)
    {
        parent::__construct("{$provider} calendar API error (HTTP {$status})");
    }

    public function isThrottled(): bool
    {
        return $this->status === 429;
    }
}
