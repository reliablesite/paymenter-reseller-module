<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Service;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;

class ServiceManagementController extends Controller
{
    public function powerOn(Service $service): JsonResponse
    {
        return $this->run($service, fn ($module, $serverId) => $module->client()->powerOn($serverId));
    }

    public function powerOff(Service $service): JsonResponse
    {
        return $this->run($service, fn ($module, $serverId) => $module->client()->powerOff($serverId));
    }

    public function kvmDetails(Service $service): JsonResponse
    {
        return $this->run($service, fn ($module, $serverId) => $module->client()->kvmDetails($serverId));
    }

    public function enableKvm(Request $request, Service $service): JsonResponse
    {
        $remoteIp = $request->input('remote_ip', $request->ip());

        return $this->run($service, fn ($module, $serverId) => $module->client()->enableKvm($serverId, $remoteIp));
    }

    public function disableKvm(Service $service): JsonResponse
    {
        return $this->run($service, fn ($module, $serverId) => $module->client()->disableKvm($serverId));
    }

    public function bandwidth(Request $request, Service $service): JsonResponse
    {
        $period = $request->input('period', 'Day');
        if (!in_array($period, ['Hour', 'Day', 'Week', 'Month', 'Year'], true)) {
            $period = 'Day';
        }

        return $this->run($service, fn ($module, $serverId) => $module->client()->bandwidthGraph($serverId, $period));
    }

    public function osCompatible(Service $service): JsonResponse
    {
        return $this->run($service, fn ($module, $serverId) => $module->client()->compatibleOs($serverId));
    }

    public function osPartitioning(Request $request, Service $service): JsonResponse
    {
        $osId = (int) $request->input('os_id');
        if ($osId <= 0) {
            return response()->json(['error' => 'os_id is required'], 422);
        }

        return $this->run($service, fn ($module) => $module->client()->partitioningSchemes($osId));
    }

    public function osStart(Request $request, Service $service): JsonResponse
    {
        $serverIp = trim((string) $request->input('server_ip'));
        $osId = (int) $request->input('os_id');
        $schemeId = (int) $request->input('partitioning_scheme_id');
        $licenseKey = (string) $request->input('license_key', '');

        if ($serverIp === '' || $osId <= 0 || $schemeId <= 0) {
            return response()->json(['error' => 'server_ip, os_id and partitioning_scheme_id are required'], 422);
        }

        return $this->run($service, fn ($module, $serverId) => $module->client()->osInstallStart($serverId, $serverIp, $osId, $schemeId, $licenseKey));
    }

    public function osCancel(Service $service): JsonResponse
    {
        return $this->run($service, fn ($module, $serverId) => $module->client()->osInstallCancel($serverId));
    }

    /**
     * Bypasses the generic run() wrapper so the `running` flag isn't flattened away.
     * osInstallStatus() returns ['running' => bool, 'message' => string, 'data' => array];
     * we need all three keys to reach the JS so it can render correctly.
     */
    public function osStatus(Service $service): JsonResponse
    {
        $this->authorizeService($service);

        $serverId = $service->properties()->where('key', 'rs_server_id')->value('value');
        if (!$serverId) {
            return response()->json(['error' => 'No server is assigned to this service yet.'], 404);
        }

        try {
            $result = $this->module($service)->client()->osInstallStatus($serverId);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }

        return response()->json([
            'ok' => true,
            'running' => (bool) ($result['running'] ?? false),
            'message' => $result['message'] ?? '',
            'data' => $result['data'] ?? [],
        ]);
    }

    public function rdnsList(Service $service): JsonResponse
    {
        $this->authorizeService($service);

        $module = $this->module($service);
        $properties = $service->properties()->pluck('value', 'key');
        $serverId = $properties['rs_server_id'] ?? null;
        if (!$serverId) {
            return response()->json(['error' => 'No server is assigned to this service.'], 404);
        }

        try {
            $detail = $module->client()->server($serverId)['data'] ?? [];
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }

        $blocks = [];
        foreach (($detail['ipAddressList'] ?? []) as $block) {
            $ipAddressId = $block['ipAddressId'] ?? null;
            if (!$ipAddressId) {
                continue;
            }
            try {
                $ips = $module->client()->reverseDnsIps($ipAddressId)['data'] ?? [];
            } catch (Exception $e) {
                $ips = [];
            }
            $blocks[] = [
                'ipAddressId' => $ipAddressId,
                'description' => $block['ipDescription'] ?? '',
                'gateway' => $block['ipGateway'] ?? '',
                'subnet' => $block['ipSubnet'] ?? '',
                'ips' => array_values($ips),
            ];
        }

        return response()->json(['ok' => true, 'blocks' => $blocks]);
    }

