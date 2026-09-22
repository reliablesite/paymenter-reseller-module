<?php

namespace Paymenter\Extensions\Servers\ReliableSite;

use App\Classes\Extension\Server;
use App\Models\Service;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Paymenter\Extensions\Servers\ReliableSite\Http\Controllers\ChatController;
use Paymenter\Extensions\Servers\ReliableSite\Http\Controllers\ServiceManagementController;
use Paymenter\Extensions\Servers\ReliableSite\Http\Controllers\WidgetController;
use Paymenter\Extensions\Servers\ReliableSite\Notifications\PendingAssignmentNotification;
use Paymenter\Extensions\Servers\ReliableSite\Support\BrianChatSettings;
use Paymenter\Extensions\Servers\ReliableSite\Support\OrderApiClient;
use Paymenter\Extensions\Servers\ReliableSite\Support\ReliableSiteClient;

class ReliableSite extends Server
{
    /**
     * Module version, displayed read-only in the extension settings page.
     * Bump on each release.
     */
    public const VERSION = '1.7';

    public function boot(): void
    {
        View::addNamespace('reliablesite', __DIR__ . '/views');

        Route::middleware(['web', 'auth'])->prefix('services/{service}/reliablesite')->group(function () {
            Route::post('power-on', [ServiceManagementController::class, 'powerOn'])->name('reliablesite.power-on');
            Route::post('power-off', [ServiceManagementController::class, 'powerOff'])->name('reliablesite.power-off');

            Route::get('kvm', [ServiceManagementController::class, 'kvmDetails'])->name('reliablesite.kvm.details');
            Route::post('kvm/enable', [ServiceManagementController::class, 'enableKvm'])->name('reliablesite.kvm.enable');
            Route::post('kvm/disable', [ServiceManagementController::class, 'disableKvm'])->name('reliablesite.kvm.disable');

            Route::get('bandwidth', [ServiceManagementController::class, 'bandwidth'])->name('reliablesite.bandwidth');

            Route::get('os/compatible', [ServiceManagementController::class, 'osCompatible'])->name('reliablesite.os.compatible');
            Route::get('os/partitioning', [ServiceManagementController::class, 'osPartitioning'])->name('reliablesite.os.partitioning');
            Route::post('os/start', [ServiceManagementController::class, 'osStart'])->name('reliablesite.os.start');
            Route::post('os/cancel', [ServiceManagementController::class, 'osCancel'])->name('reliablesite.os.cancel');
            Route::get('os/status', [ServiceManagementController::class, 'osStatus'])->name('reliablesite.os.status');

            Route::get('rdns', [ServiceManagementController::class, 'rdnsList'])->name('reliablesite.rdns.list');
            Route::get('rdns/record', [ServiceManagementController::class, 'rdnsRecord'])->name('reliablesite.rdns.record');
            Route::post('rdns/record', [ServiceManagementController::class, 'rdnsSet'])->name('reliablesite.rdns.set');

            Route::get('backups', [ServiceManagementController::class, 'backupList'])->name('reliablesite.backups.list');
            Route::post('backups/ftp', [ServiceManagementController::class, 'backupSetFtp'])->name('reliablesite.backups.ftp');

            Route::post('mac', [ServiceManagementController::class, 'macSet'])->name('reliablesite.mac.set');

            Route::get('ddos', [ServiceManagementController::class, 'ddosProfilesList'])->name('reliablesite.ddos.list');
            Route::post('ddos/assign', [ServiceManagementController::class, 'ddosAssignIp'])->name('reliablesite.ddos.assign');
            Route::post('ddos/remove', [ServiceManagementController::class, 'ddosRemoveIp'])->name('reliablesite.ddos.remove');
        });

        // Public widget API — called by the external marketing widget on a
        // different origin. No auth, no CSRF, CORS-open. The widget redirect
        // needs `web` middleware so it can set a session('currency') hint
        // before redirecting into Paymenter's checkout flow; the JSON endpoints
        // don't need a session at all.
        Route::middleware(['web'])->prefix('api/reliablesite')->group(function () {
            Route::get('widget', [WidgetController::class, 'redirect'])
                ->name('reliablesite.public.widget');
        });
        Route::prefix('api/reliablesite')->middleware(['throttle:120,1'])->group(function () {
            Route::match(['get', 'options'], 'currencies', [WidgetController::class, 'currencies'])
                ->name('reliablesite.public.currencies');
            Route::match(['get', 'options'], 'pricing', [WidgetController::class, 'pricing'])
                ->name('reliablesite.public.pricing');
        });

        // Public white-label sales assistant. Unauthenticated by design — the
        // reseller API key is attached server-side — so access is gated on the
        // configured origin allow-list plus the module's own per-visitor rate
        // limiting inside the controller. The coarse throttle here is just a
        // backstop against a flood reaching the AI service at all.
        Route::prefix('api/reliablesite')->middleware(['throttle:60,1'])->group(function () {
            // GET is matched only so the controller can answer a wrong-method
            // call with the documented JSON 405 body instead of Laravel's HTML
            // error page — a widget developer hitting the URL in a browser gets
            // a useful answer rather than a stack-trace page.
            Route::match(['get', 'post', 'options'], 'chat', [ChatController::class, 'chat'])
                ->name('reliablesite.public.chat');
        });

        foreach (['client' => 'services/{service}/reliablesite/instant-kvm', 'admin' => 'reliablesite/admin/services/{service}/instant-kvm'] as $audience => $prefix) {
            Route::middleware([\Paymenter\Extensions\Servers\ReliableSite\Http\Middleware\InstantKvmHeaders::class, 'web', 'auth'])
                ->prefix($prefix)->group(function () use ($audience) {
                    Route::get('/', [\Paymenter\Extensions\Servers\ReliableSite\Http\Controllers\InstantKvmController::class, $audience . 'Page'])
                        ->name('reliablesite.instant-kvm.' . $audience . '.page');
                    Route::post('launch', [\Paymenter\Extensions\Servers\ReliableSite\Http\Controllers\InstantKvmController::class, $audience . 'Launch'])
                        ->middleware('throttle:5,1')->name('reliablesite.instant-kvm.' . $audience . '.launch');
                });
        }

        $this->registerSchedule();
    }

