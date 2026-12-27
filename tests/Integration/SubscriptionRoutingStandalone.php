<?php
declare(strict_types=1);

// Run with php tests/Integration/SubscriptionRoutingStandalone.php [vendor/autoload.php] [custom.sing-box.json]
// No framework bootstrap, database, network, account data or writes to the panel.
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
require_once $repo . '/app/Modules/ClientGateway/PanelProxy.php';
require_once $repo . '/app/Modules/ClientGateway/SubscriptionRoutingPolicy.php';
$root = sys_get_temp_dir() . '/client-policy-' . bin2hex(random_bytes(8));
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
function verifyPolicy(bool $ok, string $label): void
{
    global $checks;
    ++$checks;
    if (!$ok) throw new RuntimeException($label);
}
function readState(int $site, string $scope, $known, int $status = 200, string $auth = 'fixture',
                   $change = null, string $endpoint = '/user/client/state'): object
{
    $panelId = sprintf('panel_%02d', $site);
    config(['panel_modules.gateway.panel_id' => $panelId]);
    $panel = ['id' => $panelId, 'panelUrl' => 'https://offline.invalid',
        'apiSign' => ['clientId' => 'test', 'clientVersion' => '1.0', 'signSecret' => 'fixture']];
    $body = (object) ['data' => (object) ['schemaVersion' => 1, 'scope' => $scope, 'subscribe' => (object) ['u' => 10],
        'sectionErrors' => new stdClass(), 'user' => (object) ['id' => 1]]];
    if ($change) $change($body);
    $history = [];
    $handler = HandlerStack::create(new MockHandler([new Response($status, [], json_encode($body, JSON_THROW_ON_ERROR))]));
    $handler->push(Middleware::history($history));
    $proxy = new PanelProxy(new Client(['handler' => $handler]));
    $args = ['scope' => $scope];
    if ($known !== null) $args['rules'] = $known;
    $request = Request::create('/', 'GET', $args, [], [], ['HTTP_X_PANEL_AUTHORIZATION' => $auth]);
    [$actual, $data] = $proxy->handle($request, $endpoint, $panel);
    verifyPolicy($actual === $status && count($history) === 1, 'status or request count');
    $expected = 'http://127.0.0.1:' . (18580 + $site) . '/api/v1' . $endpoint;
    if ($endpoint === '/user/client/state') $expected .= '?scope=' . $scope;
    verifyPolicy((string) $history[0]['request']->getUri() === $expected, 'query or site isolation');
    $clean = json_decode(json_encode($data));
    unset($clean->data->subscribe->routingRules);
    verifyPolicy(json_encode($clean) === json_encode($body), 'state mutated outside the optional field');
    return $data->data->subscribe ?? new stdClass();
}
function sample(array $ads, array $proxy, array $ips): array
{
    return ['route' => ['rules' => [
        ['action' => 'reject', 'domain_suffix' => $ads],
        ['rule_set' => ['category-ads-all'], 'action' => 'reject'],
        ['clash_mode' => 'global', 'outbound' => '节点选择'],
        ['domain_suffix' => $proxy, 'outbound' => '节点选择'],
        ['ip_cidr' => $ips, 'outbound' => '节点选择'],
    ]], 'dns' => ['secret' => 'fixture-do-not-export'], 'outbounds' => [['type' => 'direct']]];
}
$lists = [['ad.example.org'], ['service.example.net'], ['91.108.4.0/22', '2001:b28:f23d::/48']];
$valid = sample(...$lists);
$write = static function ($value) use ($file) {
    file_put_contents($file, is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR));
};
$hash = hash('sha256', json_encode($lists, JSON_UNESCAPED_SLASHES));
verifyPolicy(!isset(readState(1, 'full', '1')->routingRules), 'missing file');
$write($valid);
foreach (range(1, 6) as $site) {
    foreach (['account', 'full'] as $scope) {
        $policy = readState($site, $scope, '1')->routingRules;
        verifyPolicy($policy === ['schemaVersion' => 1, 'sha256' => $hash,
            'reject' => $lists[0], 'proxy' => $lists[1], 'cidrs' => $lists[2]], 'shape and hash');
        foreach ([$hash, null, '2', 'bad', ['1'], strtoupper($hash)] as $hint) {
            verifyPolicy(!isset(readState($site, $scope, $hint)->routingRules), 'unchanged or legacy');
        }
    }
}
foreach ([403, 500] as $status) verifyPolicy(!isset(readState(1, 'full', '1', $status)->routingRules), 'upstream error');
verifyPolicy(!isset(readState(1, 'full', '1', 200, '')->routingRules), 'missing user authorization');
verifyPolicy(!isset(readState(1, 'full', '1', 200, 'x', null, '/user/getSubscribe')->routingRules), 'other endpoint');
foreach ([fn($b) => $b->code = 401, fn($b) => $b->data->sectionErrors->subscribe = 'unavailable',
    fn($b) => $b->data->subscribe = null, fn($b) => $b->data->schemaVersion = 2] as $change) {
    verifyPolicy(!isset(readState(1, 'full', '1', 200, 'x', $change)->routingRules), 'non-success state');
}
$edited = $valid;
$edited['route']['rules'][0]['domain_suffix'] = ['xx.example.org'];
$write($edited);
$new = readState(1, 'account', $hash)->routingRules;
verifyPolicy($new['sha256'] !== $hash && $new['reject'] === ['xx.example.org'], 'same-size edit');
$write($valid);
verifyPolicy(readState(1, 'full', $new['sha256'])->routingRules['sha256'] === $hash, 'rollback');
$conditional = $valid;
$conditional['route']['rules'][3]['port'] = [443];
$missing = $valid;
array_pop($missing['route']['rules']);
foreach (['{', 'null', str_repeat(' ', 2097153), $conditional, $missing,
    sample([], ['a.test'], []), sample(['a.test'], ['a.test'], []),
    sample(['a.test'], ['a.test,REJECT'], []), sample(['a.test'], ['google.com'], ['0.0.0.0/0']),
    sample(['a.test'], ['google.com'], ['::/0']), sample(['bad..test'], ['x.test'], []),
    sample(['a.test'], ['x.test'], ['1.2.3.4/33']), sample(['a.test'], ['x.test'], ['2001:xyz::/64']),
    sample(['a.test'], array_map(fn($i) => "x$i.test", range(1, 4096)), []),
    sample(['a.test'], array_map(fn($i) => str_repeat('q', 50) . "$i.test", range(1, 4000)), [])] as $invalid) {
    $write($invalid);
    verifyPolicy(!isset(readState(2, 'account', '1')->routingRules), 'invalid template emitted a partial revision');
}
$production = null;
if (isset($argv[2])) {
    $write(file_get_contents($argv[2]));
    foreach (range(1, 6) as $site) {
        $first = readState($site, 'full', '1')->routingRules;
        $production ??= $first;
        verifyPolicy(is_array($first) && $first === $production, 'template mismatch');
        verifyPolicy(!isset(readState($site, 'account', $first['sha256'])->routingRules), 'unchanged template sent again');
    }
}
echo json_encode(['checks' => $checks, 'liveTemplatePolicy' => $production], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
