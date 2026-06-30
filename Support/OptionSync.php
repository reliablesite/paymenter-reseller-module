<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

use App\Models\ConfigOption;
use App\Models\ConfigOptionProduct;
use App\Models\Plan;
use App\Models\Price;
use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;

/**
 * Syncs the ReliableSite configurable-options feed into Paymenter's native
 * config-option system, and attaches the applicable option groups to each
 * imported product.
 *
 * Design — "improve upon WHMCS" without extra mapping tables:
 *   - Each inventory option group becomes a parent {@see ConfigOption} keyed by
 *     `env_variable = "rs_opt_{group_id}"` (a `select`).
 *   - Each addon becomes a child ConfigOption keyed by `env_variable = "{addon_id}"`,
 *     priced via the normal Plan/Price morph so option upgrades flow into the
 *     Paymenter cart/invoice total natively.
 *   - Products are attached to the parent groups via `config_option_products`,
 *     scoped by storage profile / build-to-order ({@see InventoryOptions}).
 *
 * At order time Paymenter exposes selections as
 * `properties["rs_opt_577"] = "9001"`, which {@see OrderService} rebuilds into
 * the Order API `configOptions` map `{577: 9001}`. The `rs_opt_` env-variable
 * prefix is the natural key that keeps this idempotent and isolates our options
 * from any manually-created native config options.
 */
class OptionSync
{
    private const ENV_PREFIX = 'rs_opt_';

    private const OPTIONS_CACHE_KEY = 'reliablesite.options';

    private const GROUPS_SYNCED_FLAG = 'reliablesite.options_synced';

    /**
     * Inventory pricing key → [billing_period, billing_unit, label].
     * Mirrors the catalog page's product CYCLE_MAP.
     */
    private const CYCLE_MAP = [
        'monthly' => [1, 'month', 'Monthly'],
        'quarterly' => [3, 'month', 'Quarterly'],
        'semi_annual' => [6, 'month', 'Semi-annually'],
        'annual' => [1, 'year', 'Annually'],
        'biennial' => [2, 'year', 'Biennially'],
        'triennial' => [3, 'year', 'Triennially'],
    ];

