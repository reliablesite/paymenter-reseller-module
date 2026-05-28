<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Admin\Pages;

use App\Models\Server;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;

class ReliableSiteNullRoutesPage extends Page implements HasActions, HasTable
{
    use InteractsWithActions, InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-shield-cross-line';

    protected static string|\BackedEnum|null $activeNavigationIcon = 'ri-shield-cross-fill';

    protected static string|\UnitEnum|null $navigationGroup = 'ReliableSite';

    protected static ?string $navigationLabel = 'Null Routes';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'ReliableSite Null Routes';

    protected static string $routePath = 'reliablesite-null-routes';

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
                $onlyActive = ($filters['active']['value'] ?? null) === true || ($filters['active']['value'] ?? null) === '1';

                return $this->fetchNullRoutes($search, $onlyActive);
            })
            ->emptyStateHeading('No null routes')
            ->emptyStateDescription('Add a null route to drop traffic to a specific IP.')
            ->headerActions([
                $this->addNullRouteAction(),
            ])
            ->filters([
                TernaryFilter::make('active')
                    ->label('Active state')
                    ->placeholder('All')
                    ->trueLabel('Active only')
                    ->falseLabel('Inactive only')
                    ->default(null),
            ])
            ->columns([
                TextColumn::make('nullRouteIP')
                    ->label('IP')
                    ->searchable()
                    ->state(fn ($record) => $record['nullRouteIP'] ?? '—'),
                IconColumn::make('nullRouteActive')
                    ->label('Active')
                    ->boolean()
                    ->state(fn ($record) => (bool) ($record['nullRouteActive'] ?? false)),
                TextColumn::make('server')
                    ->label('Server')
                    ->state(fn ($record) => $record['server'] !== '' ? $record['server'] : '—'),
                TextColumn::make('nullRouteDescription')
                    ->label('Reason')
                    ->wrap()
                    ->state(fn ($record) => $record['nullRouteDescription'] ?? '—'),
                TextColumn::make('nullRouteAddTime')
                    ->label('Added')
                    ->dateTime()
                    ->state(fn ($record) => $record['nullRouteAddTime'] ?? null),
                TextColumn::make('scheduledRemove')
                    ->label('Scheduled removal')
                    ->dateTime()
                    ->placeholder('—')
                    ->state(fn ($record) => $record['scheduledRemove'] ?? null),
                IconColumn::make('resellerLock')
                    ->label('Reseller lock')
                    ->boolean()
                    ->state(fn ($record) => (bool) ($record['resellerLock'] ?? false)),
                IconColumn::make('adminLock')
                    ->label('Admin lock')
                    ->boolean()
                    ->state(fn ($record) => (bool) ($record['adminLock'] ?? false)),
            ])
            ->recordActions([
                $this->removeAction(),
            ]);
    }

    private function addNullRouteAction(): Action
    {
        return Action::make('add')
            ->label('Add null route')
            ->icon('ri-add-line')
            ->color('primary')
            ->schema([
                TextInput::make('ip')
                    ->label('IP address')
                    ->required()
                    ->placeholder('192.0.2.10'),
                DateTimePicker::make('scheduled_remove')
                    ->label('Scheduled removal')
                    ->helperText('Leave blank for permanent. The API will auto-remove the null route at this time.'),
                Checkbox::make('reseller_lock')
                    ->label('Reseller lock')
                    ->helperText('Prevents downstream resellers from removing this route.'),
            ])
            ->action(function (array $data) {
                $module = $this->resolveAnyModule();
                if (!$module) {
                    Notification::make()->title('No ReliableSite extension configured')->danger()->send();

                    return;
                }
                try {
                    $scheduled = $data['scheduled_remove'] ?? null;
                    if ($scheduled) {
                        $scheduled = \Carbon\Carbon::parse($scheduled)->toIso8601String();
                    }
                    $module->client()->addNullRoute($data['ip'], $scheduled, (bool) ($data['reseller_lock'] ?? false));
                    Notification::make()->title('Null route added')->body($data['ip'])->success()->send();
                } catch (Exception $e) {
                    Notification::make()->title('Failed to add null route')->body($e->getMessage())->danger()->send();
                }
            });
    }

    private function removeAction(): Action
    {
        return Action::make('remove')
            ->label('Remove')
            ->icon('ri-delete-bin-line')
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('Remove this null route? Traffic to this IP will be allowed again immediately.')
            ->visible(fn ($record) => !($record['adminLock'] ?? false))
            ->action(function ($record) {
                $module = $this->resolveAnyModule();
                if (!$module) {
                    return;
                }
                try {
                    $module->client()->removeNullRoute($record['nullRouteIP']);
                    Notification::make()->title('Null route removed')->body($record['nullRouteIP'])->success()->send();
                } catch (Exception $e) {
                    Notification::make()->title('Failed to remove null route')->body($e->getMessage())->danger()->send();
                }
            });
    }

    private function fetchNullRoutes(?string $search, bool $onlyActive): Collection
    {
        $module = $this->resolveAnyModule();
        if (!$module) {
            return collect();
        }
        try {
            $response = $module->client()->nullRoutes(1, $search ?? '', $onlyActive);
            $rows = $module->client()->extractList($response);
        } catch (Exception $e) {
            Notification::make()->title('Failed to load null routes')->body($e->getMessage())->danger()->send();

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
