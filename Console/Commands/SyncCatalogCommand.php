<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Console\Commands;

use Illuminate\Console\Command;
use Paymenter\Extensions\Servers\ReliableSite\Support\CatalogSync;

class SyncCatalogCommand extends Command
{
    protected $signature = 'reliablesite:sync-catalog';

    protected $description = 'Refresh stock, prices, and names for ReliableSite products marked as tracked. Dispatches an email summary if sync_report_enabled.';

    public function handle(): int
    {
        $stats = CatalogSync::run('command');

        $this->info(sprintf(
            'Sync complete in %ss — %d tracked, %d updated, %d frozen, %d not found, %d failed.',
            $stats['duration_seconds'],
            $stats['total'],
            $stats['updated'],
            $stats['skipped_frozen'],
            $stats['not_found'],
            $stats['failed']
        ));

        return self::SUCCESS;
    }
}
