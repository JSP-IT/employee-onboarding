<?php

namespace App\Console\Commands;

use App\Support\IsolatedMode;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/** Runs as a part of "php artisan optimize" (App\Providers\IsolatedModeServiceProvider). */
#[Signature('isolated:report')]
#[Description('Write to the log that isolated mode is on, with the names of the settings it ignores')]
class ReportIsolatedMode extends Command
{
    public function handle(): int
    {
        if (! IsolatedMode::on()) {
            $this->info('Isolated mode is off.');

            return self::SUCCESS;
        }
        // Names only: the values may be secrets.
        Log::info('Isolated mode: no outbound connections.', ['ignored' => IsolatedMode::ignored()]);
        $this->info('Isolated mode: no outbound connections. Ignored settings: '.(implode(', ', IsolatedMode::ignored()) ?: 'none').'.');

        return self::SUCCESS;
    }
}
