<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

use App\Models\Product;
use App\Models\Setting;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Paymenter\Extensions\Servers\ReliableSite\Jobs\SyncProductFromCatalog;
use Paymenter\Extensions\Servers\ReliableSite\Notifications\SyncReportNotification;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;

/**
 * Shared catalog-sync runner used by:
 *   - SyncCatalogCommand (artisan)
 *   - The schedule closure registered in ReliableSite::boot()
 *   - The "Sync now" header action on the catalog page
 *
 * Runs every tracked product synchronously through SyncProductFromCatalog,
 * collects per-product outcomes, and (when sync_report_enabled is on) emails
 * a summary report to admin recipients.
 */
class CatalogSync
{
    /**
     * Run a full sync pass and return summary stats.
     *
     * @param  string  $trigger  Free-form label for the report ("scheduler" / "command" / "admin")
     * @return array{total:int,updated:int,skipped_frozen:int,not_found:int,failed:int,duration_seconds:float,options_changed:int,options_removed:int,options_retained:int}
     */
    public static function run(string $trigger = 'scheduler'): array
    {
        $startedAt = microtime(true);
        $ranAt = now();

        $tracked = Setting::where('settingable_type', Product::class)
            ->where('key', 'rs_tracked')
            ->where('value', '1')
            ->pluck('settingable_id');

        $stats = [
            'total' => $tracked->count(),
            'updated' => 0,
            'skipped_frozen' => 0,
            'not_found' => 0,
            'failed' => 0,
            'options_changed' => 0,
            'options_removed' => 0,
            'options_retained' => 0,
        ];

        // Refresh the global option groups + prices once from upstream before the
        // per-product pass re-attaches them. Best-effort — never blocks the sync.
        $module = self::resolveAnyModule();
        if ($module) {
            try {
                OptionSync::clearCache();
                $optionStats = OptionSync::syncGroups($module);
                $stats['options_changed'] = $optionStats['changed'] ?? 0;
                $stats['options_removed'] = $optionStats['removed'] ?? 0;
                $stats['options_retained'] = $optionStats['retained'] ?? 0;
            } catch (\Throwable $e) {
                Log::warning('ReliableSite option group sync failed', ['trigger' => $trigger, 'error' => $e->getMessage()]);
            }
        }

        foreach ($tracked as $productId) {
            try {
                $status = (new SyncProductFromCatalog((int) $productId))->handle();
                $key = match ($status) {
                    'updated' => 'updated',
                    'frozen' => 'skipped_frozen',
                    'not_found' => 'not_found',
                    default => null,
                };
                if ($key !== null) {
                    $stats[$key]++;
                }
            } catch (Exception $e) {
                $stats['failed']++;
                Log::warning('ReliableSite sync failure', [
                    'product_id' => $productId,
                    'trigger' => $trigger,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $stats['duration_seconds'] = round(microtime(true) - $startedAt, 2);

        // Stock and prices just moved — drop the cached public feeds so the
        // marketing widget and the Brian assistant stop quoting the old ones.
        CatalogFeed::flush();

        self::dispatchReport($stats, $ranAt, $trigger);

        return $stats;
    }

    private static function dispatchReport(array $stats, \DateTimeInterface $ranAt, string $trigger): void
    {
        $module = self::resolveAnyModule();
        if (!$module || !$module->config('sync_report_enabled')) {
            return;
        }

        $recipients = $module->notificationRecipients();
        if (empty($recipients)) {
            return;
        }

        try {
            Notification::route('mail', $recipients)->notify(new SyncReportNotification(array_merge($stats, [
                'ran_at' => $ranAt,
                'trigger' => $trigger,
            ])));
        } catch (Exception $e) {
            Log::warning('ReliableSite sync report dispatch failed', ['error' => $e->getMessage()]);
        }
    }

    private static function resolveAnyModule(): ?ReliableSite
    {
        $server = \App\Models\Server::where('extension', 'ReliableSite')->first();
        if (!$server) {
            return null;
        }

        return new ReliableSite($server->settings->pluck('value', 'key')->toArray());
    }
}
