<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\Product;
use App\Models\Setting;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Public CORS-enabled endpoints called by the external ReliableSite marketing
 * widget. Ports the WHMCS module's `?action=widget|currencies|pricing` endpoints
 * to Paymenter conventions.
 *
 * These endpoints are intentionally unauthenticated and CORS-open so a marketing
 * site on a different origin can pull live pricing + currency data and route
 * "Order now" clicks back into Paymenter's checkout.
 *
 * Cache strategy: currencies + pricing cached 5 minutes (catalog sync runs hourly;
 * a few minutes of staleness on the widget is acceptable and shields against
 * scraping or widget-loop abuse).
 */
class WidgetController extends Controller
{
    /**
     * (period, unit) → WHMCS-compatible cycle key. Order matters — used to
     * iterate Plans and project them into the per-cycle pricing shape the
     * widget expects.
     */
    private const CYCLE_KEYS = [
        ['period' => 1, 'unit' => 'month', 'key' => 'monthly'],
        ['period' => 3, 'unit' => 'month', 'key' => 'quarterly'],
        ['period' => 6, 'unit' => 'month', 'key' => 'semiannually'],
        ['period' => 1, 'unit' => 'year',  'key' => 'annually'],
        ['period' => 2, 'unit' => 'year',  'key' => 'biennially'],
        ['period' => 3, 'unit' => 'year',  'key' => 'triennially'],
    ];

    private const CACHE_TTL_SECONDS = 300; // 5 minutes

    /**
     * GET /api/reliablesite/widget?id={inventoryId}[&currency=USD]
     *
     * Look up the Paymenter product by its ReliableSite inventory ID and 302
     * the user into Paymenter's checkout. Optional currency hint is set on the
     * session before redirecting so the cart loads in the requested currency.
     */
    public function redirect(Request $request)
    {
        $inventoryId = trim((string) $request->query('id'));
        if ($inventoryId === '') {
            return $this->jsonError('Missing required parameter: id', 400);
        }

        $productId = Setting::query()
            ->where('settingable_type', Product::class)
            ->where('key', 'rs_inventory_id')
            ->where('value', $inventoryId)
            ->value('settingable_id');

        if (!$productId) {
            return $this->jsonError('Product not found.', 404);
        }

        /** @var Product|null $product */
        $product = Product::with('category')->find($productId);
        if (!$product || !$product->category || !$product->slug || !$product->category->slug) {
            return $this->jsonError('Product is not orderable (missing category or slug).', 404);
        }

        $currencyCode = strtoupper(trim((string) $request->query('currency')));
        if ($currencyCode !== '' && Currency::where('code', $currencyCode)->exists()) {
            $request->session()->put('currency', $currencyCode);
        }

        return redirect()->route('products.checkout', [
            'category' => $product->category->slug,
            'product' => $product->slug,
        ]);
    }

    /**
     * GET /api/reliablesite/currencies (+ OPTIONS for CORS preflight)
     *
     * Returns the Paymenter install's configured currencies. Format mirrors the
     * WHMCS endpoint except the `id` numeric field is replaced with `code` (the
     * primary key in Paymenter) and `rate` is dropped (Paymenter stores prices
     * per-currency natively — widget gets exchange rates from the global source).
     */
    public function currencies(Request $request): Response
    {
        if ($preflight = $this->handlePreflight($request)) {
            return $preflight;
        }

        $currencies = Cache::remember('reliablesite.public.currencies', self::CACHE_TTL_SECONDS, function () {
            return Currency::query()
                ->orderBy('code')
                ->get(['code', 'name', 'prefix', 'suffix'])
                ->map(fn ($c) => [
                    'code' => (string) $c->code,
                    'name' => (string) ($c->name ?? $c->code),
                    'prefix' => (string) ($c->prefix ?? ''),
                    'suffix' => (string) ($c->suffix ?? ''),
                ])
                ->values()
                ->all();
        });

        return $this->jsonSuccess(['currencies' => $currencies]);
    }

