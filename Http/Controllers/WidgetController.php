<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Paymenter\Extensions\Servers\ReliableSite\Support\CatalogFeed;

/**
 * Public CORS-enabled endpoints called by the external ReliableSite marketing
 * widget. These are the Paymenter-native shape of the catalog: currencies keyed
 * by ISO code, `null` for a billing cycle the product doesn't offer, and slugs
 * plus a ready-made checkout URL for each item.
 *
 * This is also what the white-label Brian AI reads to learn what the store can
 * sell, so the shape stays close to WHMCS's where that costs nothing — the
 * `success: 1` envelope, the cycle column names, and a numeric `currency_id`
 * alongside the ISO code.
 *
 * These endpoints are intentionally unauthenticated and CORS-open so a marketing
 * site on a different origin can pull live pricing + currency data and route
 * "Order now" clicks back into Paymenter's checkout.
 */
class WidgetController extends Controller
{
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

        $product = CatalogFeed::productByInventoryId($inventoryId);
        if (!$product) {
            return $this->jsonError('Product not found.', 404);
        }
        if (!$product->category || !$product->slug || !$product->category->slug) {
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
     * The install's configured currencies. `code` is the join key used by the
     * pricing feed; `id` and `rate` are also present for consumers written
     * against WHMCS's numeric-id convention.
     */
    public function currencies(Request $request): Response
    {
        if ($preflight = $this->handlePreflight($request)) {
            return $preflight;
        }

        return $this->jsonSuccess(['currencies' => CatalogFeed::nativeCurrencies()]);
    }

    /**
     * GET /api/reliablesite/pricing (+ OPTIONS for CORS preflight)
     *
     * Every imported ReliableSite product that has stock, with per-currency,
     * per-cycle pricing flattened into the widget's expected shape.
     */
    public function pricing(Request $request): Response
    {
        if ($preflight = $this->handlePreflight($request)) {
            return $preflight;
        }

        return $this->jsonSuccess(['items' => CatalogFeed::nativeItems()]);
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

        return response('', 204)->withHeaders($this->corsHeaders());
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
