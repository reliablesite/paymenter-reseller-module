<?php
// Read-only live framework probe. All runtime artifacts stay inside the extension.
$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';
$runtime = __DIR__ . '/.cache/compatibility';
@mkdir($runtime, 0775, true);
foreach (['APP_PACKAGES_CACHE' => 'packages.php', 'APP_SERVICES_CACHE' => 'services.php', 'APP_EVENTS_CACHE' => 'events.php', 'APP_ROUTES_CACHE' => 'routes.php', 'APP_CONFIG_CACHE' => 'config.php'] as $key => $file) {
    putenv($key . '=' . $runtime . '/' . $file);
}
$app = require $root . '/bootstrap/app.php';
$app->useStoragePath($runtime);
$app->instance('request', Illuminate\Http\Request::create('http://localhost/admin', 'GET'));
$app->bootstrapWith([
    Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables::class,
    Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
]);
$app['config']->set('cache.default', 'array');
$app['config']->set('session.driver', 'array');
$app['config']->set('view.compiled', $runtime);
$app['config']->set('logging.default', 'null');
$app->bootstrapWith([
    Illuminate\Foundation\Bootstrap\RegisterFacades::class,
    Illuminate\Foundation\Bootstrap\RegisterProviders::class,
    Illuminate\Foundation\Bootstrap\BootProviders::class,
]);
Illuminate\Support\Facades\DB::statement('SET SESSION TRANSACTION READ ONLY');
Illuminate\Support\Facades\DB::beginTransaction();
try {
    echo 'Framework: ' . $app->version() . PHP_EOL;
    $extensions = App\Helpers\ExtensionHelper::getExtensions('server');
    echo 'ReliableSite discovered: ' . (in_array('ReliableSite', array_column($extensions, 'name')) ? 'yes' : 'NO') . PHP_EOL;
    $server = App\Models\Server::where('extension', 'ReliableSite')->first();
    echo 'Configured server: ' . ($server ? 'yes' : 'NO') . PHP_EOL;
    $extension = App\Helpers\ExtensionHelper::getExtension('server', 'ReliableSite', $server->settings);
    try { echo 'API connection: ' . ($extension->testConfig() === true ? 'PASS' : 'FAIL') . PHP_EOL; }
    catch (Throwable $e) { echo 'API connection failed: ' . get_class($e) . PHP_EOL; }
    $order = $extension->orderClient()->paymentMethods();
    echo 'Order API payment methods: ' . ($order['success'] ? 'PASS' : 'FAIL') . ' HTTP ' . $order['httpCode'] . PHP_EOL;
    foreach (['servers', 'customers'] as $method) {
        try { $response = $extension->client()->$method(); echo 'Management ' . $method . ': status ' . (int) $response['status'] . PHP_EOL; }
        catch (Throwable $e) { echo 'Management ' . $method . ': FAIL ' . get_class($e) . PHP_EOL; }
    }
    try { echo 'Config fields: ' . count($extension->getConfig()) . PHP_EOL; }
    catch (Throwable $e) { echo 'Config failed: ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL; }
    $panel = Filament\Facades\Filament::getPanel('admin');
    Filament\Facades\Filament::setCurrentPanel($panel);
    $service = App\Models\Service::whereHas('product.server', fn ($q) => $q->where('extension', 'ReliableSite'))
        ->whereHas('properties', fn ($q) => $q->where('key', 'rs_server_id')->where('value', '!=', ''))->first();
    if ($service) {
        try {
            $properties = App\Helpers\ExtensionHelper::getServiceProperties($service);
            $actions = $extension->getActions($service, [], $properties);
            $html = $extension->getView($service, [], $properties, 'manage');
            echo 'Assigned client management: ' . (str_contains($html, 'Instant KVM') && count($actions) > 0 ? 'PASS' : 'FAIL') . PHP_EOL;
        } catch (Throwable $e) { echo 'Assigned client management: FAIL ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL; }
    } else { echo 'Assigned client management: SKIP (no assigned service)' . PHP_EOL; }
    $pages = array_filter($panel->getPages(), fn ($class) => str_contains($class, 'ReliableSite'));
    echo 'Admin pages: ' . count($pages) . PHP_EOL;
    foreach ($pages as $class) {
        echo basename(str_replace('\\', '/', $class)) . ': ';
        try {
            $page = $app->make($class);
            if ($page instanceof Filament\Tables\Contracts\HasTable) {
                $table = $page->table(Filament\Tables\Table::make($page));
                echo 'table built';
            } else { echo 'loaded'; }
            echo PHP_EOL;
        } catch (Throwable $e) { echo get_class($e) . ': ' . $e->getMessage() . PHP_EOL; }
    }
} finally { Illuminate\Support\Facades\DB::rollBack(); }