    /**
     * GET /api/reliablesite/pricing (+ OPTIONS for CORS preflight)
     *
     * Returns every imported ReliableSite product that has stock (matching
     * WHMCS's qty>0 filter), with per-currency, per-cycle pricing flattened
     * into the widget's expected shape.
     */
    public function pricing(Request $request): Response
    {
        if ($preflight = $this->handlePreflight($request)) {
            return $preflight;
        }

        $items = Cache::remember('reliablesite.public.pricing', self::CACHE_TTL_SECONDS, function () {
            return $this->buildPricingItems();
        });

        return $this->jsonSuccess(['items' => $items]);
    }

    private function buildPricingItems(): array
    {
        $items = [];

        $products = Product::query()
            ->whereHas('settings', fn ($q) => $q->where('key', 'rs_tracked')->where('value', '1'))
            // Paymenter convention: NULL stock = unlimited, so include those alongside stock > 0.
            ->where(fn ($q) => $q->where('stock', '>', 0)->orWhereNull('stock'))
            ->with(['plans.prices', 'category', 'settings'])
            ->get();

        foreach ($products as $product) {
            $settings = $product->settings->pluck('value', 'key');
            $inventoryId = (int) $settings->get('rs_inventory_id', 0);
            if ($inventoryId === 0) {
                continue;
            }

            $pricing = $this->collectPricing($product);

            $items[] = [
                'inventory_id' => $inventoryId,
                'paymenter_product_id' => (int) $product->id,
                'name' => (string) $product->name,
                'slug' => (string) ($product->slug ?? ''),
                'category_slug' => (string) ($product->category->slug ?? ''),
                'stock' => $product->stock === null ? null : (int) $product->stock,
                'frozen' => (string) $settings->get('rs_skip_price_sync') === '1',
                'checkout_url' => url('/api/reliablesite/widget?id=' . $inventoryId),
                'pricing' => $pricing,
            ];
        }

        return $items;
    }

    /**
     * Flatten Plans + Prices into `[ {currency_code, monthly, quarterly, …} ]`.
     * Currencies with no price for a particular cycle get `null` for that key.
     */
    private function collectPricing(Product $product): array
    {
        // Build [currency_code => [cycle_key => price]] then project to the widget shape.
        $byCurrency = [];

        foreach ($product->plans as $plan) {
            $cycleKey = $this->cycleKeyFor((int) $plan->billing_period, (string) $plan->billing_unit);
            if ($cycleKey === null) {
                continue;
            }
            foreach ($plan->prices as $price) {
                $code = strtoupper((string) $price->currency_code);
                if ($code === '') {
                    continue;
                }
                if (!isset($byCurrency[$code])) {
                    $byCurrency[$code] = [];
                }
                $byCurrency[$code][$cycleKey] = (float) $price->price;
            }
        }

        $out = [];
        foreach ($byCurrency as $code => $cycles) {
            $row = ['currency_code' => $code];
            foreach (self::CYCLE_KEYS as $meta) {
                $row[$meta['key']] = $cycles[$meta['key']] ?? null;
            }
            $out[] = $row;
        }

        return $out;
    }

    private function cycleKeyFor(int $period, string $unit): ?string
    {
        foreach (self::CYCLE_KEYS as $meta) {
            if ($meta['period'] === $period && $meta['unit'] === $unit) {
                return $meta['key'];
            }
        }

        return null;
    }

    /**
     * If this is an OPTIONS preflight, return 204 with CORS headers and stop.
     * Otherwise return null so the caller continues with the real handler.
     */
    private function handlePreflight(Request $request): ?Response
    {
        if (!$request->isMethod('options')) {
            return null;
        }

        return response('', 204)
            ->withHeaders($this->corsHeaders());
    }

    private function jsonSuccess(array $payload): Response
    {
        $body = json_encode(array_merge(['success' => 1], $payload));

        return response($body, 200)
            ->withHeaders($this->corsHeaders() + ['Content-Type' => 'application/json']);
    }

    private function jsonError(string $message, int $status = 400): Response
    {
        $body = json_encode(['success' => 0, 'errors' => [$message]]);

        return response($body, $status)
            ->withHeaders($this->corsHeaders() + ['Content-Type' => 'application/json']);
    }

    private function corsHeaders(): array
    {
        return [
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type',
        ];
    }
}
