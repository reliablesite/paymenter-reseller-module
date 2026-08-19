# White-Label Sales Assistant API

An AI sales assistant for your own website, served by your Paymenter install.

Your website posts a visitor's message to your Paymenter; your Paymenter forwards it to the
ReliableSite Brian AI with your reseller API key attached server-side, and returns the reply.
The assistant answers as **your** company, quotes **your** prices, and links into **your**
checkout. Your API key never reaches the browser.

Requires the ReliableSite Paymenter extension **1.6 or later**.

---

## Setup

1. In Paymenter admin, open **Extensions → Servers → ReliableSite**.
2. Scroll to the Brian AI settings at the bottom.
3. Set **Assistant name** and **Company name** — what the AI introduces itself as.
4. Under **Allowed websites**, add every site that will embed the chat, one per line
   (`https://www.example.com`, or `*.example.com` for all subdomains).
5. Tick **Enable the customer-facing sales assistant** and save.

Three prerequisites:

- Your **ReliableSite API Key** must be set (top of the same settings page).
- **Catalog feed base URL** must be a public `https://` address. It defaults to
  `https://your-store.example.com/api/reliablesite`, which is correct for almost every
  install — the AI reads your catalog from it over the public internet, so an `http://`,
  internal, or unreachable URL leaves it with nothing to quote.
- **Allowed websites** must be non-empty, or every browser request is rejected.

Confirm the catalog is reachable *from outside your network* before going live:

```bash
curl -s 'https://your-store.example.com/api/reliablesite/pricing' | jq '.items | length'
```

A number greater than zero means your store has something to sell.

---

## Endpoint

```http
POST https://your-store.example.com/api/reliablesite/chat
Content-Type: application/json
```

No API key or credential is sent from the browser. The endpoint is bound to your install
and authorised by the **Allowed websites** list plus rate limiting.

### Request

```json
{
  "message": "I need a server for a Minecraft community of about 200 players",
  "sessionId": "web-6264f380-5b5a-4137-a4a6-929ce689d740",
  "assignmentId": "asn-9a8f190e-8b5c-4111-83c0-7290a23cb7ab",
  "email": "visitor@example.com"
}
```

| Field | Required | Notes |
|---|---|---|
| `message` | yes | 1–2000 characters. |
| `sessionId` | no | Omit on the first message; echo back the returned value on every message after that. This is what preserves conversation history. |
| `assignmentId` | no | Long-lived visitor id returned on the first reply. Store it and send it back so returning visitors are recognised. |
| `email` | no | Send it once the visitor gives you one, to attach the conversation to them. |

`sessionId` and `assignmentId` are opaque strings — pass them back exactly as received. The
endpoint rejects anything outside `[A-Za-z0-9._:-]{1,190}` rather than forwarding it.

A form-encoded body (`application/x-www-form-urlencoded`) with the same field names is also
accepted, which avoids a CORS preflight if you prefer.

### Response

```json
{
  "success": true,
  "response": "For 200 concurrent players I'd go with... [Buy now](https://your-store.example.com/api/reliablesite/widget?id=424)",
  "sessionId": "web-6264f380-5b5a-4137-a4a6-929ce689d740",
  "assignmentId": "asn-9a8f190e-8b5c-4111-83c0-7290a23cb7ab"
}
```

`response` is markdown — expect `[label](url)` links and `**bold**`. Escape it before
inserting into the DOM, then linkify; never assign it with `innerHTML` raw.

