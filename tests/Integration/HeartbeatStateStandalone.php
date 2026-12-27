<?php
declare(strict_types=1);

// php tests/Integration/HeartbeatStateStandalone.php [vendor/autoload.php]
// No live sessions, payment requests, network, keys or database.
use App\Modules\ClientGateway\Crypto;
use App\Modules\ClientGateway\EntryRouter;
use App\Modules\ClientGateway\Gateway;
use App\Modules\ClientGateway\PanelProxy;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

$repo = dirname(__DIR__, 2);
require $argv[1] ?? $repo . '/vendor/autoload.php';
require_once $repo . '/app/Services/ClientGateway/GatewayException.php';
foreach (['GatewayException', 'Crypto', 'EntryRouter', 'Gateway', 'PanelProxy', 'SubscriptionRoutingPolicy'] as $name) {
    require_once $repo . '/app/Modules/ClientGateway/' . $name . '.php';
}
$root = sys_get_temp_dir() . '/client-heartbeat-' . bin2hex(random_bytes(8));
$file = $root . '/resources/rules/custom.sing-box.json';
if (!mkdir(dirname($file), 0700, true)) throw new RuntimeException('fixture directory');
register_shutdown_function(static function () use ($root, $file) {
    if (is_file($file)) unlink($file);
    rmdir(dirname($file));
    rmdir($root . '/resources');
    rmdir($root);
});
$app = new Application($root);
$app->instance('config', new Repository());
$checks = 0;
function checkBeat(bool $condition, string $label): void
{
    global $checks;
    ++$checks;
    if (!$condition) throw new RuntimeException($label);
}
final class HeartbeatTestStore
{
    public $entries = [];
    public $locked = false;
    public $commits = 0;
    public function transaction(callable $fn)
    {
        $this->locked = true;
        try {
            $result = $fn();
            ++$this->commits;
            return $result;
        } finally {
            $this->locked = false;
        }
    }
    public function get($kind, $id) { return $this->entries[$kind][$id] ?? null; }
    public function put($kind, $id, $data) { $this->entries[$kind][$id] = $data; }
}
$lists = [['ads.example.org'], ['service.example.net'], ['203.0.113.0/24']];
$hash = hash('sha256', json_encode($lists, JSON_UNESCAPED_SLASHES));
file_put_contents($file, json_encode(['route' => ['rules' => [
    ['action' => 'reject', 'domain_suffix' => $lists[0]],
    ['domain_suffix' => $lists[1], 'outbound' => '节点选择'],
    ['ip_cidr' => $lists[2], 'outbound' => '节点选择'],
]]], JSON_THROW_ON_ERROR));
$full = ['data' => ['scope' => 'full', 'schemaVersion' => 1, 'user' => ['id' => 7], 'subscribe' => ['plan_id' => 42],
    'servers' => [['id' => 1]], 'orders' => [['status' => 3]], 'sectionErrors' => new stdClass()]];
