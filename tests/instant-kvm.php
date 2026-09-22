<?php
// Standalone tests: vendor autoload only; never boot Paymenter or write native caches.
require dirname(__DIR__, 4) . '/vendor/autoload.php';
spl_autoload_register(function ($class) {
    $prefix = 'Paymenter\\Extensions\\Servers\\ReliableSite\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) require_once $file;
    }
});
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Paymenter\Extensions\Servers\ReliableSite\Support\InstantKvmClient;

$tests = [];
function test($name, $fn) { global $tests; $tests[$name] = $fn; }
function check($condition, $message = 'Assertion failed') { if (!$condition) throw new RuntimeException($message); }
function jsonResponse($data, $status = 200) { return new Response($status, ['Content-Type' => 'application/json'], json_encode($data)); }
function clientFor(array $responses, &$history) {
    $history = [];
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    return new InstantKvmClient('fixture-key', ['https://kvmproxy-ny1.reliablesite.net'], new Client(['handler' => $stack]));
}
function tokenResponse() { return jsonResponse(['status' => true, 'message' => 'fixture-jwt']); }
function serverResponse($extra = []) { return jsonResponse(['status' => true, 'data' => ['server' => array_replace(['serverId' => 123, 'status' => 'Active', 'instantKvmAvailable' => true], $extra)]]); }

test('launch uses exact authorized provider server and query-only POST', function () {
    check(class_exists(InstantKvmClient::class), 'InstantKvmClient is missing');
    $url = 'https://kvmproxy-ny1.reliablesite.net/embed/v1/kvm.js?token=fixture%2Btoken&x=1';
    $client = clientFor([tokenResponse(), serverResponse(), jsonResponse(['status' => true, 'data' => ['JavascriptUrl' => $url]])], $history);
    check($client->launch('123', '2001:db8::1') === $url, 'URL/query must remain unchanged');
    check(count($history) === 3, 'Exactly token, detail and launch; no legacy call');
    check($history[0]['request']->getUri()->getQuery() === 'ApiKey=fixture-key');
    $request = $history[2]['request'];
    check($request->getMethod() === 'POST');
    check($request->getUri()->getPath() === '/v2/Server/123/LaunchInstantKVM');
    check($request->getUri()->getQuery() === 'sourceIP=2001%3Adb8%3A%3A1');
    check((string) $request->getBody() === '', 'No request body');
    check($request->getHeaderLine('Authorization') === 'Bearer fixture-jwt');
});

test('invalid literal IP or provider ID never reaches transport', function () {
    foreach ([['0', '192.0.2.1'], ['01', '192.0.2.1'], ['1/path', '192.0.2.1'], ['2147483648', '192.0.2.1'], ['123', 'example.com'], ['123', '192.0.2.1:80'], ['123', '192.0.2.1, 10.0.0.1'], ['123', '192.0.2.1/24']] as [$id, $ip]) {
        $client = clientFor([tokenResponse(), serverResponse(), jsonResponse(['status' => true, 'data' => ['JavascriptUrl' => 'https://kvmproxy-ny1.reliablesite.net/embed/v1/kvm.js?token=fixture']])], $history);
        $rejected = false;
        try { $client->launch($id, $ip); } catch (RuntimeException $e) { $rejected = true; }
        check($rejected && count($history) === 0, 'Invalid input must fail before any request');
    }
});

test('capability and exact active server checked before launch', function () {
    foreach ([['instantKvmAvailable' => false], ['instantKvmAvailable' => 'true'], ['serverId' => 124], ['status' => 'Suspended'], ['status' => 'unknown']] as $extra) {
        $client = clientFor([tokenResponse(), serverResponse($extra), jsonResponse(['status' => true, 'data' => ['JavascriptUrl' => 'https://kvmproxy-ny1.reliablesite.net/embed/v1/kvm.js?token=fixture']])], $history);
        $rejected = false;
        try { $client->launch('123', '192.0.2.1'); } catch (RuntimeException $e) { $rejected = true; }
        check($rejected && count($history) === 2, 'Ineligible server must not launch');
    }
});

