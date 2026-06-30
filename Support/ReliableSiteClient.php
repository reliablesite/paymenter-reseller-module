<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

use Exception;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ReliableSiteClient
{
    private const API_BASE = 'https://dedicated-servers.reliablesite.dev/v2/';

    private const CATALOG_BASE = 'https://inventory-widget.reliablesite.net/';

    private const TOKEN_TTL_MINUTES = 50;

    public function __construct(private readonly string $apiKey) {}

    public function accountProfile(): array
    {
        return $this->request('Account/GetProfile');
    }

    public function customers(int $page = 1, string $search = '', string $filterField = ''): array
    {
        return $this->request('Reseller/GetCustomers', 'GET', array_filter([
            'page' => $page,
            'search' => $search,
            'filterField' => $filterField,
        ], fn ($v) => $v !== '' && $v !== null));
    }

    public function findCustomerByEmail(string $email): ?array
    {
        // The API requires `filterField=emailAddress` (not `email`) and returns
        // the customer's address as `emailAddress` (not `email`).
        $response = $this->customers(1, $email, 'emailAddress');
        $rows = $this->extractList($response);
        foreach ($rows as $row) {
            if (strcasecmp($row['emailAddress'] ?? $row['email'] ?? '', $email) === 0) {
                return $row;
            }
        }

        return null;
    }

    public function addCustomer(string $username, string $email, string $password): array
    {
        return $this->request('Reseller/AddCustomer', 'POST', [
            'username' => $username,
            'email' => $email,
            'password' => $password,
        ]);
    }

    public function updateCustomer(string $username, ?string $email = null, ?string $password = null): array
    {
        return $this->request('Reseller/UpdateCustomer', 'POST', array_filter([
            'username' => $username,
            'email' => $email,
            'password' => $password,
        ], fn ($v) => $v !== null && $v !== ''));
    }

    public function deleteCustomer(string $username): array
    {
        return $this->request('Reseller/DeleteCustomer', 'DELETE', ['username' => $username]);
    }

    public function assignServer(string $username, $serverId): array
    {
        return $this->request('Reseller/AssignServer', 'POST', [
            'username' => $username,
            'serverId' => $serverId,
        ]);
    }

    public function unassignServer($serverId): array
    {
        return $this->request('Reseller/UnassignServer', 'POST', [
            'serverId' => $serverId,
        ]);
    }

    public function servers(int $page = 1, ?bool $unassignedOnly = null, string $search = '', string $filterField = ''): array
    {
        $params = ['page' => $page];
        if ($unassignedOnly !== null) {
            $params['showReassignServer'] = $unassignedOnly ? 'true' : 'false';
        }
        if ($search !== '') {
            $params['search'] = $search;
        }
        if ($filterField !== '') {
            $params['filterField'] = $filterField;
        }

        return $this->request('Server/GetServers', 'GET', $params);
    }

    public function server($serverId): array
    {
        return $this->request('Server/' . $serverId);
    }

    public function powerOn($serverId): array
    {
        return $this->request('Server/' . $serverId . '/PowerOn', 'POST');
    }

    public function powerOff($serverId): array
    {
        return $this->request('Server/' . $serverId . '/PowerOff', 'POST');
    }

    public function kvmDetails($serverId): array
    {
        return $this->request('Server/GetKVMDetails/' . $serverId);
    }

    public function enableKvm($serverId, string $remoteIp): array
    {
        return $this->request('Server/' . $serverId . '/EnableKVM', 'POST', [
            'remoteIP' => $remoteIp,
        ]);
    }

    public function disableKvm($serverId): array
    {
        return $this->request('Server/' . $serverId . '/DisableKVM', 'POST');
    }

    public function bandwidthGraph($serverId, string $period = 'Day', string $timezone = ''): array
    {
        $params = ['period' => $period];
        if ($timezone !== '') {
            $params['timeZone'] = $timezone;
        }

        return $this->request('Server/' . $serverId . '/BandwidthGraph', 'GET', $params);
    }

    public function compatibleOs($serverId): array
    {
        return $this->request('Server/' . $serverId . '/GetOSInstallCompatibleOS');
    }

    public function partitioningSchemes($operatingSystemId): array
    {
        return $this->request('Server/' . $operatingSystemId . '/GetCompatiblePartitioningSchemes');
    }

    public function osInstallStart($serverId, string $serverIp, $operatingSystemId, $partitioningSchemeId, string $licenseKey = ''): array
    {
        $body = [
            'serverIp' => $serverIp,
            'operatingSystemId' => $operatingSystemId,
            'partitioningSchemeId' => $partitioningSchemeId,
        ];
        if ($licenseKey !== '') {
            $body['licenseKey'] = $licenseKey;
        }

        return $this->request('Server/' . $serverId . '/OSInstallStart', 'POST', $body);
    }

    public function osInstallCancel($serverId): array
    {
        return $this->request('Server/' . $serverId . '/OSInstallCancel', 'DELETE');
    }

    /**
     * Returns ['running' => bool, 'message' => string, 'data' => array].
     * The API returns status=false with a human message when no install is in progress —
     * we surface that as 'not running' rather than an exception.
     */
    public function osInstallStatus($serverId): array
    {
        try {
            $response = $this->request('Server/' . $serverId . '/OSInstallStatus');

            return [
                'running' => true,
                'message' => $response['message'] ?? '',
                'data' => $response['data'] ?? [],
            ];
        } catch (Exception $e) {
            return [
                'running' => false,
                'message' => $e->getMessage(),
                'data' => [],
            ];
        }
    }

    public function reverseDnsIps($ipAddressId): array
    {
        return $this->request('rDNS/' . $ipAddressId . '/GetIPs');
    }

    public function reverseDnsRecord($ipAddressId, string $ipAddress): array
    {
        return $this->request('rDNS/' . $ipAddressId . '/rDNSRecord', 'GET', ['ipAddress' => $ipAddress]);
    }

    public function setReverseDnsRecord($ipAddressId, string $ipAddress, string $rdns): array
    {
        return $this->request('rDNS/' . $ipAddressId . '/rDNSRecord', 'POST', [
            'ipAddress' => $ipAddress,
            'rDNS' => $rdns,
        ]);
    }

    public function customerBackupStorage($serverId): array
    {
        return $this->request('Backup/GetCustomerBackupStorage', 'GET', [
            'page' => 1,
            'filterField' => 'serverId',
            'search' => $serverId,
        ]);
    }

    public function backupStorageDetails($backupSpaceId): array
    {
        return $this->request('Backup/' . $backupSpaceId);
    }

    public function setFtpAccount($ftpAccountId, bool $enable, string $password): array
    {
        return $this->request('Backup/SetFTPAccount', 'POST', [
            'ftpAccountId' => $ftpAccountId,
            'enable' => $enable,
            'password' => $password,
        ]);
    }

    public function setMacAddress($serverId, string $ip, bool $isCustomMacEnable, string $customMac = ''): array
    {
        return $this->request('Server/' . $serverId . '/SetMacAddress', 'POST', [
            'ip' => $ip,
            'isCustomMacEnable' => $isCustomMacEnable,
            'customMac' => $customMac,
        ]);
    }

    public function nullRoutes(int $page = 1, string $searchIp = '', bool $onlyActive = false): array
    {
        $params = ['page' => $page, 'onlyActive' => $onlyActive ? 'true' : 'false'];
        if ($searchIp !== '') {
            $params['searchIP'] = $searchIp;
        }

        return $this->request('NullRoutes/GetNullRoutes', 'GET', $params);
    }

    public function addNullRoute(string $ipAddress, ?string $scheduledRemove = null, bool $resellerLock = false): array
    {
        return $this->request('NullRoutes/AddNullRoute', 'POST', [
            'nullRouteIP' => $ipAddress,
            'scheduledRemove' => $scheduledRemove,
            'resellerLock' => $resellerLock,
        ], json: true);
    }

    public function removeNullRoute(string $ipAddress): array
    {
        return $this->request('NullRoutes/RemoveNullRoute', 'DELETE', [
            'IPAddress' => $ipAddress,
        ]);
    }

    /**
     * List active IPMI/KVM sessions on a server. Mirrors the WHMCS
     * GetIPMISessions call shape (page + filterField=ServerId + search=serverId).
     */
    public function ipmiSessions($serverId): array
    {
        return $this->request('Server/GetIPMISessions', 'GET', [
            'page' => 1,
            'filterField' => 'ServerId',
            'search' => $serverId,
        ]);
    }

    public function ddosAttacks(int $page = 1, string $searchIp = ''): array
    {
        $params = ['page' => $page];
        if ($searchIp !== '') {
            $params['searchIP'] = $searchIp;
        }

        return $this->request('DDoS/GetDDoSAttacks', 'GET', $params);
    }

    /**
     * List all DDoS profiles available to the reseller account. The response
     * is shaped as `data.profiles[]` each with `{profile, ips, dataSourceId, dataCenterName}`.
     */
    public function ddosProfiles(): array
    {
        return $this->request('DDoS/Profiles');
    }

    /**
     * Assign an IP or CIDR to a DDoS profile. This endpoint expects a JSON body
     * (unlike most Reseller/* endpoints which want query-string params).
     */
    public function assignDdosProfileIp($dataSourceId, $profileId, string $ipInput): array
    {
        return $this->request(
            'DDoS/Profiles/' . $dataSourceId . '/' . $profileId . '/AssignIp',
            'POST',
            ['ipInput' => $ipInput],
            json: true
        );
    }

    public function removeDdosProfileIp($dataSourceId, $profileId, $ipId): array
    {
        return $this->request(
            'DDoS/Profiles/' . $dataSourceId . '/' . $profileId . '/Ips/' . $ipId,
            'DELETE'
        );
    }

    public function catalogProducts(): array
    {
        $manifest = $this->fetchCatalogJson('full-latest.json');
        $hash = $manifest['latest_hash'] ?? null;
        if (!$hash) {
            throw new Exception('ReliableSite catalog manifest missing latest_hash');
        }

        $products = $this->fetchCatalogJson('full-' . $hash . '.json');

        return [
            'hash' => $hash,
            'products' => is_array($products) ? $products : [],
        ];
    }

    /**
     * Fetch the configurable-options feed from the inventory widget host.
     *
     * Mirrors {@see catalogProducts()}: a small manifest names the current
     * content hash, then the hashed payload is fetched. Returns the group→options
     * structure keyed by group_id:
     *   { "577": { description, sort_order, options: [ { addon_id, description,
     *              sort_order, pricing: {monthly,...}, setup_fees: {...} } ] }, ... }
     */
    public function inventoryOptions(): array
    {
        $manifest = $this->fetchCatalogJson('full-options-latest.json');
        $hash = $manifest['latest_hash'] ?? null;
        if (!$hash) {
            throw new Exception('ReliableSite options manifest missing latest_hash');
        }

        $options = $this->fetchCatalogJson('full-options-' . $hash . '.json');

        return [
            'hash' => $hash,
            'groups' => is_array($options) ? $options : [],
        ];
    }

    private function fetchCatalogJson(string $path): array
    {
        $response = Http::timeout(20)->acceptJson()->get(self::CATALOG_BASE . $path);

        if (!$response->successful()) {
            throw new Exception('Failed to fetch ReliableSite catalog (' . $path . '): HTTP ' . $response->status());
        }

        $data = $response->json();
        if (!is_array($data)) {
            throw new Exception('Invalid catalog response from ' . $path);
        }

        return $data;
    }

    public function getProductProfile(array $product): string
    {
        $storage = $product['storage'] ?? [];
        if (empty($storage)) {
            return 'standard';
        }
        foreach ($storage as $disk) {
            if (strcasecmp($disk['type'] ?? '', 'NVMe') === 0) {
                return 'efi';
            }
        }
        $allHdd = true;
        foreach ($storage as $disk) {
            if (strcasecmp($disk['type'] ?? '', 'HDD') !== 0) {
                $allHdd = false;
                break;
            }
        }

        return $allHdd ? 'storage' : 'standard';
    }

    public function clearCache(): void
    {
        Cache::forget($this->tokenCacheKey());
    }

    /**
     * Extract a list of rows from a paginated ReliableSite response.
     * The API returns shapes like data.records / data.items / data depending on endpoint.
     */
    public function extractList(array $response): array
    {
        $data = $response['data'] ?? $response;
        if (!is_array($data)) {
            return [];
        }
        foreach (['records', 'items', 'list', 'results'] as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                return $data[$key];
            }
        }

        return array_is_list($data) ? $data : [];
    }

    private function request(string $endpoint, string $method = 'GET', array $body = [], bool $json = false, bool $isRetry = false): array
    {
        $url = self::API_BASE . ltrim($endpoint, '/');
        $token = $this->token();

        $client = Http::withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ])->timeout(30);

        $response = $this->dispatch($client, $url, $method, $body, $json);

        if ($response->status() === 401 && !$isRetry) {
            $this->clearCache();

            return $this->request($endpoint, $method, $body, $json, isRetry: true);
        }

        $parsed = $response->json();

        if (!$response->successful() || !is_array($parsed)) {
            throw new Exception($this->extractError($parsed, $response->body(), $response->status()));
        }

        if ((int) ($parsed['status'] ?? 0) === 1) {
            $data = $parsed['data'] ?? null;

            return is_array($data) ? $parsed : ['status' => 1, 'data' => [], 'message' => $parsed['message'] ?? ''];
        }

        throw new Exception($parsed['title'] ?? $parsed['message'] ?? 'ReliableSite API error');
    }

    private function dispatch(PendingRequest $client, string $url, string $method, array $body, bool $json)
    {
        $method = strtoupper($method);

        // ReliableSite's API is unusual: most POST/DELETE endpoints expect their
        // parameters in the URL query string with no request body. Only a few
        // (e.g. NullRoutes/AddNullRoute) accept a JSON body — those opt in via
        // $json=true. Sending a form/JSON body to a query-string endpoint causes
        // a 400 "field required" because the server doesn't read the body at all.
        $appendQuery = fn () => empty($body) ? $url : $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($body);

        return match ($method) {
            'GET' => $client->get($url, $body),
            'DELETE' => $client->delete($appendQuery()),
            'POST' => $json
                ? $client->withBody(json_encode($body), 'application/json')->post($url)
                : $client->post($appendQuery()),
            'PATCH' => $client->withBody(json_encode($body), 'application/json')->patch($url),
            'PUT' => $client->withBody(json_encode($body), 'application/json')->put($url),
            default => throw new Exception("Unsupported HTTP method: {$method}"),
        };
    }

    private function token(): string
    {
        return Cache::remember(
            $this->tokenCacheKey(),
            now()->addMinutes(self::TOKEN_TTL_MINUTES),
            fn () => $this->fetchToken()
        );
    }

    private function fetchToken(): string
    {
        $response = Http::timeout(15)
            ->withHeaders(['Content-Length' => '0'])
            ->post(self::API_BASE . 'Login/Token?ApiKey=' . urlencode($this->apiKey));

        $parsed = $response->json();
        if (!is_array($parsed) || (int) ($parsed['status'] ?? 0) !== 1 || empty($parsed['message'])) {
            $msg = is_array($parsed) ? ($parsed['title'] ?? $parsed['message'] ?? 'Unknown error') : 'Invalid response';
            Log::warning('ReliableSite: failed to fetch API token', ['error' => $msg, 'status' => $response->status()]);
            throw new Exception('ReliableSite token request failed: ' . $msg);
        }

        return (string) $parsed['message'];
    }

    private function tokenCacheKey(): string
    {
        return 'reliablesite.token.' . sha1($this->apiKey);
    }

    private function extractError($parsed, string $body, int $status): string
    {
        if (is_array($parsed)) {
            if (!empty($parsed['title'])) {
                return $parsed['title'];
            }
            if (!empty($parsed['message'])) {
                return $parsed['message'];
            }
            if (!empty($parsed['errors']) && is_array($parsed['errors'])) {
                $first = reset($parsed['errors']);
                if (is_array($first)) {
                    return $first['detail'] ?? $first['message'] ?? json_encode($first);
                }

                return (string) $first;
            }
        }

        if ($body !== '' && strlen($body) < 500) {
            return "ReliableSite API error (HTTP {$status}): {$body}";
        }

        return "ReliableSite API error (HTTP {$status})";
    }
}
