<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

use App\Models\Currency;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Builds the public catalog feed (in-stock imported products + currencies) that
 * both the marketing widget and the white-label Brian AI read.
 *
 * The shape is Paymenter's own — currencies keyed by ISO code, `null` for a
 * cycle a product does not offer, plus slugs and a ready-made checkout URL.
 * Where a WHMCS convention costs nothing it is kept, so a consumer written
 * against the WHMCS addon has little to change: the `success: 1` envelope, the
 * per-cycle column names, and a numeric `currency_id` alongside the code.
 *
 * Everything is cached for 5 minutes — the catalog sync runs hourly at most, and
 * this shields the (unauthenticated) endpoints from scraping loops.
 */
class CatalogFeed
{
    /**
     * (period, unit) → cycle key. Order matters: it is the order the cycle
     * columns appear in the feed. Names follow WHMCS's, which is the convention
     * most billing widgets already speak.
     */
    public const CYCLE_KEYS = [
        ['period' => 1, 'unit' => 'month', 'key' => 'monthly'],
        ['period' => 3, 'unit' => 'month', 'key' => 'quarterly'],
        ['period' => 6, 'unit' => 'month', 'key' => 'semiannually'],
        ['period' => 1, 'unit' => 'year',  'key' => 'annually'],
        ['period' => 2, 'unit' => 'year',  'key' => 'biennially'],
        ['period' => 3, 'unit' => 'year',  'key' => 'triennially'],
    ];

    public const CACHE_TTL_SECONDS = 300;

    /** Cache keys, kept together so {@see flush()} can clear the whole set. */
    private const CACHE_KEYS = [
        'reliablesite.feed.currencies',
        'reliablesite.feed.products',
        // Legacy keys written by earlier module versions.
        'reliablesite.public.currencies',
        'reliablesite.public.pricing',
    ];

    /**
     * Drop every cached projection. Called after a catalog sync so the widget
     * and the AI see new stock/pricing without waiting out the TTL.
     */
    public static function flush(): void
    {
        foreach (self::CACHE_KEYS as $key) {
            Cache::forget($key);
        }
    }

    // ---------------------------------------------------------------- currencies

    /**
     * Currencies with a synthesized numeric id and an exchange rate derived from
     * real stored prices.
     *
     * Paymenter has neither of those natively: `currencies.code` is the primary
     * key and there is no rate column, because a price is stored per currency
     * rather than converted at render time. Consumers coming from WHMCS expect
     * both, so they are derived:
     *
     *   - `id` is assigned deterministically — the install's default currency is
     *     always 1, the rest follow in alphabetical order. Stable as long as the
     *     currency list is unchanged.
     *   - `rate` is the *median* monthly-price ratio against the default currency
     *     across the tracked catalog. Median (not mean) so one oddly-priced
     *     product can't skew it. Falls back to 1.0 when nothing can be measured.
     *
     * @return array<int, array{id:int, code:string, name:string, prefix:string, suffix:string, rate:float}>
     */
    public static function currencies(): array
    {
        return Cache::remember('reliablesite.feed.currencies', self::CACHE_TTL_SECONDS, function () {
            $default = strtoupper((string) config('settings.default_currency'));

            $rows = Currency::query()
                ->orderBy('code')
                ->get(['code', 'name', 'prefix', 'suffix'])
                ->map(fn ($c) => [
                    'code' => strtoupper((string) $c->code),
                    'name' => (string) ($c->name ?? $c->code),
                    'prefix' => (string) ($c->prefix ?? ''),
                    'suffix' => (string) ($c->suffix ?? ''),
                ])
                ->values()
                ->all();

            // Default currency first so it gets id 1, as WHMCS numbers them.
            usort($rows, function ($a, $b) use ($default) {
                if ($a['code'] === $default) {
                    return -1;
                }
                if ($b['code'] === $default) {
                    return 1;
                }

                return strcmp($a['code'], $b['code']);
            });

            $rates = self::deriveRates($default);

            foreach ($rows as $i => $row) {
                $rows[$i]['id'] = $i + 1;
                $rows[$i]['rate'] = $rates[$row['code']] ?? 1.0;
            }

            return $rows;
        });
    }

    /** @return array<string, int> currency code → synthesized numeric id */
    public static function currencyIdMap(): array
    {
        $map = [];
        foreach (self::currencies() as $currency) {
            $map[$currency['code']] = $currency['id'];
        }

        return $map;
    }

    /**
     * Paymenter-shaped currency export — keeps `code` as the join key (what the
     * native pricing feed emits) while still exposing the numeric id and rate.
     */
    public static function nativeCurrencies(): array
    {
        return array_map(fn ($c) => [
            'code' => $c['code'],
            'name' => $c['name'],
            'prefix' => $c['prefix'],
            'suffix' => $c['suffix'],
            'id' => $c['id'],
            'rate' => round($c['rate'], 5),
        ], self::currencies());
    }

    // ------------------------------------------------------------------ products