    /**
     * Register the catalog sync via a closure-based schedule entry.
     *
     * This intentionally does NOT resolve the Console Kernel (the previous
     * approach with app(ConsoleKernel::class)->registerCommand) — that caused
     * the kernel to bootstrap inside another provider's boot and broke other
     * scheduled tasks. Schedule::call only appends to the Schedule singleton
     * and is safe to call any time.
     */
    private function registerSchedule(): void
    {
        if (!app()->runningInConsole()) {
            return;
        }

        // Register the artisan command via Artisan::starting (deferred until
        // the console kernel actually boots) — this avoids the kernel-resolution
        // outage we hit earlier with app(ConsoleKernel::class)->registerCommand.
        try {
            \Illuminate\Console\Application::starting(function ($artisan) {
                $artisan->resolve(\Paymenter\Extensions\Servers\ReliableSite\Console\Commands\SyncCatalogCommand::class);
            });
        } catch (\Throwable $e) {
            Log::warning('ReliableSite: artisan command registration skipped', ['error' => $e->getMessage()]);
        }

        try {
            if (!$this->config('catalog_sync_enabled')) {
                return;
            }

            $minutes = (int) ($this->config('sync_frequency') ?: 60);
            $cron = match (true) {
                $minutes <= 15 => '*/15 * * * *',
                $minutes <= 30 => '*/30 * * * *',
                $minutes <= 45 => '*/45 * * * *', // runs at :00 and :45
                default => '0 * * * *',
            };

            Schedule::call(function () {
                // Run synchronously so we can return per-product outcomes and
                // dispatch the sync report email. Catalog data is server-cached
                // for 15 minutes, so the loop only makes one API call total.
                \Paymenter\Extensions\Servers\ReliableSite\Support\CatalogSync::run('scheduler');
            })
                ->cron($cron)
                ->name('reliablesite-sync-catalog')
                ->withoutOverlapping()
                ->onOneServer();
        } catch (\Throwable $e) {
            Log::warning('ReliableSite: schedule registration skipped', ['error' => $e->getMessage()]);
        }
    }

