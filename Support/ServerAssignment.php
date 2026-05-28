<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

use App\Models\Service;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;

/**
 * Single source of truth for assigning / unassigning ReliableSite servers
 * to Paymenter services. Both ReliableSitePendingOrdersPage (order-first)
 * and ReliableSiteServersPage (server-first) call into this class so the
 * two workflows can't drift.
 */
class ServerAssignment
{
    /**
     * Assign a ReliableSite server to a Paymenter service.
     *
     * @return array{server_id: mixed, label: string}
     *
     * @throws Exception on missing data, stale state, or upstream API rejection.
     */
    public static function assign(Service $service, $rsServerId, ?string $label, ReliableSite $module): array
    {
        $username = $service->properties()->where('key', 'rs_user_name')->value('value');
        if (!$username) {
            throw new Exception('Service is missing the RS username — cannot assign.');
        }

        // Race-condition guards: refuse before touching the API.
        $existing = $service->properties()->where('key', 'rs_server_id')->value('value');
        if ($existing && (string) $existing !== (string) $rsServerId) {
            throw new Exception("Service #{$service->id} is already assigned to server #{$existing}.");
        }

        $pending = $service->properties()->where('key', 'rs_pending_assignment')->value('value');
        if ($pending !== '1' && $service->status !== Service::STATUS_PENDING) {
            throw new Exception("Service #{$service->id} is no longer pending (status: {$service->status}).");
        }

        // API call FIRST — if it throws, we never wrote to Paymenter.
        $module->client()->assignServer($username, $rsServerId);

        $label = trim((string) $label) !== '' ? trim((string) $label) : (string) $rsServerId;

        DB::transaction(function () use ($service, $rsServerId, $label) {
            $service->properties()->updateOrCreate(
                ['key' => 'rs_server_id'],
                ['name' => 'ReliableSite Server ID', 'value' => $rsServerId]
            );
            $service->properties()->updateOrCreate(
                ['key' => 'rs_server_label'],
                ['name' => 'ReliableSite Server Label', 'value' => $label]
            );
            $service->properties()->where('key', 'rs_pending_assignment')->delete();
            $service->properties()->where('key', 'rs_pending_since')->delete();

            $service->status = Service::STATUS_ACTIVE;
            if (!$service->expires_at) {
                $service->expires_at = $service->calculateNextDueDate();
            }
            $service->save();
        });

        return ['server_id' => $rsServerId, 'label' => $label];
    }

    /**
     * Unassign a ReliableSite server. If no Paymenter Service references this
     * server ID, the API call still runs and the result returns orphan=true so
     * the UI can show a warning instead of a hard error.
     *
     * @return array{server_id: mixed, prior_label: ?string, service_id: ?int, orphan: bool}
     *
     * @throws Exception on upstream API failure.
     */
    public static function unassign($rsServerId, ReliableSite $module, ?Service $service = null): array
    {
        $service ??= self::findServiceByServerId($rsServerId);

        // API first regardless of linkage — operators must be able to clean orphans.
        $module->client()->unassignServer($rsServerId);

        $priorLabel = null;
        if ($service) {
            $priorLabel = $service->properties()->where('key', 'rs_server_label')->value('value');

            DB::transaction(function () use ($service) {
                $service->properties()->where('key', 'rs_server_id')->delete();
                $service->properties()->where('key', 'rs_server_label')->delete();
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
            });
        }

        return [
            'server_id' => $rsServerId,
            'prior_label' => $priorLabel,
            'service_id' => $service?->id,
            'orphan' => $service === null,
        ];
    }

    public static function findServiceByServerId($rsServerId): ?Service
    {
        return Service::query()
            ->whereHas('product.server', fn ($q) => $q->where('extension', 'ReliableSite'))
            ->whereHas('properties', fn ($q) => $q->where('key', 'rs_server_id')->where('value', (string) $rsServerId))
            ->first();
    }

    public static function resolveModuleForService(Service $service): ReliableSite
    {
        $server = $service->product->server;
        if (!$server || $server->extension !== 'ReliableSite') {
            throw new Exception('Service is not bound to a ReliableSite server extension.');
        }

        return new ReliableSite($server->settings->pluck('value', 'key')->toArray());
    }

    /**
     * Eloquent builder for all services currently awaiting assignment.
     * Shared between the Pending Orders page (table + nav badge) and the
     * Servers page (assignment dropdown + table description).
     */
    public static function pendingServicesQuery(): Builder
    {
        return Service::query()
            ->whereHas('product.server', fn ($q) => $q->where('extension', 'ReliableSite'))
            ->whereExists(function ($query) {
                $query->select('id')
                    ->from('properties')
                    ->whereColumn('properties.model_id', 'services.id')
                    ->where('properties.model_type', Service::class)
                    ->where('properties.key', 'rs_pending_assignment')
                    ->where('properties.value', '1');
            })
            ->with(['user', 'product']);
    }
}
