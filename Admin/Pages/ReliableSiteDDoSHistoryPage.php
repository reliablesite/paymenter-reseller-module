<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Admin\Pages;

use App\Models\Server;
use Exception;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;

class ReliableSiteDDoSHistoryPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-radar-line';

    protected static string|\BackedEnum|null $activeNavigationIcon = 'ri-radar-fill';

    protected static string|\UnitEnum|null $navigationGroup = 'ReliableSite';

    protected static ?string $navigationLabel = 'DDoS History';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'ReliableSite DDoS Attack History';

    protected static string $routePath = 'reliablesite-ddos-history';

    protected string $view = 'reliablesite::admin.simple-table';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user && $user->hasPermission('admin.services.viewAny');
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search) => $this->fetchAttacks($search))
            ->emptyStateHeading('No DDoS attacks recorded')
            ->emptyStateDescription('When ReliableSite detects a DDoS attack against your IPs it will appear here.')
            ->columns([
                TextColumn::make('attackTime')
                    ->label('When')
                    ->dateTime()
                    ->sortable()
                    ->state(fn ($record) => $record['attackTime'] ?? $record['startTime'] ?? null),
                TextColumn::make('targetIp')
                    ->label('Target IP')
                    ->searchable()
                    ->state(fn ($record) => $record['targetIp'] ?? $record['ipAddress'] ?? '—'),
                TextColumn::make('attackType')
                    ->label('Type')
                    ->badge()
                    ->state(fn ($record) => $record['attackType'] ?? $record['type'] ?? '—'),
                TextColumn::make('peakMbps')
                    ->label('Peak Mbps')
                    ->state(fn ($record) => $record['peakMbps'] ?? $record['peakBandwidth'] ?? '—'),
                TextColumn::make('peakPps')
                    ->label('Peak PPS')
                    ->state(fn ($record) => $record['peakPps'] ?? $record['peakPacketsPerSecond'] ?? '—'),
                TextColumn::make('durationSeconds')
                    ->label('Duration')
                    ->state(fn ($record) => isset($record['durationSeconds']) ? gmdate('H:i:s', (int) $record['durationSeconds']) : '—'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn ($record) => $record['status'] ?? '—'),
            ]);
    }

    private function fetchAttacks(?string $search): Collection
    {
        $module = $this->resolveAnyModule();
        if (!$module) {
            return collect();
        }
        try {
            $response = $module->client()->ddosAttacks(1, $search ?? '');
            $rows = $module->client()->extractList($response);
        } catch (Exception $e) {
            Notification::make()->title('Failed to load DDoS attacks')->body($e->getMessage())->danger()->send();

            return collect();
        }

        return collect($rows);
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