test('untrusted or malformed JavascriptUrl rejected without exposing it', function () {
    foreach (['http://kvmproxy-ny1.reliablesite.net/a', 'https://kvmproxy-ny1.reliablesite.net.evil.test/a', 'https://user:password@kvmproxy-ny1.reliablesite.net/a', 'https://kvmproxy-ny1.reliablesite.net:444/a', '//kvmproxy-ny1.reliablesite.net/a', "https://kvmproxy-ny1.reliablesite.net/\na", 'https://kvmproxy-ny1.reliablesite.net/a#fragment', 'https://evil.test/a', ''] as $url) {
        $client = clientFor([tokenResponse(), serverResponse(), jsonResponse(['status' => true, 'data' => ['JavascriptUrl' => $url]])], $history);
        $rejected = false;
        try { $client->launch('123', '192.0.2.1'); } catch (RuntimeException $e) { $rejected = true; check(!str_contains($e->getMessage(), 'password')); }
        check($rejected, 'Untrusted URL accepted');
    }
});

test('provider failures are sanitized and never retried', function () {
    $responses = [
        jsonResponse(['status' => false, 'message' => 'SECRET_URL'], 401),
        jsonResponse(['status' => true, 'data' => ['JavascriptUrl' => 'SECRET_URL']], 502),
        new Response(200, ['Content-Type' => 'text/html'], '<html>SECRET_URL</html>'),
        jsonResponse(['status' => false, 'message' => 'SECRET_URL']),
        jsonResponse(['status' => true, 'data' => ['javascriptUrl' => 'SECRET_URL']]),
        new GuzzleHttp\Exception\ConnectException('SECRET_URL', new GuzzleHttp\Psr7\Request('POST', 'https://example.test')),
    ];
    foreach ($responses as $failure) {
        $client = clientFor([tokenResponse(), serverResponse(), $failure], $history);
        $rejected = false;
        try { $client->launch('123', '192.0.2.1'); } catch (RuntimeException $e) { $rejected = true; check(!str_contains($e->getMessage(), 'SECRET_URL')); check($e->getPrevious() === null, 'No secret-bearing previous exception'); }
        check($rejected && count($history) === 3, 'Failure must be sanitized, not retried');
    }
    $client = clientFor([jsonResponse(['status' => false, 'message' => 'SECRET_URL'], 401)], $history);
    try { $client->launch('123', '192.0.2.1'); throw new LogicException('Token failure accepted'); }
    catch (RuntimeException $e) { check(!str_contains($e->getMessage(), 'SECRET_URL')); }
    check(count($history) === 1);
});

