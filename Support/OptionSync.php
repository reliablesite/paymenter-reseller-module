<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

use App\Models\ConfigOption;
use App\Models\ConfigOptionProduct;
use App\Models\Plan;
use App\Models\Price;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceConfig;
use App\Models\ServiceUpgrade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;

/**
 * Syncs the ReliableSite configurable-options feed into Paymenter's native
 * config-option system, and attaches the option groups upstream assigns to each
 * imported product.
 *
 * Design — "improve upon WHMCS" without extra mapping tables:
 *   - Each inventory option group becomes a parent {@see ConfigOption} keyed by
 *     `env_variable = "rs_opt_{group_id}"` (a `select`).
 *   - Each addon becomes a child ConfigOption keyed by `env_variable = "{addon_id}"`,
 *     priced via the normal Plan/Price morph so option upgrades flow into the
 *     Paymenter cart/invoice total natively.
 *   - Products are attached to the parent groups via `config_option_products`,
 *     using the feed's per-product `option_group_ids` ({@see InventoryOptions}).
 *
 * At order time Paymenter exposes selections as
 * `properties["rs_opt_651"] = "2256"`, which {@see OrderService} rebuilds into
 * the Order API `configOptions` map `{651: 2256}`. The `rs_opt_` env-variable
 * prefix is the natural key that keeps this idempotent and isolates our options
 * from any manually-created native config options.
 *
 * Deletion safety: Paymenter cascades `service_configs` off both
 * `config_option_id` and `config_value_id`, so deleting a ConfigOption silently
 * erases the customer selections pointing at it. Every removal path here checks
 * for those references first and keeps anything still referenced, retrying on
 * the next sync once the last service using it is gone.
 */
class OptionSync
{
    private const ENV_PREFIX = 'rs_opt_';

    private const OPTIONS_CACHE_KEY = 'reliablesite.options';

    private const GROUPS_SYNCED_FLAG = 'reliablesite.options_synced';

    /** `config_options.sort` is an unsignedTinyInteger; feed IDs overflow it. */
    private const MAX_SORT = 255;

