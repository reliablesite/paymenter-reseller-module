# Catalog API

Public read-only endpoints exposed by the **ReliableSite** Paymenter server extension (v1.6).

These exist so an external storefront widget — hosted anywhere, on any domain — can display **your** prices, **your** currencies and **your** live stock, and then hand the visitor off to your Paymenter checkout with the right product pre-selected. The same data is what the [white-label sales assistant](CHAT_API.md) is meant to read when recommending hardware.

Implemented in [WidgetController.php](../Http/Controllers/WidgetController.php), projecting from [CatalogFeed.php](../Support/CatalogFeed.php).

---

## Base URL

```
https://your-store.example.com/api/reliablesite
```

These are native Paymenter routes. The response bodies deliberately stay close to the WHMCS `rspanel` addon's conventions where that costs nothing — the `success: 1` envelope, the per-cycle column names, and a numeric `currency_id` alongside the ISO code — so a widget written against the WHMCS feeds has little to change. The *shape* is familiar; the *URLs and semantics* are Paymenter's.

---

## Endpoints at a glance

| Purpose | Request | Returns |
|---|---|---|
| [Pricing & stock](#1-pricing--stock) | `GET /api/reliablesite/pricing` | JSON — every in-stock imported product, priced in every currency |
| [Currencies](#2-currencies) | `GET /api/reliablesite/currencies` | JSON — your configured currencies |
| [Cart handoff](#3-cart-handoff) | `GET /api/reliablesite/widget?id=…` | `302` into Paymenter checkout |

---

## Conventions

Applies to both JSON endpoints (`pricing`, `currencies`):

| | |
|---|---|
| **Method** | `GET`. `OPTIONS` is answered `204` for CORS preflight. |
| **Authentication** | **None.** Public — no key, no login, no session. |
| **CORS** | Open, so browser `fetch()` from any domain works. |
| **Content-Type** | `application/json` |
| **Parameters** | None. Both always return the full data set. |
| **Throttling** | 120 requests/minute per IP. Over that, Laravel answers `429`. |
| **Caching** | Server-side, 5 minutes. Flushed immediately after every catalog sync. |

### Response envelope

**Success**

```json
{ "success": 1, "items": [ … ] }
```

**Failure**

```json
{ "success": 0, "errors": ["Product not found."] }
```

> `success` is the number `1` or `0` — not a boolean. Compare loosely (`if (data.success)`).

Unlike the WHMCS addon, which answers `200` even on failure, these endpoints use real HTTP status codes (`400`, `404`, `429`). Check the status *and* the `success` field.

---

## 1. Pricing & Stock

Every product imported from ReliableSite inventory that a customer could order right now.

```
GET https://your-store.example.com/api/reliablesite/pricing
```

### Response fields

Each item:

| Field | Type | Description |
|---|---|---|
| `inventory_id` | int | **ReliableSite inventory product ID.** Your join key — it matches `product_id` in the upstream inventory feed, and it is the `id` you pass to the [cart handoff](#3-cart-handoff). |
| `paymenter_product_id` | int | Internal Paymenter product ID this was imported into |
| `name` | string | Product name as configured in Paymenter |
| `slug` | string | Product slug |
| `category_slug` | string | Slug of the category the product sits in |
| `stock` | int \| null | Units available. **`null` means unlimited** — not zero. |
| `frozen` | bool | `true` if an admin pinned this product's price so syncs won't overwrite it |
| `checkout_url` | string | Ready-made cart handoff link — send the visitor here to buy |
| `pricing` | array | One entry per currency — see below |

Each entry in `pricing`:

| Field | Type | Description |
|---|---|---|
| `currency_code` | string | ISO code — matches `code` from the [currency export](#2-currencies) |
| `currency_id` | int | The synthesized numeric id, for consumers using WHMCS's numeric convention |
| `monthly` | float \| null | Monthly price |
| `quarterly` | float \| null | Quarterly price |
| `semiannually` | float \| null | Semi-annual price |
| `annually` | float \| null | Annual price |
| `biennially` | float \| null | Biennial price |
| `triennially` | float \| null | Triennial price |

### Example response

```json
{
  "success": 1,
  "items": [
    {
      "inventory_id": 424,
      "paymenter_product_id": 448,
      "name": "AMD Ryzen 9950X · 256 GB DDR5 · 2× 4 TB NVME (Amsterdam)",
      "slug": "amd-ryzen-9950x-256gb-424",
      "category_slug": "dedicated-servers",
      "stock": 100,
      "frozen": false,
      "checkout_url": "https://your-store.example.com/api/reliablesite/widget?id=424",
      "pricing": [
        {
          "currency_code": "USD",
          "currency_id": 1,
          "monthly": 415.0,
          "quarterly": null,
          "semiannually": null,
          "annually": null,
          "biennially": null,
          "triennially": null
        }
      ]
    }
  ]
}
```

### Things to know

**Out-of-stock products disappear from the feed.** Only products with stock above zero — or unlimited stock — are returned. If an `inventory_id` you rendered yesterday is missing today, treat it as sold out, not as an error.

**`null` means "this billing cycle is not offered."** It is not a price. Skip any cycle whose value is `null`. (The WHMCS addon used `-1` for this; Paymenter uses `null`, which is the one place the shapes deliberately differ.) Most imports are monthly-only — the `cycle_mode` setting — so expect the other cycles to be `null` unless an admin enabled them. A value of `0` genuinely means free.

**`stock: null` means unlimited.** Guard for it before comparing numerically — `stock < 5` is true for `null` in JavaScript.

**Prices exclude tax.** Final invoiced totals are calculated by Paymenter at checkout.

**One entry per currency that has a stored price.** Paymenter stores a separate price per currency rather than converting on the fly, so prefer the exact `currency_code` match over doing your own conversion. `pricing` is an empty array if the product has no price rows yet — guard against this.

---

## 2. Currencies

Every currency configured in your Paymenter install, so the widget can offer a switcher and format prices correctly.

```
GET https://your-store.example.com/api/reliablesite/currencies
```

| Field | Type | Description |
|---|---|---|
| `code` | string | ISO code, e.g. `USD` — the join key used by the pricing feed |
| `name` | string | Display name |
| `prefix` | string | Symbol shown *before* the amount, e.g. `$` (may be empty) |
| `suffix` | string | Text shown *after* the amount, e.g. ` EUR` (may be empty) |
| `id` | int | Synthesized numeric id, for consumers using WHMCS's numeric convention |
| `rate` | float | Approximate rate relative to your default currency |

```json
{
  "success": 1,
  "currencies": [
    { "code": "USD", "name": "US Dollar", "prefix": "$", "suffix": "", "id": 1, "rate": 1.0 },
    { "code": "EUR", "name": "Euro",      "prefix": "€", "suffix": "", "id": 2, "rate": 0.923 }
  ]
}
```

### Things to know

**`id` and `rate` are synthesized, not stored.** Paymenter keys currencies by ISO code and has no exchange-rate column, because it stores a real price per currency. Both are derived so consumers expecting WHMCS's numeric ids still work:

- `id` — your default currency is always `1`; the rest follow alphabetically. Stable as long as your currency list doesn't change.
- `rate` — the *median* ratio of monthly prices against the default currency across your catalog. Median rather than mean so one oddly-priced product can't skew it. `1.0` when there is nothing to measure from.

**Prefer `code` over `id`.** The numeric id exists for compatibility; `code` is Paymenter's real key and is stable across currency-list changes.

**Don't use `rate` for pricing display.** The pricing feed already gives you a real stored price per currency. `rate` is a rough fallback for a currency with no price rows.

Format prices as `prefix + amount + suffix` — both can be empty strings, and both need applying to match how Paymenter renders the price at checkout.

---

## 3. Cart Handoff

Takes a ReliableSite inventory ID, resolves the Paymenter product it was imported into, and redirects the visitor into checkout.

```
GET https://your-store.example.com/api/reliablesite/widget?id=424&currency=EUR
```

| Parameter | Required | Description |
|---|---|---|
| `id` | Yes | ReliableSite inventory product ID (`inventory_id` from the pricing feed) |
| `currency` | No | ISO currency code. Stored on the visitor's session so the cart loads in that currency. |

On a match, responds `302 Found` to `/{category-slug}/{product-slug}/checkout`.

If `id` is missing → `400`. If nothing is mapped, or the product has no category/slug → `404`, as JSON.

### Things to know

**This is a navigation target, not an AJAX call.** Point a link or a button's `window.location` at it. It needs to run in the visitor's browser so the session currency sticks.

**It saves you from hardcoding Paymenter product IDs.** Your widget only ever needs ReliableSite inventory IDs; the extension resolves the mapping at click time, so re-syncs and product rebuilds can't break your links.

---

## Putting it together

A minimal widget that renders in-stock servers in the visitor's chosen currency:

```js
const BASE = 'https://your-store.example.com/api/reliablesite';

async function loadWidget(currencyCode = 'USD') {
  const [pricing, currencies] = await Promise.all([
    fetch(`${BASE}/pricing`).then(r => r.json()),
    fetch(`${BASE}/currencies`).then(r => r.json()),
  ]);

  if (!pricing.success || !currencies.success) throw new Error('Feed unavailable');

  const currency = currencies.currencies.find(c => c.code === currencyCode);
  if (!currency) throw new Error(`Currency ${currencyCode} not configured`);

  return pricing.items.map(item => {
    const price = item.pricing.find(p => p.currency_code === currency.code);
    if (!price || price.monthly == null) return null;   // null == cycle not offered

    return {
      name:  item.name,
      // null stock means unlimited, not zero.
      stock: item.stock === null ? Infinity : item.stock,
      price: `${currency.prefix}${price.monthly.toFixed(2)}${currency.suffix}`,
      url:   `${item.checkout_url}&currency=${currency.code}`,
    };
  }).filter(Boolean);
}
```

Quick check from the command line:

```bash
curl -s 'https://your-store.example.com/api/reliablesite/pricing' | jq .
curl -s 'https://your-store.example.com/api/reliablesite/currencies' | jq .
```

---

## Migrating from the WHMCS `rspanel` feeds

If you have a widget written against `?m=rspanel&action=pricing`, the changes are small:

| WHMCS | Paymenter |
|---|---|
| `index.php?m=rspanel&action=pricing` | `/api/reliablesite/pricing` |
| `index.php?m=rspanel&action=currencies` | `/api/reliablesite/currencies` |
| `index.php?m=rspanel&action=widget&id=…` | `/api/reliablesite/widget?id=…` |
| `whmcs_product_id` | `paymenter_product_id` |
| `skip_price_sync` | `frozen` |
| cycle `-1` = disabled | cycle `null` = not offered |
| `stock` always a positive int | `stock` may be `null`, meaning unlimited |
| currency joined on numeric `id` | join on `code` (numeric `id` still provided) |
| `&currency=2` (numeric) | `&currency=EUR` (ISO code) |
| HTTP `200` even on failure | real status codes |

New fields you didn't have before: `slug`, `category_slug`, `checkout_url`, and a `triennially` cycle.

---

## Operational notes

**Data freshness.** These endpoints read straight from your Paymenter database — they don't call ReliableSite. Values change when the catalog sync runs, controlled by the **Enable automatic catalog sync** and **Sync frequency** settings. Upstream inventory itself refreshes every 10–15 minutes, so syncing more often than every 15 minutes gains nothing.

**Caching.** Responses are cached server-side for 5 minutes and the cache is flushed at the end of every sync, so a sync's results are visible immediately. No HTTP cache headers are sent; put a CDN in front if you expect meaningful traffic.

**These endpoints are public and unauthenticated.** Anyone who knows your store URL can read your full imported product list, your retail prices in every currency, and your live stock levels. That is by design — the same data appears in your public catalog. There is a 120 req/min per-IP throttle; if the volume concerns you, front the endpoints with a cache or a WAF rule rather than relying on obscurity.
