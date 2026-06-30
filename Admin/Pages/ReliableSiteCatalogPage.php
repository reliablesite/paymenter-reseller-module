<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Admin\Pages;

use App\Models\Category;
use App\Models\Price;
use App\Models\Product;
use App\Models\Server;
use App\Models\Setting;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;
use Paymenter\Extensions\Servers\ReliableSite\Support\OptionSync;
use Paymenter\Extensions\Servers\ReliableSite\Support\ProductFormatter;

class ReliableSiteCatalogPage extends Page implements HasActions, HasTable
{
    use InteractsWithActions, InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-store-2-line';

    protected static string|\BackedEnum|null $activeNavigationIcon = 'ri-store-2-fill';

    protected static string|\UnitEnum|null $navigationGroup = 'ReliableSite';

    protected static ?string $navigationLabel = 'Catalog';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'ReliableSite Catalog';

    protected static string $routePath = 'reliablesite-catalog';

    protected string $view = 'reliablesite::admin.catalog';

    /**
     * Inventory pricing key → Paymenter Plan billing_period/billing_unit.
     * Order matters: it dictates the plan sort order created during import.
     */
    private const CYCLE_MAP = [
        'monthly' => ['period' => 1, 'unit' => 'month', 'label' => 'Monthly', 'months' => 1],
        'quarterly' => ['period' => 3, 'unit' => 'month', 'label' => 'Quarterly', 'months' => 3],
        'semi_annual' => ['period' => 6, 'unit' => 'month', 'label' => 'Semi-annually', 'months' => 6],
        'annual' => ['period' => 1, 'unit' => 'year', 'label' => 'Annually', 'months' => 12],
        'biennial' => ['period' => 2, 'unit' => 'year', 'label' => 'Biennially', 'months' => 24],
        'triennial' => ['period' => 3, 'unit' => 'year', 'label' => 'Triennially', 'months' => 36],
    ];