    public function rdnsRecord(Request $request, Service $service): JsonResponse
    {
        $this->authorizeService($service);
        $ipAddressId = (int) $request->input('ip_address_id');
        $ipAddress = trim((string) $request->input('ip_address'));
        if ($ipAddressId <= 0 || $ipAddress === '') {
            return response()->json(['error' => 'ip_address_id and ip_address are required'], 422);
        }
        try {
            $resp = $this->module($service)->client()->reverseDnsRecord($ipAddressId, $ipAddress);

            return response()->json(['ok' => true, 'rdns' => $resp['data'] ?? '']);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
    }

    public function rdnsSet(Request $request, Service $service): JsonResponse
    {
        $this->authorizeService($service);
        $ipAddressId = (int) $request->input('ip_address_id');
        $ipAddress = trim((string) $request->input('ip_address'));
        $rdns = trim((string) $request->input('rdns'));
        if ($ipAddressId <= 0 || $ipAddress === '') {
            return response()->json(['error' => 'ip_address_id and ip_address are required'], 422);
        }
        try {
            $resp = $this->module($service)->client()->setReverseDnsRecord($ipAddressId, $ipAddress, $rdns);

            return response()->json(['ok' => true, 'data' => $resp['data'] ?? null]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
    }

    public function backupList(Service $service): JsonResponse
    {
        return $this->run($service, fn ($module, $serverId) => $module->client()->customerBackupStorage($serverId));
    }

    public function backupSetFtp(Request $request, Service $service): JsonResponse
    {
        $this->authorizeService($service);
        $ftpAccountId = (int) $request->input('ftp_account_id');
        $enable = (bool) $request->boolean('enable');
        $password = (string) $request->input('password', '');
        if ($ftpAccountId <= 0) {
            return response()->json(['error' => 'ftp_account_id is required'], 422);
        }
        try {
            $this->module($service)->client()->setFtpAccount($ftpAccountId, $enable, $password);

            return response()->json(['ok' => true]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
    }

    public function ddosProfilesList(Service $service): JsonResponse
    {
        $this->authorizeService($service);

        $properties = $service->properties()->pluck('value', 'key');
        $serverId = $properties['rs_server_id'] ?? null;
        if (!$serverId) {
            return response()->json(['error' => 'No server is assigned to this service.'], 404);
        }

        $module = $this->module($service);

        try {
            $detail = $module->client()->server($serverId)['data'] ?? [];
            $profileResponse = $module->client()->ddosProfiles()['data'] ?? [];
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }

        $profiles = $profileResponse['profiles'] ?? [];
        $myAvailableIps = $profileResponse['myAvailableIps'] ?? [];

        // The DDoS endpoint reports datacenters as short codes (NY1/LA1/MI1/NL1)
        // but Server/{id} reports them as long labels ("New York City Metro").
        // myAvailableIps bridges the two: each reseller IP block is tagged with
        // its dataCenterName code, so we CIDR-match each of this server's IPs
        // against the reseller blocks to derive the correct datacenter code.
        $serverBlocks = [];
        $datacenterCodes = [];
        foreach (($detail['ipAddressList'] ?? []) as $block) {
            $ipAddressId = $block['ipAddressId'] ?? null;
            $description = $block['ipDescription'] ?? '';
            if ($description === '') {
                continue;
            }

            $dc = null;
            foreach ($myAvailableIps as $entry) {
                $availIp = $entry['ipAddress'] ?? '';
                $entryDc = $entry['dataCenterName'] ?? '';
                if ($availIp !== '' && $entryDc !== '' && $this->cidrInCidr($description, $availIp)) {
                    $dc = $entryDc;
                    break;
                }
            }
            if ($dc) {
                $datacenterCodes[$dc] = true;
            }

            $serverBlocks[] = [
                'ipAddressId' => $ipAddressId,
                'description' => $description,
                'isCidr' => str_contains($description, '/'),
                'dataCenterName' => $dc,
            ];
        }
        $datacenterCodes = array_keys($datacenterCodes);

        // Filter profiles to only those in datacenters the server's IPs live in.
        $filteredProfiles = array_values(array_filter($profiles, function ($p) use ($datacenterCodes) {
            return in_array($p['dataCenterName'] ?? '', $datacenterCodes, true);
        }));

        return response()->json([
            'ok' => true,
            'server_datacenter_label' => $detail['server']['dataCenterLabel'] ?? null,
            'server_datacenter_codes' => $datacenterCodes,
            // Each entry: {ipAddressId, description, isCidr, dataCenterName}.
            // Individual IPs within a block are fetched lazily via /rdns when the
            // user picks "Single IP" scope (avoids loading 256 IPs per /24 upfront).
            'server_blocks' => $serverBlocks,
            'profiles' => $filteredProfiles,
            // Diagnostic surface so the UI can explain why a profile list is empty.
            'all_profile_count' => count($profiles),
        ]);
    }

    /**
     * Return true if $child (an IP or CIDR) is contained within $parent (an IP or CIDR).
     * IPv4 only — ReliableSite's reseller blocks are exclusively IPv4 today.
     */
    private function cidrInCidr(string $child, string $parent): bool
    {
        $split = function (string $cidr): array {
            if (str_contains($cidr, '/')) {
                [$ip, $mask] = explode('/', $cidr);

                return [$ip, (int) $mask];
            }

            return [$cidr, 32];
        };

        [$childIp, $childMask] = $split(trim($child));
        [$parentIp, $parentMask] = $split(trim($parent));

        if ($childMask < $parentMask) {
            return false;
        }
        $childLong = ip2long($childIp);
        $parentLong = ip2long($parentIp);
        if ($childLong === false || $parentLong === false) {
            return false;
        }
        $maskLong = $parentMask === 0 ? 0 : (-1 << (32 - $parentMask)) & 0xFFFFFFFF;

        return ($childLong & $maskLong) === ($parentLong & $maskLong);
    }

    public function ddosAssignIp(Request $request, Service $service): JsonResponse
    {
        $this->authorizeService($service);
        $dataSourceId = $request->input('data_source_id');
        $profileId = $request->input('profile_id');
        $ipInput = trim((string) $request->input('ip_input'));
        if (!$dataSourceId || !$profileId || $ipInput === '') {
            return response()->json(['error' => 'data_source_id, profile_id and ip_input are required'], 422);
        }
        try {
            $this->module($service)->client()->assignDdosProfileIp($dataSourceId, $profileId, $ipInput);

            return response()->json(['ok' => true]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
    }

    public function ddosRemoveIp(Request $request, Service $service): JsonResponse
    {
        $this->authorizeService($service);
        $dataSourceId = $request->input('data_source_id');
        $profileId = $request->input('profile_id');
        $ipId = $request->input('ip_id');
        if (!$dataSourceId || !$profileId || !$ipId) {
            return response()->json(['error' => 'data_source_id, profile_id and ip_id are required'], 422);
        }
        try {
            $this->module($service)->client()->removeDdosProfileIp($dataSourceId, $profileId, $ipId);

            return response()->json(['ok' => true]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
    }

    public function macSet(Request $request, Service $service): JsonResponse
    {
        $this->authorizeService($service);
        $ip = trim((string) $request->input('ip'));
        $useCustom = (bool) $request->boolean('custom');
        $customMac = trim((string) $request->input('mac', ''));
        if ($ip === '') {
            return response()->json(['error' => 'ip is required'], 422);
        }
        if ($useCustom && $customMac === '') {
            return response()->json(['error' => 'mac is required when custom is enabled'], 422);
        }

        $properties = $service->properties()->pluck('value', 'key');
        $serverId = $properties['rs_server_id'] ?? null;
        if (!$serverId) {
            return response()->json(['error' => 'No server is assigned to this service.'], 404);
        }

        try {
            $this->module($service)->client()->setMacAddress($serverId, $ip, $useCustom, $customMac);

            return response()->json(['ok' => true]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
    }

    private function run(Service $service, callable $work): JsonResponse
    {
        $this->authorizeService($service);

        $serverId = $service->properties()->where('key', 'rs_server_id')->value('value');
        if (!$serverId) {
            return response()->json(['error' => 'No server is assigned to this service yet.'], 404);
        }

        try {
            $result = $work($this->module($service), $serverId);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }

        return response()->json([
            'ok' => true,
            'data' => $result['data'] ?? $result,
        ]);
    }

    private function authorizeService(Service $service): void
    {
        if ($service->user_id !== Auth::id()) {
            abort(403, 'Forbidden');
        }
        if ($service->status !== Service::STATUS_ACTIVE) {
            abort(403, 'Service is not active.');
        }
    }

    private function module(Service $service): ReliableSite
    {
        $server = $service->product->server;
        if (!$server || $server->extension !== 'ReliableSite') {
            abort(400, 'Service is not a ReliableSite service.');
        }

        return new ReliableSite($server->settings->pluck('value', 'key')->toArray());
    }
}
