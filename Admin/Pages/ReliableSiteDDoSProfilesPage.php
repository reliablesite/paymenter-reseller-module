<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Admin\Pages;

use App\Models\Server;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;

class ReliableSiteDDoSProfilesPage extends Page implements HasActions, HasTable
{
    use InteractsWithActions, InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-shield-check-line';

    protected static string|\BackedEnum|null $activeNavigationIcon = 'ri-shield-check-fill';

    protected static string|\UnitEnum|null $navigationGroup = 'ReliableSite';

    protected static ?string $navigationLabel = 'DDoS Profiles';

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'ReliableSite DDoS Profiles';

    protected static string $routePath = 'reliablesite-ddos-profiles';

    protected string $view = 'reliablesite::admin.simple-table';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user && $user->hasPermission('admin.services.viewAny');
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search) => $this->fetchProfiles($search))
            ->emptyStateHeading('No DDoS profiles')
            ->emptyStateDescription('No DDoS profiles are visible to your reseller account.')
            ->columns([
                TextColumn::make('name')
                    ->label('Profile')
                    ->state(fn ($record) => $record['profile']['name'] ?? '—')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('description')
                    ->label('Description')
                    ->state(fn ($record) => $record['profile']['description'] ?? '—')
                    ->wrap(),
                TextColumn::make('datacenter')
                    ->label('Datacenter')
                    ->badge()
                    ->state(fn ($record) => $record['dataCenterName'] ?? '—'),
                IconColumn::make('enabled')
                    ->label('Enabled')
                    ->boolean()
                    ->state(fn ($record) => (bool) ($record['profile']['enabled'] ?? false)),
                TextColumn::make('ipCount')
                    ->label('IPs')
                    ->state(fn ($record) => (int) ($record['profile']['ipCount'] ?? 0))
                    ->badge()
                    ->color(fn ($record) => ((int) ($record['profile']['ipCount'] ?? 0)) > 0 ? 'success' : 'gray'),
                TextColumn::make('portRanges')
                    ->label('Port ranges')
                    ->wrap()
                    ->state(function ($record) {
                        $parts = [];
                        if (!empty($record['profile']['tcpPortRanges'])) {
                            $parts[] = 'TCP: ' . $record['profile']['tcpPortRanges'];
                        }
                        if (!empty($record['profile']['udpPortRanges'])) {
                            $parts[] = 'UDP: ' . $record['profile']['udpPortRanges'];
                        }

                        return empty($parts) ? '—' : implode("\n", $parts);
                    }),
            ])
            ->recordActions([
                $this->viewIpsAction(),
                $this->assignIpAction(),
                $this->removeIpAction(),
            ]);
    }

    private function viewIpsAction(): Action
    {
        return Action::make('viewIps')
            ->label('View IPs')
            ->icon('ri-eye-line')
            ->visible(fn ($record) => ((int) ($record['profile']['ipCount'] ?? 0)) > 0)
            ->modalHeading(fn ($record) => 'Protected IPs — ' . ($record['profile']['name'] ?? ''))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalWidth('2xl')
            ->modalContent(fn ($record): Htmlable => new HtmlString($this->renderIpList($record)));
    }

    private function renderIpList(array $record): string
    {
        $ips = $record['ips'] ?? [];
        if (empty($ips)) {
            return '<p class="text-sm text-gray-500">No IPs are currently assigned to this profile.</p>';
        }

        $html = '<ul class="divide-y divide-gray-200 dark:divide-white/10">';
        foreach ($ips as $ip) {
            $address = $ip['ipAddress'] ?? $ip['ip'] ?? '—';
            $ipId = $ip['ipId'] ?? $ip['id'] ?? null;
            $html .= '<li class="px-3 py-2 flex items-center justify-between gap-3 text-sm">';
            $html .= '<span class="font-mono">' . e((string) $address) . '</span>';
            if ($ipId) {
                $html .= '<span class="text-xs text-gray-500">IP ID ' . e((string) $ipId) . '</span>';
            }
            $html .= '</li>';
        }
        $html .= '</ul>';
        $html .= '<p class="mt-3 text-xs text-gray-500">To release an IP, close this modal and use the <strong>Remove IP</strong> row action.</p>';

        return $html;
    }

    private function removeIpAction(): Action
    {
        return Action::make('removeIp')
            ->label('Remove IP')
            ->icon('ri-link-unlink')
            ->color('danger')
            ->visible(fn ($record) => !empty($record['ips']))
            ->schema([
                Select::make('ip_id')
                    ->label('IP to remove')
                    ->required()
                    ->options(function ($record) {
                        $opts = [];
                        foreach (($record['ips'] ?? []) as $ip) {
                            $ipId = $ip['ipId'] ?? $ip['id'] ?? null;
                            $addr = $ip['ipAddress'] ?? $ip['ip'] ?? '';
                            if ($ipId) {
                                $opts[$ipId] = $addr . ' (#' . $ipId . ')';
                            }
                        }

                        return $opts;
                    }),
            ])
            ->requiresConfirmation()
            ->modalDescription('Release the selected IP from this profile. It will no longer receive DDoS protection from this profile.')
            ->action(function (array $data, $record) {
                $module = $this->resolveAnyModule();
                if (!$module) {
                    return;
                }
                try {
                    $module->client()->removeDdosProfileIp(
                        $record['dataSourceId'],
                        $record['profile']['id'],
                        $data['ip_id']
                    );
                    Notification::make()
                        ->title('IP removed')
                        ->body("Released from {$record['profile']['name']}.")
                        ->success()
                        ->send();
                } catch (Exception $e) {
                    Notification::make()->title('Remove failed')->body($e->getMessage())->danger()->send();
                }
            });
    }

    private function assignIpAction(): Action
    {
        return Action::make('assignIp')
            ->label('Assign IP')
            ->icon('ri-add-line')
            ->color('primary')
            ->schema([
                TextInput::make('ip_input')
                    ->label('IP or CIDR')
                    ->required()
                    ->placeholder('192.0.2.10 or 192.0.2.0/24')
                    ->helperText('Must be an IP or subnet in the same datacenter as this profile.'),
            ])
            ->action(function (array $data, $record) {
                $module = $this->resolveAnyModule();
                if (!$module) {
                    Notification::make()->title('No ReliableSite extension configured')->danger()->send();

                    return;
                }
                try {
                    $module->client()->assignDdosProfileIp(
                        $record['dataSourceId'],
                        $record['profile']['id'],
                        $data['ip_input']
                    );
                    Notification::make()
                        ->title('IP assigned')
                        ->body("Added {$data['ip_input']} to {$record['profile']['name']}.")
                        ->success()
                        ->send();
                } catch (Exception $e) {
                    Notification::make()->title('Assignment failed')->body($e->getMessage())->danger()->send();
                }
            });
    }

    private function fetchProfiles(?string $search): Collection
    {
        $module = $this->resolveAnyModule();
        if (!$module) {
            return collect();
        }
        try {
            $profiles = $module->client()->ddosProfiles()['data']['profiles'] ?? [];
        } catch (Exception $e) {
            Notification::make()->title('Failed to load DDoS profiles')->body($e->getMessage())->danger()->send();

            return collect();
        }

        $collection = collect($profiles)->map(function ($p) {
            // Filament's records() needs a stable per-row key.
            $p['id'] = ($p['dataSourceId'] ?? 0) . ':' . ($p['profile']['id'] ?? 0);

            return $p;
        });

        if ($search) {
            $needle = strtolower($search);
            $collection = $collection->filter(function ($p) use ($needle) {
                $hay = strtolower(($p['profile']['name'] ?? '') . ' ' . ($p['profile']['description'] ?? '') . ' ' . ($p['dataCenterName'] ?? ''));

                return str_contains($hay, $needle);
            });
        }

        return $collection->values();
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
