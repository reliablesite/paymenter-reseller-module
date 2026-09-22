# Instant KVM

## Flow and configuration

- Client: active service → Manage Server → KVM → **Launch Instant KVM**.
- Admin: ReliableSite → Servers → assigned active server → Manage → **Launch Instant KVM**. The action and endpoint require `admin.services.update`; a view-only administrator cannot launch. This follows the existing assigned-service Manage flow; unassigned-inventory console access is not added.
- Both links open an authenticated, standalone GET page in a new tab. GET does not contact the launch API. That page makes one CSRF-protected POST, then inserts the exact returned `JavascriptUrl` with `data-target="instant-kvm"` and `referrerPolicy="no-referrer"`.
- The provider target fills the tab viewport, with internal scrolling for tall mobile provider layouts. No automatic browser Fullscreen API request is made. There is no billing layout, navigation, or iframe around the provider.
- Before launch, ownership/administrator permission, local active status, ReliableSite product binding, and the stored `rs_server_id` are checked. The provider detail response must have the same positive int32 `serverId`, active status, and boolean `instantKvmAvailable === true`. The billing service ID is never substituted.
- Configure **Instant KVM provider origins** on the existing ReliableSite server extension settings. Supply exact lowercase HTTPS origins, one per line, without paths, wildcards or credentials. Blank defaults to the investigated `https://kvmproxy-ny1.reliablesite.net`. Confirm other locations with ReliableSite; this does not assume that New York serves every server. These origins authorize third-party JavaScript execution in the console tab.
- The browser IP comes only from Laravel `Request::ip()`, after Paymenter's existing trusted-proxy middleware. Raw forwarding headers and user-submitted IP parameters are not accepted. The wildcard trusted-proxy setting is rejected for this operation; configure explicit trusted proxies through the application's normal supported administration path. No native settings were changed by this integration.

Routes:

| Audience | Page (GET) | Launch (POST) |
|---|---|---|
| Client | `/services/{service}/reliablesite/instant-kvm` | same path + `/launch` |
| Admin | `/reliablesite/admin/services/{service}/instant-kvm` | same path + `/launch` |

Both use `web` and `auth`. POST additionally uses Laravel `throttle:5,1` (an application-side safety limit, **not** a claim about provider limits). Responses, including caught authentication, CSRF, permission and throttle failures, are `no-store` and `no-referrer`.

## Sensitive transport and lifecycle

`Support/InstantKvmClient.php` deliberately does not use the legacy client wrapper. The legacy wrapper automatically replays 401 operations and exposes raw provider errors; it remains unchanged. The new client:

1. Gets a JWT via backend-only query-parameter `POST Login/Token?ApiKey=...`.
2. Checks the exact server's detail/capability.
3. Sends exactly one bodyless `POST Server/{serverId}/LaunchInstantKVM?sourceIP=...`.
4. Checks HTTP 200, JSON content type, strict application success, case-sensitive `data.JavascriptUrl`, HTTPS, and the exact allowed origin; preserves the URL/query unchanged.

TLS verification is enabled, redirects disabled, and timeouts bounded. Authentication, detail and launch transport are isolated from Laravel HTTP event/logging hooks. Tokens are not cached or persisted by this client. No operation automatically retries and no `EnableKVM` call is made. Provider bodies, credentials, URLs, and transport exceptions are never logged or returned as error detail; exceptions are not chained. Only the launch URL reaches the authorized browser.

A pre-mount failure offers a manual retry. Once a provider script has been inserted, another script is never mounted on that document. Script-load failure offers **Request a fresh launch**, which reloads the standalone page. The provider owns its own session/video/input cleanup. No undocumented teardown/session endpoint is called.

Do not add analytics or request/response-body capture to the console page/launch route. Review deployment-level APM/proxy redaction independently. Existing CSP is not weakened; approve only the actual provider HTTPS/WSS/style resources according to your deployment's policy.

## Scope ledger

Authority: the requested client/admin Instant KVM integration and supplied `instant-kvm.md` specification (authentication, selection, launch, embedding, errors, security/lifecycle), plus the requested new-tab/full-viewport behavior.

| Behavior | Scope | Baseline → result |
|---|---|---|
| Authenticated client/admin launch and exact service binding | approved requirement | legacy KVM only → distinct Instant KVM flow |
| Capability, active server and literal browser-IP validation | approved requirement | no Instant KVM checks → fail-closed pre-launch checks |
| Query-only sensitive transport, no replay/logging | approved requirement | existing generic transport unsuitable → isolated new-operation client |
| CSRF, rate limit, no-store, trusted origin validation | approved requirement | no launch route → protected new routes |
| New-tab viewport UI, one mount, explicit retry | approved requirement | embedded legacy controls → separate console page, old controls preserved |
| Scrollable target and contrast-safe new button | introduced-regression repair | initial fixture assertions failed → verified responsive controls |

No legacy API/controller behavior, native application file, vendor code, native configuration, database record, or unrelated management operation was changed. No commit or push was made.

## Verification

Run from the installed extension directory:

```sh
php tests/instant-kvm.php
node --test tests/instant-kvm-ui.cjs
```