    public function getConfig($values = []): array
    {
        return [
            [
                'name' => 'module_version',
                'label' => 'Module version',
                'type' => 'text',
                'default' => self::VERSION,
                'disabled' => true,
                'description' => 'Read-only — currently installed version of the ReliableSite Paymenter module.',
            ],
            [
                'name' => 'api_key',
                'label' => 'ReliableSite API Key',
                'type' => 'text',
                'description' => 'API key from your ReliableSite reseller management interface.',
                'required' => true,
                'encrypted' => true,
            ],
            [
                'name' => 'instant_kvm_origins',
                'label' => 'Instant KVM provider origins',
                'type' => 'textarea',
                'default' => 'https://kvmproxy-ny1.reliablesite.net',
                'description' => 'Exact HTTPS provider origins, one per line; no wildcards, paths or credentials. Confirm each location with ReliableSite. Blank permits only the tested New York provider. These hosts execute privileged JavaScript in the console tab.',
            ],
            [
                'name' => 'admin_notify_enabled',
                'label' => 'Email admins on new pending orders',
                'type' => 'checkbox',
                'description' => 'Send an email when a customer orders a ReliableSite service that needs manual server assignment.',
            ],
            [
                'name' => 'admin_notify_emails',
                'label' => 'Notification recipients',
                'type' => 'text',
                'description' => 'Comma-separated list of email addresses to notify. Leave blank to notify all admin-role users.',
                'placeholder' => 'ops@example.com, alerts@example.com',
            ],
            [
                'name' => 'order_api_enabled',
                'label' => 'Enable the Order API',
                'type' => 'checkbox',
                'description' => 'When on, admins can place a fresh order with ReliableSite via the Order API from the Pending Orders page (in addition to assigning an existing server).',
            ],
            [
                'name' => 'order_default_payment_method',
                'label' => 'Default Order API payment method',
                'type' => 'select',
                'options' => $this->paymentMethodOptions(),
                'description' => 'Payment gateway used for orders placed through the Order API. Populated from your ReliableSite account (requires the API key saved and this server\'s IP whitelisted for the Order API). Can be overridden per order.',
            ],
            [
                'name' => 'catalog_sync_enabled',
                'label' => 'Enable automatic catalog sync',
                'type' => 'checkbox',
                'description' => 'When on, stock (and prices for non-frozen products) on every imported product is refreshed automatically. Requires Laravel\'s schedule:run cron to be wired up on this server.',
            ],
            [
                'name' => 'sync_report_enabled',
                'label' => 'Email sync report after each catalog sync',
                'type' => 'checkbox',
                'description' => 'When on, dispatch a summary email (updated / skipped / failed counts) to the notification recipients after every sync run, scheduled or manual.',
            ],
            [
                'name' => 'sync_frequency',
                'label' => 'Sync frequency',
                'type' => 'select',
                'options' => [
                    '15' => 'Every 15 minutes',
                    '30' => 'Every 30 minutes',
                    '45' => 'Every 45 minutes (runs at :00 and :45)',
                    '60' => 'Hourly (at :00)',
                ],
                'default' => '60',
                'description' => 'How often the automatic sync runs. Only used when automatic sync is enabled.',
            ],
            [
                'name' => 'default_category_id',
                'label' => 'Default category for catalog imports',
                'type' => 'select',
                'options' => $this->categoryOptions(),
                'description' => 'Catalog imports will create products under this category.',
            ],
            [
                'name' => 'markup_type',
                'label' => 'Markup type',
                'type' => 'select',
                'options' => [
                    'percent' => 'Percentage of base price (%)',
                    'flat' => 'Flat fee in USD per month',
                ],
                'default' => 'percent',
                'description' => 'How the markup value is interpreted when importing.',
            ],
            [
                'name' => 'markup_value',
                'label' => 'Markup value',
                'type' => 'number',
                'default' => 0,
                'description' => 'For percentage: e.g. 25 for a 25% markup. For flat: USD per month, multiplied by cycle length (so $5 flat → $30 added to a 6-month cycle).',
            ],
            [
                'name' => 'cycle_mode',
                'label' => 'Billing cycles to import',
                'type' => 'select',
                'options' => [
                    'monthly_only' => 'Monthly only',
                    'all' => 'All cycles supported by the inventory item',
                ],
                'default' => 'monthly_only',
                'description' => '"All cycles" creates a separate plan for each billing period the inventory item offers (monthly, semi-annual, annual, etc.).',
            ],
            // ---------------------------------------------------------------
            // Brian AI — customer-facing white-label sales assistant.
            // Powers POST /api/reliablesite/chat. See docs/CHAT_API.md.
            // ---------------------------------------------------------------
            [
                'name' => 'brian_chat_enabled',
                'label' => 'Enable the customer-facing sales assistant',
                'type' => 'checkbox',
                'description' => 'Exposes POST /api/reliablesite/chat so your website can embed an AI sales assistant that speaks as your brand, quotes your prices, and links into your checkout. Your ReliableSite API key stays server-side and is never sent to the browser.',
            ],
            [
                'name' => 'brian_agent_name',
                'label' => 'Assistant name',
                'type' => 'text',
                'default' => 'Brian',
                'placeholder' => 'Alex',
                'description' => 'The name the assistant introduces itself with to your visitors.',
            ],
            [
                'name' => 'brian_company_name',
                'label' => 'Company name',
                'type' => 'text',
                'placeholder' => 'Example Hosting',
                'description' => 'The company the assistant says it works for. Required when the assistant is enabled.',
            ],
            [
                'name' => 'brian_currency',
                'label' => 'Assistant quoting currency',
                'type' => 'select',
                'options' => $this->currencyOptions(),
                'description' => 'Currency the assistant quotes prices in. Defaults to your store default currency.',
            ],
            [
                'name' => 'brian_allowed_origins',
                'label' => 'Allowed websites',
                'type' => 'textarea',
                'placeholder' => "https://www.example.com\n*.example.com",
                'description' => 'One site per line. Only these origins may call the chat endpoint from a browser. Use *.example.com to cover every subdomain, or a single * to allow any site. Leaving this blank rejects all browser requests (server-to-server calls are unaffected).',
            ],
            [
                'name' => 'brian_feed_base_url',
                'label' => 'Catalog feed base URL',
                'type' => 'text',
                'default' => BrianChatSettings::defaultFeedBaseUrl(),
                'placeholder' => 'https://store.example.com/api/reliablesite',
                'description' => 'Where the AI reads your live prices and stock — the base of this install\'s catalog endpoints. Leave blank to use this install automatically. Must be a public https:// address, since the AI service fetches it over the internet; an internal or http:// URL means replies come back with no prices and no purchase links.',
            ],
            [
                'name' => 'brian_rate_limit',
                'label' => 'Messages per visitor',
                'type' => 'number',
                'default' => 20,
                'description' => 'How many messages one visitor may send inside the window below before being throttled.',
            ],
            [
                'name' => 'brian_rate_window',
                'label' => 'Visitor rate-limit window (seconds)',
                'type' => 'number',
                'default' => 600,
                'description' => 'Length of the per-visitor throttle window. 600 = ten minutes.',
            ],
            [
                'name' => 'brian_daily_cap',
                'label' => 'Store-wide daily message cap',
                'type' => 'number',
                'default' => 0,
                'description' => 'Optional ceiling on total assistant messages across your whole site per day (UTC). 0 disables the cap.',
            ],
            [
                'name' => 'brian_trust_proxy',
                'label' => 'This install sits behind Cloudflare or a reverse proxy',
                'type' => 'checkbox',
                'description' => 'Read the visitor IP from CF-Connecting-IP / X-Forwarded-For when rate limiting. Without this, every visitor behind the proxy shares one bucket and they collectively trip the per-visitor limit. Only turn on when a proxy really is in front — a direct client can forge those headers.',
            ],
        ];
    }

