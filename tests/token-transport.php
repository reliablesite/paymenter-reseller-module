<?php
// Vendor-only transport regression: no app boot, network, DB or native cache writes.
require dirname(__DIR__, 4) . '/vendor/autoload.php';

use GuzzleHttp\Handler\RequestFraming;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Paymenter\Extensions\Servers\ReliableSite\Support\ReliableSiteClient;

$app = new Container();
$app->instance('cache', new Repository(new ArrayStore()));
$http = new Factory();
$app->instance(Factory::class, $http);
Facade::setFacadeApplication($app);
$seen = [];
Http::globalRequestMiddleware(function ($request) use (&$seen) {
    // Exercise the installed Guzzle framing validation even with a fake handler.
    RequestFraming::analyze($request);
    $seen[] = $request;
    return $request;
});
Http::preventStrayRequests();
Http::fake([
    'dedicated-servers.reliablesite.dev/v2/Login/Token?*' => Http::response(['status' => true, 'message' => 'fixture-token']),
    '*/Account/GetProfile' => Http::response(['status' => true, 'data' => ['fixture' => true]]),
]);
try {
    $result = (new ReliableSiteClient('fixture key+&'))->accountProfile();
    if (($result['data']['fixture'] ?? null) !== true) throw new RuntimeException('Profile response lost');
    if (count($seen) !== 2) throw new RuntimeException('Expected token then profile');
    $token = $seen[0];
    if ($token->getMethod() !== 'POST' || (string) $token->getBody() !== '') throw new RuntimeException('Token POST must be bodyless');
    parse_str($token->getUri()->getQuery(), $query);
    if ($query !== ['ApiKey' => 'fixture key+&']) throw new RuntimeException('Token query changed');
    if ($seen[1]->getHeaderLine('Authorization') !== 'Bearer fixture-token') throw new RuntimeException('Bearer token missing');
    echo "PASS management token has valid framing and an empty body; profile succeeds\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL management token: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

// Same upgrade regression in the separate Order API login; never submit an order.
$seen = [];
Http::fake([
    '*/Login/Token?*' => Http::response(['status' => true, 'message' => 'fixture-order-token']),
    '*/PaymentMethods' => Http::response(['paymentMethods' => [['module' => 'fixture', 'displayName' => 'Fixture']]]),
]);
try {
    $client = new Paymenter\Extensions\Servers\ReliableSite\Support\OrderApiClient('fixture key+&');
    $result = $client->paymentMethods();
    if (!$result['success']) throw new RuntimeException(implode('; ', $result['errors']));
    if (count($seen) !== 2) throw new RuntimeException('Expected token then payment methods');
    $token = $seen[0];
    if ($token->getMethod() !== 'POST' || (string) $token->getBody() !== '') throw new RuntimeException('Order token POST must be bodyless');
    parse_str($token->getUri()->getQuery(), $query);
    if ($query !== ['apiKey' => 'fixture key+&']) throw new RuntimeException('Order token query changed');
    if ($seen[1]->getHeaderLine('Authorization') !== 'Bearer fixture-order-token') throw new RuntimeException('Order bearer token missing');
    echo "PASS Order API token has valid framing and an empty body; payment methods succeed\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL Order API token: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