$ok = new Response(200, [], json_encode($full));
$sync = ['sync' => ['scope' => 'full', 'rules' => '1']];
$policy = ['sites' => array_map(fn($i) => ['panel_id' => sprintf('panel_%02d', $i)], range(1, 6))];
foreach (range(1, 6) as $site) {
    $id = sprintf('panel_%02d', $site);
    config(['panel_modules.gateway.panel_id' => $id]);
    $panel = ['id' => $id, 'status' => 'active', 'allowedClientNames' => ['Fixture'], 'panelUrl' => 'https://offline.invalid',
        'apiSign' => ['clientId' => 'test', 'clientVersion' => '1.0', 'signSecret' => 'private-fixture']];
    $token = $id . '.test-device';
    $key = hash('sha256', $token);
    $store = new HeartbeatTestStore();
    $store->put('sessions', $key, ['panelId' => $id, 'deviceId' => 'test-device', 'tokenHash' => $key, 'expiresAt' => Crypto::now(60)]);
    $store->put('devices', 'test-device', ['panelId' => $id, 'deviceId' => 'test-device', 'clientName' => 'Fixture', 'runtimeName' => 'Fixture']);
    $history = [];
    $mock = new MockHandler();
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $states = [];
    $stack->push(Middleware::tap(function () use ($store, &$states) { $states[] = [$store->locked, $store->commits]; }));
    $proxy = new PanelProxy(new Client(['handler' => $stack]));
    $class = new ReflectionClass(Gateway::class);
    $gateway = $class->newInstanceWithoutConstructor();
    foreach (['store' => $store, 'base' => $panel, 'settings' => ['heartbeatAfterSeconds' => 300], 'proxy' => $proxy] as $prop => $value) {
        $class->getProperty($prop)->setValue($gateway, $value);
    }
    $beat = static function (array $body, $response, $status, $auth = 'user-fixture', $valid = true)
        use ($token, $gateway, $store, $mock, &$history, &$states, $key, $id, $policy, $site) {
        $device = $valid ? $token : $token . 'invalid';
        $request = Request::create('/?scope=account&trade_no=untrusted', 'POST', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $device, 'HTTP_X_PANEL_AUTHORIZATION' => $auth],
            json_encode($body));
        $before = count($history);
        $commits = $store->commits;
        if ($response) $mock->append($response);
        checkBeat((new EntryRouter())->target($request, 'api/client/heartbeat', $policy) === $id, 'wrong entry');
        [$http, $result] = $gateway->handle($request, 'api/client/heartbeat');
        checkBeat(count($history) === $before + (int) (bool) $response, 'unexpected extra or missing read');
        checkBeat($store->commits === $commits + (int) $valid, 'device transaction');
        if (!$valid) {
            checkBeat($http === 401 && !$result['authorized'] && !isset($result['data']), 'bad device');
            return null;
        }
        $data = $result['data'];
        checkBeat($http === 200 && $result['authorized'] && $result['ok'] && $data['heartbeatAfter'] === 300, 'renewal failed');
        checkBeat($data['expiresAt'] === $store->get('sessions', $key)['expiresAt'] && $data['expiresAt'] > Crypto::now(600), 'expiry');
        checkBeat(($data['clientStateStatus'] ?? null) === $status && isset($data['clientState']) === ($status === 200), 'optional state result');
        checkBeat(!preg_match('/user-fixture|private-fixture|test-device|exception-fixture/', json_encode($result)), 'leaked credential or exception');
        checkBeat(!preg_match('/user-fixture|clientState|routingRules|plan_id/', json_encode($store->entries)), 'snapshot persisted');
        if ($response) {
            checkBeat($states[$before] === [false, $store->commits], 'read under lock');
            $read = $history[$before]['request'];
            $options = $history[$before]['options'];
            checkBeat($options['timeout'] <= 3 && $options['connect_timeout'] <= 1 && !$options['allow_redirects'], 'unbounded request');
            checkBeat($read->getMethod() === 'GET' && (string) $read->getUri() === 'http://127.0.0.1:' . (18580 + $site)
                . '/api/v1/user/client/state?scope=full' && (string) $read->getBody() === '', 'non-fixed request');
            checkBeat($read->getHeaderLine('Authorization') === $auth && $read->hasHeader('X-Xiao-Sign'), 'wrong panel identity');
        }
        return $data;
    };
    checkBeat(count($beat([], null, null)) === 3, 'legacy response changed');
    $beat($sync, null, null, 'user-fixture', false);
    $beat($sync, null, 401, '');
    $beat($sync, null, 503, str_repeat('x', 501));
    foreach ([null, 'full', ['scope' => 'account', 'rules' => '1'], ['scope' => 'full', 'rules' => ['1']]] as $bad) {
        $beat(['sync' => $bad], null, 400);
    }
    $first = $beat($sync + ['path' => '/user/order/save'], $ok, 200)['clientState']->data;
    checkBeat($first->subscribe->routingRules['sha256'] === $hash && $first->subscribe->plan_id === 42
        && is_object($first->sectionErrors) && $first->orders[0]->status === 3, 'incomplete dashboard or policy');
    $next = $beat(['sync' => ['scope' => 'full', 'rules' => $hash]], $ok, 200)['clientState'];
    checkBeat(json_encode($next) === json_encode($full), 'unchanged rules sent again or state changed');
    foreach ([401, 403, 429, 500] as $code) $beat($sync, new Response($code, [], '{"message":"exception-fixture"}'), $code < 405 ? $code : 503);
    $expired = $beat($sync, new Response(403, ['X-Panel-Session' => 'expired'], '{"message":"expired"}'), 403);
    checkBeat($expired['clientStateError'] === 'PANEL_SESSION_EXPIRED', 'account expiration lost');
    foreach ([403, 503] as $code) {
        $other = $beat($sync, new Response($code, [], '{"panelError":"PANEL_SESSION_EXPIRED"}'), $code);
        checkBeat(!isset($other['clientStateError']), 'independent failure reported as account expiration');
    }
    $list = static function (string $query, $response) use ($token, $gateway, $mock, &$history) {
        $request = Request::create('/?' . $query, 'GET', [], [], [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_X_PANEL_AUTHORIZATION' => 'user-fixture']);
        $count = count($history);
        if ($response) $mock->append($response);
        [$http, $result] = $gateway->handle($request, 'api/gateway/panel/user/ticket/fetch');
        checkBeat(count($history) === $count + (int)(bool)$response, 'ticket request count');
        if (!$response) {
            checkBeat($http === 400, 'ambiguous summary accepted');
            return;
        }
        checkBeat($http === $response->getStatusCode(), 'wrong list status');
        $read = $history[$count]['request'];
        checkBeat($read->getHeaderLine('Authorization') === 'user-fixture', 'bad list identity');
        checkBeat($read->getUri()->getPath() === '/api/v1/user/ticket/fetch', 'bad list route');
        return [$read->getUri()->getQuery(), $result];
    };
    $summary = new Response(200, [], '{"summary":true,"data":[],"revision":"abc"}');
    [$query, $response] = $list('summary=1&user_id=999&auth_data=bad', $summary);
    checkBeat($query === 'summary=1' && $response->summary && $response->revision === 'abc', 'summary contract');
    checkBeat($list('user_id=999', new Response(200, [], '{"data":[]}'))[0] === 'revision=1', 'list revision');
    checkBeat($list('id=12', new Response(200, [], '{"data":{}}'))[0] === 'id=12', 'detail changed');
    $list('id=12&summary=1', null);
    $list('summary=invalid', null);
    [, $denied] = $list('', new Response(403, ['X-Panel-Session' => 'expired'], '{"message":"expired"}'));
    checkBeat($denied->panelError === 'PANEL_SESSION_EXPIRED', 'normal reads must expose explicit session expiry');
    foreach ([new RuntimeException('exception-fixture'), new Response(302), new Response(200, [], '{'),
        new Response(200, [], '{"data":{"scope":"account","schemaVersion":1}}'),
        new Response(200, [], '{"code":403,"data":{"schemaVersion":1,"scope":"full"}}')] as $failure) {
        $beat($sync, $failure, 503);
    }
    if ($site === 1) $beat($sync, new Response(200, [], str_repeat('x', 4194305)), 503);
    $beat($sync, $ok, 200);
}
echo json_encode(['sites' => 6, 'checks' => $checks, 'heartbeatAfter' => 300]), "\n";