    /**
     * Categories used to build the picker dropdown in the table toolbar.
     */
    public function getCategoryOptionsProperty(): array
    {
        try {
            return Category::orderBy('name')->pluck('name', 'id')->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user && $user->hasPermission('admin.products.create');
    }

    /**
     * Exposed to the blade view as $this->defaults.
     */
    public function getDefaultsProperty(): array
    {
        $module = $this->resolveAnyModule();
        if (!$module) {
            return [
                'configured' => false,
                'category' => null,
                'markup_type' => null,
                'markup_value' => 0.0,
                'cycle_mode' => 'monthly_only',
            ];
        }

        $categoryId = (int) ($module->config('default_category_id') ?? 0);
        $categoryName = $categoryId ? Category::find($categoryId)?->name : null;

        return [
            'configured' => $categoryId > 0,
            'category' => $categoryName,
            'category_id' => $categoryId,
            'markup_type' => $module->config('markup_type') ?: 'percent',
            'markup_value' => (float) ($module->config('markup_value') ?? 0),
            'cycle_mode' => $module->config('cycle_mode') ?: 'monthly_only',
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, ?array $filters) => $this->fetchCatalog($search, $filters ?? []))
            ->emptyStateHeading('No products in the catalog')
            ->emptyStateDescription('The ReliableSite inventory widget returned no products. Try refreshing.')
            ->headerActions([
                $this->categoryPickerAction(),
                Action::make('refresh')
                    ->label('Refresh catalog')
                    ->icon('ri-refresh-line')
                    ->tooltip('Re-fetch the ReliableSite catalog from the inventory widget (busts the 15-minute cache).')
                    ->action(function () {
                        Cache::forget('reliablesite.catalog');
                        OptionSync::clearCache();
                        Notification::make()->title('Catalog cache cleared')->success()->send();
                    }),
                $this->syncNowAction(),
                $this->reformatNamesAction(),
                $this->importAllAction(),
            ])
            ->filters([
                TernaryFilter::make('in_stock')
                    ->label('Stock')
                    ->placeholder('All products')
                    ->trueLabel('In stock only')
                    ->falseLabel('Out of stock only')
                    ->default(null),
                SelectFilter::make('location')
                    ->label('Location')
                    ->options(fn () => $this->locationOptions())
                    ->searchable(),
                SelectFilter::make('profile')
                    ->label('Profile')
                    ->options([
                        'standard' => 'Standard',
                        'efi' => 'EFI / NVMe',
                        'storage' => 'Storage',
                    ]),
                TernaryFilter::make('imported')
                    ->label('Imported state')
                    ->placeholder('All products')
                    ->trueLabel('Already imported')
                    ->falseLabel('Not yet imported')
                    ->default(null),
            ])
            ->columns([
                TextColumn::make('id')
                    ->label('SKU')
                    ->state(fn ($record) => $record['product_id'] ?? $record['id'] ?? '?')
                    ->searchable(),
                TextColumn::make('description')
                    ->label('Name (preview)')
                    ->tooltip(fn ($record) => 'Raw API: ' . ($record['description'] ?? '—'))
                    ->state(fn ($record) => ProductFormatter::formatName($record))
                    ->wrap(),
                TextColumn::make('cpu')
                    ->label('CPU')
                    ->state(fn ($record) => $record['cpu']['raw_string'] ?? trim(($record['cpu']['brand'] ?? '') . ' ' . ($record['cpu']['model'] ?? '')) ?: '—')
                    ->wrap(),
                TextColumn::make('profile')
                    ->label('Profile')
                    ->state(fn ($record) => $record['option_profile'] ?? $record['_profile'] ?? '—')
                    ->badge(),
                TextColumn::make('location')
                    ->label('Location')
                    ->state(fn ($record) => $record['data_center'] ?? $record['location']['name'] ?? $record['location'] ?? '—'),
                TextColumn::make('stock')
                    ->label('Stock')
                    ->state(fn ($record) => (int) ($record['stock'] ?? 0))
                    ->badge()
                    ->color(fn ($record) => ((int) ($record['stock'] ?? 0)) > 0 ? 'success' : 'gray'),
                TextColumn::make('price')
                    ->label('Base price (USD)')
                    ->money('USD')
                    ->state(fn ($record) => $record['_base_price']),
                TextColumn::make('imported')
                    ->label('Imported')
                    ->state(fn ($record) => match (true) {
                        ($record['_frozen'] ?? false) => 'Imported (frozen)',
                        ($record['_imported'] ?? false) => 'Imported',
                        default => '',
                    })
                    ->badge()
                    ->color(fn ($record) => ($record['_frozen'] ?? false) ? 'warning' : 'success'),
            ])
            ->recordActions([
                $this->importAction(),
                $this->togglePriceSyncAction(),
            ]);
    }

    private function togglePriceSyncAction(): Action
    {
        return Action::make('togglePriceSync')
            ->label(fn ($record) => ($record['_frozen'] ?? false) ? 'Resume sync' : 'Freeze')
            ->icon(fn ($record) => ($record['_frozen'] ?? false) ? 'ri-play-line' : 'ri-pause-line')
            ->color('gray')
            ->visible(fn ($record) => $this->isImported($record))
            ->requiresConfirmation()
            ->modalHeading(fn ($record) => ($record['_frozen'] ?? false) ? 'Resume sync for this product?' : 'Freeze this product?')
            ->modalDescription(fn ($record) => ($record['_frozen'] ?? false)
                ? 'The hourly catalog sync will start updating this product\'s price, name, and description again whenever the upstream catalog changes.'
                : 'The hourly catalog sync will skip this product\'s price, name, and description. Stock still syncs. Use this to preserve manual customizations.')
            ->action(function ($record) {
                $id = $this->extractId($record);
                if ($id === '') {
                    return;
                }
                $productId = Setting::where('settingable_type', Product::class)
                    ->where('key', 'rs_inventory_id')
                    ->where('value', $id)
                    ->value('settingable_id');
                if (!$productId) {
                    Notification::make()->title('Could not find imported product')->danger()->send();

                    return;
                }
                $newValue = ($record['_frozen'] ?? false) ? '0' : '1';
                Setting::updateOrCreate(
                    ['settingable_type' => Product::class, 'settingable_id' => $productId, 'key' => 'rs_skip_price_sync'],
                    ['value' => $newValue]
                );
                Notification::make()
                    ->title($newValue === '1' ? 'Price sync frozen' : 'Price sync resumed')
                    ->success()
                    ->send();
            });
    }

