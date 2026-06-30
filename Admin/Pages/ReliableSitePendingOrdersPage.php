<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Admin\Pages;

use App\Models\Server;
use App\Models\Service;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;
use Paymenter\Extensions\Servers\ReliableSite\Support\OrderService;
use Paymenter\Extensions\Servers\ReliableSite\Support\ServerAssignment;

class ReliableSitePendingOrdersPage extends Page implements HasActions, HasTable
{
    use InteractsWithActions, InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-time-line';

    protected static string|\BackedEnum|null $activeNavigationIcon = 'ri-time-fill';

    protected static string|\UnitEnum|null $navigationGroup = 'ReliableSite';

    protected static ?string $navigationLabel = 'Pending Orders';

    protected static ?int $navigationSort = 0;

    protected static ?string $title = 'ReliableSite — Pending Server Assignments';

    protected static string $routePath = 'reliablesite-pending-orders';

    protected string $view = 'reliablesite::admin.simple-table';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user && $user->hasPermission('admin.services.viewAny');
    }

    public static function getNavigationBadge(): ?string
    {
        return self::pendingQuery()->count() ?: null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(self::pendingQuery())
            ->defaultSort('created_at', 'asc')
            ->emptyStateHeading('No pending orders')
            ->emptyStateDescription('When a customer orders a ReliableSite service, it will appear here for assignment.')
            ->columns([
                TextColumn::make('id')
                    ->label('Service')
                    ->prefix('#')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('user.name')
                    ->label('Customer')
                    ->description(fn (Service $record) => $record->user?->email)
                    ->searchable(['users.first_name', 'users.last_name', 'users.email']),
                TextColumn::make('product.name')
                    ->label('Product')
                    ->searchable(),
                TextColumn::make('rs_user_name')
                    ->label('RS Username')
                    ->state(fn (Service $record) => $record->properties()->where('key', 'rs_user_name')->value('value') ?: '—'),
                TextColumn::make('created_at')
                    ->label('Ordered')
                    ->since()
                    ->sortable(),
                TextColumn::make('age_label')
                    ->label('Age')
                    ->state(fn (Service $record) => $record->created_at?->diffForHumans(null, true))
                    ->badge()
                    ->color(fn (Service $record) => $this->ageColor($record)),
                TextColumn::make('order_state')
                    ->label('Order API')
                    ->state(fn (Service $record) => $this->orderStateLabel($record))
                    ->badge()
                    ->color('success')
                    ->placeholder('—'),
            ])
            ->recordActions([
                $this->assignAction(),
                $this->createOrderAction(),
                $this->cancelAction(),
            ]);
    }

    private function createOrderAction(): Action
    {
        return Action::make('createOrder')
            ->label('Create Order')
            ->icon('ri-shopping-cart-2-line')
            ->color('success')
            ->visible(fn (Service $record) => $this->orderApiEnabled() && !$this->isOrdered($record))
            ->modalDescription('Place a fresh order with ReliableSite via the Order API. The customer\'s selected configurable options are forwarded automatically. The service stays pending until you assign the provisioned server.')
            ->fillForm(fn (Service $record) => [
                'hostname' => $record->properties()->where('key', 'hostname')->value('value') ?: '',
                'paymentMethod' => $this->defaultPaymentMethod(),
            ])
            ->schema([
                TextInput::make('hostname')
                    ->label('Hostname')
                    ->required()
                    ->maxLength(255)
                    ->helperText('Sent to ReliableSite as the server hostname. Prefilled from the customer\'s checkout entry.'),
                Select::make('paymentMethod')
                    ->label('Payment method')
                    ->required()
                    ->options(fn () => $this->paymentMethodOptions())
                    ->helperText('Gateway used for the ReliableSite order. Defaults to the module setting.'),
                TextInput::make('promoCode')
                    ->label('Promo code (optional)')
                    ->helperText('Optional reseller promo code.'),
            ])
            ->action(function (array $data, Service $record) {
                $module = $this->resolveAnyModule();
                if (!$module) {
                    Notification::make()->title('No ReliableSite extension is configured')->danger()->send();

                    return;
                }

                try {
                    $order = (new OrderService($module))->placeOrder($record, $data);
                    Notification::make()
                        ->title('Order placed')
                        ->body('ReliableSite order #' . ($order['orderId'] ?? '?') . ' created for service #' . $record->id . '.')
                        ->success()
                        ->send();
                } catch (Exception $e) {
                    Notification::make()
                        ->title('Order failed')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    private function assignAction(): Action
    {
        return Action::make('assign')
            ->label('Assign Server')
            ->icon('ri-server-line')
            ->color('primary')
            ->schema([
                Select::make('rs_server_id')
                    ->label('ReliableSite Server')
                    ->required()
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search) => $this->lookupServers($search))
                    ->getOptionLabelUsing(fn ($value) => $value)
                    ->helperText('Search by hostname or server ID. Only unassigned servers are shown.'),
                TextInput::make('rs_server_label')
                    ->label('Server label (optional)')
                    ->placeholder('e.g. KC-12345 / 192.0.2.10')
                    ->helperText('Shown to the customer on the service page. Leave blank to use the server ID.'),
            ])
            ->action(function (array $data, Service $record) {
                try {
                    ServerAssignment::assign(
                        $record,
                        $data['rs_server_id'],
                        $data['rs_server_label'] ?? null,
                        ServerAssignment::resolveModuleForService($record)
                    );

                    Notification::make()
                        ->title('Server assigned')
                        ->body("Service #{$record->id} is now active.")
                        ->success()
                        ->send();
                } catch (Exception $e) {
                    Notification::make()
                        ->title('Assignment failed')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    private function cancelAction(): Action
    {
        return Action::make('cancel')
            ->label('Cancel Order')
            ->icon('ri-close-line')
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('Mark this service as cancelled. Use when the order cannot be fulfilled. The customer will need to be refunded separately.')
            ->action(function (Service $record) {
                $record->status = Service::STATUS_CANCELLED;
                $record->save();

                Notification::make()
                    ->title('Order cancelled')
                    ->body("Service #{$record->id} has been cancelled.")
                    ->warning()
                    ->send();
            });
    }

    private function lookupServers(string $search): array
    {
        $module = $this->resolveAnyModule();
        if (!$module) {
            return [];
        }

        try {
            $response = $module->client()->servers(1, unassignedOnly: true, search: $search);
            $rows = $module->client()->extractList($response);
            $options = [];
            foreach ($rows as $row) {
                $id = $row['id'] ?? $row['serverId'] ?? null;
                if (!$id) {
                    continue;
                }
                $label = trim(implode(' · ', array_filter([
                    $row['serverLabel'] ?? $row['name'] ?? null,
                    $row['mainIp'] ?? $row['primaryIp'] ?? null,
                    $row['location'] ?? $row['locationName'] ?? null,
                ])));
                $options[$id] = $label !== '' ? "{$label} (#{$id})" : (string) $id;
            }

            return $options;
        } catch (Exception $e) {
            Notification::make()
                ->title('Failed to load servers')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return [];
        }
    }

    private function isOrdered(Service $service): bool
    {
        return $service->properties()->where('key', 'rs_order_placed')->value('value') === '1';
    }

    private function orderStateLabel(Service $service): ?string
    {
        if (!$this->isOrdered($service)) {
            return null;
        }
        $orderId = $service->properties()->where('key', 'rs_order_id')->value('value');

        return $orderId ? "Ordered #{$orderId}" : 'Ordered';
    }

    private function orderApiEnabled(): bool
    {
        $module = $this->resolveAnyModule();

        return $module ? (bool) $module->config('order_api_enabled') : false;
    }

    private function defaultPaymentMethod(): ?string
    {
        $module = $this->resolveAnyModule();
        $value = $module ? trim((string) ($module->config('order_default_payment_method') ?? '')) : '';

        return $value !== '' ? $value : null;
    }

    private function paymentMethodOptions(): array
    {
        $module = $this->resolveAnyModule();
        if (!$module) {
            return [];
        }

        $options = [];
        try {
            $options = $module->orderClient()->paymentMethodOptions();
        } catch (Exception $e) {
            // API unreachable — fall back to the configured default below.
        }

        // Guarantee the configured default is selectable even if the live list is empty.
        $default = $this->defaultPaymentMethod();
        if ($default && !isset($options[$default])) {
            $options[$default] = $default;
        }

        return $options;
    }

    private function ageColor(Service $service): string
    {
        if (!$service->created_at) {
            return 'gray';
        }
        $hours = $service->created_at->diffInHours(now());
        if ($hours >= 24) {
            return 'danger';
        }
        if ($hours >= 4) {
            return 'warning';
        }

        return 'success';
    }

    private function resolveAnyModule(): ?ReliableSite
    {
        $server = Server::where('extension', 'ReliableSite')->first();
        if (!$server) {
            return null;
        }

        return new ReliableSite($server->settings->pluck('value', 'key')->toArray());
    }

    private static function pendingQuery(): Builder
    {
        return ServerAssignment::pendingServicesQuery();
    }
}