    private function categoryOptions(): array
    {
        try {
            return \App\Models\Category::orderBy('name')->pluck('name', 'id')->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Currency choices for the assistant's quoting currency, keyed by ISO code.
     * Falls back to the store default alone if the table can't be read (which
     * happens while the settings page renders during a failed migration).
     */
    private function currencyOptions(): array
    {
        try {
            $options = \App\Models\Currency::orderBy('code')
                ->pluck('code', 'code')
                ->toArray();
        } catch (\Throwable $e) {
            $options = [];
        }

        $default = strtoupper((string) config('settings.default_currency'));
        if ($default !== '' && !isset($options[$default])) {
            $options[$default] = $default;
        }

        return $options;
    }

    public function testConfig(): bool|string
    {
        try {
            $this->client()->accountProfile();
        } catch (Exception $e) {
            return $e->getMessage();
        }

        return true;
    }

    public function getProductConfig($values = []): array
    {
        return [];
    }

    public function getCheckoutConfig($product, $values = [], $settings = []): array
    {
        // Dedicated-server orders need a hostname; the customer supplies it at
        // checkout and Paymenter stores it as the `hostname` service property,
        // which the Order API "Create Order" modal prefills. Configurable options
        // themselves render natively (synced as ConfigOptions) and are not here.
        return [
            [
                'name' => 'hostname',
                'type' => 'text',
                'label' => 'Hostname / server label',
                'required' => true,
                'placeholder' => 'server.example.com',
                'description' => 'A hostname or label for your dedicated server.',
                'validation' => 'string|max:255',
            ],
        ];
    }


    public function createServer(Service $service, $settings, $properties)
    {
        try {
            $username = $this->ensureCustomer($service);

            $service->properties()->updateOrCreate(
                ['key' => 'rs_user_name'],
                ['name' => 'ReliableSite Username', 'value' => $username]
            );
            $service->properties()->updateOrCreate(
                ['key' => 'rs_pending_assignment'],
                ['name' => 'Awaiting Server Assignment', 'value' => '1']
            );
            $service->properties()->updateOrCreate(
                ['key' => 'rs_pending_since'],
                ['name' => 'Pending Since', 'value' => now()->toIso8601String()]
            );

            $service->status = Service::STATUS_PENDING;
            $service->save();

            $this->dispatchAdminNotification($service);
        } catch (Exception $e) {
            Log::error('ReliableSite createServer failed', [
                'service_id' => $service->id,
                'user_id' => $service->user->id ?? null,
                'error' => $e->getMessage(),
            ]);
            $service->status = Service::STATUS_PENDING;
            $service->save();
            throw $e;
        }

        return [
            'pending_assignment' => true,
            'username' => $username,
        ];
    }

    public function suspendServer(Service $service, $settings, $properties)
    {
        $serverId = $properties['rs_server_id'] ?? null;
        if (!$serverId) {
            return true;
        }

        try {
            $this->client()->powerOff($serverId);
        } catch (Exception $e) {
            Log::warning('ReliableSite suspendServer power-off failed', [
                'service_id' => $service->id,
                'rs_server_id' => $serverId,
                'error' => $e->getMessage(),
            ]);
        }

        return true;
    }

    public function unsuspendServer(Service $service, $settings, $properties)
    {
        return true;
    }

    public function terminateServer(Service $service, $settings, $properties)
    {
        $serverId = $properties['rs_server_id'] ?? null;
        if ($serverId) {
            try {
                $this->client()->unassignServer($serverId);
            } catch (Exception $e) {
                Log::warning('ReliableSite terminateServer unassign failed', [
                    'service_id' => $service->id,
                    'rs_server_id' => $serverId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $service->properties()->whereIn('key', [
            'rs_server_id',
            'rs_server_label',
            'rs_pending_assignment',
            'rs_pending_since',
        ])->delete();

        return true;
    }

    public function upgradeServer(Service $service, $settings, $properties)
    {
        throw new Exception('Physical dedicated servers cannot be upgraded in place. Please order a new service.');
    }

    public function getActions(Service $service, $settings, $properties): array
    {
        $serverLabel = $properties['rs_server_label'] ?? null;
        $hasServer = !empty($properties['rs_server_id']);

        $actions = [];

        if ($serverLabel) {
            $actions[] = [
                'type' => 'text',
                'label' => 'Server',
                'text' => $serverLabel,
            ];
        }

        if ($hasServer) {
            $actions[] = [
                'type' => 'view',
                'name' => 'manage',
                'label' => 'Manage Server',
                'function' => 'getView',
            ];
        }

        return $actions;
    }

    public function getView(Service $service, $settings, $properties, $view)
    {
        if ($view !== 'manage') {
            return '';
        }

        $serverId = $properties['rs_server_id'] ?? null;
        if (!$serverId) {
            return view('reliablesite::pending', ['service' => $service])->render();
        }

        try {
            $details = $this->client()->server($serverId)['data'] ?? [];
        } catch (Exception $e) {
            return $this->errorBlock('Unable to load server details', $e->getMessage());
        }

        return view('reliablesite::manage', [
            'service' => $service,
            'serverId' => $serverId,
            // Full payload kept for backward-compat with any tab still reading it raw.
            'details' => $details,
            // Pre-unwrapped for easy access — server fields are nested under the
            // 'server' key in the API response, plus IP blocks live separately.
            'server' => $details['server'] ?? [],
            'ipBlocks' => $details['ipAddressList'] ?? [],
            // Customer's real IP as seen by Paymenter (honors ProxyMiddleware).
            // The API's `yourIp` reflects Paymenter's server IP since it makes the
            // request, not the customer's — so we capture the customer's IP here
            // and pass it to the KVM form as the default.
            'clientIp' => request()->ip(),
        ])->render();
    }

    public function client(): ReliableSiteClient
    {
        $apiKey = $this->config('api_key');
        if (empty($apiKey)) {
            throw new Exception('ReliableSite API key is not configured.');
        }

        return new ReliableSiteClient($apiKey);
    }

    /**
     * Payment-method options for the Order API default-method dropdown.
     *
     * Safe to call during settings render: a successful list is cached for 10
     * minutes, and the underlying client negative-caches auth failures (60s) so a
     * not-yet-whitelisted server IP can't spam the API or the log on every render.
     * The currently-saved value is always kept selectable even when the live list
     * is empty (API unreachable), so the stored setting never silently blanks.
     */
    private function paymentMethodOptions(): array
    {
        $apiKey = $this->config('api_key');
        $options = [];

        if (!empty($apiKey)) {
            $cacheKey = 'reliablesite.order_payment_methods.' . sha1($apiKey);
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                $options = $cached;
            } else {
                try {
                    $options = (new OrderApiClient($apiKey))->paymentMethodOptions();
                } catch (\Throwable $e) {
                    $options = [];
                }
                // Only cache a real list — never cache "empty" (would otherwise
                // mask the methods for 10 minutes after the IP is whitelisted).
                if (!empty($options)) {
                    Cache::put($cacheKey, $options, now()->addMinutes(10));
                }
            }
        }

        $current = trim((string) ($this->config('order_default_payment_method') ?? ''));
        if ($current !== '' && !isset($options[$current])) {
            $options[$current] = $current;
        }

        return $options;
    }

    public function orderClient(): OrderApiClient
    {
        $apiKey = $this->config('api_key');
        if (empty($apiKey)) {
            throw new Exception('ReliableSite API key is not configured.');
        }

        return new OrderApiClient($apiKey);
    }

    public function notificationRecipients(): array
    {
        $configured = trim((string) $this->config('admin_notify_emails'));
        if ($configured !== '') {
            return collect(explode(',', $configured))
                ->map(fn ($e) => trim($e))
                ->filter()
                ->values()
                ->all();
        }

        return \App\Models\User::query()
            ->whereNotNull('role_id')
            ->whereHas('role')
            ->pluck('email')
            ->filter()
            ->values()
            ->all();
    }

    private function dispatchAdminNotification(Service $service): void
    {
        if (!$this->config('admin_notify_enabled')) {
            return;
        }

        $recipients = $this->notificationRecipients();
        if (empty($recipients)) {
            return;
        }

        try {
            Notification::route('mail', $recipients)->notify(new PendingAssignmentNotification($service));
        } catch (Exception $e) {
            Log::warning('ReliableSite admin notification dispatch failed', [
                'service_id' => $service->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function ensureCustomer(Service $service): string
    {
        $client = $this->client();
        $user = $service->user;

        // 1) Honor a manual admin-set link first. If the Paymenter user has a
        //    `rs_user_name` property (set via the Customers admin page → Link),
        //    use that exact RS customer even when emails don't match.
        $linked = $user?->properties()->where('key', 'rs_user_name')->value('value');
        if (is_string($linked) && trim($linked) !== '') {
            return $linked;
        }

        // 2) Fall back to email lookup against the RS API.
        $email = $user->email;
        $existing = $client->findCustomerByEmail($email);
        // API returns customers with `userName`; some endpoints normalize to `username`.
        $existingUsername = $existing['userName'] ?? $existing['username'] ?? null;
        if ($existingUsername) {
            return $existingUsername;
        }

        // 3) Create a new RS customer.
        $username = $this->deriveUsername($service);
        $password = Str::random(16);

        $client->addCustomer($username, $email, $password);

        return $username;
    }

    private function deriveUsername(Service $service): string
    {
        $base = preg_replace('/[^a-zA-Z0-9]/', '', strtolower(Str::transliterate($service->user->name ?? '')));
        if (strlen($base) < 5) {
            $base = 'rs' . str_pad((string) $service->user->id, 3, '0', STR_PAD_LEFT);
        }

        return substr($base, 0, 16) . Str::random(4);
    }

    private function errorBlock(string $title, string $detail): string
    {
        return '<div class="p-4 rounded-lg border border-red-500/40 bg-red-500/10 text-red-300">'
            . '<div class="font-semibold">' . htmlspecialchars($title) . '</div>'
            . '<div class="text-sm mt-1">' . htmlspecialchars($detail) . '</div>'
            . '</div>';
    }
}
