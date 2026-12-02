<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Spec 76 F0 (M1, SEC-13) — the user's delegated calendar token can no longer be
 * used (revoked, expired refresh token, MFA/consent required, missing). Sync for
 * that connection stops and the user must reconnect; retrying will not help.
 */
class CalendarReauthRequired extends \RuntimeException
{
    /** Enumerated reasons — safe to store and show (never provider messages). */
    public const REASONS = [
        'invalid_grant',
        'interaction_required',
        'consent_required',
        'no_refresh_token',
        'no_token',
        'not_configured',
        'app_changed',
    ];

    public function __construct(public readonly string $reason)
    {
        parent::__construct("Calendar re-authorization required: {$reason}");
    }

    /** Map an Entra ID token-endpoint error to a reauth reason, or null if transient. */
    public static function fromEntraError(?string $error, ?string $description = null): ?self
    {
        $codes = (string) $error . ' ' . (string) $description;

        if (str_contains($codes, 'interaction_required') || str_contains($codes, 'AADSTS50076') || str_contains($codes, 'AADSTS50079')) {
            return new self('interaction_required');
        }
        if (str_contains($codes, 'consent_required') || str_contains($codes, 'AADSTS65001')) {
            return new self('consent_required');
        }
        if ($error === 'invalid_grant' || $error === 'unauthorized_client' || $error === 'invalid_client') {
            return new self('invalid_grant');
        }

        return null;
    }
}
