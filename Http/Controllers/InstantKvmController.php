<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;
use Paymenter\Extensions\Servers\ReliableSite\Support\InstantKvmClient;

class InstantKvmController extends Controller
{
    public function clientPage(Request $request, Service $service): \Illuminate\Http\Response
    {
        return $this->page($request, $service, false);
    }

    public function adminPage(Request $request, Service $service): \Illuminate\Http\Response
    {
        return $this->page($request, $service, true);
    }

    private function page(Request $request, Service $service, bool $admin): \Illuminate\Http\Response
    {
        [$module] = $this->context($request, $service, $admin);
        $origins = InstantKvmClient::approvedOrigins($module->config('instant_kvm_origins'));
        $launchUrl = route('reliablesite.instant-kvm.' . ($admin ? 'admin' : 'client') . '.launch', $service);

        return new \Illuminate\Http\Response(view('reliablesite::instant-kvm', compact('origins', 'launchUrl'))->render(), 200, ['Cache-Control' => 'no-store']);
    }

    public function clientLaunch(Request $request, Service $service): JsonResponse
    {
        return $this->launch($request, $service, false);
    }

    public function adminLaunch(Request $request, Service $service): JsonResponse
    {
        return $this->launch($request, $service, true);
    }

    private function context(Request $request, Service $service, bool $admin): array
    {
        $user = $request->user();
        abort_unless($user && ($admin ? $user->hasPermission('admin.services.update') : (string) $service->user_id === (string) $user->id), 403);
        abort_unless($service->status === Service::STATUS_ACTIVE, 403);
        $server = $service->product?->server;
        abort_unless($server && $server->extension === 'ReliableSite', 404);
        $serverId = (string) $service->properties()->where('key', 'rs_server_id')->value('value');
        abort_unless(preg_match('/^[1-9][0-9]{0,9}$/D', $serverId) && (int) $serverId <= 2147483647, 404);

        return [new ReliableSite($server->settings->pluck('value', 'key')->toArray()), $serverId];
    }

    private function launch(Request $request, Service $service, bool $admin): JsonResponse
    {
        [$module, $serverId] = $this->context($request, $service, $admin);
        $ip = $this->browserIp($request);
        try {
            $url = $this->launchFor($module, $serverId, $ip);
            return new JsonResponse(['JavascriptUrl' => $url], 200, ['Cache-Control' => 'no-store']);
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => 'Instant KVM could not be started. Please try again manually.'], 502, ['Cache-Control' => 'no-store']);
        }
    }

    private function browserIp(Request $request): string
    {
        // Paymenter's ProxyMiddleware resolves Request::ip(). Do not read raw forwarding headers.
        abort_if(in_array('*', (array) config('settings.trusted_proxies', []), true), 503, 'Instant KVM requires explicitly trusted proxies.');
        $ip = (string) $request->ip();
        abort_unless(filter_var($ip, FILTER_VALIDATE_IP), 422, 'Unable to determine browser IP.');

        return $ip;
    }

    protected function launchFor($module, string $serverId, string $ip): string
    {
        return (new InstantKvmClient((string) $module->config('api_key'), InstantKvmClient::approvedOrigins($module->config('instant_kvm_origins'))))->launch($serverId, $ip);
    }
}
