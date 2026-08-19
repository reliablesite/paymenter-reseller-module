<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

use App\Models\Server;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;

/**
 * Typed view of the module's white-label chat configuration.
 *
 * Reading extension settings means hitting the DB and coercing loose strings, so
 * this resolves the whole block once per request and hands back sane defaults.
 * {@see problems()} reports the same setup gaps the admin page warns about, so
 * the config screen and the runtime never disagree about what "ready" means.
 */
class BrianChatSettings
{
    /** Default per-visitor allowance: 20 messages per 10 minutes. */
    public const DEFAULT_RATE_LIMIT = 20;

    public const DEFAULT_RATE_WINDOW = 600;

    /**
     * Base path of this install's catalog endpoints. The AI service reads
     * `{billingBaseUrl}/pricing` and `{billingBaseUrl}/currencies` from here to
     * learn what this store can actually sell.
     */
    public const FEED_PATH = '/api/reliablesite';

    private function __construct(
        public readonly bool $enabled,
        public readonly ?string $apiKey,
        public readonly string $agentName,
        public readonly string $companyName,
        public readonly string $feedBaseUrl,
        public readonly string $currency,
        /** @var array<int, string> Origin patterns; `*` allows any. */
        public readonly array $allowedOrigins,
        public readonly int $rateLimit,
        public readonly int $rateWindow,
        public readonly int $dailyCap,
        public readonly bool $trustProxy,
    ) {}

    /**
     * Resolve from the installed ReliableSite server extension. Returns a
     * disabled instance when the extension isn't installed at all, so callers
     * never have to null-check.
     */
    public static function resolve(?ReliableSite $module = null): self
    {
        $module ??= self::resolveModule();

        if (!$module) {
            return new self(
                enabled: false,
                apiKey: null,
                agentName: 'Brian',
                companyName: '',
                feedBaseUrl: self::defaultFeedBaseUrl(),
                currency: self::defaultCurrency(),
                allowedOrigins: [],
                rateLimit: self::DEFAULT_RATE_LIMIT,
                rateWindow: self::DEFAULT_RATE_WINDOW,
                dailyCap: 0,
                trustProxy: false,
            );
        }

        $apiKey = trim((string) $module->config('api_key'));
        $feedBaseUrl = trim((string) $module->config('brian_feed_base_url'));

        return new self(
            enabled: (bool) $module->config('brian_chat_enabled'),
            apiKey: $apiKey !== '' ? $apiKey : null,
            agentName: self::stringOr($module->config('brian_agent_name'), 'Brian'),
            companyName: trim((string) $module->config('brian_company_name')),
            feedBaseUrl: rtrim($feedBaseUrl !== '' ? $feedBaseUrl : self::defaultFeedBaseUrl(), '/'),
            currency: self::stringOr($module->config('brian_currency'), self::defaultCurrency()),
            allowedOrigins: self::parseOrigins((string) $module->config('brian_allowed_origins')),
            rateLimit: self::intOr($module->config('brian_rate_limit'), self::DEFAULT_RATE_LIMIT),
            rateWindow: self::intOr($module->config('brian_rate_window'), self::DEFAULT_RATE_WINDOW),
            dailyCap: max(0, self::intOr($module->config('brian_daily_cap'), 0)),
            trustProxy: (bool) $module->config('brian_trust_proxy'),
        );
    }

    /**
     * The `reseller` block sent to the white-label API.
     *
     * @return array{agentName:string, companyName:string, billingBaseUrl:string, currency:string}
     */
    public function resellerBlock(): array
    {
        return [
            'agentName' => $this->agentName,
            'companyName' => $this->companyName,
            'billingBaseUrl' => $this->feedBaseUrl,
            'currency' => $this->currency,
        ];
    }

    /**
     * Setup gaps that would make the assistant answer without prices or links.
     * Empty array means the endpoint is ready to serve.
     *
     * @return array<int, string>
     */
    public function problems(): array
    {
        $problems = [];

        if ($this->apiKey === null) {
            $problems[] = 'No ReliableSite API key is set. Add your reseller API key in the extension settings.';
        }
        if ($this->companyName === '') {
            $problems[] = 'No company name is set — the assistant would have no brand to speak as.';
        }
        if ($this->allowedOrigins === []) {
            $problems[] = 'No allowed websites are listed, so every browser request will be rejected. Add the sites that embed the chat.';
        }

        try {
            BrianClient::assertUsableBillingBaseUrl($this->feedBaseUrl);
        } catch (\Throwable $e) {
            $problems[] = $e->getMessage();
        }

        return $problems;
    }

    /**
     * Does `$origin` match the allow-list?
     *
     * Entries are matched host-only (scheme and port are ignored) and may be a
     * bare host (`example.com`), a full URL (`https://www.example.com`), a
     * wildcard subdomain (`*.example.com`, which also matches the apex), or `*`
     * for any origin.
     */
    public function allowsOrigin(string $origin): bool
    {
        $host = strtolower((string) (parse_url($origin, PHP_URL_HOST) ?: $origin));
        if ($host === '') {
            return false;
        }

        foreach ($this->allowedOrigins as $pattern) {
            if ($pattern === '*') {
                return true;
            }

            $allowed = strtolower((string) (parse_url($pattern, PHP_URL_HOST) ?: $pattern));

            if (str_starts_with($allowed, '*.')) {
                $apex = substr($allowed, 2);
                if ($host === $apex || str_ends_with($host, '.' . $apex)) {
                    return true;
                }

                continue;
            }

            if ($host === $allowed) {
                return true;
            }
        }

        return false;
    }

    /**
     * Default catalog URL: this install's public URL plus {@see FEED_PATH}.
     */
    public static function defaultFeedBaseUrl(): string
    {
        return rtrim((string) config('app.url'), '/') . self::FEED_PATH;
    }

    private static function defaultCurrency(): string
    {
        return strtoupper((string) (config('settings.default_currency') ?: 'USD'));
    }

    /** @return array<int, string> */
    private static function parseOrigins(string $raw): array
    {
        // Accept newline- or comma-separated lists so pasting either shape works.
        $parts = preg_split('/[\r\n,]+/', $raw) ?: [];

        return array_values(array_filter(array_map('trim', $parts), fn ($v) => $v !== ''));
    }

    private static function stringOr(mixed $value, string $fallback): string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : $fallback;
    }

    private static function intOr(mixed $value, int $fallback): int
    {
        return is_numeric($value) ? (int) $value : $fallback;
    }

    /**
     * Load the module with the settings of whichever ReliableSite server row
     * exists. Mirrors how the admin pages resolve it — a Paymenter install has
     * one ReliableSite account, so the first row is the right one.
     */
    public static function resolveModule(): ?ReliableSite
    {
        try {
            $server = Server::where('extension', 'ReliableSite')->first();
        } catch (\Throwable $e) {
            return null;
        }

        if (!$server) {
            return null;
        }

        return new ReliableSite($server->settings->pluck('value', 'key')->toArray());
    }
}
