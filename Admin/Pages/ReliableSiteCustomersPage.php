<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Admin\Pages;

use App\Models\Server;
use App\Models\Service;
use App\Models\User;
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
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;

class ReliableSiteCustomersPage extends Page implements HasActions, HasTable
{
    use InteractsWithActions, InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-user-line';

    protected static string|\BackedEnum|null $activeNavigationIcon = 'ri-user-fill';

    protected static string|\UnitEnum|null $navigationGroup = 'ReliableSite';

    protected static ?string $navigationLabel = 'Customers';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'ReliableSite Customers';

    protected static string $routePath = 'reliablesite-customers';

    protected string $view = 'reliablesite::admin.simple-table';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user && $user->hasPermission('admin.services.viewAny');
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search) => $this->fetchCustomers($search))
            ->emptyStateHeading('No customers found')
            ->emptyStateDescription('Customers are created automatically when ReliableSite services are ordered.')
            ->headerActions([
                $this->addCustomerAction(),
            ])
            ->columns([
                TextColumn::make('userId')
                    ->label('ID')
                    ->prefix('#')
                    ->state(fn ($record) => $record['userId'] ?? '—'),
                TextColumn::make('userName')
                    ->label('Username')
                    ->searchable()
                    ->state(fn ($record) => $record['userName'] ?? '—'),
                TextColumn::make('emailAddress')
                    ->label('Email')
                    ->copyable()
                    ->state(fn ($record) => $record['emailAddress'] ?? '—'),
                TextColumn::make('linkedPaymenterUser')
                    ->label('Linked Paymenter user')
                    ->state(function ($record) {
                        $user = $this->linkedUser($record['userName'] ?? '');

                        return $user ? ($user->name ?: $user->email) : '—';
                    })
                    ->color(fn ($record) => $this->linkedUser($record['userName'] ?? '') ? 'primary' : 'gray'),
                TextColumn::make('paymenterServices')
                    ->label('Linked services')
                    ->state(fn ($record) => $this->paymenterServiceCount($record))
                    ->badge()
                    ->color(fn ($record) => $this->paymenterServiceCount($record) > 0 ? 'success' : 'gray'),
            ])
            ->recordActions([
                $this->viewAction(),
                $this->editAction(),
                $this->linkUserAction(),
                $this->unlinkUserAction(),
                $this->deleteAction(),
            ]);
    }

    private function addCustomerAction(): Action
    {
        return Action::make('addCustomer')
            ->label('Add customer')
            ->icon('ri-user-add-line')
            ->color('primary')
            ->schema([
                TextInput::make('username')
                    ->label('Username')
                    ->required()
                    ->minLength(5)
                    ->regex('/^[A-Za-z0-9_]+$/')
                    ->helperText('5+ characters, alphanumeric and underscore only. Immutable on ReliableSite side.'),
                TextInput::make('email')
                    ->label('Email')
                    ->required()
                    ->email(),
                TextInput::make('password')
                    ->label('Password')
                    ->required()
                    ->minLength(8)
                    ->default(fn () => Str::random(16))
                    ->helperText('Pre-filled with a random 16-char value — overwrite if you want something memorable.'),
            ])
            ->action(function (array $data) {
                $module = $this->resolveAnyModule();
                if (!$module) {
                    Notification::make()->title('No ReliableSite extension configured')->danger()->send();

                    return;
                }
                try {
                    $module->client()->addCustomer($data['username'], $data['email'], $data['password']);
                    Notification::make()
                        ->title('Customer added')
                        ->body($data['username'] . ' / ' . $data['email'])
                        ->success()
                        ->send();
                    $this->resetTable();
                } catch (Exception $e) {
                    Notification::make()->title('Add failed')->body($e->getMessage())->danger()->send();
                }
            });
    }

    private function editAction(): Action
    {
        return Action::make('edit')
            ->label('Edit')
            ->icon('ri-edit-line')
            ->schema(fn ($record) => [
                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->default($record['emailAddress'] ?? '')
                    ->helperText('Leave unchanged to keep current.'),
                TextInput::make('password')
                    ->label('New password')
                    ->password()
                    ->minLength(8)
                    ->helperText('Leave blank to keep current. 8+ characters.'),
            ])
            ->action(function (array $data, $record) {
                $module = $this->resolveAnyModule();
                if (!$module) {
                    return;
                }
                $email = trim((string) ($data['email'] ?? ''));
                $password = trim((string) ($data['password'] ?? ''));
                if ($email === '' && $password === '') {
                    Notification::make()->title('Nothing to update')->warning()->send();

                    return;
                }
                try {
                    $module->client()->updateCustomer(
                        $record['userName'],
                        $email !== '' ? $email : null,
                        $password !== '' ? $password : null
                    );
                    Notification::make()->title('Customer updated')->body($record['userName'])->success()->send();
                    $this->resetTable();
                } catch (Exception $e) {
                    Notification::make()->title('Update failed')->body($e->getMessage())->danger()->send();
                }
            });
    }

    private function deleteAction(): Action
    {
        return Action::make('delete')
            ->label('Delete')
            ->icon('ri-delete-bin-line')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn ($record) => 'Delete customer ' . ($record['userName'] ?? '') . '?')
            ->modalDescription('Removes the customer from ReliableSite. Any servers currently assigned to them are released. This cannot be undone.')
            ->action(function ($record) {
                // Refuse if a Paymenter user is linked — operator should unlink first
                // so future provisioning doesn't keep trying to reuse this dead username.
                if ($this->linkedUser($record['userName'] ?? '')) {
                    Notification::make()
                        ->title('Unlink the Paymenter user first')
                        ->body('This RS customer is linked to a Paymenter user. Unlink before deleting so future orders don\'t reference a missing customer.')
                        ->warning()
                        ->send();

                    return;
                }

                $module = $this->resolveAnyModule();
                if (!$module) {
                    return;
                }
                try {
                    $module->client()->deleteCustomer($record['userName']);
                    Notification::make()->title('Customer deleted')->body($record['userName'])->success()->send();
                    $this->resetTable();
                } catch (Exception $e) {
                    Notification::make()->title('Delete failed')->body($e->getMessage())->danger()->send();
                }
            });
    }

    private function linkUserAction(): Action
    {
        return Action::make('linkUser')
            ->label('Link to Paymenter user')
            ->icon('ri-link')
            ->color('primary')
            ->visible(fn ($record) => !$this->linkedUser($record['userName'] ?? ''))
            ->schema([
                Select::make('user_id')
                    ->label('Paymenter user')
                    ->required()
                    ->searchable()
                    ->getSearchResultsUsing(function (string $search) {
                        return User::query()
                            ->where(function ($q) use ($search) {
                                $q->where('first_name', 'like', "%{$search}%")
                                    ->orWhere('last_name', 'like', "%{$search}%")
                                    ->orWhere('email', 'like', "%{$search}%");
                            })
                            ->limit(20)
                            ->get()
                            ->mapWithKeys(fn (User $u) => [$u->id => "{$u->name} <{$u->email}> (#{$u->id})"])
                            ->all();
                    })
                    ->getOptionLabelUsing(function ($value) {
                        $u = User::find($value);

                        return $u ? "{$u->name} <{$u->email}> (#{$u->id})" : (string) $value;
                    })
                    ->helperText('Future RS orders from this user will reuse this customer instead of creating a new one.'),
            ])
            ->action(function (array $data, $record) {
                $user = User::find($data['user_id']);
                if (!$user) {
                    Notification::make()->title('User not found')->danger()->send();

                    return;
                }
                // Warn (but allow) if the user already has a different RS link
                $existing = $user->properties()->where('key', 'rs_user_name')->value('value');
                if ($existing && $existing !== $record['userName']) {
                    Log::info('ReliableSite: overwriting existing user→RS link', [
                        'user_id' => $user->id,
                        'old' => $existing,
                        'new' => $record['userName'],
                    ]);
                }
                $user->properties()->updateOrCreate(
                    ['key' => 'rs_user_name'],
                    ['name' => 'ReliableSite Username', 'value' => $record['userName']]
                );
                Notification::make()
                    ->title('Linked')
                    ->body($user->name . ' → ' . $record['userName'])
                    ->success()
                    ->send();
                $this->resetTable();
            });
    }

    private function unlinkUserAction(): Action
    {
        return Action::make('unlinkUser')
            ->label('Unlink')
            ->icon('ri-link-unlink')
            ->color('warning')
            ->visible(fn ($record) => (bool) $this->linkedUser($record['userName'] ?? ''))
            ->requiresConfirmation()
            ->modalHeading('Unlink Paymenter user from this RS customer?')
            ->modalDescription('Future orders from the linked user will fall back to email matching.')
            ->action(function ($record) {
                $user = $this->linkedUser($record['userName'] ?? '');
                if (!$user) {
                    return;
                }
                $user->properties()->where('key', 'rs_user_name')->where('value', $record['userName'])->delete();
                Notification::make()
                    ->title('Unlinked')
                    ->body($user->name . ' ⇎ ' . $record['userName'])
                    ->success()
                    ->send();
                $this->resetTable();
            });
    }

    /**
     * Return the Paymenter User linked to a given RS username (via the
     * `rs_user_name` property), or null. Cached per-request via a simple
     * static map since this is called once per row * up to 4 times during render.
     */
    private function linkedUser(string $rsUserName): ?User
    {
        static $cache = [];
        if ($rsUserName === '') {
            return null;
        }
        if (array_key_exists($rsUserName, $cache)) {
            return $cache[$rsUserName];
        }

        $userId = \App\Models\Property::query()
            ->where('model_type', User::class)
            ->where('key', 'rs_user_name')
            ->where('value', $rsUserName)
            ->value('model_id');

        return $cache[$rsUserName] = $userId ? User::find($userId) : null;
    }

    private function viewAction(): Action
    {
        return Action::make('view')
            ->label('View')
            ->icon('ri-eye-line')
            ->modalHeading(fn ($record) => 'Customer: ' . ($record['userName'] ?? 'unknown'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent(fn ($record): Htmlable => new HtmlString($this->renderCustomerDetail($record)));
    }

    private function renderCustomerDetail(array $record): string
    {
        $userName = (string) ($record['userName'] ?? '');
        $email = (string) ($record['emailAddress'] ?? '');
        $userId = (string) ($record['userId'] ?? '');

        $servers = $this->fetchCustomerServers($userName);
        $services = $this->fetchPaymenterServices($userName);

        $linkedUser = $this->linkedUser($userName);
        $linkedLabel = '—';
        if ($linkedUser) {
            $url = url('/admin/users/' . $linkedUser->id . '/edit');
            $linkedLabel = '<a href="' . e($url) . '" class="text-primary-600 hover:underline">'
                . e($linkedUser->name ?: $linkedUser->email) . '</a>';
        }

        $rows = [
            'ReliableSite User ID' => $userId !== '' ? '#' . $userId : '—',
            'Username' => $userName !== '' ? e($userName) : '—',
            'Email' => $email !== '' ? e($email) : '—',
            'Linked Paymenter user' => $linkedLabel,
        ];

        $html = '<div class="space-y-6">';

        $html .= '<dl class="grid sm:grid-cols-2 gap-2 text-sm">';
        foreach ($rows as $label => $value) {
            $html .= '<div class="flex justify-between gap-4 px-3 py-2 rounded bg-gray-50 dark:bg-white/5">';
            $html .= '<dt class="text-gray-500 dark:text-gray-400">' . e($label) . '</dt>';
            $html .= '<dd class="font-mono text-right">' . $value . '</dd>';
            $html .= '</div>';
        }
        $html .= '</dl>';

        $html .= '<div>';
        $html .= '<h3 class="text-base font-semibold mb-2">Assigned servers (' . count($servers) . ')</h3>';
        if (empty($servers)) {
            $html .= '<p class="text-sm text-gray-500">No ReliableSite servers are currently assigned to this user.</p>';
        } else {
            $html .= '<div class="space-y-1 text-sm">';
            foreach ($servers as $server) {
                $id = $server['id'] ?? $server['serverId'] ?? '?';
                $label = $server['serverLabel'] ?? $server['name'] ?? '';
                $ip = $server['mainIp'] ?? $server['primaryIp'] ?? '';
                $loc = $server['location'] ?? $server['locationName'] ?? '';
                $html .= '<div class="px-3 py-2 rounded bg-gray-50 dark:bg-white/5 flex flex-wrap gap-2 justify-between">';
                $html .= '<span class="font-mono">#' . e((string) $id) . '</span>';
                $html .= '<span>' . e((string) $label) . '</span>';
                $html .= '<span class="font-mono text-gray-500">' . e((string) $ip) . '</span>';
                $html .= '<span class="text-gray-500">' . e((string) $loc) . '</span>';
                $html .= '</div>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';

        $html .= '<div>';
        $html .= '<h3 class="text-base font-semibold mb-2">Linked Paymenter services (' . count($services) . ')</h3>';
        if (empty($services)) {
            $html .= '<p class="text-sm text-gray-500">No Paymenter services reference this ReliableSite username.</p>';
        } else {
            $html .= '<div class="space-y-1 text-sm">';
            foreach ($services as $service) {
                $url = url('/admin/services/' . $service->id . '/edit');
                $html .= '<div class="px-3 py-2 rounded bg-gray-50 dark:bg-white/5 flex flex-wrap gap-2 justify-between">';
                $html .= '<a class="font-mono text-primary-600 hover:underline" href="' . e($url) . '">#' . $service->id . '</a>';
                $html .= '<span>' . e($service->user->name ?? $service->user->email ?? '—') . '</span>';
                $html .= '<span class="text-gray-500">' . e($service->product->name ?? '—') . '</span>';
                $html .= '<span class="text-xs uppercase font-semibold">' . e($service->status) . '</span>';
                $html .= '</div>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';

        $html .= '</div>';

        return $html;
    }

    private function fetchCustomers(?string $search): Collection
    {
        $module = $this->resolveAnyModule();
        if (!$module) {
            return collect();
        }

        try {
            $response = $module->client()->customers(1, $search ?? '');
            $rows = $module->client()->extractList($response);
        } catch (Exception $e) {
            Notification::make()->title('Failed to load customers')->body($e->getMessage())->danger()->send();

            return collect();
        }

        return collect($rows);
    }

    private function fetchCustomerServers(string $userName): array
    {
        if ($userName === '') {
            return [];
        }
        $module = $this->resolveAnyModule();
        if (!$module) {
            return [];
        }
        try {
            $response = $module->client()->servers(1, unassignedOnly: false, search: $userName, filterField: 'username');

            return $module->client()->extractList($response);
        } catch (Exception $e) {
            return [];
        }
    }

    private function fetchPaymenterServices(string $userName): Collection
    {
        if ($userName === '') {
            return collect();
        }

        return Service::query()
            ->whereHas('product.server', fn ($q) => $q->where('extension', 'ReliableSite'))
            ->whereExists(function ($q) use ($userName) {
                $q->select('id')->from('properties')
                    ->whereColumn('properties.model_id', 'services.id')
                    ->where('properties.model_type', Service::class)
                    ->where('properties.key', 'rs_user_name')
                    ->where('properties.value', $userName);
            })
            ->with(['user', 'product'])
            ->get();
    }

    private function paymenterServiceCount(array $record): int
    {
        $userName = (string) ($record['userName'] ?? '');
        if ($userName === '') {
            return 0;
        }

        return $this->fetchPaymenterServices($userName)->count();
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
