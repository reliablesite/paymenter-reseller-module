<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Admin\Pages;

use App\Models\Server;
use App\Models\Service;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;
use Paymenter\Extensions\Servers\ReliableSite\Support\ServerAssignment;

class ReliableSiteServersPage extends Page implements HasActions, HasTable
{
    use InteractsWithActions, InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-server-line';

    protected static string|\BackedEnum|null $activeNavigationIcon = 'ri-server-fill';

    protected static string|\UnitEnum|null $navigationGroup = 'ReliableSite';

    protected static ?string $navigationLabel = 'Servers';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'ReliableSite Servers';

    protected static string $routePath = 'reliablesite-servers';

    protected string $view = 'reliablesite::admin.simple-table';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user && $user->hasPermission('admin.services.viewAny');
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (?string $search, ?array $filters) {
                $assignment = $filters['assignment']['value'] ?? null;

                return $this->fetchServers($search, is_string($assignment) ? $assignment : null);
            })
            ->description(fn () => 'Pending orders awaiting assignment: ' . ServerAssignment::pendingServicesQuery()->count())
            ->emptyStateHeading('No servers')
            ->emptyStateDescription('Either no servers are visible to your reseller account, or the API is unreachable.')
            ->columns([
                TextColumn::make('serverId')
                    ->label('ID')
                    ->prefix('#')
                    ->sortable()
                    ->searchable()
                    ->state(fn ($record) => $record['serverId'] ?? $record['id'] ?? '?'),
                TextColumn::make('serverLabel')
                    ->label('Server')
                    ->searchable()
                    ->wrap()
                    ->state(fn ($record) => $record['serverLabel'] ?? $record['name'] ?? '—'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn ($record) => match (strtolower($record['status'] ?? '')) {
                        'active' => 'success',
                        'suspended' => 'warning',
                        'cancelled', 'terminated' => 'danger',
                        default => 'gray',
                    })
                    ->state(fn ($record) => $record['status'] ?? '—'),
                TextColumn::make('assigned_customer')
                    ->label('Assigned to')
                    ->state(function ($record) {
                        $service = $record['_assigned_service'] ?? null;
                        if (!$service) {
                            return '— Unassigned —';
                        }
                        $name = $service->user?->name ?: $service->user?->email ?: 'Unknown user';

                        return $name . ' (service #' . $service->id . ')';
                    })
                    ->url(function ($record) {
                        $service = $record['_assigned_service'] ?? null;
                        if (!$service?->user) {
                            return null;
                        }

                        return \App\Admin\Resources\UserResource::getUrl('edit', ['record' => $service->user_id]);
                    })
                    ->openUrlInNewTab()
                    ->color(fn ($record) => !empty($record['_assigned_service']) ? 'primary' : 'success'),
            ])
            ->filters([
                SelectFilter::make('assignment')
                    ->label('Assignment')
                    ->options([
                        'all' => 'All servers',
                        'unassigned' => 'Unassigned only',
                    ])
                    ->default('unassigned'),
            ])
            ->recordActions([
                $this->viewAction(),
                $this->assignAction(),
                $this->manageActionGroup(),
                $this->unassignAction(),
            ]);
    }

    /**
     * Admin "Manage" dropdown — power, KVM, MAC, OS reinstall, rDNS on behalf
     * of the customer. Visible only when the server is currently assigned;
     * acting on an unassigned server makes no sense.
     */
    private function manageActionGroup(): ActionGroup
    {
        return ActionGroup::make([
            $this->powerOnAction(),
            $this->powerOffAction(),
            $this->instantKvmAction(),
            $this->enableKvmAction(),
            $this->disableKvmAction(),
            $this->setMacAction(),
            $this->reinstallOsAction(),
            $this->setRdnsAction(),
        ])
            ->label('Manage')
            ->icon('ri-settings-3-line')
            ->color('gray')
            ->button()
            ->visible(fn ($record) => !empty($record['_assigned_service']));
    }

    private function powerOnAction(): Action
    {
        return Action::make('powerOn')
            ->label('Power on')
            ->icon('ri-play-line')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Power on this server?')
            ->action(fn ($record) => $this->callClient(
                $record,
                fn ($module, $serverId) => $module->client()->powerOn($serverId),
                'Power on requested.'
            ));
    }

    private function powerOffAction(): Action
    {
        return Action::make('powerOff')
            ->label('Power off')
            ->icon('ri-shut-down-line')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Power off this server?')
            ->modalDescription('The server will go offline. Any unsaved work in active sessions will be lost.')
            ->action(fn ($record) => $this->callClient(
                $record,
                fn ($module, $serverId) => $module->client()->powerOff($serverId),
                'Power off requested.'
            ));
    }

    private function instantKvmAction(): Action
    {
        return Action::make('instantKvm')
            ->label('Launch Instant KVM')
            ->icon('ri-terminal-box-line')
            ->url(fn ($record) => route('reliablesite.instant-kvm.admin.page', $record['_assigned_service']))
            ->openUrlInNewTab()
            ->visible(fn ($record) => Auth::user()?->hasPermission('admin.services.update')
                && ($record['instantKvmAvailable'] ?? null) === true
                && !empty($record['serverId'])
                && strtolower((string) ($record['status'] ?? '')) === 'active'
                && ($record['_assigned_service'] ?? null)?->status === Service::STATUS_ACTIVE);
    }

    private function enableKvmAction(): Action
    {
        return Action::make('enableKvm')
            ->label('Enable KVM')
            ->icon('ri-terminal-box-line')
            ->color('primary')
            ->schema([
                TextInput::make('remote_ip')
                    ->label('Remote IP to whitelist for KVM access')
                    ->required()
                    ->default(fn () => request()->ip())
                    ->helperText('Defaults to your admin IP. Change this to whitelist a different IP (e.g. the customer\'s).'),
            ])
            ->action(fn (array $data, $record) => $this->callClient(
                $record,
                fn ($module, $serverId) => $module->client()->enableKvm($serverId, $data['remote_ip']),
                'KVM enabled for ' . $data['remote_ip']
            ));
    }

    private function disableKvmAction(): Action
    {
        return Action::make('disableKvm')
            ->label('Disable KVM')
            ->icon('ri-terminal-box-fill')
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading('Disable KVM access?')
            ->action(fn ($record) => $this->callClient(
                $record,
                fn ($module, $serverId) => $module->client()->disableKvm($serverId),
                'KVM disabled.'
            ));
    }

    private function setMacAction(): Action
    {
        return Action::make('setMac')
            ->label('Set MAC address')
            ->icon('ri-router-line')
            ->schema(fn ($record) => [
                Select::make('ip')
                    ->label('IP / block')
                    ->required()
                    ->options(fn () => $this->ipOptionsForServer($record))
                    ->helperText('Pick which IP\'s MAC you want to change.'),
                Radio::make('mode')
                    ->label('Mode')
                    ->options([
                        'default' => 'Server-generated MAC (revert to default)',
                        'custom' => 'Custom MAC address',
                    ])
                    ->default('default')
                    ->required()
                    ->live(),
                TextInput::make('mac')
                    ->label('Custom MAC')
                    ->placeholder('aa:bb:cc:dd:ee:ff')
                    ->visible(fn ($get) => $get('mode') === 'custom')
                    ->required(fn ($get) => $get('mode') === 'custom'),
            ])
            ->action(fn (array $data, $record) => $this->callClient(
                $record,
                fn ($module, $serverId) => $module->client()->setMacAddress(
                    $serverId,
                    $data['ip'],
                    $data['mode'] === 'custom',
                    $data['mode'] === 'custom' ? ($data['mac'] ?? '') : ''
                ),
                $data['mode'] === 'custom' ? 'Custom MAC applied.' : 'Reverted to server-generated MAC.'
            ));
    }

    private function reinstallOsAction(): Action
    {
        return Action::make('reinstallOs')
            ->label('Reinstall OS')
            ->icon('ri-install-line')
            ->color('danger')
            ->schema(fn ($record) => [
                Select::make('os_id')
                    ->label('Operating system')
                    ->required()
                    ->options(fn () => $this->osOptionsForServer($record))
                    ->live(),
                TextInput::make('partitioning_scheme_id')
                    ->label('Partitioning scheme ID')
                    ->numeric()
                    ->required()
                    ->default(fn ($get) => $this->defaultPartitioningSchemeFor($record, $get('os_id')))
                    ->helperText('Default scheme is preselected based on OS. Override only if you know the scheme IDs.'),
                TextInput::make('server_ip')
                    ->label('Target IP')
                    ->required()
                    ->placeholder('192.0.2.10'),
                TextInput::make('license_key')
                    ->label('License key (Windows only, optional)'),
            ])
            ->requiresConfirmation()
            ->modalHeading('Reinstall OS on this server?')
            ->modalDescription('ALL DATA ON THE SERVER WILL BE ERASED. This cannot be undone.')
            ->modalSubmitActionLabel('Reinstall (wipe server)')
            ->action(fn (array $data, $record) => $this->callClient(
                $record,
                fn ($module, $serverId) => $module->client()->osInstallStart(
                    $serverId,
                    $data['server_ip'],
                    (int) $data['os_id'],
                    (int) $data['partitioning_scheme_id'],
                    (string) ($data['license_key'] ?? '')
                ),
                'OS install started.'
            ));
    }

    private function setRdnsAction(): Action
    {
        return Action::make('setRdns')
            ->label('Manage rDNS')
            ->icon('ri-global-line')
            ->schema(fn ($record) => [
                Select::make('ip_address_id')
                    ->label('IP block')
                    ->required()
                    ->options(fn () => $this->ipBlockOptionsForServer($record))
                    ->helperText('Pick the block the IP belongs to.'),
                TextInput::make('ip_address')
                    ->label('IP address')
                    ->required()
                    ->placeholder('192.0.2.10')
                    ->helperText('Any single IP within the selected block. Bulk editing remains on the customer-facing tab.'),
                TextInput::make('rdns')
                    ->label('rDNS hostname')
                    ->placeholder('server.example.com.')
                    ->helperText('FQDN ending in a dot. Blank clears the record.')
                    ->hintAction(
                        Action::make('loadCurrent')
                            ->label('Load current')
                            ->action(function ($get, $set, $record) {
                                $ipAddressId = (int) $get('ip_address_id');
                                $ip = (string) $get('ip_address');
                                if (!$ipAddressId || $ip === '') {
                                    Notification::make()->title('Pick the block + IP first')->warning()->send();

                                    return;
                                }
                                $module = $this->resolveAnyModule();
                                if (!$module) {
                                    return;
                                }
                                try {
                                    $current = $module->client()->reverseDnsRecord($ipAddressId, $ip)['data'] ?? '';
                                    $set('rdns', (string) $current);
                                } catch (Exception $e) {
                                    Notification::make()->title('Failed to load rDNS')->body($e->getMessage())->danger()->send();
                                }
                            })
                    ),
            ])
            ->action(fn (array $data, $record) => $this->callClient(
                $record,
                fn ($module) => $module->client()->setReverseDnsRecord(
                    (int) $data['ip_address_id'],
                    (string) $data['ip_address'],
                    (string) ($data['rdns'] ?? '')
                ),
                'rDNS saved for ' . $data['ip_address']
            ));
    }

    /**
     * Shared executor for the Manage actions. Resolves the module, derives the
     * server ID from the row, calls the client closure, and surfaces success
     * / error via Filament notifications.
     */
    private function callClient(array $record, callable $work, string $successMessage): void
    {
        $serverId = $record['serverId'] ?? $record['id'] ?? null;
        if (!$serverId) {
            Notification::make()->title('Missing server ID')->danger()->send();

            return;
        }
        $module = $this->resolveAnyModule();
        if (!$module) {
            Notification::make()->title('No ReliableSite extension configured')->danger()->send();

            return;
        }
        try {
            $work($module, $serverId);
            Notification::make()->title($successMessage)->success()->send();
        } catch (Exception $e) {
            Notification::make()->title('Operation failed')->body($e->getMessage())->danger()->send();
        }
    }

    /**
     * Flat list of every IP within every block on this server, used by the
     * MAC action's IP picker.
     */
    private function ipOptionsForServer(array $record): array
    {
        $serverId = $record['serverId'] ?? $record['id'] ?? null;
        $module = $this->resolveAnyModule();
        if (!$serverId || !$module) {
            return [];
        }
        try {
            $detail = $module->client()->server($serverId)['data'] ?? [];
        } catch (Exception $e) {
            return [];
        }
        $opts = [];
        foreach (($detail['ipAddressList'] ?? []) as $block) {
            $desc = $block['ipDescription'] ?? '';
            if ($desc !== '') {
                $opts[$desc] = $desc;
            }
        }

        return $opts;
    }

    /**
     * IP-block options (ipAddressId → description) for the rDNS picker.
     */
    private function ipBlockOptionsForServer(array $record): array
    {
        $serverId = $record['serverId'] ?? $record['id'] ?? null;
        $module = $this->resolveAnyModule();
        if (!$serverId || !$module) {
            return [];
        }
        try {
            $detail = $module->client()->server($serverId)['data'] ?? [];
        } catch (Exception $e) {
            return [];
        }
        $opts = [];
        foreach (($detail['ipAddressList'] ?? []) as $block) {
            $id = $block['ipAddressId'] ?? null;
            $desc = $block['ipDescription'] ?? '';
            if ($id && $desc !== '') {
                $opts[$id] = $desc;
            }
        }

        return $opts;
    }

    private function osOptionsForServer(array $record): array
    {
        $serverId = $record['serverId'] ?? $record['id'] ?? null;
        $module = $this->resolveAnyModule();
        if (!$serverId || !$module) {
            return [];
        }
        try {
            $list = $module->client()->compatibleOs($serverId)['data'] ?? [];
        } catch (Exception $e) {
            return [];
        }
        $opts = [];
        foreach ($list as $os) {
            $id = $os['operatingSystemId'] ?? null;
            $label = $os['osLabel'] ?? null;
            if ($id && $label) {
                $opts[$id] = $label;
            }
        }

        return $opts;
    }

    private function defaultPartitioningSchemeFor(array $record, ?string $osId): ?int
    {
        if (!$osId) {
            return null;
        }
        $serverId = $record['serverId'] ?? $record['id'] ?? null;
        $module = $this->resolveAnyModule();
        if (!$serverId || !$module) {
            return null;
        }
        try {
            $list = $module->client()->compatibleOs($serverId)['data'] ?? [];
        } catch (Exception $e) {
            return null;
        }
        foreach ($list as $os) {
            if ((string) ($os['operatingSystemId'] ?? '') === (string) $osId) {
                return (int) ($os['defaultPartitioningSchemeId'] ?? 0) ?: null;
            }
        }

        return null;
    }

    private function assignAction(): Action
    {
        return Action::make('assign')
            ->label('Assign to service')
            ->icon('ri-link')
            ->color('primary')
            ->visible(fn ($record) => empty($record['_assigned_service']))
            ->schema([
                Select::make('service_id')
                    ->label('Pending service')
                    ->required()
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search) => $this->lookupPendingServices($search))
                    ->getOptionLabelUsing(fn ($value) => $this->formatPendingServiceOption(Service::find($value)))
                    ->helperText('Search by service ID, customer name, or product. Only services awaiting assignment are listed.'),
                TextInput::make('rs_server_label')
                    ->label('Server label (optional)')
                    ->default(fn ($record) => $record['serverLabel'] ?? '')
                    ->helperText('Shown to the customer on their service page. Defaults to the server label.'),
            ])
            ->action(function (array $data, $record) {
                try {
                    $service = Service::find($data['service_id']);
                    if (!$service) {
                        throw new Exception('Selected service no longer exists.');
                    }
                    $module = ServerAssignment::resolveModuleForService($service);

                    $rsServerId = $record['serverId'] ?? $record['id'] ?? null;
                    if (!$rsServerId) {
                        throw new Exception('Missing server ID.');
                    }

                    ServerAssignment::assign($service, $rsServerId, $data['rs_server_label'] ?? null, $module);

                    Notification::make()
                        ->title('Server assigned')
                        ->body("Service #{$service->id} is now active on server #{$rsServerId}.")
                        ->success()
                        ->send();

                    $this->resetTable();
                } catch (Exception $e) {
                    Notification::make()
                        ->title('Assignment failed')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    private function unassignAction(): Action
    {
        return Action::make('unassign')
            ->label('Unassign')
            ->icon('ri-link-unlink')
            ->color('danger')
            ->visible(fn ($record) => !empty($record['_assigned_service']))
            ->requiresConfirmation()
            ->modalHeading(fn ($record) => 'Unassign server #' . ($record['serverId'] ?? '?'))
            ->modalDescription('Returns the server to the unassigned pool and reverts the linked Paymenter service to PENDING. The customer will lose access until reassigned.')
            ->modalSubmitActionLabel('Unassign')
            ->action(function ($record) {
                $rsServerId = $record['serverId'] ?? $record['id'] ?? null;
                if (!$rsServerId) {
                    Notification::make()->title('Missing server ID')->danger()->send();

                    return;
                }

                $module = $this->resolveAnyModule();
                if (!$module) {
                    Notification::make()->title('No ReliableSite extension configured')->danger()->send();

                    return;
                }

                try {
                    $result = ServerAssignment::unassign($rsServerId, $module);

                    if ($result['orphan']) {
                        Notification::make()
                            ->title('Server unassigned (orphan)')
                            ->body("API succeeded but no Paymenter service referenced server #{$rsServerId} — nothing to revert.")
                            ->warning()
                            ->send();
                    } else {
                        Notification::make()
                            ->title('Server unassigned')
                            ->body("Service #{$result['service_id']} is back in the pending queue.")
                            ->success()
                            ->send();
                    }

                    $this->resetTable();
                } catch (Exception $e) {
                    Notification::make()
                        ->title('Unassign failed')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    private function lookupPendingServices(string $search): array
    {
        $query = ServerAssignment::pendingServicesQuery();

        if ($search !== '') {
            $needle = '%' . $search . '%';
            $query->where(function ($q) use ($needle, $search) {
                $q->where('services.id', 'like', $needle)
                    ->orWhereHas('user', fn ($u) => $u->where('first_name', 'like', $needle)
                        ->orWhere('last_name', 'like', $needle)
                        ->orWhere('email', 'like', $needle))
                    ->orWhereHas('product', fn ($p) => $p->where('name', 'like', $needle));
            });
        }

        return $query->limit(20)
            ->get()
            ->mapWithKeys(fn (Service $s) => [$s->id => $this->formatPendingServiceOption($s)])
            ->all();
    }

    private function formatPendingServiceOption(?Service $service): string
    {
        if (!$service) {
            return 'Unknown service';
        }
        $customer = $service->user?->name ?: ($service->user?->email ?: 'unknown customer');
        $product = $service->product?->name ?: 'unknown product';
        $age = $service->created_at?->diffForHumans(null, true) ?: '';

        return trim("#{$service->id} · {$customer} · {$product}" . ($age !== '' ? " · {$age} old" : ''));
    }

    private function viewAction(): Action
    {
        return Action::make('view')
            ->label('View')
            ->icon('ri-eye-line')
            ->modalHeading(fn ($record) => 'Server #' . ($record['serverId'] ?? '?') . ' — ' . ($record['serverLabel'] ?? ''))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalWidth('4xl')
            ->modalContent(fn ($record): Htmlable => new HtmlString($this->renderServerDetail($record)));
    }

    private function renderServerDetail(array $record): string
    {
        $serverId = $record['serverId'] ?? $record['id'] ?? null;
        if (!$serverId) {
            return '<div class="text-sm text-red-500">Missing server ID.</div>';
        }

        $module = $this->resolveAnyModule();
        if (!$module) {
            return '<div class="text-sm text-red-500">No ReliableSite extension is configured.</div>';
        }

        try {
            $detail = $module->client()->server($serverId)['data'] ?? [];
        } catch (Exception $e) {
            return '<div class="text-sm text-red-500">Failed to load server details: ' . e($e->getMessage()) . '</div>';
        }

        $server = $detail['server'] ?? [];
        $ips = $detail['ipAddressList'] ?? [];

        $bwUsed = (float) ($server['bandwidthUsed'] ?? 0);
        $bwAllowed = (float) ($server['bandwidthAllowed'] ?? 0);
        $bwPct = $bwAllowed > 0 ? min(100, round(($bwUsed / $bwAllowed) * 100, 1)) : 0;
        $bwColor = $bwPct >= 90 ? 'bg-red-500' : ($bwPct >= 75 ? 'bg-yellow-500' : 'bg-primary-500');

        $statusColor = match (strtolower($server['status'] ?? '')) {
            'active' => 'bg-green-500/15 text-green-600 dark:text-green-400 border-green-500/30',
            'suspended' => 'bg-yellow-500/15 text-yellow-600 dark:text-yellow-400 border-yellow-500/30',
            'cancelled', 'terminated' => 'bg-red-500/15 text-red-600 dark:text-red-400 border-red-500/30',
            default => 'bg-gray-500/15 text-gray-600 dark:text-gray-400 border-gray-500/30',
        };

        $cardClasses = 'rounded-lg border border-gray-200 dark:border-white/10 bg-white dark:bg-white/5';
        $headerClasses = 'px-4 py-2 border-b border-gray-200 dark:border-white/10 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400';
        $rowClasses = 'px-4 py-2 flex justify-between gap-4 text-sm';

        $html = '<div class="space-y-4">';

        // === Header strip: status, datacenter, assigned user ===
        $html .= '<div class="flex flex-wrap items-center gap-3 px-4 py-3 rounded-lg bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10">';
        $html .= '<span class="px-2 py-1 rounded text-xs font-semibold border ' . $statusColor . '">' . e($server['status'] ?? 'Unknown') . '</span>';
        $html .= '<span class="text-sm flex items-center gap-1"><span class="text-gray-500">Datacenter:</span><span class="font-medium">' . e((string) ($server['dataCenterLabel'] ?? '—')) . '</span></span>';
        $html .= '<span class="text-sm flex items-center gap-1"><span class="text-gray-500">Assigned to:</span><span class="font-medium">' . e((string) ($server['user'] ?? '—')) . '</span></span>';
        $html .= '<span class="text-sm flex items-center gap-1 ml-auto"><span class="text-gray-500">OS:</span><span class="font-medium">' . e((string) ($server['operatingSystem'] ?? '—')) . '</span></span>';
        $html .= '</div>';

        // === Two-column grid: Hardware (left) | Network (right) ===
        $html .= '<div class="grid lg:grid-cols-2 gap-4">';

        // -- Hardware card --
        $html .= '<div class="' . $cardClasses . '">';
        $html .= '<div class="' . $headerClasses . '">Hardware</div>';
        $html .= '<dl class="divide-y divide-gray-200 dark:divide-white/10">';
        $html .= $this->renderRow($rowClasses, 'CPU', $server['cpuName'] ?? '—');
        $html .= $this->renderRow($rowClasses, 'Memory', trim(($server['memorySize'] ?? '') . ' ' . ($server['memoryType'] ?? '')) ?: '—');
        $html .= $this->renderRow($rowClasses, 'Storage', $this->formatStorage($server));
        $html .= $this->renderRow($rowClasses, 'RAID', $server['raidName'] ?? '—');
        $html .= $this->renderRow($rowClasses, 'GPU', $server['gpuName'] ?? '—');
        $html .= '</dl>';
        $html .= '</div>';

        // -- Network card --
        $html .= '<div class="' . $cardClasses . '">';
        $html .= '<div class="' . $headerClasses . '">Network</div>';
        $html .= '<dl class="divide-y divide-gray-200 dark:divide-white/10">';
        $html .= $this->renderRow($rowClasses, 'Port speed', $server['portSpeed'] ?? '—');
        $html .= $this->renderRow($rowClasses, 'Primary NIC', $server['primaryNIC'] !== null ? (string) $server['primaryNIC'] : '—');
        $html .= $this->renderRow($rowClasses, 'Server MAC', !empty($server['serverMac']) ? $server['serverMac'] : '—', mono: true);
        $html .= $this->renderRow($rowClasses, 'IP blocks', (string) count($ips));
        $html .= '</dl>';
        $html .= '</div>';

        $html .= '</div>'; // end grid

        // === Bandwidth card (full width, with progress bar) ===
        $html .= '<div class="' . $cardClasses . '">';
        $html .= '<div class="' . $headerClasses . ' flex items-center justify-between">';
        $html .= '<span>Bandwidth</span>';
        $html .= '<span class="text-xs text-gray-500 normal-case font-normal">' . number_format($bwUsed, 2) . ' GB of ' . number_format($bwAllowed, 0) . ' GB used (' . $bwPct . '%)</span>';
        $html .= '</div>';
        $html .= '<div class="px-4 py-3">';
        $html .= '<div class="w-full h-2 bg-gray-200 dark:bg-white/10 rounded-full overflow-hidden">';
        $html .= '<div class="h-full ' . $bwColor . '" style="width: ' . $bwPct . '%"></div>';
        $html .= '</div>';
        $html .= '</div>';
        $html .= '</div>';

        // === IP addresses card ===
        $html .= '<div class="' . $cardClasses . '">';
        $html .= '<div class="' . $headerClasses . '">IP addresses (' . count($ips) . ')</div>';
        if (empty($ips)) {
            $html .= '<p class="px-4 py-3 text-sm text-gray-500">No IP addresses are assigned to this server.</p>';
        } else {
            $html .= '<table class="w-full text-sm">';
            $html .= '<thead><tr class="text-xs uppercase text-gray-500 dark:text-gray-400 border-b border-gray-200 dark:border-white/10">';
            $html .= '<th class="px-4 py-2 text-left font-medium">Block</th>';
            $html .= '<th class="px-4 py-2 text-left font-medium">Gateway</th>';
            $html .= '<th class="px-4 py-2 text-left font-medium">Subnet</th>';
            $html .= '<th class="px-4 py-2 text-left font-medium">Custom MAC</th>';
            $html .= '</tr></thead><tbody class="divide-y divide-gray-200 dark:divide-white/10">';
            foreach ($ips as $ip) {
                $html .= '<tr>';
                $html .= '<td class="px-4 py-2 font-mono">' . e((string) ($ip['ipDescription'] ?? '—')) . '</td>';
                $html .= '<td class="px-4 py-2 font-mono">' . e((string) ($ip['ipGateway'] ?? '—')) . '</td>';
                $html .= '<td class="px-4 py-2 font-mono">' . e((string) ($ip['ipSubnet'] ?? '—')) . '</td>';
                $html .= '<td class="px-4 py-2 font-mono text-gray-500">' . e((string) ($ip['customMac'] ?? '—')) . '</td>';
                $html .= '</tr>';
            }
            $html .= '</tbody></table>';
        }
        $html .= '</div>';

        // === Active KVM sessions card ===
        try {
            $sessions = $module->client()->extractList($module->client()->ipmiSessions($serverId));
        } catch (Exception $e) {
            $sessions = [];
        }
        $html .= '<div class="' . $cardClasses . '">';
        $html .= '<div class="' . $headerClasses . '">Active KVM sessions (' . count($sessions) . ')</div>';
        if (empty($sessions)) {
            $html .= '<p class="px-4 py-3 text-sm text-gray-500">No active sessions.</p>';
        } else {
            $html .= '<table class="w-full text-sm">';
            $html .= '<thead><tr class="text-xs uppercase text-gray-500 dark:text-gray-400 border-b border-gray-200 dark:border-white/10">';
            $html .= '<th class="px-4 py-2 text-left font-medium">Started</th>';
            $html .= '<th class="px-4 py-2 text-left font-medium">Source IP</th>';
            $html .= '<th class="px-4 py-2 text-left font-medium">User</th>';
            $html .= '</tr></thead><tbody class="divide-y divide-gray-200 dark:divide-white/10">';
            foreach ($sessions as $session) {
                $started = $session['startTime'] ?? $session['sessionStart'] ?? $session['createdAt'] ?? '—';
                $sourceIp = $session['remoteIP'] ?? $session['sourceIp'] ?? $session['ipAddress'] ?? '—';
                $user = $session['kvM_User'] ?? $session['userName'] ?? $session['user'] ?? '—';
                $html .= '<tr>';
                $html .= '<td class="px-4 py-2 font-mono">' . e((string) $started) . '</td>';
                $html .= '<td class="px-4 py-2 font-mono">' . e((string) $sourceIp) . '</td>';
                $html .= '<td class="px-4 py-2">' . e((string) $user) . '</td>';
                $html .= '</tr>';
            }
            $html .= '</tbody></table>';
        }
        $html .= '</div>';

        // === Root credentials card ===
        if (!empty($server['username']) || !empty($server['password'])) {
            $html .= '<div class="' . $cardClasses . ' border-yellow-500/40 bg-yellow-500/5">';
            $html .= '<div class="' . $headerClasses . ' border-yellow-500/40 text-yellow-600 dark:text-yellow-400">Root credentials</div>';
            $html .= '<dl class="divide-y divide-yellow-500/30">';
            $html .= $this->renderRow($rowClasses, 'Username', $server['username'] ?? '—', mono: true);
            $html .= $this->renderRow($rowClasses, 'Password', $server['password'] ?? '—', mono: true);
            $html .= '</dl>';
            $html .= '</div>';
        }

        $html .= '</div>';

        return $html;
    }

    private function renderRow(string $rowClasses, string $label, string $value, bool $mono = false): string
    {
        $valueClasses = $mono ? 'font-mono text-right break-all' : 'text-right';

        return '<div class="' . $rowClasses . '">'
            . '<dt class="text-gray-500 dark:text-gray-400">' . e($label) . '</dt>'
            . '<dd class="' . $valueClasses . '">' . e($value) . '</dd>'
            . '</div>';
    }

    private function formatStorage(array $server): string
    {
        $disks = array_filter([
            $server['hardDrive1'] ?? null,
            $server['hardDrive2'] ?? null,
            $server['hardDrive3'] ?? null,
            $server['hardDrive4'] ?? null,
        ]);

        return empty($disks) ? '—' : implode(' + ', $disks);
    }

    private function fetchServers(?string $search, ?string $assignment): Collection
    {
        $module = $this->resolveAnyModule();
        if (!$module) {
            return collect();
        }

        try {
            $unassignedOnly = $assignment !== 'all';
            $response = $module->client()->servers(1, unassignedOnly: $unassignedOnly, search: $search ?? '');
            $rows = $module->client()->extractList($response);
        } catch (Exception $e) {
            return collect();
        }

        // The list endpoint doesn't tell us who each server is assigned to, so
        // resolve assignments locally via the rs_server_id property on Services.
        // Batch-load to avoid N+1 — build a serverId => Service lookup map once.
        $rsServerIds = collect($rows)->map(fn ($r) => (string) ($r['serverId'] ?? $r['id'] ?? ''))->filter()->values();
        $assignedMap = Service::query()
            ->whereHas('product.server', fn ($q) => $q->where('extension', 'ReliableSite'))
            ->whereHas('properties', fn ($q) => $q->where('key', 'rs_server_id')->whereIn('value', $rsServerIds))
            ->with(['user', 'properties' => fn ($q) => $q->where('key', 'rs_server_id')])
            ->get()
            ->keyBy(fn (Service $s) => (string) $s->properties->first()?->value);

        return collect($rows)->map(function ($row) use ($assignedMap) {
            $row['id'] = $row['id'] ?? $row['serverId'] ?? null;
            $key = (string) ($row['serverId'] ?? $row['id'] ?? '');
            $row['_assigned_service'] = $assignedMap->get($key);

            return $row;
        });
    }

    private function resolveAnyModule(): ?ReliableSite
    {
        $server = Server::where('extension', 'ReliableSite')->first();
        if (!$server) {
            return null;
        }

        return new ReliableSite($server->settings->pluck('value', 'key')->toArray());
    }
}
