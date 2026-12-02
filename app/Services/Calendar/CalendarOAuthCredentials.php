<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\Models\Tenant;
use App\Services\OAuthCredentialService;

/**
 * Spec 76 F0 (N4, M13/I3, SEC-2) — credentials used ONLY for user calendar sync.
 *
 * Microsoft: always the SYSTEM Entra app (D2), never a firm's own `ms_client_id`
 * (those stay for OneDrive/SharePoint storage), and always the configured single
 * directory (D16) for authorize, code exchange and refresh — never `/common`,
 * which a single-tenant app rejects (AADSTS50194).
 *
 * Google: unchanged (firm credentials with system fallback).
 */
class CalendarOAuthCredentials
{
    /** Delegated scopes requested at authorize, code exchange and refresh (must match). */
    public const MICROSOFT_SCOPES = 'Calendars.ReadWrite offline_access User.Read';

    public function __construct(private readonly OAuthCredentialService $credentialService) {}

    /**
     * @return array{client_id: string, client_secret: string, directory_id: string}|null
     *         null when the system app or a concrete directory is not configured.
     */
    public function microsoft(): ?array
    {
        $clientId = config('services.microsoft.client_id');
        $secret = config('services.microsoft.client_secret');
        $directory = self::directory();

        if (empty($clientId) || empty($secret) || $directory === null) {
            return null;
        }

        return ['client_id' => $clientId, 'client_secret' => $secret, 'directory_id' => $directory];
    }

    /** The Entra directory (MICROSOFT_TENANT_ID). Multi-tenant aliases are rejected. */
    public static function directory(): ?string
    {
        $directory = trim((string) config('services.microsoft.tenant', ''));

        if ($directory === '' || in_array(strtolower($directory), ['common', 'organizations', 'consumers'], true)) {
            return null;
        }

        return $directory;
    }

    public static function tokenEndpoint(string $directoryId): string
    {
        return 'https://login.microsoftonline.com/' . rawurlencode($directoryId) . '/oauth2/v2.0/token';
    }

    public static function authorizeEndpoint(string $directoryId): string
    {
        return 'https://login.microsoftonline.com/' . rawurlencode($directoryId) . '/oauth2/v2.0/authorize';
    }

    public function google(?Tenant $tenant): ?array
    {
        return $this->credentialService->getGoogleCredentials($tenant);
    }

    public function for(string $provider, ?Tenant $tenant): ?array
    {
        return $provider === 'microsoft' ? $this->microsoft() : $this->google($tenant);
    }
}
