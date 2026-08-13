<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Jobs;

use App\Models\Plan;
use App\Models\Price;
use App\Models\Product;
use App\Models\Server;
use App\Models\Setting;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;
use Paymenter\Extensions\Servers\ReliableSite\Support\OptionSync;
use Paymenter\Extensions\Servers\ReliableSite\Support\ProductFormatter;

class SyncProductFromCatalog implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Mirrors ReliableSiteCatalogPage::CYCLE_MAP. Kept locally so the job stays self-contained.
     */
    private const CYCLE_MAP = [
        'monthly' => ['period' => 1, 'unit' => 'month', 'months' => 1],
        'quarterly' => ['period' => 3, 'unit' => 'month', 'months' => 3],
        'semi_annual' => ['period' => 6, 'unit' => 'month', 'months' => 6],
        'annual' => ['period' => 1, 'unit' => 'year', 'months' => 12],
        'biennial' => ['period' => 2, 'unit' => 'year', 'months' => 24],
        'triennial' => ['period' => 3, 'unit' => 'year', 'months' => 36],
    ];

    public function __construct(public int $productId) {}

    /**
     * Returns a status string for use by the synchronous CatalogSync runner:
     *   'updated'   — at least one field (stock/price/name/description) was changed
     *   'unchanged' — product matched in catalog but nothing differed
     *   'frozen'    — product is marked rs_skip_price_sync; stock-only refresh happened
     *   'not_found' — inventory_id no longer exists in upstream catalog
     *   'noop'      — product was missing locally or had no rs_inventory_id
     * Queue-mode callers (dispatch()) ignore the return value.
     */
    public function handle(): string
    {
        $product = Product::find($this->productId);
        if (!$product) {
            return 'noop';
        }

        $settings = $product->settings()->pluck('value', 'key');
        $inventoryId = $settings->get('rs_inventory_id');
        if (!$inventoryId) {
            return 'noop';
        }
        // Note: we don't early-exit on rs_skip_price_sync here — stock should
        // always sync even when prices are frozen. The flag is honored further down.
        $priceSyncFrozen = (string) $settings->get('rs_skip_price_sync') === '1';

        $server = Server::where('extension', 'ReliableSite')->first();
        if (!$server) {
            return 'noop';
        }

        try {
            $module = new ReliableSite($server->settings->pluck('value', 'key')->toArray());
            $catalog = Cache::remember(
                'reliablesite.catalog',
                now()->addMinutes(15),
                fn () => $module->client()->catalogProducts()
            );
        } catch (Exception $e) {
            Log::warning('ReliableSite catalog refresh failed', ['error' => $e->getMessage()]);

            // Surface as a failure so the report counts this row in `failed`.
            throw $e;
        }

        $products = $catalog['products'] ?? [];
        $row = collect($products)->first(function ($r) use ($inventoryId) {
            $candidate = (string) ($r['product_id'] ?? $r['id'] ?? '');

            return $candidate !== '' && $candidate === (string) $inventoryId;
        });

        if (!$row) {
            Log::info('ReliableSite product no longer in catalog; skipping price update', [
                'product_id' => $product->id,
                'inventory_id' => $inventoryId,
            ]);

            return 'not_found';
        }

        $didChange = false;

        // Always refresh stock — it changes more frequently than prices and is the
        // most operationally important field. Independent of price-sync freeze.
        // Note: Paymenter treats NULL stock as unlimited, so we must distinguish
        // NULL from 0; (int) null === 0 would incorrectly skip the NULL→0 update.
        $newStock = (int) ($row['stock'] ?? 0);
        if ($product->stock === null || (int) $product->stock !== $newStock) {
            $product->stock = $newStock;
            $product->save();
            $didChange = true;
            Log::info('ReliableSite stock updated', [
                'product_id' => $product->id,
                'inventory_id' => $inventoryId,
                'new_stock' => $newStock,
            ]);
        }

        // Re-attach the option groups upstream assigns to this product so changes
        // to `option_group_ids` propagate. Runs before the pricing paths so a row
        // without pricing still gets its options; skipped for frozen products,
        // which preserve manual customizations. Best-effort — never fails the sync.
        if (!$priceSyncFrozen) {
            try {
                OptionSync::attachToProduct($product, $row);
            } catch (\Throwable $e) {
                Log::warning('ReliableSite option attach failed during sync', [
                    'product_id' => $product->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $pricing = is_array($row['pricing'] ?? null) ? $row['pricing'] : [];
        if (!isset($pricing['monthly']) && isset($row['monthly_price'])) {
            $pricing['monthly'] = (float) $row['monthly_price'];
        }
        if (empty($pricing)) {
            return $didChange ? 'updated' : 'unchanged';
        }

        // Bail out of the price/name/description update path if the product is
        // frozen. Stock was already updated above (operationally critical).
        if ($priceSyncFrozen) {
            return 'frozen';
        }

        // Refresh name + description from the formatter so changes upstream
        // (new CPU model, new storage, etc.) flow through to Paymenter. Admins
        // who want a custom name should freeze the product (rs_skip_price_sync=1).
        $newName = ProductFormatter::formatName($row);
        $newDesc = ProductFormatter::formatDescription($row);
        if ($product->name !== $newName || $product->description !== $newDesc) {
            $product->name = $newName;
            $product->description = $newDesc;
            $product->save();
            $didChange = true;
            Log::info('ReliableSite product name/description updated', [
                'product_id' => $product->id,
                'inventory_id' => $inventoryId,
            ]);
        }

        $monthlyBase = (float) ($pricing['monthly'] ?? 0);
        $lastMonthly = (float) ($settings->get('rs_last_synced_price') ?? 0);

        if ($monthlyBase > 0 && abs($monthlyBase - $lastMonthly) < 0.005) {
            return $didChange ? 'updated' : 'unchanged';
        }

        $plans = Plan::where('priceable_type', Product::class)
            ->where('priceable_id', $product->id)
            ->where('type', 'recurring')
            ->get();

        if ($plans->isEmpty()) {
            return $didChange ? 'updated' : 'unchanged';
        }

        $updated = 0;
        foreach ($plans as $plan) {
            $cycleKey = $this->cycleKeyFor($plan->billing_period, $plan->billing_unit);
            if (!$cycleKey || !isset($pricing[$cycleKey])) {
                continue;
            }

            $base = (float) $pricing[$cycleKey];
            if ($base <= 0) {
                continue;
            }
            $months = self::CYCLE_MAP[$cycleKey]['months'] ?? 1;
            $newPrice = round($this->applyMarkup($module, $base, $months), 2);

            $price = Price::where('plan_id', $plan->id)->first();
            if (!$price) {
                continue;
            }
            if (abs((float) $price->price - $newPrice) < 0.005) {
                continue;
            }
            $price->price = $newPrice;
            $price->save();
            $updated++;
            $didChange = true;
        }

        Setting::updateOrCreate(
            ['settingable_type' => Product::class, 'settingable_id' => $product->id, 'key' => 'rs_last_synced_price'],
            ['value' => (string) $monthlyBase]
        );

        if ($updated > 0) {
            Log::info('ReliableSite product prices updated', [
                'product_id' => $product->id,
                'inventory_id' => $inventoryId,
                'plans_updated' => $updated,
                'monthly_base' => $monthlyBase,
            ]);
        }

        return $didChange ? 'updated' : 'unchanged';
    }

    private function applyMarkup(ReliableSite $module, float $base, int $cycleMonths): float
    {
        $type = $module->config('markup_type') ?: 'percent';
        $value = (float) ($module->config('markup_value') ?? 0);

        if ($type === 'flat') {
            return $base + ($value * $cycleMonths);
        }

        return $base * (1 + ($value / 100));
    }

    private function cycleKeyFor(?int $period, ?string $unit): ?string
    {
        foreach (self::CYCLE_MAP as $key => $meta) {
            if ((int) $meta['period'] === (int) $period && $meta['unit'] === $unit) {
                return $key;
            }
        }

        return null;
    }
}
