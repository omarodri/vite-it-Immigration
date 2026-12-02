<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\CalendarSyncStatus;
use App\Services\Calendar\CalendarSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class PullCalendarEventsJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    public function handle(CalendarSyncService $syncService): void
    {
        // Spec 76 F0 (H2, D13): no auto-provisioning — only connections a user
        // explicitly opened (`active`), of active users in active tenants.
        $statuses = CalendarSyncStatus::withoutGlobalScopes()
            ->where('status', 'active')
            ->where(function ($q) {
                $q->whereNull('last_pull_at')
                  ->orWhere('last_pull_at', '<', now()->subMinutes(15));
            })
            ->whereHas('user', fn ($q) => $q->where('is_active', true)
                ->whereHas('tenant', fn ($t) => $t->where('is_active', true)))
            ->with('user.tenant')
            ->get();

        foreach ($statuses as $syncStatus) {

            try {
                $syncService->pullEvents($syncStatus->user, $syncStatus->provider);
            } catch (\Throwable $e) {
                \Log::warning('PullCalendarEventsJob: pull failed for provider', [
                    'sync_status_id' => $syncStatus->id,
                    'user_id'        => $syncStatus->user_id,
                    'provider'       => $syncStatus->provider,
                    'error'          => class_basename($e),
                ]);
            }
        }
    }
}
