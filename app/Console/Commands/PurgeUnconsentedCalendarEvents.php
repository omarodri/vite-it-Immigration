<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Calendar\LegacyCalendarCleanup;
use Illuminate\Console\Command;

/**
 * Spec 76 F0 / E5 — soft-delete Outlook events imported without consent by the
 * removed auto-provisioning (application permissions). Events linked to a case
 * are kept and reported for manual review. Recoverable from the trash for 30 days.
 *
 * Run `--dry-run` first (staging, then production) and keep the output.
 */
class PurgeUnconsentedCalendarEvents extends Command
{
    protected $signature = 'calendar:purge-unconsented {--dry-run : Only count, change nothing}';

    protected $description = 'Soft-delete Outlook events imported without user consent (Spec 76 E5)';

    public function handle(LegacyCalendarCleanup $cleanup): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $cleanup->purgeUnconsentedEvents($dryRun);

        $this->table(
            ['Auto-provisioned users', $dryRun ? 'Would be deleted' : 'Deleted (trash)', 'Kept (linked to a case)'],
            [[$result['users'], $result['deleted'], $result['kept_with_case']]]
        );

        if ($result['kept_with_case'] > 0) {
            $this->warn('Some unconsented events are linked to a case and were kept: review them manually.');
        }

        $this->info($dryRun ? 'Dry run — nothing changed.' : 'Done. Deleted events stay in the trash for 30 days.');

        return self::SUCCESS;
    }
}