test('client launch binds owned active ReliableSite service; admin requires update permission', function () {
    $class = 'Paymenter\\Extensions\\Servers\\ReliableSite\\Http\\Controllers\\InstantKvmController';
    check(class_exists($class), 'InstantKvmController is missing');
    $app = new Illuminate\Foundation\Application(__DIR__);
    $app->instance('config', new Illuminate\Config\Repository(['settings' => ['trusted_proxies' => []]]));
    Illuminate\Support\Facades\Facade::setFacadeApplication($app);
    $service = new class extends App\Models\Service {
        public function properties() { return new class { function where(...$args) { return $this; } function value($key) { return '123'; } }; }
    };
    $service->forceFill(['id' => 42, 'user_id' => 7, 'status' => 'active']);
    $service->setRelation('product', (object) ['server' => (object) ['extension' => 'ReliableSite', 'settings' => collect([(object) ['key' => 'api_key', 'value' => 'fixture-key']])]]);
    $controller = new class extends Paymenter\Extensions\Servers\ReliableSite\Http\Controllers\InstantKvmController {
        public array $calls = [];
        protected function launchFor($module, string $serverId, string $ip): string { $this->calls[] = [$serverId, $ip]; return 'https://kvmproxy-ny1.reliablesite.net/a?token=fixture'; }
    };
    $request = Illuminate\Http\Request::create('/launch', 'POST', ['sourceIP' => '203.0.113.99'], [], [], ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.50']);
    $user = new class { public int $id = 7; public array $permissions = []; function hasPermission($p) { return in_array($p, $this->permissions, true); } };
    $request->setUserResolver(fn () => $user);
    $result = $controller->clientLaunch($request, $service);
    check($result->getStatusCode() === 200);
    check($controller->calls === [['123', '192.0.2.1']], 'Bound provider ID and trusted request IP only');
    check(str_contains($result->headers->get('Cache-Control'), 'no-store'));
    foreach (['other-owner', 'inactive', 'wrong-extension', 'view-only-admin'] as $case) {
        $user->id = $case === 'other-owner' ? 8 : 7;
        $user->permissions = ['admin.services.viewAny'];
        $service->status = $case === 'inactive' ? 'suspended' : 'active';
        $service->product->server->extension = $case === 'wrong-extension' ? 'Other' : 'ReliableSite';
        $before = count($controller->calls);
        try {
            $case === 'view-only-admin' ? $controller->adminLaunch($request, $service) : $controller->clientLaunch($request, $service);
            throw new LogicException('Unauthorized launch accepted: ' . $case);
        } catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { check(in_array($e->getStatusCode(), [403,404], true)); }
        check(count($controller->calls) === $before);
    }
    $user->id = 8; $user->permissions = ['admin.services.update'];
    $service->status = 'active'; $service->product->server->extension = 'ReliableSite';
    check($controller->adminLaunch($request, $service)->getStatusCode() === 200);
});

test('provider origins are explicit configurable HTTPS origins', function () {
    check(method_exists(InstantKvmClient::class, 'approvedOrigins'), 'Configurable provider origins missing');
    check(InstantKvmClient::approvedOrigins(null) === ['https://kvmproxy-ny1.reliablesite.net']);
    check(InstantKvmClient::approvedOrigins("https://kvmproxy-ny1.reliablesite.net\nhttps://kvmproxy-other.reliablesite.net") === ['https://kvmproxy-ny1.reliablesite.net', 'https://kvmproxy-other.reliablesite.net']);
    foreach (['*', 'https://*.reliablesite.net', 'http://example.test', 'https://example.test/path', 'https://u@example.test', 'https://example.test?x=y'] as $origin) {
        try { InstantKvmClient::approvedOrigins($origin); throw new LogicException('Invalid allowlist accepted'); } catch (RuntimeException $e) {}
    }
});

test('wildcard proxy configuration fails closed before launch', function () {
    // Reuse the preceding isolated application; no Paymenter bootstrap.
    config(['settings.trusted_proxies' => ['*']]);
    $class = 'Paymenter\\Extensions\\Servers\\ReliableSite\\Http\\Controllers\\InstantKvmController';
    check(method_exists($class, 'browserIp'), 'Explicit proxy trust guard missing');
    $method = new ReflectionMethod($class, 'browserIp');
    $request = Illuminate\Http\Request::create('/launch', 'POST', [], [], [], ['REMOTE_ADDR' => '192.0.2.1']);
    try { $method->invoke(new $class, $request); throw new LogicException('Wildcard proxy accepted'); }
    catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { check($e->getStatusCode() === 503); }
    config(['settings.trusted_proxies' => ['10.0.0.1']]);
    Illuminate\Http\Request::setTrustedProxies(['10.0.0.1'], Illuminate\Http\Request::HEADER_X_FORWARDED_FOR);
    $request = Illuminate\Http\Request::create('/launch', 'POST', [], [], [], ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '2001:db8::7']);
    check($method->invoke(new $class, $request) === '2001:db8::7');
    Illuminate\Http\Request::setTrustedProxies([], -1);
    config(['settings.trusted_proxies' => []]);
});

test('dedicated GET pages and rate-limited POST routes retain web auth CSRF stack', function () {
    $app = app();
    $router = new Illuminate\Routing\Router(new Illuminate\Events\Dispatcher($app), $app);
    Illuminate\Support\Facades\Route::swap($router);
    Illuminate\Support\Facades\View::swap(new class { function addNamespace(...$args) {} });
    (new Paymenter\Extensions\Servers\ReliableSite\ReliableSite(['catalog_sync_enabled' => false]))->boot();
    $router->getRoutes()->refreshNameLookups();
    foreach (['client', 'admin'] as $audience) {
        foreach (['page' => 'GET', 'launch' => 'POST'] as $action => $verb) {
            $route = $router->getRoutes()->getByName("reliablesite.instant-kvm.$audience.$action");
            check($route !== null, 'Instant KVM route missing');
            check(in_array($verb, $route->methods()));
            check(in_array('web', $route->gatherMiddleware()) && in_array('auth', $route->gatherMiddleware()));
            check(in_array(Paymenter\Extensions\Servers\ReliableSite\Http\Middleware\InstantKvmHeaders::class, $route->gatherMiddleware()));
            if ($action === 'launch') { check(!in_array('GET', $route->methods())); check(in_array('throttle:5,1', $route->gatherMiddleware())); }
            check(method_exists(Paymenter\Extensions\Servers\ReliableSite\Http\Controllers\InstantKvmController::class, $audience . ucfirst($action)));
        }
    }
});

