<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use RuntimeException;

/** Sensitive, single-attempt transport, isolated from legacy retries/logging/events. */
class InstantKvmClient
{
    private const BASE = 'https://dedicated-servers.reliablesite.dev/v2/';
    private ClientInterface $http;

    public function __construct(private string $apiKey, private array $origins, ?ClientInterface $http = null)
    {
        $this->http = $http ?? new Client();
    }

    public static function approvedOrigins(?string $configured): array
    {
        $origins = preg_split('/\s+/', trim($configured ?? ''));
        if ($origins === ['']) {
            return ['https://kvmproxy-ny1.reliablesite.net'];
        }
        foreach ($origins as $origin) {
            if (!preg_match('~^https://[a-z0-9]+(?:[.-][a-z0-9]+)*(?::[1-9][0-9]{0,4})?$~D', $origin)
                || !filter_var($origin, FILTER_VALIDATE_URL)) {
                throw new RuntimeException('Configure exact HTTPS Instant KVM provider origins.');
            }
        }

        return array_values(array_unique($origins));
    }

    public function launch(string $serverId, string $sourceIp): string
    {
        if (!preg_match('/^[1-9][0-9]{0,9}$/D', $serverId) || (int) $serverId > 2147483647 || !filter_var($sourceIp, FILTER_VALIDATE_IP)) {
            throw new RuntimeException('Invalid server or browser IP.');
        }
        $auth = $this->request('POST', 'Login/Token', ['ApiKey' => $this->apiKey]);
        $token = $auth['message'] ?? null;
        if (!is_string($token) || $token === '' || preg_match('/[\x00-\x20\x7f]/', $token)) {
            throw new RuntimeException('Instant KVM authentication failed.');
        }
        $server = $this->request('GET', 'Server/' . $serverId, [], $token)['data']['server'] ?? [];
        if (($server['instantKvmAvailable'] ?? null) !== true
            || (string) ($server['serverId'] ?? '') !== $serverId
            || strtolower((string) ($server['status'] ?? '')) !== 'active') {
            throw new RuntimeException('Instant KVM is unavailable for this server.', 409);
        }
        $result = $this->request('POST', 'Server/' . $serverId . '/LaunchInstantKVM', ['sourceIP' => $sourceIp], $token);

        $url = $result['data']['JavascriptUrl'] ?? null;
        $parts = is_string($url) ? parse_url($url) : false;
        if (!$parts || !filter_var($url, FILTER_VALIDATE_URL) || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || !in_array('https://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : ''), $this->origins, true)) {
            throw new RuntimeException('Unexpected Instant KVM provider URL.');
        }

        return $url;
    }

    private function request(string $method, string $path, array $query = [], ?string $token = null): array
    {
        try {
            $response = $this->http->request($method, self::BASE . $path, [
                'query' => $query,
                'headers' => array_filter(['Accept' => 'application/json', 'Authorization' => $token ? 'Bearer ' . $token : null]),
                'body' => '',
                'http_errors' => false,
                'allow_redirects' => false,
                'verify' => true,
                'connect_timeout' => 5,
                'timeout' => 20,
            ]);
            $data = json_decode((string) $response->getBody(), true);
            $contentType = strtolower(explode(';', $response->getHeaderLine('Content-Type'))[0]);
            if ($response->getStatusCode() !== 200 || $contentType !== 'application/json'
                || !is_array($data) || ($data['status'] ?? null) !== true) {
                throw new RuntimeException('Invalid provider response.');
            }

            return $data;
        } catch (\Throwable $e) {
            // Never chain transport exceptions: URLs can contain ApiKey or launch tokens.
            throw new RuntimeException('Instant KVM request failed. Please try again manually.', 502);
        }
    }
}