    /** Service states whose config selections still matter for ordering/upgrades. */
    private const LIVE_SERVICE_STATUSES = [
        Service::STATUS_PENDING,
        Service::STATUS_ACTIVE,
        Service::STATUS_SUSPENDED,
    ];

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
     * Upsert all global option groups + their priced children from the feed, and
     * remove the ones the feed has dropped.
     *
     * Idempotent by design: a second run against unchanged data must write
     * nothing and log nothing, so a noisy sync log means real upstream movement.
     *
     * @return array{groups:int,options:int,changed:int,removed:int,retained:int}
     */
    public static function syncGroups(ReliableSite $module): array
    {
        $stats = ['groups' => 0, 'options' => 0, 'changed' => 0, 'removed' => 0, 'retained' => 0];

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

        $groups = is_array($feed['groups'] ?? null) ? $feed['groups'] : [];
        if (empty($groups)) {
            // An empty feed is far more likely to be a bad fetch than upstream
            // dropping every group. Never let it drive removals.
            Log::warning('ReliableSite option feed returned no groups; skipping sync');

            return $stats;
        }

        $currency = self::currency();
        $seenGroupIds = [];

        foreach ($groups as $key => $group) {
            $groupId = (int) ($group['group_id'] ?? $key);
            if ($groupId <= 0) {
                continue;
            }
            $seenGroupIds[] = $groupId;

            try {
                $parent = self::upsertParent($groupId, $group, $stats);
                $stats['groups']++;

                $sort = 0;
                $seenAddonIds = [];
                foreach (($group['options'] ?? []) as $addon) {
                    $addonId = (int) ($addon['addon_id'] ?? 0);
                    if ($addonId <= 0) {
                        continue;
                    }
                    $seenAddonIds[] = $addonId;
                    $child = self::upsertChild($parent, $addonId, $addon, $sort++, $stats);
                    self::syncChildPricing($module, $child, $addon, $currency, $stats);
                    $stats['options']++;
                }

                self::removeStaleChildren($parent, $groupId, $seenAddonIds, $stats);
            } catch (\Throwable $e) {
                Log::warning('ReliableSite option group sync failed', [
                    'group_id' => $groupId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        self::removeStaleGroups($seenGroupIds, $stats);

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
     * Attach the option groups upstream assigns to a product, detaching any
     * rs_opt_* groups that no longer apply.
     *
     * Only touches rs_opt_* config options — never disturbs manually-added ones —
     * and never detaches a group a live service of this product has a selection
     * under, which matters most on the first sync after the assignment fix, when
     * the correct group list differs from the old guessed one on every product.
     */
    public static function attachToProduct(Product $product, array $inventoryRow): void
    {
        $groupIds = InventoryOptions::groupsForProduct($inventoryRow);
        $envVars = array_map(fn ($g) => self::ENV_PREFIX . $g, $groupIds);

        if (!InventoryOptions::hasFeedAssignment($inventoryRow)) {
            Log::warning('ReliableSite product has no option_group_ids; falling back to legacy group guess', [
                'product_id' => $product->id,
                'inventory_id' => $inventoryRow['product_id'] ?? $inventoryRow['id'] ?? null,
            ]);
        }

        // Intersect with what the options feed actually carries: a group id we
        // have no ConfigOption for simply cannot be attached.
        $desiredByEnv = ConfigOption::query()
            ->whereNull('parent_id')
            ->whereIn('env_variable', $envVars)
            ->pluck('id', 'env_variable');

        $missing = array_diff($envVars, $desiredByEnv->keys()->all());
        if (!empty($missing)) {
            Log::warning('ReliableSite product assigned option groups missing from the options feed', [
                'product_id' => $product->id,
                'groups' => array_values($missing),
            ]);
        }

        $desired = $desiredByEnv->values()->all();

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
        if (empty($toDetach)) {
            return;
        }

        $inUse = self::groupsSelectedByLiveServices($product, $toDetach);
        if (!empty($inUse)) {
            Log::info('ReliableSite kept option groups still selected by existing services', [
                'product_id' => $product->id,
                'groups' => ConfigOption::whereIn('id', $inUse)->pluck('env_variable')->all(),
            ]);
            $toDetach = array_values(array_diff($toDetach, $inUse));
        }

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

    /**
     * Parent group IDs (of those given) that a live service — or a pending
     * upgrade of one — of this product currently has a selection under.
     *
     * @param  int[]  $configOptionIds
     * @return int[]
     */
    private static function groupsSelectedByLiveServices(Product $product, array $configOptionIds): array
    {
        if (empty($configOptionIds)) {
            return [];
        }

        $serviceIds = Service::where('product_id', $product->id)
            ->whereIn('status', self::LIVE_SERVICE_STATUSES)
            ->pluck('id');

        if ($serviceIds->isEmpty()) {
            return [];
        }

        return ServiceConfig::query()
            ->whereIn('config_option_id', $configOptionIds)
            ->where(function ($query) use ($serviceIds) {
                $query->where(function ($q) use ($serviceIds) {
                    $q->where('configurable_type', Service::class)
                        ->whereIn('configurable_id', $serviceIds);
                })->orWhere(function ($q) use ($serviceIds) {
                    $q->where('configurable_type', ServiceUpgrade::class)
                        ->whereIn('configurable_id', ServiceUpgrade::whereIn('service_id', $serviceIds)->select('id'));
                });
            })
            ->distinct()
            ->pluck('config_option_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Delete the children of a group that the feed no longer lists.
     *
     * Without this, an option upstream withdrew stays attached and orderable
     * forever, frozen at whatever price it was last synced at. Only rows we
     * created are considered — a child added by hand under one of our groups has
     * no numeric addon id and is left alone.
     *
     * @param  int[]  $seenAddonIds
     */
    private static function removeStaleChildren(ConfigOption $parent, int $groupId, array $seenAddonIds, array &$stats): void
    {
        $stale = ConfigOption::where('parent_id', $parent->id)
            ->when(!empty($seenAddonIds), fn ($q) => $q->whereNotIn('env_variable', array_map('strval', $seenAddonIds)))
            ->get()
            ->filter(fn (ConfigOption $child) => ctype_digit((string) $child->env_variable));

        foreach ($stale as $child) {
            if (self::isConfigOptionInUse($child)) {
                $stats['retained']++;
                Log::info('ReliableSite kept withdrawn option still selected by existing services', [
                    'group_id' => $groupId,
                    'addon_id' => $child->env_variable,
                    'name' => $child->name,
                ]);

                continue;
            }

            self::deleteConfigOption($child);
            $stats['removed']++;
            Log::info('ReliableSite removed withdrawn option', [
                'group_id' => $groupId,
                'addon_id' => $child->env_variable,
                'name' => $child->name,
            ]);
        }
    }

    /**
     * Delete rs_opt_* parent groups the feed has dropped entirely.
     *
     * Deliberately conservative: a group is only removed once nothing at all
     * depends on it — no product still carries it, and neither it nor any of its
     * children is referenced by a service selection.
     *
     * @param  int[]  $seenGroupIds
     */
    private static function removeStaleGroups(array $seenGroupIds, array &$stats): void
    {
        $keepEnvVars = array_map(fn ($g) => self::ENV_PREFIX . $g, $seenGroupIds);

        $stale = ConfigOption::query()
            ->whereNull('parent_id')
            ->where('env_variable', 'like', self::ENV_PREFIX . '%')
            ->whereNotIn('env_variable', $keepEnvVars)
            ->get();

        foreach ($stale as $parent) {
            $childIds = ConfigOption::where('parent_id', $parent->id)->pluck('id')->all();

            $attached = ConfigOptionProduct::where('config_option_id', $parent->id)->exists();
            $referenced = ServiceConfig::query()
                ->where('config_option_id', $parent->id)
                ->orWhereIn('config_value_id', $childIds ?: [0])
                ->orWhereIn('config_option_id', $childIds ?: [0])
                ->exists();

            if ($attached || $referenced) {
                $stats['retained']++;
                Log::info('ReliableSite kept withdrawn option group still in use', [
                    'group' => $parent->env_variable,
                    'attached_to_products' => $attached,
                    'selected_by_services' => $referenced,
                ]);

                continue;
            }

            foreach (ConfigOption::whereIn('id', $childIds)->get() as $child) {
                self::deleteConfigOption($child);
            }
            self::deleteConfigOption($parent);
            $stats['removed']++;
            Log::info('ReliableSite removed withdrawn option group', [
                'group' => $parent->env_variable,
                'name' => $parent->name,
            ]);
        }
    }

    /**
     * Any service selection pointing at this option, in any state. Cancelled
     * services count: the cascade would erase their historical configuration too.
     */
    private static function isConfigOptionInUse(ConfigOption $option): bool
    {
        return ServiceConfig::where('config_value_id', $option->id)
            ->orWhere('config_option_id', $option->id)
            ->exists();
    }

    /**
     * Remove an option together with its pricing. `plans` is a morph and `prices`
     * has no cascade, so both have to go explicitly or they outlive the option.
     */
    private static function deleteConfigOption(ConfigOption $option): void
    {
        $planIds = Plan::where('priceable_type', ConfigOption::class)
            ->where('priceable_id', $option->id)
            ->pluck('id');

        if ($planIds->isNotEmpty()) {
            Price::whereIn('plan_id', $planIds)->delete();
            Plan::whereIn('id', $planIds)->delete();
        }

        ConfigOptionProduct::where('config_option_id', $option->id)->delete();

        $option->delete();
    }

    private static function upsertParent(int $groupId, array $group, array &$stats): ConfigOption
    {
        $env = self::ENV_PREFIX . $groupId;
        $name = trim((string) ($group['description'] ?? ('Option group ' . $groupId))) ?: ('Option group ' . $groupId);
        $sort = self::clampSort($group['sort_order'] ?? null);

        $parent = ConfigOption::whereNull('parent_id')->where('env_variable', $env)->first();
        if (!$parent) {
            $stats['changed']++;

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
            $stats['changed']++;
        }

        return $parent;
    }

    private static function upsertChild(ConfigOption $parent, int $addonId, array $addon, int $sort, array &$stats): ConfigOption
    {
        $name = trim((string) ($addon['description'] ?? ('Option ' . $addonId))) ?: ('Option ' . $addonId);
        $childSort = self::clampSort($addon['sort_order'] ?? $sort);

        // Keyed on (parent, addon id), not addon id alone: the feed does move an
        // addon between groups, and the copy left behind in the old group is
        // cleaned up by removeStaleChildren() rather than being updated in place.
        $child = ConfigOption::where('parent_id', $parent->id)
            ->where('env_variable', (string) $addonId)
            ->first();

        if (!$child) {
            $stats['changed']++;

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
            $stats['changed']++;
        }

        return $child;
    }

    /**
     * Create/update the per-cycle Plan + Price rows for an option child. Zero-cost
     * options (e.g. most OS images) still get $0 plans so they remain selectable
     * without affecting the total.
     */
    private static function syncChildPricing(ReliableSite $module, ConfigOption $child, array $addon, string $currency, array &$stats): void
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
                $stats['changed']++;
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
                $stats['changed']++;

                continue;
            }

            if (abs((float) $priceRow->price - $price) >= 0.005 || abs((float) $priceRow->setup_fee - $setup) >= 0.005) {
                $priceRow->price = $price;
                $priceRow->setup_fee = $setup;
                $priceRow->save();
                $stats['changed']++;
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

    private static function clampSort($value): int
    {
        $sort = is_numeric($value) ? (int) $value : 0;

        return max(0, min(self::MAX_SORT, $sort));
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