test('no-store and no-referrer apply to success and auth CSRF throttle failures', function () {
    $class = 'Paymenter\\Extensions\\Servers\\ReliableSite\\Http\\Middleware\\InstantKvmHeaders';
    check(class_exists($class), 'No-store middleware missing');
    $middleware = new $class;
    $request = Illuminate\Http\Request::create('/launch', 'POST');
    $cases = [null, new Illuminate\Auth\AuthenticationException(), new Illuminate\Session\TokenMismatchException(), new Symfony\Component\HttpKernel\Exception\HttpException(429)];
    foreach ($cases as $error) {
        $result = $middleware->handle($request, function () use ($error) { if ($error) throw $error; return new Illuminate\Http\JsonResponse(['ok' => true]); });
        check(str_contains($result->headers->get('Cache-Control'), 'no-store'));
        check($result->headers->get('Referrer-Policy') === 'no-referrer');
        check($result->getStatusCode() === ($error instanceof Illuminate\Auth\AuthenticationException ? 401 : ($error instanceof Illuminate\Session\TokenMismatchException ? 419 : ($error ? 429 : 200))));
    }
});

test('client Instant KVM control is gated by capability and opens service-bound new tab', function () {
    $router = Illuminate\Support\Facades\Route::getFacadeRoot();
    app()->instance('url', new Illuminate\Routing\UrlGenerator($router->getRoutes(), Illuminate\Http\Request::create('https://paymenter.test')));
    $compiler = new Illuminate\View\Compilers\BladeCompiler(new Illuminate\Filesystem\Filesystem, __DIR__ . '/.cache');
    $compiled = $compiler->compileString(file_get_contents(dirname(__DIR__) . '/views/tabs/kvm.blade.php'));
    $service = new App\Models\Service; $service->forceFill(['id' => 42, 'status' => 'active']);
    $serverId = '123';
    foreach ([true, false, 'true'] as $capability) {
        $server = ['serverId' => 123, 'status' => 'Active', 'instantKvmAvailable' => $capability];
        ob_start(); eval('?>' . $compiled); $html = ob_get_clean();
        $dom = new DOMDocument; @$dom->loadHTML($html);
        $links = (new DOMXPath($dom))->query('//a[contains(text(), "Launch Instant KVM")]');
        check($links->length === ($capability === true ? 1 : 0), 'Capability-gated Instant KVM link missing');
        if ($capability === true) {
            check($links[0]->getAttribute('target') === '_blank');
            check(str_contains($links[0]->getAttribute('rel'), 'noopener'));
            check(str_contains($links[0]->getAttribute('href'), '/services/42/reliablesite/instant-kvm'));
        }
    }
});

test('admin Instant KVM action requires update permission and active assigned capability', function () {
    $class = Paymenter\Extensions\Servers\ReliableSite\Admin\Pages\ReliableSiteServersPage::class;
    check(method_exists($class, 'instantKvmAction'), 'Admin Instant KVM action missing');
    $user = new class { public bool $allowed = true; function hasPermission($p) { return $this->allowed && $p === 'admin.services.update'; } };
    Illuminate\Support\Facades\Auth::swap(new class($user) { function __construct(public $user) {} function user() { return $this->user; } });
    $page = new $class;
    $method = new ReflectionMethod($class, 'instantKvmAction');
    $service = new App\Models\Service; $service->forceFill(['id' => 42, 'status' => 'active']);
    $action = $method->invoke($page)->record(['serverId' => 123, 'instantKvmAvailable' => true, 'status' => 'Active', '_assigned_service' => $service]);
    check($action->isVisible());
    check($action->shouldOpenUrlInNewTab());
    check(str_contains($action->getUrl(), '/reliablesite/admin/services/42/instant-kvm'));
    $user->allowed = false;
    $action->record(['serverId' => 123, 'instantKvmAvailable' => true, 'status' => 'Active', '_assigned_service' => $service]);
    check(!$action->isVisible());
    $user->allowed = true;
    $action->record(['serverId' => 123, 'instantKvmAvailable' => false, 'status' => 'Active', '_assigned_service' => $service]);
    check(!$action->isVisible());
});

test('admin Manage includes Instant KVM and extension settings expose origin allowlist', function () {
    $class = Paymenter\Extensions\Servers\ReliableSite\Admin\Pages\ReliableSiteServersPage::class;
    $group = (new ReflectionMethod($class, 'manageActionGroup'))->invoke(new $class);
    $names = array_map(fn ($action) => $action->getName(), $group->getActions());
    check(in_array('instantKvm', $names), 'Instant KVM not wired into Manage');
    $fields = (new Paymenter\Extensions\Servers\ReliableSite\ReliableSite(['catalog_sync_enabled' => false]))->getConfig();
    check(in_array('instant_kvm_origins', array_column($fields, 'name')), 'Provider allowlist setting missing');
});