Purchase links point at the [cart handoff](CATALOG_API.md#3-cart-handoff), which maps the
recommended server to the matching product in your Paymenter and redirects the visitor into
your checkout at your price. See the note below on when links start appearing.

### Errors

```json
{ "success": false, "errors": ["You have sent too many messages. Please wait a moment and try again."] }
```

| Status | Meaning |
|---|---|
| `400` | Invalid request — empty/oversized message, malformed email or ids. |
| `403` | The assistant is disabled, or the calling site is not in **Allowed websites**. |
| `405` | Wrong method — use `POST`. |
| `429` | Rate limited. A `Retry-After` header and `retryAfter` field give the seconds to wait. |
| `502` | The AI service returned an error. |
| `503` | The assistant is misconfigured (check the prerequisites above) or the service is down. |
| `504` | The AI service did not reply in time. Retrying usually succeeds. |

Every error body carries `errors` as an array of human-readable strings, and `errors[0]` is
always safe to show a visitor: messages are brand-neutral and never mention ReliableSite or
which part of your configuration is wrong. The real cause goes to your Laravel log
(`storage/logs/laravel.log`) instead, prefixed `ReliableSite Brian`.

---

## What the assistant can sell

Recommendations are meant to come from your live Paymenter catalog, published by this
extension at:

```text
GET /api/reliablesite/pricing      # imported products, in stock, at your prices
GET /api/reliablesite/currencies   # your currencies
```

Only products imported from ReliableSite inventory **and currently in stock in your
Paymenter** appear in `pricing`, so the assistant cannot recommend hardware you can't fulfil.
Prices quoted are the ones in your catalog, including your configured markup.

See [CATALOG_API.md](CATALOG_API.md) for the full field reference.

> ### ⚠️ Catalog awareness needs an upstream change
>
> The assistant currently replies **without prices or purchase links**, saying live
> availability is unavailable. Everything on this side works — the endpoint, the branding,
> the catalog feeds — but the AI service cannot read the catalog yet.
>
> The service validates `reseller.billingPlatform` against a fixed enum and rejects anything
> but `whmcs` (`400 reseller.billingPlatform must be whmcs`), then derives its catalog URLs
> the WHMCS way, as `{billingBaseUrl}/index.php?m=rspanel&action=pricing`. Those paths do not
> exist on a Paymenter install.
>
> To finish the integration, ReliableSite needs to either:
>
> 1. accept `billingPlatform: "paymenter"` and read `{billingBaseUrl}/pricing` and
>    `{billingBaseUrl}/currencies`, or
> 2. accept explicit `pricingUrl` / `currenciesUrl` fields in the `reseller` block.
>
> Option 1 is the smaller change and needs no new fields — the response bodies already follow
> WHMCS's conventions closely (`success: 1` envelope, same cycle column names, numeric
> `currency_id` alongside the ISO code), so the existing parser should need little more than
> a new base-path rule. The differences are listed under
> [Migrating from the WHMCS rspanel feeds](CATALOG_API.md#migrating-from-the-whmcs-rspanel-feeds).
>
> Until then the assistant still answers in your brand's voice and gives sizing advice — it
> just can't quote. Nothing needs to change in your widget when the upstream lands; prices
> and links will simply start appearing.

Once catalog reads work, expect the AI service to cache them for about 10 minutes, so a price
or stock change will take up to that long to reach the assistant — on top of your own sync
interval.

---

## Rate limits

Two limits, both in the extension settings:

- **Per visitor** — default 20 messages per 600 seconds, keyed on visitor IP.
- **Per store** — an optional cap on total messages per 24 hours (UTC) across your whole
  site. Default `0`, which disables it.

If Paymenter sits behind Cloudflare or a reverse proxy, tick **This install sits behind
Cloudflare or a reverse proxy** — otherwise every visitor shares the proxy's IP and they
will collectively trip the per-visitor limit. Leave it off when no proxy is in front: a
direct client can forge those headers and dodge the limit.

A coarse 60 req/min per-IP route throttle sits in front of both as a backstop; it answers
`429` with Laravel's own body rather than the JSON shape above.

---

## Worked example

```html
<script>
(function () {
  var ENDPOINT = 'https://your-store.example.com/api/reliablesite/chat';

  function send(message) {
    return fetch(ENDPOINT, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        message: message,
        // Session id lives for the tab; assignment id follows the visitor across visits.
        sessionId: sessionStorage.getItem('chat_session') || undefined,
        assignmentId: localStorage.getItem('chat_visitor') || undefined
      })
    })
    .then(function (r) { return r.json().then(function (body) { return { status: r.status, body: body }; }); })
    .then(function (res) {
      if (!res.body.success) {
        throw new Error(res.body.errors ? res.body.errors[0] : 'Chat unavailable');
      }
      // Persist the ids or the next message starts a brand new conversation.
      if (res.body.sessionId) sessionStorage.setItem('chat_session', res.body.sessionId);
      if (res.body.assignmentId) localStorage.setItem('chat_visitor', res.body.assignmentId);
      return res.body.response;
    });
  }

  // Escape first, then apply the small subset of markdown the assistant emits.
  function render(markdown) {
    var html = markdown
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    return html
      .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g,
               '<a href="$2" target="_blank" rel="noopener">$1</a>')
      .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
      .replace(/\n/g, '<br>');
  }

  window.salesAssistant = { send: send, render: render };
})();
</script>
```

Wire `send()` to your input field and `render()` to your message list, and you have a
working assistant. Expect a reply in a few seconds; allow up to 60 for the first message of
a session, which is when the catalog may need rebuilding.

---

## Notes

- **Server-to-server** calls (no browser `Origin` header) are accepted, so you can proxy
  the endpoint from your own backend if you prefer. Rate limits still apply, keyed on the
  IP that reaches Paymenter — send the visitor's IP through your proxy, or all visitors
  share one bucket.
- **CORS.** The endpoint sets `Access-Control-Allow-Origin` for allow-listed origins only.
  Note that a stock Paymenter install also runs Laravel's global CORS middleware over
  `api/*` with `allowed_origins => ['*']`, which will widen that header. This does not
  weaken the gate: the allow-list is enforced server-side and a disallowed origin gets a
  `403` regardless of what the CORS header says.
- **Conversation history** is held by the AI service against `sessionId`. Nothing is stored
  in your Paymenter database beyond rate-limit counters.
- **Admin preview.** The **ReliableSite → Ask Brian** admin page talks to a different
  channel — Brian as *ReliableSite*, quoting upstream inventory at cost. It is a sales
  research tool for your staff, not a preview of what customers see.
- **Logging.** Failures are recorded in `storage/logs/laravel.log`. The API key is never
  logged.
