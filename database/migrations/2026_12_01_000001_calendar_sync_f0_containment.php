<?php

use App\Services\Calendar\LegacyCalendarCleanup;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 76 F0 — containment of the Microsoft calendar sync.
 *
 * Schema: `reauth_required` status + enumerated `last_error_code` on
 * calendar_sync_status; `sync_detached_at` on events (local copy after disconnect).
 *
 * Data (idempotent):
 *  - Microsoft status rows created by auto-provisioning (no delegated token) → paused
 *    + `last_error_code = auto_provisioned` (H2).
 *  - Delegated tokens issued to another app or directory → deleted, status
 *    `reauth_required` (SEC-2). Run AFTER setting MICROSOFT_TENANT_ID.
 *  - Unconsented imported events are NOT deleted here: `calendar:purge-unconsented`
 *    (E5, run with --dry-run first).
 */
return new class extends Migration
{
    public function up(): void
    {
        // No FK involved in the enum column (G2 not applicable).
        DB::statement("ALTER TABLE calendar_sync_status MODIFY status ENUM('active','error','paused','reauth_required') NOT NULL DEFAULT 'active'");

        if (!Schema::hasColumn('calendar_sync_status', 'last_error_code')) {
            Schema::table('calendar_sync_status', function (Blueprint $table) {
                $table->string('last_error_code', 50)->nullable()->after('last_error');
            });
        }

        if (!Schema::hasColumn('events', 'sync_detached_at')) {
            Schema::table('events', function (Blueprint $table) {
                $table->dateTime('sync_detached_at')->nullable()->after('last_synced_at');
            });
        }

        $cleanup = app(LegacyCalendarCleanup::class);
        $paused = $cleanup->pauseAutoProvisioned();
        $invalidated = $cleanup->invalidateForeignTokens();

        Log::info('Spec 76 F0 calendar cleanup', [
            'auto_provisioned_paused' => $paused,
            'foreign_tokens_invalidated' => $invalidated,
        ]);
    }

    public function down(): void
    {
        DB::table('calendar_sync_status')->where('status', 'reauth_required')->update(['status' => 'paused']);
        DB::statement("ALTER TABLE calendar_sync_status MODIFY status ENUM('active','error','paused') NOT NULL DEFAULT 'active'");

        Schema::table('calendar_sync_status', function (Blueprint $table) {
            $table->dropColumn('last_error_code');
        });
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('sync_detached_at');
        });
    }
};