test('framework CSRF rejects missing token and throttle rejects sixth request without disk writes', function () {
    $app = app(); $app->instance('env', 'production');
    $session = new Illuminate\Session\Store('kvm-test', new Illuminate\Session\ArraySessionHandler(120));
    $session->put('_token', 'fixture-csrf');
    $request = Illuminate\Http\Request::create('/launch', 'POST'); $request->setLaravelSession($session);
    $csrf = new class($app, new Illuminate\Encryption\Encrypter(str_repeat('x', 32), 'AES-256-CBC')) extends Illuminate\Foundation\Http\Middleware\VerifyCsrfToken { protected $addHttpCookie = false; };
    try { $csrf->handle($request, fn () => new Illuminate\Http\Response('ok')); throw new LogicException('Missing CSRF accepted'); }
    catch (Illuminate\Session\TokenMismatchException $e) {}
    $request->headers->set('X-CSRF-TOKEN', 'fixture-csrf');
    check($csrf->handle($request, fn () => new Illuminate\Http\Response('ok'))->getStatusCode() === 200);
    $limiter = new Illuminate\Cache\RateLimiter(new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore));
    $throttle = new Illuminate\Routing\Middleware\ThrottleRequests($limiter);
    $request->setUserResolver(fn () => new class { function getAuthIdentifier() { return 7; } });
    for ($i = 0; $i < 5; $i++) check($throttle->handle($request, fn () => new Illuminate\Http\Response('ok'), 5, 1)->getStatusCode() === 200);
    try { $throttle->handle($request, fn () => new Illuminate\Http\Response('should not execute'), 5, 1); throw new LogicException('Rate limit bypassed'); }
    catch (Illuminate\Http\Exceptions\ThrottleRequestsException $e) { check($e->getStatusCode() === 429); }
});

test('authorized GET renders standalone console without calling launch transport', function () {
    $files = new Illuminate\Filesystem\Filesystem;
    $cache = __DIR__ . '/.cache'; if (!is_dir($cache)) mkdir($cache, 0700, true);
    $compiler = new Illuminate\View\Compilers\BladeCompiler($files, $cache);
    $engines = new Illuminate\View\Engines\EngineResolver;
    $engines->register('blade', fn () => new Illuminate\View\Engines\CompilerEngine($compiler));
    $finder = new Illuminate\View\FileViewFinder($files, []); $finder->addNamespace('reliablesite', dirname(__DIR__) . '/views');
    $factory = new Illuminate\View\Factory($engines, $finder, new Illuminate\Events\Dispatcher(app()));
    $factory->setContainer(app()); $factory->share('__env', $factory);
    Illuminate\Support\Facades\View::swap($factory);
    $session = new Illuminate\Session\Store('kvm-test', new Illuminate\Session\ArraySessionHandler(120));
    $session->put('_token', 'fixture-csrf'); app()->instance('session', $session);
    $service = new class extends App\Models\Service {
        public function properties() { return new class { function where(...$args) { return $this; } function value($key) { return '123'; } }; }
    };
    $service->forceFill(['id' => 42, 'user_id' => 7, 'status' => 'active']);
    $service->setRelation('product', (object) ['server' => (object) ['extension' => 'ReliableSite', 'settings' => collect([(object) ['key' => 'api_key', 'value' => 'fixture-key']])]]);
    $controller = new class extends Paymenter\Extensions\Servers\ReliableSite\Http\Controllers\InstantKvmController {
        protected function launchFor($module, string $serverId, string $ip): string { throw new LogicException('GET must not create launch'); }
    };
    $request = Illuminate\Http\Request::create('/console');
    $user = new class { public int $id = 7; function hasPermission($p) { return $p === 'admin.services.update'; } };
    $request->setUserResolver(fn () => $user);
    foreach (['clientPage', 'adminPage'] as $method) {
        $result = $controller->$method($request, $service);
        check($result->getStatusCode() === 200);
        check(str_contains($result->getContent(), '<!doctype html>'));
        check(str_contains($result->getContent(), 'id="instant-kvm"'));
        check(!str_contains($result->getContent(), 'fixture-key'));
        check(str_contains($result->headers->get('Cache-Control'), 'no-store'));
    }
});

$failed = 0;
foreach ($tests as $name => $fn) {
    try { $fn(); print "PASS $name\n"; }
    catch (Throwable $e) { $failed++; print "FAIL $name: {$e->getMessage()}\n"; }
}
print count($tests) . " tests, $failed failures\n";
exit($failed ? 1 : 0);