    private function syncNowAction(): Action
    {
        return Action::make('syncNow')
            ->label('Sync now')
            ->icon('ri-loop-right-line')
            ->color('gray')
            ->tooltip('Refresh stock and (non-frozen) prices on every imported ReliableSite product now.')
            ->requiresConfirmation()
            ->modalHeading('Sync stock and prices now?')
            ->modalDescription('Stock is always refreshed. Prices are refreshed for non-frozen products. This bypasses the queue and runs synchronously.')
            ->modalSubmitActionLabel('Sync now')
            ->action(function () {
                // Bust the catalog + options caches so we read fresh upstream data.
                Cache::forget('reliablesite.catalog');
                OptionSync::clearCache();

                $stats = \Paymenter\Extensions\Servers\ReliableSite\Support\CatalogSync::run('admin');

                if ($stats['total'] === 0) {
                    Notification::make()
                        ->title('Nothing to sync')
                        ->body('No ReliableSite products are imported yet.')
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Sync complete')
                    ->body(sprintf(
                        '%d processed in %ss — %d updated, %d frozen, %d not found, %d failed.',
                        $stats['total'],
                        $stats['duration_seconds'],
                        $stats['updated'],
                        $stats['skipped_frozen'],
                        $stats['not_found'],
                        $stats['failed']
                    ))
                    ->success()
                    ->send();
            });
    }

    private function reformatNamesAction(): Action
    {
        return Action::make('reformatNames')
            ->label('Re-format names')
            ->icon('ri-text')
            ->color('gray')
            ->tooltip('Rewrite every imported product\'s name and description using the latest formatter. Frozen products are skipped.')
            ->requiresConfirmation()
            ->modalHeading('Re-format all imported product names?')
            ->modalDescription('Updates every imported ReliableSite product\'s name and description to the latest formatter output. Frozen products (where you\'ve disabled price sync) are skipped to preserve manual customizations.')
            ->modalSubmitActionLabel('Re-format')
            ->action(function () {
                Cache::forget('reliablesite.catalog');

                $catalog = $this->loadCatalog();
                if ($catalog->isEmpty()) {
                    Notification::make()->title('No catalog data')->danger()->send();

                    return;
                }

                $byId = $catalog->keyBy(fn ($r) => $this->extractId($r));

                $trackedIds = Setting::where('settingable_type', Product::class)
                    ->where('key', 'rs_tracked')
                    ->where('value', '1')
                    ->pluck('settingable_id');

                $frozenIds = Setting::where('settingable_type', Product::class)
                    ->where('key', 'rs_skip_price_sync')
                    ->where('value', '1')
                    ->whereIn('settingable_id', $trackedIds)
                    ->pluck('settingable_id')
                    ->all();

                $updated = 0;
                $frozen = 0;
                $notFound = 0;

                foreach (Product::whereIn('id', $trackedIds)->get() as $product) {
                    if (in_array($product->id, $frozenIds, true)) {
                        $frozen++;

                        continue;
                    }
                    $inventoryId = (string) $product->settings()->where('key', 'rs_inventory_id')->value('value');
                    $row = $byId->get($inventoryId);
                    if (!$row) {
                        $notFound++;

                        continue;
                    }
                    $newName = ProductFormatter::formatName($row);
                    $newDesc = ProductFormatter::formatDescription($row);
                    if ($product->name !== $newName || $product->description !== $newDesc) {
                        $product->name = $newName;
                        $product->description = $newDesc;
                        $product->save();
                        $updated++;
                    }
                }

                Notification::make()
                    ->title('Re-format complete')
                    ->body("Updated {$updated}, skipped {$frozen} frozen, {$notFound} not found in catalog.")
                    ->success()
                    ->send();
            });
    }

    private function categoryPickerAction(): ActionGroup
    {
        $current = $this->getDefaultsProperty();
        $options = $this->categoryOptions;

        $children = [];
        $children[] = Action::make('cat_none')
            ->label('— No category —')
            ->icon($current['category_id'] === 0 ? 'ri-check-line' : 'ri-close-circle-line')
            ->action(fn () => $this->setDefaultCategory(null));

        foreach ($options as $id => $name) {
            $children[] = Action::make('cat_' . $id)
                ->label((string) $name)
                ->icon((int) $id === ($current['category_id'] ?? 0) ? 'ri-check-line' : 'ri-folder-line')
                ->action(fn () => $this->setDefaultCategory((int) $id));
        }

        $label = $current['category']
            ? 'Category: ' . $current['category']
            : 'Set default category';

        return ActionGroup::make($children)
            ->label($label)
            ->icon('ri-folder-settings-line')
            ->button()
            ->color($current['category'] ? 'gray' : 'warning')
            ->dropdownPlacement('bottom-start');
    }

    public function setDefaultCategory(?int $categoryId): void
    {
        $server = Server::where('extension', 'ReliableSite')->first();
        if (!$server) {
            return;
        }
        Setting::updateOrCreate(
            ['settingable_type' => Server::class, 'settingable_id' => $server->id, 'key' => 'default_category_id'],
            ['value' => $categoryId !== null ? (string) $categoryId : null]
        );
        $name = $categoryId ? Category::find($categoryId)?->name : null;
        Notification::make()
            ->title($categoryId ? 'Default category set to ' . ($name ?? '#' . $categoryId) : 'Default category cleared')
            ->success()
            ->send();
    }

    private function importAction(): Action
    {
        return Action::make('import')
            ->label('Import')
            ->icon('ri-download-line')
            ->color('primary')
            ->visible(fn ($record) => !$this->isImported($record))
            ->requiresConfirmation()
            ->modalHeading(fn ($record) => 'Import "' . ($record['description'] ?? 'this product') . '"?')
            ->modalDescription(fn () => $this->describeImportContext())
            ->modalSubmitActionLabel('Import')
            ->action(function ($record) {
                $module = $this->resolveAnyModule();
                if (!$module) {
                    Notification::make()->title('No ReliableSite extension is configured')->danger()->send();

                    return;
                }

                try {
                    $product = $this->createProduct($record, $module);
                    $this->syncOptions($module, $product, $record);
                    Notification::make()
                        ->title('Imported')
                        ->body("Created product '{$product->name}' (#{$product->id}). Edit it under Products to fine-tune.")
                        ->success()
                        ->send();
                } catch (Exception $e) {
                    Notification::make()->title('Import failed')->body($e->getMessage())->danger()->send();
                }
            });
    }

    private function importAllAction(): Action
    {
        return Action::make('importAll')
            ->label('Import all')
            ->icon('ri-download-cloud-line')
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading('Import every catalog item?')
            ->modalDescription(fn () => 'This will import every product in the ReliableSite catalog that has not already been imported. ' . $this->describeImportContext())
            ->modalSubmitActionLabel('Import all')
            ->action(function () {
                $module = $this->resolveAnyModule();
                if (!$module) {
                    Notification::make()->title('No ReliableSite extension is configured')->danger()->send();

                    return;
                }

                $defaults = $this->getDefaultsProperty();
                if (!$defaults['configured']) {
                    Notification::make()
                        ->title('Set a default category first')
                        ->body('Go to the ReliableSite extension settings and pick a default category before bulk importing.')
                        ->danger()
                        ->send();

                    return;
                }

                $rows = $this->loadCatalog();
                $created = 0;
                $skipped = 0;
                $failed = 0;

                foreach ($rows as $row) {
                    if ($row['_imported'] ?? false) {
                        $skipped++;

                        continue;
                    }
                    try {
                        $product = $this->createProduct($row, $module);
                        $this->syncOptions($module, $product, $row);
                        $created++;
                    } catch (Exception $e) {
                        $failed++;
                        Log::warning('ReliableSite bulk import failed for product', [
                            'product_id' => $row['product_id'] ?? null,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                Notification::make()
                    ->title('Bulk import finished')
                    ->body("Created {$created}, skipped {$skipped} (already imported), failed {$failed}.")
                    ->success()
                    ->send();
            });
    }

    private function describeImportContext(): string
    {
        $defaults = $this->getDefaultsProperty();
        $markup = $defaults['markup_type'] === 'flat'
            ? '$' . number_format($defaults['markup_value'], 2) . ' / month flat'
            : number_format($defaults['markup_value'], 2) . '%';
        $cycles = $defaults['cycle_mode'] === 'all'
            ? 'Every cycle the upstream item supports'
            : 'Monthly only';
        $category = $defaults['category'] ?: '(not set — import will fail until you set one)';

        return "Category: {$category}. Markup: {$markup}. Cycles: {$cycles}. Currency: USD.";
    }

    private function createProduct(array $row, ReliableSite $module): Product
    {
        $categoryId = (int) ($module->config('default_category_id') ?? 0);
        if ($categoryId === 0) {
            throw new Exception('Default category is not set. Open the ReliableSite extension settings and pick a category.');
        }

        $cycleMode = $module->config('cycle_mode') ?: 'monthly_only';
        $cycles = $this->resolveCycles($row, $cycleMode);
        if (empty($cycles)) {
            throw new Exception('Inventory item has no usable pricing data.');
        }

        $serverRecord = Server::where('extension', 'ReliableSite')->firstOrFail();
        $name = ProductFormatter::formatName($row);
        $description = ProductFormatter::formatDescription($row);
        $inventoryId = $this->extractId($row);
        $slug = $this->buildUniqueSlug($name, $inventoryId);

        return DB::transaction(function () use ($row, $module, $categoryId, $serverRecord, $name, $description, $slug, $inventoryId, $cycles) {
            $product = Product::create([
                'category_id' => $categoryId,
                'server_id' => $serverRecord->id,
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'allow_quantity' => 'disabled',
                'stock' => (int) ($row['stock'] ?? 0),
            ]);

            $sort = 0;
            foreach ($cycles as $cycleKey => $base) {
                $mapping = self::CYCLE_MAP[$cycleKey] ?? null;
                if (!$mapping) {
                    continue;
                }

                $finalPrice = $this->applyMarkup($module, (float) $base, $mapping['months']);

                // Plan's $fillable does not include priceable_*; create through the
                // morph relationship so Eloquent populates them automatically.
                $plan = $product->plans()->create([
                    'name' => $mapping['label'],
                    'type' => 'recurring',
                    'billing_period' => $mapping['period'],
                    'billing_unit' => $mapping['unit'],
                    'sort' => $sort++,
                ]);

                Price::create([
                    'price' => round($finalPrice, 2),
                    'currency_code' => 'USD',
                    'plan_id' => $plan->id,
                ]);
            }

            $monthlyBase = (float) ($row['pricing']['monthly'] ?? $row['monthly_price'] ?? 0);

            Setting::create([
                'settingable_type' => Product::class,
                'settingable_id' => $product->id,
                'key' => 'rs_inventory_id',
                'value' => $inventoryId,
            ]);

            Setting::create([
                'settingable_type' => Product::class,
                'settingable_id' => $product->id,
                'key' => 'rs_tracked',
                'value' => '1',
            ]);

            Setting::create([
                'settingable_type' => Product::class,
                'settingable_id' => $product->id,
                'key' => 'rs_last_synced_price',
                'value' => (string) $monthlyBase,
            ]);

            return $product;
        });
    }

    /**
     * Returns [cycleKey => baseUsdPrice].
     */
    private function resolveCycles(array $row, string $mode): array
    {
        $pricing = is_array($row['pricing'] ?? null) ? $row['pricing'] : [];
        if (!isset($pricing['monthly']) && isset($row['monthly_price'])) {
            $pricing['monthly'] = (float) $row['monthly_price'];
        }

        if ($mode === 'monthly_only') {
            return isset($pricing['monthly']) ? ['monthly' => (float) $pricing['monthly']] : [];
        }

        $out = [];
        foreach (self::CYCLE_MAP as $key => $_meta) {
            if (isset($pricing[$key]) && is_numeric($pricing[$key]) && (float) $pricing[$key] > 0) {
                $out[$key] = (float) $pricing[$key];
            }
        }

        return $out;
    }

    /**
     * Ensure the global option groups are synced (cached) and attach the
     * applicable ones to a freshly imported product. Best-effort: a failure here
     * must not undo the already-created product.
     */
    private function syncOptions(ReliableSite $module, Product $product, array $row): void
    {
        try {
            OptionSync::importForProduct($module, $product, $row);
        } catch (\Throwable $e) {
            Log::warning('ReliableSite option sync failed during import', [
                'product_id' => $product->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function applyMarkup(ReliableSite $module, float $base, int $cycleMonths): float
    {
        $type = $module->config('markup_type') ?: 'percent';
        $value = (float) ($module->config('markup_value') ?? 0);

        if ($type === 'flat') {
            return $base + ($value * $cycleMonths);
        }

        return $base * (1 + ($value / 100));
    }

    private function extractId(array $row): string
    {
        return (string) ($row['product_id'] ?? $row['id'] ?? '');
    }

    /**
     * Produces a URL-safe slug for a Paymenter product. The slug is required
     * because the products.checkout route binds {product} via :slug.
     * We seed with the inventory ID to keep slugs distinct across very similar
     * names ("12 Core Server …") and dedupe defensively against the products table.
     */
    private function buildUniqueSlug(string $name, string $inventoryId): string
    {
        $base = Str::slug($name);
        if ($base === '') {
            $base = 'reliablesite-' . $inventoryId;
        } elseif ($inventoryId !== '') {
            $base .= '-' . Str::slug($inventoryId);
        }

        $candidate = Str::limit($base, 240, '');
        $i = 1;
        while (Product::where('slug', $candidate)->exists()) {
            $candidate = Str::limit($base, 235, '') . '-' . (++$i);
        }

        return $candidate;
    }

    private function fetchCatalog(?string $search, array $filters = []): Collection
    {
        $collection = $this->loadCatalog();
        if ($collection->isEmpty()) {
            return $collection;
        }

        $inStock = $filters['in_stock']['value'] ?? null;
        if ($inStock === true || $inStock === '1' || $inStock === 1) {
            $collection = $collection->filter(fn ($row) => (int) ($row['stock'] ?? 0) > 0);
        } elseif ($inStock === false || $inStock === '0' || $inStock === 0) {
            $collection = $collection->filter(fn ($row) => (int) ($row['stock'] ?? 0) <= 0);
        }

        $location = $filters['location']['value'] ?? null;
        if (is_string($location) && $location !== '') {
            $collection = $collection->filter(fn ($row) => ($row['data_center'] ?? null) === $location);
        }

        $profile = $filters['profile']['value'] ?? null;
        if (is_string($profile) && $profile !== '') {
            $collection = $collection->filter(fn ($row) => ($row['_profile'] ?? null) === $profile);
        }

        $imported = $filters['imported']['value'] ?? null;
        if ($imported === true || $imported === '1' || $imported === 1) {
            $collection = $collection->filter(fn ($row) => $row['_imported'] ?? false);
        } elseif ($imported === false || $imported === '0' || $imported === 0) {
            $collection = $collection->filter(fn ($row) => !($row['_imported'] ?? false));
        }

        if ($search) {
            $needle = strtolower($search);
            $collection = $collection->filter(function ($row) use ($needle) {
                $hay = strtolower(implode(' ', [
                    $row['description'] ?? '',
                    $row['product_id'] ?? $row['id'] ?? '',
                    $row['data_center'] ?? '',
                    $row['cpu']['raw_string'] ?? '',
                ]));

                return str_contains($hay, $needle);
            });
        }

        return $collection->values();
    }

    private function loadCatalog(): Collection
    {
        $module = $this->resolveAnyModule();
        if (!$module) {
            return collect();
        }

        try {
            $catalog = Cache::remember('reliablesite.catalog', now()->addMinutes(15), function () use ($module) {
                $response = $module->client()->catalogProducts();

                return [
                    'hash' => $response['hash'] ?? null,
                    'products' => $response['products'] ?? [],
                ];
            });
            $rows = $catalog['products'] ?? [];
        } catch (Exception $e) {
            Notification::make()->title('Catalog fetch failed')->body($e->getMessage())->danger()->send();

            return collect();
        }

        $imported = $this->importedInventoryIds();
        $frozen = $this->frozenInventoryIds();

        return collect($rows)->map(function ($row) use ($module, $imported, $frozen) {
            $row['_profile'] = $row['option_profile'] ?? $module->client()->getProductProfile($row);
            $row['_base_price'] = $this->extractBasePrice($row);
            $id = $this->extractId($row);
            $row['_imported'] = $id !== '' && in_array($id, $imported, true);
            $row['_frozen'] = $id !== '' && in_array($id, $frozen, true);
            if (!isset($row['id']) && $id !== '') {
                $row['id'] = $id;
            }

            return $row;
        });
    }

    /**
     * Inventory IDs of products whose price sync is currently frozen.
     */
    private function frozenInventoryIds(): array
    {
        $frozenProductIds = Setting::where('settingable_type', Product::class)
            ->where('key', 'rs_skip_price_sync')
            ->where('value', '1')
            ->pluck('settingable_id');

        if ($frozenProductIds->isEmpty()) {
            return [];
        }

        return Setting::where('settingable_type', Product::class)
            ->where('key', 'rs_inventory_id')
            ->whereIn('settingable_id', $frozenProductIds)
            ->pluck('value')
            ->map(fn ($v) => (string) $v)
            ->all();
    }

    private function locationOptions(): array
    {
        return $this->loadCatalog()
            ->pluck('data_center')
            ->filter()
            ->unique()
            ->sort()
            ->mapWithKeys(fn ($v) => [$v => $v])
            ->all();
    }

    private function extractBasePrice(array $row): float
    {
        if (isset($row['pricing']['monthly'])) {
            return (float) $row['pricing']['monthly'];
        }
        if (isset($row['monthly_price'])) {
            return (float) $row['monthly_price'];
        }
        if (isset($row['price'])) {
            return (float) (is_array($row['price']) ? ($row['price']['monthly'] ?? $row['price']['amount'] ?? 0) : $row['price']);
        }

        return 0.0;
    }

    private function isImported(array $row): bool
    {
        return $row['_imported'] ?? false;
    }

    private function importedInventoryIds(): array
    {
        return Setting::where('settingable_type', Product::class)
            ->where('key', 'rs_inventory_id')
            ->pluck('value')
            ->map(fn ($v) => (string) $v)
            ->all();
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
