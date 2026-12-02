<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\CalendarReauthRequired;
use App\Http\Controllers\Controller;
use App\Models\CalendarSyncStatus;
use App\Models\Event;
use App\Models\OauthToken;
use App\Services\Calendar\CalendarOAuthCredentials;
use App\Services\Calendar\CalendarSyncService;
use App\Services\OAuthTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * User-level calendar connections (Google / Microsoft).
 *
 * Spec 76 F0: delegated OAuth only (no application token, no auto-connect, no
 * auto-provisioning), Microsoft always through the system app and the configured
 * single directory, disconnect really stops sync, errors are enumerated codes.
 * (F1 will bind the OAuth flow to the user's session — H5.)
 */
class UserCalendarOAuthController extends Controller
{
    public function __construct(
        private readonly OAuthTokenService $tokenService,
        private readonly CalendarOAuthCredentials $credentials,
        private readonly CalendarSyncService $syncService,
    ) {}

    /**
     * Return the provider's OAuth authorization URL. Every connection requires the
     * user's own sign-in and consent (D1) — there is no `auto_connected` path.
     */
    public function redirect(string $provider): JsonResponse
    {
        $user = Auth::user();
        $credentials = $this->credentials->for($provider, $user->tenant);

        if (!$credentials) {
            return response()->json(['error' => 'not_configured'], 422);
        }

        $state = Str::random(40);
        Cache::put("calendar_oauth_state:{$state}", $user->id, now()->addMinutes(10));

        $url = match ($provider) {
            'microsoft' => $this->buildMicrosoftAuthUrl($credentials, $state),
            default     => $this->buildGoogleAuthUrl($credentials, $state),
        };

        return response()->json(['url' => $url]);
    }

    /**
     * Handle the OAuth callback from the provider for calendar access.
     */
    public function callback(Request $request, string $provider): RedirectResponse
    {
        $profilePage = rtrim(config('app.url'), '/') . '/users/profile';

        // SEC-9 / B5: only enumerated codes travel in the URL — never the provider's
        // error_description (AADSTS details, trace ids) nor any free text.
        $fail = fn (string $code) => redirect("{$profilePage}?calendar_error={$code}");

        if ($request->has('error')) {
            Log::warning("Calendar OAuth {$provider} callback error", [
                'error' => (string) $request->input('error'),
            ]);

            return $fail($request->input('error') === 'access_denied' ? 'oauth_denied' : 'generic');
        }

        $code = $request->input('code');
        $state = $request->input('state');

        if (!$code) {
            return $fail('generic');
        }

        $userId = $state ? Cache::pull("calendar_oauth_state:{$state}") : null;

        if (!$userId) {
            Log::warning("Calendar OAuth {$provider} callback with invalid or reused state");
            return $fail('state_mismatch');
        }

        try {
            $user = \App\Models\User::findOrFail($userId);
            $credentials = $this->credentials->for($provider, $user->tenant);

            if (!$credentials) {
                return $fail('tenant_not_configured');
            }

            $tokenData = match ($provider) {
                'microsoft' => $this->exchangeMicrosoftCode($code, $credentials),
                'google'    => $this->exchangeGoogleCode($code, $credentials),
            };

            if (!$tokenData) {
                return $fail('token_exchange_failed');
            }

            $this->tokenService->storeUserCalendarToken($user, $provider, $tokenData);

            CalendarSyncStatus::withoutGlobalScopes()->updateOrCreate(
                ['user_id' => $user->id, 'provider' => $provider],
                [
                    'tenant_id'       => $user->tenant_id,
                    'status'          => 'active',
                    'error_count'     => 0,
                    'last_error'      => null,
                    'last_error_code' => null,
                    // A (re)connection is a fresh consent: backfill the whole window
                    // instead of resuming from a stale last_pull_at.
                    'last_pull_at'    => null,
                ]
            );

            // Initial backfill (non-fatal — the connection persists even if it fails).
            // Spec 76 F2 moves it to the queue (M12).
            try {
                $this->syncService->pullEvents($user, $provider);
            } catch (\Throwable $e) {
                Log::warning('Initial calendar backfill failed (non-fatal)', [
                    'user_id'  => $user->id,
                    'provider' => $provider,
                    'error'    => class_basename($e),
                ]);
            }

            return redirect("{$profilePage}?calendar_connected={$provider}");
        } catch (\Throwable $e) {
            Log::error("Calendar OAuth {$provider} callback exception", ['error' => class_basename($e)]);

            return $fail('generic');
        }
    }

    /**
     * Calendar connection status for the current user.
     *
     * Spec 76 F0 (M10): "connected" requires an ACTIVE status AND a stored token —
     * a status row alone (e.g. created by the old auto-provisioning) is not a
     * connection. Errors are exposed only as enumerated codes (B6).
     */
    public function status(): JsonResponse
    {
        $user = Auth::user();

        return response()->json([
            'microsoft' => $this->providerStatus($user, 'microsoft'),
            'google'    => $this->providerStatus($user, 'google'),
        ]);
    }

    /**
     * Disconnect a provider.
     *
     * Spec 76 F0 (H3, D7, §9.2 of Spec 73): the delegated token is DELETED, the
     * status becomes `paused` (no push, no pull from then on) and the events that
     * were synced stay in the app as a local copy (`sync_detached_at`).
     */
    public function disconnect(string $provider): JsonResponse
    {
        $user = Auth::user();

        $syncStatus = CalendarSyncStatus::where('user_id', $user->id)
            ->where('provider', $provider)
            ->first();

        $tokenDeleted = $this->tokenService->revokeUserCalendarToken($user, $provider);

        if (!$syncStatus && !$tokenDeleted) {
            return response()->json(['error' => 'no_connection'], 404);
        }

        $syncStatus?->update([
            'status'          => 'paused',
            'error_count'     => 0,
            'last_error'      => null,
            'last_error_code' => null,
        ]);

        // Only this provider's events: imported ones (sync_source) and local ones pushed
        // by this user. Spec 76 F2 adds `external_provider` to tell pushed-local events
        // apart per provider; until then D6 (one provider per user) keeps this exact.
        Event::where('tenant_id', $user->tenant_id)
            ->where('synced_by_user_id', $user->id)
            ->whereIn('sync_source', [$provider === 'google' ? 'google' : 'outlook', 'local'])
            ->whereNotNull('external_id')
            ->whereNull('sync_detached_at')
            ->update(['sync_detached_at' => now()]);

        return response()->json([
            'message' => ucfirst($provider) . ' calendar disconnected successfully.',
        ]);
    }

    /**
     * Reset the circuit breaker (`error`) and pull again. A connection whose token
     * is gone (`reauth_required`) or that was disconnected cannot be retried — the
     * user must connect again.
     */
    public function retry(Request $request, string $provider): JsonResponse
    {
        $user = Auth::user();

        $syncStatus = CalendarSyncStatus::where('user_id', $user->id)
            ->where('provider', $provider)
            ->first();

        if (!$syncStatus || $syncStatus->status === 'paused') {
            return response()->json(['error' => 'no_connection'], 404);
        }

        if ($syncStatus->status === 'reauth_required') {
            return response()->json(['error' => 'reauth_required'], 409);
        }

        $syncStatus->update([
            'status'          => 'active',
            'error_count'     => 0,
            'last_error'      => null,
            'last_error_code' => null,
        ]);

        try {
            $this->syncService->pullEvents($user, $provider);

            return response()->json([
                'success'   => true,
                'pulled_at' => now()->toIso8601String(),
                'provider'  => $provider,
            ]);
        } catch (CalendarReauthRequired) {
            return response()->json(['success' => false, 'error' => 'reauth_required'], 409);
        } catch (\Throwable $e) {
            Log::warning('Calendar retry pull failed', [
                'user_id'  => $user->id,
                'provider' => $provider,
                'error'    => class_basename($e),
            ]);

            // SEC-15 / B6: never return exception messages to the client.
            return response()->json(['success' => false, 'error' => 'sync_failed'], 502);
        }
    }

    /**
     * On-demand pull for the authenticated user (15-minute cooldown per provider).
     *
     * Spec 76 F0 (H2, H3, B1): never creates connections, only pulls ACTIVE ones,
     * and pulls each provider once (not every provider per iteration).
     */
    public function pull(): JsonResponse
    {
        $user = Auth::user();
        $cooldownMinutes = 15;

        if (!$this->syncService->isSyncable($user)) {
            return response()->json(['pulled' => false, 'reason' => 'no_connection']);
        }

        $statuses = CalendarSyncStatus::where('user_id', $user->id)
            ->where('status', 'active')
            ->get();

        if ($statuses->isEmpty()) {
            return response()->json(['pulled' => false, 'reason' => 'no_connection']);
        }

        $due = $statuses->filter(
            fn ($s) => $s->last_pull_at === null || $s->last_pull_at->lt(now()->subMinutes($cooldownMinutes))
        );

        if ($due->isEmpty()) {
            return response()->json(['pulled' => false, 'reason' => 'cooldown']);
        }

        $pulled = [];
        $errors = [];
        foreach ($due as $syncStatus) {
            try {
                $this->syncService->pullEvents($user, $syncStatus->provider);
                $pulled[] = $syncStatus->provider;
            } catch (CalendarReauthRequired) {
                $errors[] = ['provider' => $syncStatus->provider, 'error' => 'reauth_required'];
            } catch (\Throwable $e) {
                $errors[] = ['provider' => $syncStatus->provider, 'error' => 'sync_failed'];
                Log::warning('On-demand calendar pull failed', [
                    'user_id'  => $user->id,
                    'provider' => $syncStatus->provider,
                    'error'    => class_basename($e),
                ]);
            }
        }

        return response()->json([
            'pulled'    => true,
            'providers' => $pulled,
            'errors'    => $errors,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function providerStatus(\App\Models\User $user, string $provider): array
    {
        $sync = CalendarSyncStatus::where('user_id', $user->id)
            ->where('provider', $provider)
            ->first();

        $token = OauthToken::where('user_id', $user->id)
            ->where('provider', $provider)
            ->where('purpose', 'calendar')
            ->first();

        return [
            'credentials_configured' => $this->credentials->for($provider, $user->tenant) !== null,
            'connected'              => $sync?->status === 'active' && $token !== null,
            'sync_status'            => $sync?->status,
            'last_pull_at'           => $sync?->last_pull_at?->toIso8601String(),
            'last_push_at'           => $sync?->last_push_at?->toIso8601String(),
            'last_error_code'        => $sync?->last_error_code,
        ];
    }

    /**
     * Microsoft authorize URL — system app, configured directory (never /common).
     */
    private function buildMicrosoftAuthUrl(array $credentials, string $state): string
    {
        $params = http_build_query([
            'client_id'     => $credentials['client_id'],
            'response_type' => 'code',
            'redirect_uri'  => $this->getRedirectUri('microsoft'),
            'scope'         => CalendarOAuthCredentials::MICROSOFT_SCOPES,
            'state'         => $state,
            'response_mode' => 'query',
        ]);

        return CalendarOAuthCredentials::authorizeEndpoint($credentials['directory_id']) . "?{$params}";
    }

    /**
     * Build Google OAuth authorization URL for calendar access.
     */
    private function buildGoogleAuthUrl(array $credentials, string $state): string
    {
        $params = http_build_query([
            'client_id'     => $credentials['client_id'],
            'response_type' => 'code',
            'redirect_uri'  => $this->getRedirectUri('google'),
            'scope'         => 'https://www.googleapis.com/auth/calendar.events offline_access openid email',
            'state'         => $state,
            'access_type'   => 'offline',
            'prompt'        => 'consent',
        ]);

        return "https://accounts.google.com/o/oauth2/v2/auth?{$params}";
    }

    /**
     * Exchange the Microsoft authorization code — system app, configured directory.
     */
    private function exchangeMicrosoftCode(string $code, array $credentials): ?array
    {
        $response = Http::timeout(30)->asForm()->post(
            CalendarOAuthCredentials::tokenEndpoint($credentials['directory_id']),
            [
                'grant_type'    => 'authorization_code',
                'client_id'     => $credentials['client_id'],
                'client_secret' => $credentials['client_secret'],
                'code'          => $code,
                'redirect_uri'  => $this->getRedirectUri('microsoft'),
                'scope'         => CalendarOAuthCredentials::MICROSOFT_SCOPES,
            ]
        );

        if (!$response->successful()) {
            Log::error('Microsoft calendar token exchange failed', [
                'status' => $response->status(),
                'error'  => $response->json('error'),
            ]);
            return null;
        }

        $data = $response->json();

        return [
            'access_token'  => $data['access_token'],
            'refresh_token' => $data['refresh_token'] ?? null,
            'expires_in'    => $data['expires_in'] ?? 3600,
            'scopes'        => explode(' ', $data['scope'] ?? ''),
        ];
    }

    /**
     * Exchange Google authorization code for tokens.
     */
    private function exchangeGoogleCode(string $code, array $credentials): ?array
    {
        $response = Http::timeout(30)->asForm()->post(
            'https://oauth2.googleapis.com/token',
            [
                'grant_type'    => 'authorization_code',
                'client_id'     => $credentials['client_id'],
                'client_secret' => $credentials['client_secret'],
                'code'          => $code,
                'redirect_uri'  => $this->getRedirectUri('google'),
            ]
        );

        if (!$response->successful()) {
            Log::error('Google calendar token exchange failed', [
                'status' => $response->status(),
                'error'  => $response->json('error'),
            ]);
            return null;
        }

        $data = $response->json();

        return [
            'access_token'  => $data['access_token'],
            'refresh_token' => $data['refresh_token'] ?? null,
            'expires_in'    => $data['expires_in'] ?? 3600,
            'scopes'        => isset($data['scope']) ? explode(' ', $data['scope']) : [],
        ];
    }

    /**
     * Get the full redirect URI for a calendar OAuth provider.
     */
    private function getRedirectUri(string $provider): string
    {
        return rtrim(config('app.url'), '/') . "/api/calendar-oauth/{$provider}/callback";
    }
}
