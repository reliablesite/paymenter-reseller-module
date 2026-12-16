<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * ReliableSite Order API client.
 *
 * Wraps the customer-facing Order API (https://order-api.reliablesite.dev/v1/)
 * used to submit fresh dedicated-server orders on the reseller's ReliableSite
 * account. This is a *separate* API from the v2 management API wrapped by
 * {@see ReliableSiteClient}: different host, a required per-request
 * Idempotency-Key header on order creation, and plain REST status codes
 * (200/201/400/409) rather than the v2 `{status:1,data:...}` envelope — which is
 * why it is a standalone client.
 *
 * Authentication reuses the same reseller API key (GUID) from the module config;
 * the resulting bearer JWT is cached separately from the v2 token.
 *
 * Every public call returns a normalized array:
 *   ['success' => bool, 'httpCode' => int, 'data' => mixed, 'errors' => string[]]
 */
class OrderApiClient
{
    private const API_BASE = 'https://order-api.reliablesite.dev/v1/';

    public function __construct(private readonly string $apiKey) {}

    /**
     * POST /v1/Orders — create one unpaid order + invoice.
     * The Idempotency-Key header is required; reuse the same key only when
     * retrying the exact same request.
     */
    public function createOrder(array $request, string $idempotencyKey): array
    {
        return $this->call('Orders', 'POST', [], $request, ['Idempotency-Key' => $idempotencyKey]);
    }

    /**
     * GET /v1/PaymentMethods — gateways available for ordering.
     */
    public function paymentMethods(?int $productId = null): array
    {
        $query = [];
        if ($productId !== null && $productId > 0) {
            $query['productId'] = $productId;
        }

        return $this->call('PaymentMethods', 'GET', $query);
    }

    /**
     * GET /v1/Products/{productId}/Stock — live orderable stock.
     */
    public function productStock(int $productId): array
    {
        return $this->call('Products/' . $productId . '/Stock', 'GET');
    }

    /**
     * GET /v1/Reseller/PromoCodes — active reseller promo codes + reseller pricing.
     * Returns HTTP 403 when the account is not a reseller (callers treat that as
     * "unavailable", not a hard failure).
     */
    public function resellerPromoCodes(?int $configurationId = null): array
    {
        $query = [];
        if ($configurationId !== null && $configurationId > 0) {
            $query['configurationId'] = $configurationId;
        }

        return $this->call('Reseller/PromoCodes', 'GET', $query);
    }

    /**
     * GET /v1/Login/VerifyToken — confirm the cached bearer token is valid.
     */
    public function verifyToken(): array
    {
        return $this->call('Login/VerifyToken', 'GET');
    }

    /**
     * Convenience helper returning a [module => displayName] map for building a
     * payment-method <select>, or an empty array when the API is unreachable.
     */
    public function paymentMethodOptions(?int $productId = null): array
    {
        $response = $this->paymentMethods($productId);
        if (!$response['success'] || !is_array($response['data'] ?? null)) {
            return [];
        }

        $methods = $response['data']['paymentMethods'] ?? $response['data'] ?? [];
        $options = [];
        foreach ($methods as $method) {
            if (!is_array($method)) {
                continue;
            }
            $module = $method['module'] ?? null;
            if (!$module) {
                continue;
            }
            $options[(string) $module] = $method['displayName'] ?? $method['name'] ?? (string) $module;
        }

        return $options;
    }

    /**
     * Perform a request against the Order API and normalize the response.
     * Refreshes the bearer token once on a 401.
     */
    private function call(string $endpoint, string $method, array $query = [], ?array $jsonBody = null, array $extraHeaders = [], bool $isRetry = false): array
    {
        $response = [
            'success' => false,
            'httpCode' => 0,
            'data' => null,
            'errors' => [],
        ];

        try {
            $token = $this->token();
        } catch (\Throwable $e) {
            $response['errors'][] = $e->getMessage();

            return $response;
        }

        $url = self::API_BASE . ltrim($endpoint, '/');

        $client = Http::withHeaders(array_merge([
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ], $extraHeaders))->timeout(20)->connectTimeout(5);

        try {
            $http = match (strtoupper($method)) {
                'GET' => $client->get($url, $query),
                'POST' => $jsonBody !== null
                    ? $client->post($url . $this->queryString($query), $jsonBody)
                    : $client->post($url . $this->queryString($query)),
                'DELETE' => $client->delete($url . $this->queryString($query)),
                default => $client->send(strtoupper($method), $url . $this->queryString($query), $jsonBody !== null ? ['json' => $jsonBody] : []),
            };
        } catch (\Throwable $e) {
            $response['errors'][] = 'Unable to reach the ReliableSite Order API. Please try again shortly.';
            Log::warning('ReliableSite Order API request failed', ['endpoint' => $endpoint, 'error' => $e->getMessage()]);

            return $response;
        }

        // Token expired mid-flight — refresh once and retry.
        if ($http->status() === 401 && !$isRetry) {
            Cache::forget($this->tokenCacheKey());

            return $this->call($endpoint, $method, $query, $jsonBody, $extraHeaders, isRetry: true);
        }

        $response['httpCode'] = $http->status();
        $parsed = $http->json();
        $response['data'] = $parsed;
        $response['success'] = $http->successful();

        if (!$response['success']) {
            $err = '';
            if (is_array($parsed)) {
                $err = $parsed['message'] ?? $parsed['title'] ?? '';
            }
            $response['errors'][] = $err !== '' ? $err : "ReliableSite Order API returned HTTP {$http->status()}.";
        }

        return $response;
    }

    private function queryString(array $query): string
    {
        return empty($query) ? '' : '?' . http_build_query($query);
    }

    /**
     * Resolve a valid bearer token, refreshing from the Order API when the
     * cached one is missing or expired.
     */
    private function token(): string
    {
        $cached = Cache::get($this->tokenCacheKey());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        // Negative cache: if a recent auth attempt failed (e.g. the server IP is
        // not whitelisted on the Order API), don't re-hit the endpoint on every
        // call within the window — just re-throw the stored reason.
        $failure = Cache::get($this->failureCacheKey());
        if (is_string($failure) && $failure !== '') {
            throw new \RuntimeException($failure);
        }

        try {
            [$jwt, $ttlSeconds] = $this->fetchToken();
        } catch (\Throwable $e) {
            Cache::put($this->failureCacheKey(), $e->getMessage(), now()->addSeconds(60));
            throw $e;
        }

        // Cache until expiry with a 60s safety margin; never below 60s.
        Cache::put($this->tokenCacheKey(), $jwt, now()->addSeconds(max(60, $ttlSeconds - 60)));

        return $jwt;
    }

    /**
     * @return array{0:string,1:int} [jwt, ttlSeconds]
     */
    private function fetchToken(): array
    {
        $response = Http::timeout(15)
            ->connectTimeout(5)
            ->acceptJson()
            // Keep query-only authentication bodyless under Laravel's JSON defaults.
            ->withBody('', 'application/json')
            ->post(self::API_BASE . 'Login/Token?' . http_build_query(['apiKey' => $this->apiKey]));

        $parsed = $response->json();

        // LoginTokenResponse: { status: bool, message: JWT, tokenExpirationTimestamp }
        if (is_array($parsed) && !empty($parsed['status']) && !empty($parsed['message'])) {
            $ttl = 300;
            if (!empty($parsed['tokenExpirationTimestamp'])) {
                $expiry = strtotime((string) $parsed['tokenExpirationTimestamp']);
                if ($expiry) {
                    $ttl = max(60, $expiry - time());
                }
            }

            return [(string) $parsed['message'], $ttl];
        }

        $msg = (is_array($parsed) && !empty($parsed['message']))
            ? $parsed['message']
            : 'Invalid API key or Order API authentication failed.';
        Log::warning('ReliableSite Order API token request failed', ['status' => $response->status(), 'error' => $msg]);

        throw new \RuntimeException('ReliableSite Order API authentication failed: ' . $msg);
    }

    private function tokenCacheKey(): string
    {
        return 'reliablesite.order_api_token.' . sha1($this->apiKey);
    }

    private function failureCacheKey(): string
    {
        return 'reliablesite.order_api_token_failed.' . sha1($this->apiKey);
    }
}
