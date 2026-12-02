<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CalendarReauthRequired;
use App\Models\OauthToken;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Calendar\CalendarOAuthCredentials;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OAuthTokenService
{
    public function __construct(
        private readonly OAuthCredentialService $credentialService,
        private readonly CalendarOAuthCredentials $calendarCredentials,
    ) {}

    /**
     * Get a valid access token for the user and provider.
     * Automatically refreshes if expired or expiring soon.
     */
    public function getValidToken(User $user, string $provider): ?string
    {
        $token = OauthToken::where('user_id', $user->id)
            ->where('provider', $provider)
            ->first();

        if (!$token) {
            return null;
        }

        if ($token->isExpiringSoon()) {
            $token = $this->refreshToken($token);
            if (!$token) {
                return null;
            }
        }

        return $token->access_token;
    }

    /**
     * Get a valid access token for the tenant and provider.
     * This is used for shared cloud storage (OneDrive/Google Drive).
     */
    public function getValidTenantToken(int $tenantId, string $provider): ?string
    {
        $token = OauthToken::where('tenant_id', $tenantId)
            ->where('provider', $provider)
            ->first();

        if (!$token) {
            return null;
        }

        if ($token->isExpiringSoon()) {
            $token = $this->refreshToken($token);
            if (!$token) {
                return null;
            }
        }

        return $token->access_token;
    }

    /**
     * Store or update OAuth tokens at tenant level.
     * The user_id records WHO connected it (for audit), but the token is shared.
     */
    public function storeTenantToken(int $tenantId, int $connectedByUserId, string $provider, array $tokenData): OauthToken
    {
        return OauthToken::updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'provider' => $provider,
            ],
            [
                'user_id' => $connectedByUserId,
                'access_token' => $tokenData['access_token'],
                'refresh_token' => $tokenData['refresh_token'] ?? null,
                'expires_at' => now()->addSeconds((int) ($tokenData['expires_in'] ?? 3600)),
                'scopes' => $tokenData['scopes'] ?? null,
            ]
        );
    }

    /**
     * Revoke tenant-level OAuth token for a provider.
     */
    public function revokeTenantToken(int $tenantId, string $provider): bool
    {
        $deleted = OauthToken::where('tenant_id', $tenantId)
            ->where('provider', $provider)
            ->delete();

        return $deleted > 0;
    }

    /**
     * Check if a tenant has a valid token for a provider.
     */
    public function hasTenantToken(int $tenantId, string $provider): bool
    {
        $token = OauthToken::where('tenant_id', $tenantId)
            ->where('provider', $provider)
            ->first();

        return $token !== null && !$token->isExpired();
    }

    /**
     * Refresh an OAuth token using the provider's token endpoint.
     * Uses a cache lock to prevent race conditions.
     */
    public function refreshToken(OauthToken $token): ?OauthToken
    {
        $lockKey = "oauth_refresh_{$token->tenant_id}_{$token->provider}";

        $lock = Cache::lock($lockKey, 10);

        if (!$lock->get()) {
            // Another process is refreshing; wait and re-fetch
            sleep(1);
            return $token->fresh();
        }

        try {
            if (!$token->refresh_token) {
                Log::error('OAuth token refresh failed: no refresh token', [
                    'user_id' => $token->user_id,
                    'provider' => $token->provider,
                ]);
                return null;
            }

            $tenant = Tenant::find($token->tenant_id);
            $credentials = $this->getCredentialsForProvider($token->provider, $tenant);

            if (!$credentials) {
                Log::error('OAuth token refresh failed: no credentials found', [
                    'user_id' => $token->user_id,
                    'provider' => $token->provider,
                ]);
                return null;
            }

            $response = match ($token->provider) {
                'microsoft' => $this->refreshMicrosoftToken($token, $credentials),
                'google' => $this->refreshGoogleToken($token, $credentials),
                default => null,
            };

            if (!$response) {
                return null;
            }

            $token->update([
                'access_token' => $response['access_token'],
                'refresh_token' => $response['refresh_token'] ?? $token->refresh_token,
                'expires_at' => now()->addSeconds((int) $response['expires_in']),
            ]);

            return $token->fresh();
        } catch (\Exception $e) {
            Log::error('OAuth token refresh exception', [
                'user_id' => $token->user_id,
                'provider' => $token->provider,
                'error' => $e->getMessage(),
            ]);
            return null;
        } finally {
            $lock->release();
        }
    }

    /**
     * Store or update OAuth tokens after a successful authorization flow.
     */
    public function storeToken(User $user, string $provider, array $tokenData): OauthToken
    {
        return OauthToken::updateOrCreate(
            [
                'user_id' => $user->id,
                'provider' => $provider,
            ],
            [
                'tenant_id' => $user->tenant_id,
                'access_token' => $tokenData['access_token'],
                'refresh_token' => $tokenData['refresh_token'] ?? null,
                'expires_at' => now()->addSeconds((int) ($tokenData['expires_in'] ?? 3600)),
                'scopes' => $tokenData['scopes'] ?? null,
            ]
        );
    }

    /**
     * Revoke and delete a user's OAuth token for a provider.
     */
    public function revokeToken(User $user, string $provider): bool
    {
        $deleted = OauthToken::where('user_id', $user->id)
            ->where('provider', $provider)
            ->delete();

        return $deleted > 0;
    }

    /**
     * Check if a user has a valid token for a provider.
     */
    public function hasValidToken(User $user, string $provider): bool
    {
        $token = OauthToken::where('user_id', $user->id)
            ->where('provider', $provider)
            ->first();

        return $token !== null && !$token->isExpired();
    }

    /**
     * Store or update OAuth calendar tokens at user level (purpose='calendar').
     */
    public function storeUserCalendarToken(User $user, string $provider, array $tokenData): OauthToken
    {
        return OauthToken::updateOrCreate(
            [
                'user_id'  => $user->id,
                'provider' => $provider,
                'purpose'  => 'calendar',
            ],
            [
                'tenant_id'     => $user->tenant_id,
                'access_token'  => $tokenData['access_token'],
                'refresh_token' => $tokenData['refresh_token'] ?? null,
                'expires_at'    => now()->addSeconds((int) ($tokenData['expires_in'] ?? 3600)),
                'scopes'        => $tokenData['scopes'] ?? null,
            ]
        );
    }

    /**
     * Get a valid calendar access token for a user and provider.
     *
     * Spec 76 F0 (M1, SEC-13): never fails silently. A token that can no longer be
     * used throws CalendarReauthRequired (the connection must be re-authorized);
     * a transient failure (network, 5xx, lock timeout) throws RuntimeException so
     * it counts towards the circuit breaker.
     *
     * @throws CalendarReauthRequired
     * @throws \RuntimeException
     */
    public function getValidUserCalendarToken(User $user, string $provider): string
    {
        $token = OauthToken::where('user_id', $user->id)
            ->where('provider', $provider)
            ->where('purpose', 'calendar')
            ->first();

        if (!$token) {
            throw new CalendarReauthRequired('no_token');
        }

        if ($token->isExpiringSoon()) {
            $token = $this->refreshUserCalendarToken($token);
        }

        return $token->access_token;
    }

    /**
     * Spec 76 F0 (M2, SEC-12) — one lock per token (not per tenant/provider, which
     * made concurrent users get a stale expired token), re-read after acquiring it,
     * and the calendar-only credentials/directory (SEC-2).
     */
    private function refreshUserCalendarToken(OauthToken $token): OauthToken
    {
        try {
            // Lock TTL (60 s) > HTTP timeout (20 s) so it cannot expire mid-refresh;
            // waiters block up to 25 s, enough to receive the refreshed token.
            return Cache::lock("oauth_refresh:{$token->id}", 60)->block(25, function () use ($token) {
                $current = $token->fresh();
                if (!$current) {
                    throw new CalendarReauthRequired('no_token');
                }
                if (!$current->isExpiringSoon()) {
                    return $current; // refreshed by another process while we waited
                }
                if (!$current->refresh_token) {
                    throw new CalendarReauthRequired('no_refresh_token');
                }

                $credentials = $this->calendarCredentials->for($current->provider, Tenant::find($current->tenant_id));
                if (!$credentials) {
                    throw new CalendarReauthRequired('not_configured');
                }

                $endpoint = $current->provider === 'microsoft'
                    ? CalendarOAuthCredentials::tokenEndpoint($credentials['directory_id'])
                    : 'https://oauth2.googleapis.com/token';

                $payload = [
                    'grant_type'    => 'refresh_token',
                    'client_id'     => $credentials['client_id'],
                    'client_secret' => $credentials['client_secret'],
                    'refresh_token' => $current->refresh_token,
                ];
                if ($current->provider === 'microsoft') {
                    $payload['scope'] = CalendarOAuthCredentials::MICROSOFT_SCOPES;
                }

                $response = Http::timeout(20)->asForm()->post($endpoint, $payload);

                if (!$response->successful()) {
                    $error = $response->json('error');
                    // SEC-15: only the enumerated error code, never the description/body.
                    Log::warning('Calendar token refresh failed', [
                        'user_id'  => $current->user_id,
                        'provider' => $current->provider,
                        'status'   => $response->status(),
                        'error'    => is_string($error) ? $error : null,
                    ]);

                    $reauth = $response->status() < 500
                        ? CalendarReauthRequired::fromEntraError(is_string($error) ? $error : null, (string) $response->json('error_description'))
                        : null;

                    throw $reauth ?? new \RuntimeException("Calendar token refresh failed (HTTP {$response->status()})");
                }

                $current->forceFill([
                    'access_token'  => $response->json('access_token'),
                    'refresh_token' => $response->json('refresh_token') ?: $current->refresh_token,
                    'expires_at'    => now()->addSeconds((int) $response->json('expires_in', 3600)),
                ])->save();

                return $current;
            });
        } catch (LockTimeoutException) {
            throw new \RuntimeException('Calendar token refresh lock timeout');
        }
    }

    /**
     * Revoke a user's calendar OAuth token for a provider.
     */
    public function revokeUserCalendarToken(User $user, string $provider): bool
    {
        return OauthToken::where('user_id', $user->id)
            ->where('provider', $provider)
            ->where('purpose', 'calendar')
            ->delete() > 0;
    }

    /**
     * Check if a user has a valid calendar token for a provider.
     */
    public function hasUserCalendarToken(User $user, string $provider): bool
    {
        $token = OauthToken::where('user_id', $user->id)
            ->where('provider', $provider)
            ->where('purpose', 'calendar')
            ->first();

        return $token !== null && !$token->isExpired();
    }

    /**
     * Get credentials for a provider using OAuthCredentialService.
     */
    private function getCredentialsForProvider(string $provider, $tenant): ?array
    {
        return match ($provider) {
            'microsoft' => $this->credentialService->getMicrosoftCredentials($tenant),
            'google' => $this->credentialService->getGoogleCredentials($tenant),
            default => null,
        };
    }

    /**
     * Refresh a Microsoft OAuth token.
     */
    private function refreshMicrosoftToken(OauthToken $token, array $credentials): ?array
    {
        $scope = match ($token->purpose ?? 'storage') {
            'calendar' => CalendarOAuthCredentials::MICROSOFT_SCOPES,
            default    => 'Files.ReadWrite.All Sites.ReadWrite.All offline_access',
        };

        $response = Http::timeout(30)->asForm()->post(
            'https://login.microsoftonline.com/common/oauth2/v2.0/token',
            [
                'grant_type'    => 'refresh_token',
                'client_id'     => $credentials['client_id'],
                'client_secret' => $credentials['client_secret'],
                'refresh_token' => $token->refresh_token,
                'scope'         => $scope,
            ]
        );

        if (!$response->successful()) {
            Log::error('Microsoft token refresh failed', [
                'user_id' => $token->user_id,
                'status' => $response->status(),
                'error' => $response->json('error_description', $response->json('error', 'Unknown error')),
            ]);
            return null;
        }

        return $response->json();
    }

    /**
     * Refresh a Google OAuth token.
     */
    private function refreshGoogleToken(OauthToken $token, array $credentials): ?array
    {
        $response = Http::timeout(30)->asForm()->post(
            'https://oauth2.googleapis.com/token',
            [
                'grant_type' => 'refresh_token',
                'client_id' => $credentials['client_id'],
                'client_secret' => $credentials['client_secret'],
                'refresh_token' => $token->refresh_token,
            ]
        );

        if (!$response->successful()) {
            Log::error('Google token refresh failed', [
                'user_id' => $token->user_id,
                'status' => $response->status(),
                'error' => $response->json('error_description', $response->json('error', 'Unknown error')),
            ]);
            return null;
        }

        return $response->json();
    }
}
