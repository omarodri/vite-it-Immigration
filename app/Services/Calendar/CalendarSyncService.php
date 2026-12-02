<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\Exceptions\CalendarProviderException;
use App\Exceptions\CalendarReauthRequired;
use App\Models\CalendarSyncStatus;
use App\Models\Event;
use App\Models\OauthToken;
use App\Models\User;
use App\Services\OAuthTokenService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CalendarSyncService
{
    public static bool $isPulling = false;

    public function __construct(
        private readonly GoogleCalendarService $googleService,
        private readonly MicrosoftCalendarService $microsoftService,
        private readonly OAuthTokenService $tokenService,
    ) {}

    public function pushEvent(Event $event, User $user): void
    {
        $provider = $this->getConnectedProvider($user);
        if (!$provider || !$this->isSyncable($user)) return;

        try {
            [$service, $token] = $this->resolveServiceAndToken($provider, $user);
        } catch (CalendarReauthRequired $e) {
            // Retrying cannot help: stop here and ask the user to reconnect.
            $this->markReauthRequired($user, $provider, $e->reason);
            return;
        }

        try {
            if ($event->external_id) {
                $result = $service->updateEvent($token, $event->external_id, $event);
            } else {
                $result = $service->createEvent($token, $event);
            }

            if ($result) {
                $event->updateQuietly([
                    'external_id'       => $result['id'],
                    'external_etag'     => $result['etag'] ?? null,
                    'last_synced_at'    => now(),
                    'synced_by_user_id' => $user->id,
                    'sync_detached_at'  => null,
                ]);

                CalendarSyncStatus::where('user_id', $user->id)
                    ->where('provider', $provider)
                    ->update(['last_push_at' => now()]);
            }
        } catch (\Exception $e) {
            Log::error('Calendar pushEvent failed', [
                'event_id' => $event->id,
                'user_id'  => $user->id,
                'provider' => $provider,
                'error'    => class_basename($e),
            ]);
            throw $e;
        }
    }

    public function deleteExternalEvent(string $externalId, User $user): void
    {
        $provider = $this->getConnectedProvider($user);
        if (!$provider || !$this->isSyncable($user)) return;

        try {
            [$service, $token] = $this->resolveServiceAndToken($provider, $user);
        } catch (CalendarReauthRequired $e) {
            $this->markReauthRequired($user, $provider, $e->reason);
            return;
        }

        $service->deleteEvent($token, $externalId);
    }

    public function pullEvents(User $user, ?string $provider = null): void
    {
        if ($provider === null) {
            foreach ($this->getConnectedProviders($user) as $p) {
                $this->pullEvents($user, $p);
            }
            return;
        }

        $syncStatus = CalendarSyncStatus::where('user_id', $user->id)
            ->where('provider', $provider)
            ->first();

        // Spec 76 F0 (H3, D13): only an `active` connection of an active user/tenant syncs.
        // `paused` (disconnected), `error` (circuit open) and `reauth_required` never do.
        if (!$syncStatus || $syncStatus->status !== 'active' || !$this->isSyncable($user)) {
            return;
        }

        try {
            [$service, $token] = $this->resolveServiceAndToken($provider, $user);
        } catch (CalendarReauthRequired $e) {
            $this->markReauthRequired($user, $provider, $e->reason);
            throw $e;
        } catch (\Throwable $e) {
            $this->handlePullError($syncStatus, $e);
            throw $e;
        }

        $tenant          = $user->tenant;
        $backfillMonths  = $tenant->calendarBackfillMonths();
        $lookaheadMonths = $tenant->calendarLookaheadMonths();
        $since           = $syncStatus->last_pull_at ?? now()->subMonths($backfillMonths);
        $until           = now()->addMonths($lookaheadMonths);

        try {
            self::$isPulling = true;
            $externalEvents  = $service->listEvents($token, $since, $until);
            $this->processExternalEvents($externalEvents, $user, $provider);

            $syncStatus->update([
                'last_pull_at'    => now(),
                'status'          => 'active',
                'error_count'     => 0,
                'last_error'      => null,
                'last_error_code' => null,
            ]);
        } catch (CalendarReauthRequired $e) {
            $this->markReauthRequired($user, $provider, $e->reason);
            throw $e;
        } catch (\Throwable $e) {
            $this->handlePullError($syncStatus, $e);
            throw $e;
        } finally {
            self::$isPulling = false;
        }
    }

    private function handlePullError(CalendarSyncStatus $syncStatus, \Throwable $e): void
    {
        $newCount = $syncStatus->error_count + 1;
        // SEC-15 / B6: only an enumerated code reaches the DB and the API, never
        // exception messages (they may carry provider response fragments).
        $code = ($e instanceof CalendarProviderException && $e->isThrottled()) ? 'throttled' : 'sync_failed';

        $syncStatus->update([
            'error_count'     => $newCount,
            'last_error'      => null,
            'last_error_code' => $code,
            'status'          => $newCount >= 5 ? 'error' : $syncStatus->status,
        ]);

        if ($newCount >= 5) {
            Log::warning('Calendar sync circuit breaker opened', [
                'user_id'  => $syncStatus->user_id,
                'provider' => $syncStatus->provider,
                'error'    => $code,
            ]);
        }
    }

    /**
     * Spec 76 F0 (M1, SEC-13): the token is unusable — drop it and stop syncing
     * until the user reconnects (no retry loop, no silent "Connected").
     */
    public function markReauthRequired(User $user, string $provider, string $reason): void
    {
        OauthToken::where('user_id', $user->id)
            ->where('provider', $provider)
            ->where('purpose', 'calendar')
            ->delete();

        CalendarSyncStatus::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('provider', $provider)
            ->update([
                'status'          => 'reauth_required',
                'last_error'      => null,
                'last_error_code' => $reason,
            ]);

        Log::warning('Calendar connection requires re-authorization', [
            'user_id'  => $user->id,
            'provider' => $provider,
            'reason'   => $reason,
        ]);
    }

    /** D13 — inactive users and inactive tenants never sync. */
    public function isSyncable(User $user): bool
    {
        return (bool) $user->is_active && (bool) ($user->tenant?->is_active ?? false);
    }

    private function processExternalEvents(array $events, User $user, string $provider): void
    {
        foreach ($events as $ext) {
            // Skip deleted events (Google: status='cancelled')
            if (($ext['status'] ?? 'confirmed') === 'cancelled') {
                Event::where('external_id', $ext['external_id'])
                    ->where('tenant_id', $user->tenant_id)
                    ->whereNull('deleted_at')
                    ->each(fn ($ev) => $ev->delete());
                continue;
            }

            $existing = Event::where('external_id', $ext['external_id'])
                ->where('tenant_id', $user->tenant_id)
                ->withTrashed()
                ->first();

            if ($existing) {
                // Restore if soft-deleted
                if ($existing->trashed()) {
                    $existing->restore();
                }

                $existing->updateQuietly([
                    'title' => $ext['title'],
                    'description' => $ext['description'],
                    'location' => $ext['location'],
                    'start_date' => $ext['start_date'],
                    'end_date' => $ext['end_date'],
                    'all_day' => $ext['all_day'],
                    'external_etag' => $ext['etag'],
                    'last_synced_at' => now(),
                    'synced_by_user_id' => $user->id,
                    'sync_detached_at' => null,
                ]);
            } else {
                Event::create([
                    'tenant_id' => $user->tenant_id,
                    'created_by' => $user->id,
                    'assigned_to_id' => $user->id,
                    'title' => $ext['title'],
                    'description' => $ext['description'],
                    'location' => $ext['location'],
                    'start_date' => $ext['start_date'],
                    'end_date' => $ext['end_date'],
                    'all_day' => $ext['all_day'],
                    'category' => 'personal',
                    'sync_source' => $provider === 'google' ? 'google' : 'outlook',
                    'external_id' => $ext['external_id'],
                    'external_etag' => $ext['etag'],
                    'last_synced_at' => now(),
                    'synced_by_user_id' => $user->id,
                ]);
            }
        }
    }

    /**
     * Returns the providers with an ACTIVE sync for a user.
     * Spec 76 F0 (H3): `paused` (disconnected) is not connected — no push, no pull.
     */
    public function getConnectedProviders(User $user): \Illuminate\Support\Collection
    {
        return CalendarSyncStatus::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->pluck('provider');
    }

    /**
     * @deprecated Use getConnectedProviders() and iterate. Kept for backward compat.
     */
    public function getConnectedProvider(User $user): ?string
    {
        return $this->getConnectedProviders($user)->first();
    }

    /**
     * Return [service, accessToken] for the given provider and user.
     *
     * Spec 76 F0 (D1, H1, SEC-1): delegated OAuth only. The token belongs to the
     * user who consented and Graph is always called as `/me` — there is no
     * application token and no routing by e-mail.
     *
     * @throws CalendarReauthRequired
     */
    public function resolveServiceAndToken(string $provider, User $user): array
    {
        $token = $this->tokenService->getValidUserCalendarToken($user, $provider);

        return [$provider === 'microsoft' ? $this->microsoftService : $this->googleService, $token];
    }

    private function getProviderService(string $provider): CalendarProviderInterface
    {
        return match ($provider) {
            'google'    => $this->googleService,
            'microsoft' => $this->microsoftService,
            default     => throw new \InvalidArgumentException("Unknown provider: {$provider}"),
        };
    }
}