    /**
     * Upsert all global option groups + their priced children from the feed.
     * Idempotent: re-running updates names/prices in place via env_variable keys.
     *
     * @return array{groups:int,options:int}
     */
    public static function syncGroups(ReliableSite $module): array
    {
        $stats = ['groups' => 0, 'options' => 0];

        try {
            $feed = Cache::remember(
                self::OPTIONS_CACHE_KEY,
                now()->addMinutes(15),
                fn () => $module->client()->inventoryOptions()
            );
        } catch (\Throwable $e) {
            Log::warning('ReliableSite option feed fetch failed', ['error' => $e->getMessage()]);

            return $stats;
        }

        $currency = self::currency();

        foreach (($feed['groups'] ?? []) as $groupId => $group) {
            $groupId = (int) ($group['group_id'] ?? $groupId);
            if ($groupId <= 0) {
                continue;
            }

            try {
                $parent = self::upsertParent($groupId, $group);
                $stats['groups']++;

                $sort = 0;
                foreach (($group['options'] ?? []) as $addon) {
                    $addonId = (int) ($addon['addon_id'] ?? 0);
                    if ($addonId <= 0) {
                        continue;
                    }
                    $child = self::upsertChild($parent, $addonId, $addon, $sort++);
                    self::syncChildPricing($module, $child, $addon, $currency);
                    $stats['options']++;
                }
            } catch (\Throwable $e) {
                Log::warning('ReliableSite option group sync failed', [
                    'group_id' => $groupId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $stats;
    }

    /**
     * Run the global group sync at most once per cache window. Used by the import
     * path so a bulk import doesn't re-sync every group for every product.
     */
    public static function ensureGroupsSynced(ReliableSite $module): void
    {
        if (Cache::get(self::GROUPS_SYNCED_FLAG)) {
            return;
        }
        self::syncGroups($module);
        Cache::put(self::GROUPS_SYNCED_FLAG, true, now()->addMinutes(15));
    }

    /**
     * Attach the parent option groups applicable to a product (by profile /
     * build-to-order), detaching any rs_opt_* groups that no longer apply.
     * Only touches rs_opt_* config options — never disturbs manually-added ones.
     */
    public static function attachToProduct(Product $product, array $inventoryRow): void
    {
        $groupIds = InventoryOptions::groupsForProduct($inventoryRow);
        $envVars = array_map(fn ($g) => self::ENV_PREFIX . $g, $groupIds);

        $desired = ConfigOption::query()
            ->whereNull('parent_id')
            ->whereIn('env_variable', $envVars)
            ->pluck('id')
            ->all();

        // All rs_opt_* parent option IDs (the universe we are allowed to manage).
        $managedIds = ConfigOption::query()
            ->whereNull('parent_id')
            ->where('env_variable', 'like', self::ENV_PREFIX . '%')
            ->pluck('id')
            ->all();

        $currentManaged = ConfigOptionProduct::query()
            ->where('product_id', $product->id)
            ->whereIn('config_option_id', $managedIds)
            ->pluck('config_option_id')
            ->all();

        foreach (array_diff($desired, $currentManaged) as $configOptionId) {
            ConfigOptionProduct::firstOrCreate([
                'config_option_id' => $configOptionId,
                'product_id' => $product->id,
            ]);
        }

        $toDetach = array_diff($currentManaged, $desired);
        if (!empty($toDetach)) {
            ConfigOptionProduct::query()
                ->where('product_id', $product->id)
                ->whereIn('config_option_id', $toDetach)
                ->delete();
        }
    }

    /**
     * Convenience for the import flow: ensure groups exist (cached) then attach.
     */
    public static function importForProduct(ReliableSite $module, Product $product, array $inventoryRow): void
    {
        self::ensureGroupsSynced($module);
        self::attachToProduct($product, $inventoryRow);
    }

    private static function upsertParent(int $groupId, array $group): ConfigOption
    {
        $env = self::ENV_PREFIX . $groupId;
        $name = trim((string) ($group['description'] ?? ('Option group ' . $groupId))) ?: ('Option group ' . $groupId);
        $sort = (int) ($group['sort_order'] ?? $groupId);

        $parent = ConfigOption::whereNull('parent_id')->where('env_variable', $env)->first();
        if (!$parent) {
            return ConfigOption::create([
                'name' => $name,
                'env_variable' => $env,
                'type' => 'select',
                'sort' => $sort,
                'hidden' => false,
            ]);
        }

        if ($parent->name !== $name || (int) $parent->sort !== $sort) {
            $parent->name = $name;
            $parent->sort = $sort;
            $parent->save();
        }

        return $parent;
    }

    private static function upsertChild(ConfigOption $parent, int $addonId, array $addon, int $sort): ConfigOption
    {
        $name = trim((string) ($addon['description'] ?? ('Option ' . $addonId))) ?: ('Option ' . $addonId);
        $childSort = (int) ($addon['sort_order'] ?? $sort);

        $child = ConfigOption::where('parent_id', $parent->id)
            ->where('env_variable', (string) $addonId)
            ->first();

        if (!$child) {
            return ConfigOption::create([
                'parent_id' => $parent->id,
                'name' => $name,
                'env_variable' => (string) $addonId,
                'sort' => $childSort,
            ]);
        }

        if ($child->name !== $name || (int) $child->sort !== $childSort) {
            $child->name = $name;
            $child->sort = $childSort;
            $child->save();
        }

        return $child;
    }

    /**
     * Create/update the per-cycle Plan + Price rows for an option child. Zero-cost
     * options (e.g. most OS images) still get $0 plans so they remain selectable
     * without affecting the total.
     */
    private static function syncChildPricing(ReliableSite $module, ConfigOption $child, array $addon, string $currency): void
    {
        $pricing = is_array($addon['pricing'] ?? null) ? $addon['pricing'] : [];
        $setupFees = is_array($addon['setup_fees'] ?? null) ? $addon['setup_fees'] : [];

        $sort = 0;
        foreach (self::CYCLE_MAP as $key => [$period, $unit, $label]) {
            if (!array_key_exists($key, $pricing) || !is_numeric($pricing[$key])) {
                continue;
            }

            $price = round(self::applyMarkup($module, (float) $pricing[$key]), 2);
            $setupRaw = $setupFees[$key] ?? 0;
            $setup = round(self::applyMarkup($module, is_numeric($setupRaw) ? (float) $setupRaw : 0.0), 2);

            $plan = Plan::where('priceable_type', ConfigOption::class)
                ->where('priceable_id', $child->id)
                ->where('billing_period', $period)
                ->where('billing_unit', $unit)
                ->where('type', 'recurring')
                ->first();

            if (!$plan) {
                $plan = $child->plans()->create([
                    'name' => $label,
                    'type' => 'recurring',
                    'billing_period' => $period,
                    'billing_unit' => $unit,
                    'sort' => $sort,
                ]);
            }
            $sort++;

            $priceRow = Price::where('plan_id', $plan->id)->where('currency_code', $currency)->first();
            if (!$priceRow) {
                Price::create([
                    'plan_id' => $plan->id,
                    'currency_code' => $currency,
                    'price' => $price,
                    'setup_fee' => $setup,
                ]);

                continue;
            }

            if (abs((float) $priceRow->price - $price) >= 0.005 || abs((float) $priceRow->setup_fee - $setup) >= 0.005) {
                $priceRow->price = $price;
                $priceRow->setup_fee = $setup;
                $priceRow->save();
            }
        }
    }

    /**
     * Options apply the percentage markup only. A flat per-server markup must not
     * be duplicated onto every option (it would turn free OS choices into paid
     * ones), so flat-mode options pass through at wholesale.
     */
    private static function applyMarkup(ReliableSite $module, float $base): float
    {
        if ($base <= 0) {
            return 0.0;
        }
        if (($module->config('markup_type') ?: 'percent') !== 'percent') {
            return $base;
        }
        $value = (float) ($module->config('markup_value') ?? 0);

        return $base * (1 + ($value / 100));
    }

    private static function currency(): string
    {
        // Must match the currency the catalog import writes product prices in
        // (ReliableSiteCatalogPage::createProduct hardcodes USD) so option prices
        // resolve alongside the product plan at checkout.
        return 'USD';
    }

    public static function clearCache(): void
    {
        Cache::forget(self::OPTIONS_CACHE_KEY);
        Cache::forget(self::GROUPS_SYNCED_FLAG);
    }
}
