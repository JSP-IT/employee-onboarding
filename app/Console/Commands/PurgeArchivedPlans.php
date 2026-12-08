<?php

namespace App\Console\Commands;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\Setting;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Deletes archived plans whose retention period has ended (Settings → Data retention). */
#[Signature('onboarding:purge-archived {--dry-run : List the plans without deleting them}')]
#[Description('Delete archived onboarding plans that are older than the retention period')]
class PurgeArchivedPlans extends Command
{
    public function handle(): int
    {
        $settings = Setting::current();
        if ($settings->retention_months === 0) {
            $this->info('Retention is set to keep archived plans; nothing to delete.');

            return self::SUCCESS;
        }

        $cutoff = now()->subMonthsNoOverflow($settings->retention_months);
        // The example data of JSP-IT Business Suite is left alone: it is removed as a whole (DELETE /api/suite/demo).
        $plans = Plan::query()->status(PlanStatus::Archived)->where('demo', false)->where('archived_at', '<', $cutoff)->get();
        foreach ($plans as $plan) {
            $this->line(($this->option('dry-run') ? 'Would delete' : 'Deleting')." plan {$plan->id} (archived {$plan->archived_at?->toDateString()})");
            if (! $this->option('dry-run')) {
                $plan->delete();
            }
        }

        if (! $this->option('dry-run')) {
            $settings->forceFill(['last_purge_at' => now()])->save();
        }
        $this->info(count($plans).' archived plan(s) older than '.$cutoff->toDateString().'.');

        return self::SUCCESS;
    }
}