The PHP suite loads the installed vendor autoloader, **not** Paymenter's application bootstrap. Guzzle uses a mock handler. Framework middleware is exercised with array-backed sessions/cache; Blade compiled test output stays in ignored `tests/.cache/`. No production database, session store, provider session, or native cache is used. The Node suite executes the actual Blade-rendered page script with a deterministic DOM/transport fixture.

Verified results:

- PHP: **15 tests, 0 failures**, including real Laravel CSRF rejection, fifth/sixth request rate-limit boundary, both GET renderers, authorization, service binding, origin/IP/capability rejection, exact transport requests, and sanitized no-retry failures.
- Node: **4 tests, 4 pass**, including one automatic POST/mount, exact URL preservation, manual retry, script-load failure, and fresh-page recovery.
- `php -l`: **48 extension PHP/Blade files passed**; changed console Blade was also actually compiled/rendered.
- `git diff --check`: passed.

Observed test-first progression (executed RED → GREEN, not inferred):

| Slice | RED | GREEN |
|---|---|---|
| Query-only API launch | missing client, 1 failure | 1 test passed |
| IP/ID + provider capability boundary | 2 failures | 3 tests passed |
| Provider URL/errors/no replay | 2 failures | 5 tests passed |
| Client/admin service authorization | missing controller | 6 tests passed |
| Configurable origins + explicit proxy trust | 2 failures | 8 tests passed |
| Route/middleware integration | missing routes/header middleware | 10 tests passed |
| Dedicated console initial mount | missing template | 1 Node test passed |
| Manual retry + script failure recovery | 2 Node failures | 3 Node tests passed |
| Client/admin controls | 2 failures | 12 PHP tests passed |
| Manage wiring/settings + fresh-page recovery | missing wiring/handler | 13 PHP + 4 Node tests passed |
| Mobile provider viewport | inaccessible tall-content scroll assertion | scrollable viewport passed |
| New client primary styling/contrast | absent compiled utility, then 4.44:1 default primary contrast | explicit console-matched blue, 6.70:1 white text |

Framework middleware and actual GET rendering tests were subsequently added as verification/characterization of the already-tested integration. Test harness issues (route name lookup refresh, fixture CSS bundle selection) were corrected without changing product behavior.

### Visual QA evidence on the review host

Workspace: `/home/ubuntu/kvm-qa/`.

- `router.php`, `admin.php`: loopback-only synthetic fixtures rendering the actual client Blade and actual Filament-generated admin menu items. The wrapper is synthetic; admin icons and Livewire action dispatch are disabled. The fixture uses installed frontend/admin CSS bundles separately and default theme colors, not the complete authenticated application shell.
- `baseline.cjs`: baseline client component comparison. Initial screenshots were captured before UI edits; after discovering the fixture's initial missing CSS bundle, `baseline-native-client-{390,1366}.png` was reconstructed from the unchanged Git HEAD template with the corrected native CSS fixture. Use these native-CSS baselines for comparison.
- `baseline-admin-*.png`: reconstructed existing Manage action sequence with only the new action omitted; full live admin-shell baseline was not captured.
- `qa.cjs`: **20 console state/viewport checks** (loading, launch failure, script failure, synthetic mounted) plus client available/unavailable control checks at 320×568, 390×844, 768×1024, 1366×768 and 1920×1080. Every console target had exact `{x:0,y:0,width:viewportWidth,height:viewportHeight}` bounds; no horizontal overflow. Tall synthetic mobile content's bottom controls were actually scrolled into view.
- `admin-qa.cjs`: admin/client new-tab flows at the same five widths, **10 popups**, one intercepted synthetic launch POST per popup, `window.opener === null`. Native-sized admin menu items retained their layout; client launch controls were at least 44px tall.
- `metrics.json`, `control-metrics.json`: machine-readable results.
- Screenshots: `final-client-*.png`, `final-admin-*.png`, `final-unavailable-*.png`, `final-loading-*.png`, `final-error-*.png`, `final-script-error-*.png`, `final-mounted-*.png`, `final-mounted-bottom-*.png`.

Visual claims: the new client card stays inside its parent; baseline surrounding content is unchanged; the admin action is grouped between existing power and legacy KVM actions; error/retry controls are readable and fit at 320px; the standalone provider target covers the tab and its tall mobile content remains reachable. Screenshot comparisons passed within the stated fixture scope.

The browser-harness screenshot call timed out during baseline capture; local Playwright/installed Chromium was used successfully instead. Browser dependencies and artifacts are outside the Paymenter application.

### Explicit limitations / rollout checks

No real launch API, privileged console, power operation, OS install, keyboard input, virtual-media operation, or legacy enable/disable operation was executed. The public, tokenless provider JavaScript/CSS were retrieved read-only to confirm `data-target`, Shadow DOM ownership and responsive layout behavior; **the provider script was not executed** in QA.

The mounted screenshots show a clearly labeled synthetic provider, not real video. Live provider token redemption, IP binding, WebSockets/video/input, deployment CSP/CORS and the full authenticated Paymenter/Filament shell remain unverified. Parent review and an explicitly authorized end-user browser test are required before treating those as verified. No deployment caches or native assets were rebuilt, and no credential/settings values were changed.