    /**
     * Paymenter-shaped catalog: per-currency-code pricing, `null` for cycles the
     * product does not offer, plus slugs and a ready-made checkout URL.
     */
    public static function nativeItems(): array
    {
        return array_map(function (array $p) {
            return [
                'inventory_id' => $p['inventory_id'],
                'paymenter_product_id' => $p['product_id'],
                'name' => $p['name'],
                'slug' => $p['slug'],
                'category_slug' => $p['category_slug'],
                'stock' => $p['stock'],
                'frozen' => $p['frozen'],
                'checkout_url' => url('/api/reliablesite/widget?id=' . $p['inventory_id']),
                'pricing' => array_map(function (array $row) {
                    $out = ['currency_code' => $row['currency_code'], 'currency_id' => $row['currency_id']];
                    foreach (self::CYCLE_KEYS as $meta) {
                        $out[$meta['key']] = $row['cycles'][$meta['key']] ?? null;
                    }

                    return $out;
                }, $p['pricing']),
            ];
        }, self::products());
    }

    /**
     * Shared, cached, projection-neutral product list. Both public shapes are
     * derived from this so they can never disagree about stock or price.
     *
     * @return array<int, array{
     *   inventory_id:int, product_id:int, name:string, slug:string,
     *   category_slug:string, stock:?int, frozen:bool,
     *   pricing:array<int, array{currency_code:string, currency_id:int, cycles:array<string,float>}>
     * }>
     */
    public static function products(): array
    {
        return Cache::remember('reliablesite.feed.products', self::CACHE_TTL_SECONDS, function () {
            $currencyIds = self::currencyIdMap();
            $items = [];

            foreach (self::trackedInStockProducts() as $product) {
                $settings = $product->settings->pluck('value', 'key');
                $inventoryId = (int) $settings->get('rs_inventory_id', 0);
                if ($inventoryId === 0) {
                    continue;
                }

                $pricing = [];
                foreach (self::cyclesByCurrency($product) as $code => $cycles) {
                    $pricing[] = [
                        'currency_code' => $code,
                        'currency_id' => $currencyIds[$code] ?? 0,
                        'cycles' => $cycles,
                    ];
                }

                $items[] = [
                    'inventory_id' => $inventoryId,
                    'product_id' => (int) $product->id,
                    'name' => (string) $product->name,
                    'slug' => (string) ($product->slug ?? ''),
                    'category_slug' => (string) ($product->category->slug ?? ''),
                    'stock' => $product->stock === null ? null : (int) $product->stock,
                    'frozen' => (string) $settings->get('rs_skip_price_sync') === '1',
                    'pricing' => $pricing,
                ];
            }

            return $items;
        });
    }

    /**
     * Every ReliableSite-imported product that a customer could actually buy
     * right now. A NULL stock column means unlimited in Paymenter, so those are
     * included alongside stock > 0.
     */
    private static function trackedInStockProducts()
    {
        return Product::query()
            ->whereHas('settings', fn ($q) => $q->where('key', 'rs_tracked')->where('value', '1'))
            ->where(fn ($q) => $q->where('stock', '>', 0)->orWhereNull('stock'))
            ->with(['plans.prices', 'category', 'settings'])
            ->get();
    }

    /**
     * Flatten a product's Plans + Prices into `[currency_code => [cycle => price]]`,
     * dropping any plan on a billing cycle the feed contract has no column for.
     *
     * @return array<string, array<string, float>>
     */
    private static function cyclesByCurrency(Product $product): array
    {
        $byCurrency = [];

        foreach ($product->plans as $plan) {
            $cycleKey = self::cycleKeyFor((int) $plan->billing_period, (string) $plan->billing_unit);
            if ($cycleKey === null) {
                continue;
            }
            foreach ($plan->prices as $price) {
                $code = strtoupper((string) $price->currency_code);
                if ($code === '') {
                    continue;
                }
                $byCurrency[$code][$cycleKey] = (float) $price->price;
            }
        }

        return $byCurrency;
    }

    private static function cycleKeyFor(int $period, string $unit): ?string
    {
        foreach (self::CYCLE_KEYS as $meta) {
            if ($meta['period'] === $period && $meta['unit'] === $unit) {
                return $meta['key'];
            }
        }

        return null;
    }

    /**
     * Median monthly-price ratio of each currency against the default currency,
     * measured across products that carry a monthly price in both.
     *
     * @return array<string, float>
     */
    private static function deriveRates(string $defaultCode): array
    {
        $ratios = [];

        foreach (self::trackedInStockProducts() as $product) {
            $cycles = self::cyclesByCurrency($product);
            $base = $cycles[$defaultCode]['monthly'] ?? null;
            if (!$base || $base <= 0) {
                continue;
            }
            foreach ($cycles as $code => $prices) {
                $monthly = $prices['monthly'] ?? null;
                if ($code === $defaultCode || !$monthly || $monthly <= 0) {
                    continue;
                }
                $ratios[$code][] = $monthly / $base;
            }
        }

        $rates = [$defaultCode => 1.0];
        foreach ($ratios as $code => $values) {
            sort($values);
            $mid = intdiv(count($values), 2);
            $rates[$code] = count($values) % 2
                ? $values[$mid]
                : ($values[$mid - 1] + $values[$mid]) / 2;
        }

        return $rates;
    }

    // ------------------------------------------------------------------ lookups

    /**
     * Resolve a ReliableSite inventory id to the Paymenter product it was
     * imported into. Returns null when nothing is mapped.
     */
    public static function productByInventoryId(string $inventoryId): ?Product
    {
        $productId = Setting::query()
            ->where('settingable_type', Product::class)
            ->where('key', 'rs_inventory_id')
            ->where('value', $inventoryId)
            ->value('settingable_id');

        if (!$productId) {
            return null;
        }

        return Product::with('category')->find($productId);
    }
}
