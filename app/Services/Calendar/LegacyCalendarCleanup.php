<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\Models\CalendarSyncStatus;
use App\Models\Event;
use App\Models\OauthToken;
use App\Models\Scopes\TenantScope;
use Illuminate\Support\Facades\Log;

/**
 * Spec 76 F0 — one-off cleanup of the state left by the removed application-
 * permission mode (H1) and auto-provisioning (H2). Idempotent: safe to run again.
 *
 * Used by the F0 migration (statuses/tokens) and by `calendar:purge-unconsented` (E5).
 */
class LegacyCalendarCleanup
{
    /** Marker for rows created by the old auto-provisioning (never consented). */
    public const AUTO_PROVISIONED = 'auto_provisioned';

    /**
     * A Microsoft status row without a delegated token was never connected by the
     * user (the delegated callback always stores a token; the old disconnect kept
     * it). Those rows come from auto-provisioning → paused and flagged.
     *
     * @return int rows flagged
     */
    public function pauseAutoProvisioned(): int
    {
        $userIdsWithToken = OauthToken::withoutGlobalScopes()
            ->where('provider', 'microsoft')
            ->where('purpose', 'calendar')
            ->pluck('user_id');

        return CalendarSyncStatus::withoutGlobalScopes()
            ->where('provider', 'microsoft')
            ->whereNotIn('user_id', $userIdsWithToken)
            ->where(fn ($q) => $q->whereNull('last_error_code')->orWhere('last_error_code', '!=', self::AUTO_PROVISIONED))
            ->update([
                'status'          => 'paused',
                'last_error'      => null,
                'last_error_code' => self::AUTO_PROVISIONED,
                'updated_at'      => now(),
            ]);
    }

    /**
     * Delegated Microsoft calendar tokens issued to another app (a firm's own
     * `ms_client_id`) or another directory cannot be refreshed with the system
     * app (SEC-2) → delete them and ask the user to reconnect.
     *
     * @return int tokens invalidated
     */
    public function invalidateForeignTokens(): int
    {
        $clientId = (string) config('services.microsoft.client_id');
        $directory = CalendarOAuthCredentials::directory();
        $count = 0;

        OauthToken::withoutGlobalScopes()
            ->where('provider', 'microsoft')
            ->where('purpose', 'calendar')
            ->get()
            ->each(function (OauthToken $token) use ($clientId, $directory, &$count) {
                $claims = self::jwtClaims((string) $token->access_token);
                $appId = $claims['appid'] ?? $claims['azp'] ?? null;
                $tid = $claims['tid'] ?? null;

                $foreign = $claims === null
                    || ($clientId !== '' && $appId !== $clientId)
                    || ($directory !== null && $tid !== null && strcasecmp($tid, $directory) !== 0);

                if (!$foreign) {
                    return;
                }

                CalendarSyncStatus::withoutGlobalScopes()
                    ->where('user_id', $token->user_id)
                    ->where('provider', 'microsoft')
                    ->update([
                        'status'          => 'reauth_required',
                        'last_error'      => null,
                        'last_error_code' => 'app_changed',
                        'updated_at'      => now(),
                    ]);

                $token->delete();
                $count++;
            });

        return $count;
    }

    /**
     * E5 — events imported from Outlook for users whose Microsoft sync was
     * auto-provisioned (imported with application permissions, without consent).
     * Soft-deleted (recoverable 30 days via the trash, then purged by trash:purge);
     * events linked to a case are kept and only counted for manual review.
     *
     * @return array{users: int, deleted: int, kept_with_case: int}
     */
    public function purgeUnconsentedEvents(bool $dryRun): array
    {
        $statuses = CalendarSyncStatus::withoutGlobalScopes()
            ->where('provider', 'microsoft')
            ->where('last_error_code', self::AUTO_PROVISIONED)
            ->get(['user_id', 'tenant_id']);

        $deleted = 0;
        $keptWithCase = 0;

        foreach ($statuses as $status) {
            // Only the tenant scope is dropped (console): the soft-delete scope stays,
            // so trashed events are neither counted nor re-deleted (idempotent).
            $base = Event::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $status->tenant_id)
                ->where('sync_source', 'outlook')
                ->where(fn ($q) => $q->where('synced_by_user_id', $status->user_id)
                    ->orWhere(fn ($q2) => $q2->whereNull('synced_by_user_id')->where('created_by', $status->user_id)));

            $keptWithCase += (clone $base)->whereNotNull('case_id')->count();
            $toDelete = (clone $base)->whereNull('case_id');

            if ($dryRun) {
                $deleted += $toDelete->count();
                continue;
            }

            // Quietly: these are imported events — nothing must be pushed back to Outlook.
            $toDelete->get()->each(function (Event $event) use (&$deleted) {
                $event->deleteQuietly();
                $deleted++;
            });
        }

        $result = ['users' => $statuses->count(), 'deleted' => $deleted, 'kept_with_case' => $keptWithCase];

        if (!$dryRun) {
            Log::info('calendar:purge-unconsented executed', $result);
        }

        return $result;
    }

    /** Decode a JWT payload without verifying it (only to read appid/tid). */
    public static function jwtClaims(string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }

        $payload = base64_decode(strtr($parts[1], '-_', '+/') . str_repeat('=', (4 - strlen($parts[1]) % 4) % 4), true);
        $claims = $payload !== false ? json_decode($payload, true) : null;

        return is_array($claims) ? $claims : null;
    }
}
