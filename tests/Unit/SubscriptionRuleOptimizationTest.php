<?php

namespace Tests\Unit;

use App\Http\Controllers\V1\Admin\SubscriptionRuleController;
use App\Http\Controllers\V2\Server\Hy2Controller;
use App\Models\SubscriptionRule;
use App\Models\SubscriptionRuleLog;
use App\Models\User;
use App\Modules\Core\NodeExitIpService;
use App\Modules\Security\AiRiskService;
use App\Modules\Security\SubscriptionClientIp;
use App\Modules\Security\SubscriptionRuleService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class SubscriptionRuleOptimizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'v2board.trusted_proxy_ips' => ['192.0.2.10'],
            'v2board.trusted_proxy_cidrs' => ['2001:db8:100::/48'], 'v2board.ai_risk_enable' => false]);
        DB::purge('sqlite');
        Schema::create('v2_subscription_rule', function (Blueprint $t) {
            $t->increments('id');
            foreach (['type', 'name', 'action', 'remark', 'condition_value'] as $c) $t->string($c)->nullable();
            foreach (['enabled', 'sort', 'created_at', 'updated_at'] as $c) $t->integer($c)->default(0);
        });
        Schema::create('v2_subscription_rule_log', function (Blueprint $t) {
            $t->increments('id');
            foreach (['rule_id', 'user_id', 'created_at', 'updated_at', 'ai_score'] as $c) $t->integer($c)->nullable();
            foreach (['token_hash', 'rule_type', 'action', 'reason', 'matched_value', 'client_ip', 'proxy_ip',
                'x_forwarded_for', 'user_agent', 'path', 'method', 'flag', 'referer', 'accept', 'ai_decision', 'ai_reason'] as $c) $t->text($c)->nullable();
        });
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    private function invoke($object, string $method, array $args = [])
    {
        return (new ReflectionMethod($object, $method))->invokeArgs($object, $args);
    }

    private function request(string $peer = '198.51.100.9', string $ua = 'Clash/1.0', array $headers = []): Request
    {
        $r = Request::create('https://fixture.example/api/v1/client/subscribe', 'GET', [], [], [], ['REMOTE_ADDR' => $peer]);
        $r->headers->set('User-Agent', $ua);
        foreach ($headers as $key => $value) $r->headers->set($key, $value);
        return $r;
    }

    private function user(): User
    {
        $u = new User();
        $u->forceFill(['id' => 77, 'token' => 'fixture-not-a-customer-token', 'uuid' => 'fixture-uuid',
            'u' => 0, 'd' => 0, 'transfer_enable' => 100]);
        return $u;
    }

    private function rule(string $type, string $action = 'no_nodes', int $limit = 10, int $sort = 0): SubscriptionRule
    {
        return SubscriptionRule::create(['type' => $type, 'name' => $type, 'action' => $action,
            'condition_value' => $limit, 'enabled' => 1, 'sort' => $sort]);
    }

    public function test_only_connected_trusted_proxies_can_supply_client_addresses(): void
    {
        $cases = [
            ['198.51.100.9', ['X-Forwarded-For' => '203.0.113.7, 192.0.2.10'], '198.51.100.9'],
            ['198.51.100.9', ['CF-Connecting-IP' => '203.0.113.7', 'X-Real-IP' => '203.0.113.8'], '198.51.100.9'],
            ['192.0.2.10', ['X-Forwarded-For' => '203.0.113.7, 198.51.100.9'], '198.51.100.9'],
            ['192.0.2.10', ['X-Forwarded-For' => '203.0.113.7, 192.0.2.10'], '203.0.113.7'],
            ['192.0.2.10', ['CF-Connecting-IP' => '203.0.113.7'], '203.0.113.7'],
            ['192.0.2.10', ['X-Real-IP' => '203.0.113.7'], '203.0.113.7'],
            ['192.0.2.10', ['X-Forwarded-For' => '203.0.113.7, garbage'], '192.0.2.10'],
            ['192.0.2.10', ['X-Forwarded-For' => str_repeat('1,', 33)], '192.0.2.10'],
            ['192.0.2.10', ['X-Forwarded-For' => str_repeat('x', 4097)], '192.0.2.10'],
            ['2001:db8:100::1', ['X-Forwarded-For' => '2001:db8:200:0::3'], '2001:db8:200::3'],
            ['2001:db8:200::1', ['X-Real-IP' => '203.0.113.7'], '2001:db8:200::1'],
        ];
        foreach ($cases as [$peer, $headers, $expected]) {
            $r = $this->request($peer, 'Clash', $headers);
            $this->assertSame($expected, SubscriptionClientIp::resolve($r));
            $this->assertSame($expected, $this->invoke(new SubscriptionRuleService(), 'clientIp', [$r]));
            $this->assertSame($expected, $this->invoke(new AiRiskService(), 'clientIp', [$r]));
        }
    }

    public function test_raw_socket_peer_is_not_replaced_by_framework_forwarded_ip(): void
    {
        Request::setTrustedProxies(['198.51.100.9'], Request::HEADER_X_FORWARDED_FOR);
        try {
            $r = $this->request('198.51.100.9', 'Clash', ['X-Forwarded-For' => '192.0.2.10']);
            $this->assertSame('192.0.2.10', $r->ip());
            $this->assertSame('198.51.100.9', SubscriptionClientIp::resolve($r));
        } finally { Request::setTrustedProxies([], 0); }
    }

    public function test_ipv4_ipv6_validation_and_node_observations(): void
    {
        foreach (['192.0.2.0/24', '0.0.0.0/0', '2001:db8::/32', '::1/128'] as $cidr) $this->assertTrue(SubscriptionClientIp::validCidr($cidr));
        foreach (['192.0.2.0/33', '::/129', '::/-1', '::/abc', 'junk/24'] as $cidr) $this->assertFalse(SubscriptionClientIp::validCidr($cidr));
        $controller = new SubscriptionRuleController();
        $this->assertSame(['192.0.2.10', '2001:db8::1'], $this->invoke($controller, 'normalizeTrustedProxyIps', ["192.0.2.10\n2001:db8::1"]));
        $this->assertSame(['2001:db8::/32'], $this->invoke($controller, 'normalizeTrustedProxyCidrs', ['2001:db8::/32']));
        $service = new NodeExitIpService();
        $r = $this->request('2001:db8:100::1', 'node', ['X-Forwarded-For' => '2001:db8:200::9']);
        $record = $service->observe($r, 'v2ray', 1, 'fixture');
        $this->assertNull($record);
        $this->assertFalse($service->isNodeExitIp('2001:db8:200::9'));
        $record = $service->observe($r, 'v2ray', 1, 'fixture', '198.51.100.55');
        $this->assertSame('198.51.100.55', $record['ip']);
        $this->assertSame('', $record['proxy_ip']);
        $this->assertTrue($service->isNodeExitIp($record['ip']));
        $this->assertNull($service->observe($r, 'v2ray', 1, 'fixture', '2001:db8::11'));
        $this->assertNull($service->observe($r, 'v2ray', 1, 'fixture', '1.1.1.1'));
        $r->headers->set('X-Forwarded-For', '203.0.113.1, 2001:db8:200::9');
        $this->assertNull($service->observe($r, 'v2ray', 1, 'fixture'));
        $this->assertFalse($service->isNodeExitIp('203.0.113.1'));
        $r->headers->set('X-Forwarded-For', '203.0.113.9');
        $this->assertSame('203.0.113.9', $service->observe($r, 'v2ray', 1, 'fixture', '198.51.100.55')['ip']);
        $untrusted = $this->request('198.51.100.9', 'node', ['X-Real-IP' => '203.0.113.9']);
        $this->assertSame('198.51.100.9', $service->observe($untrusted, 'v2ray', 2)['ip']);
        $this->assertNull($service->observe($this->request('192.0.2.10'), 'v2ray', 3));
    }

    public function test_ipv6_node_heartbeat_uses_real_ipv4_line_and_collapses_website_aliases(): void
    {
        Schema::create('v2_server_v2node', function (Blueprint $t) {
            $t->integer('id'); $t->integer('parent_id')->nullable(); $t->integer('show');
            $t->string('name'); $t->string('host');
        });
        $parent = ['id'=>1, 'name'=>'香港', 'host'=>'1.1.1.1', 'show'=>0, 'parent_id'=>null];
        $lines = [
            ['id'=>2, 'name'=>'1元100G https://site.invalid', 'host'=>'192.0.2.111', 'show'=>1, 'parent_id'=>1],
            ['id'=>3, 'name'=>'香港 00', 'host'=>'192.0.2.112', 'show'=>0, 'parent_id'=>1],
            ['id'=>4, 'name'=>'香港 01', 'host'=>'hk.invalid', 'show'=>1, 'parent_id'=>1],
            ['id'=>5, 'name'=>'香港 02', 'host'=>'203.0.113.8', 'show'=>1, 'parent_id'=>1],
        ];
        DB::table('v2_server_v2node')->insert($lines);
        Cache::put('SUB_RULE_NODE_A:' . sha1('hk.invalid'), ['203.0.113.8'], 15);
        $r = $this->request('2001:db8:100::1', 'node', ['X-Forwarded-For'=>'2001:db8:200::3']);
        $r->attributes->set('hy2_node', (object)$parent);
        $this->invoke(new Hy2Controller(), 'heartbeat', [$r, 'LAST_CHECK_AT']);
        $service = new NodeExitIpService();
        $this->assertTrue($service->isNodeExitIp('203.0.113.8'));
        $this->assertFalse($service->isNodeExitIp('192.0.2.111'));
        $this->assertFalse($service->isNodeExitIp('192.0.2.112'));
        $this->assertNull($service->observe($this->request(), 'v2node', 2, $lines[0]['name']));
        $servers = array_map(fn ($line) => ['type'=>'v2node'] + $line, [$parent, ...$lines]);
        $reported = $this->invoke($service, 'markReportedRecords', [$this->invoke($service, 'records')]);
        foreach ([$reported, []] as $initial) {
            $result = $this->invoke($service, 'mergeConfiguredServers', [$initial, $servers]);
            $this->assertSame(['ip:203.0.113.8'], array_keys($result));
            $row = reset($result);
            $this->assertSame('香港', $row['node_name']);
            $this->assertSame(['v2node:1'], array_keys($row['nodes']));
            $this->assertSame((bool)$initial, $row['reported']);
        }
    }

    public function test_cached_v6_and_website_reports_never_bypass_subscription_rules(): void
    {
        Cache::put('SUB_RULE_NODE_EXIT_IPS', [
            ['ip'=>'2001:db8::7','node_id'=>'1','node_name'=>'fixture','last_seen_at'=>time()],
            ['ip'=>'192.0.2.20','node_id'=>'2','node_name'=>'官网','last_seen_at'=>time()],
            ['ip'=>'192.0.2.21','node_id'=>'3','node_name'=>'real','proxy_ip'=>'2001:db8::4','last_seen_at'=>time()],
        ], 240);
        $service = new NodeExitIpService();
        $this->assertFalse($service->isNodeExitIp('2001:db8::7'));
        $this->assertFalse($service->isNodeExitIp('192.0.2.20'));
        $this->assertTrue($service->isNodeExitIp('192.0.2.21'));
        $records = $this->invoke($service, 'records');
        $this->assertSame(['ip:192.0.2.21'], array_keys($records));
        $this->assertSame('', $records['ip:192.0.2.21']['proxy_ip']);
        $this->assertCount(3, Cache::get('SUB_RULE_NODE_EXIT_IPS'));
    }

    public function test_expired_ip_spread_entries_are_pruned_without_losing_recent_ones(): void
    {
        $this->rule('ip_spread', 'no_nodes', 2);
        $u = $this->user();
        $key = 'SUB_RULE_IP_SPREAD_' . $u->id . '_' . $u->token;
        Cache::put($key, ['203.0.113.1' => time()-601, '203.0.113.2' => time()-600,
            '203.0.113.3' => time()-100, '203.0.113.4' => time()+30, 'broken' => 'bad'], 600);
        $service = new SubscriptionRuleService();
        $this->assertNull($this->invoke($service, 'guardIpSpread', [$this->request(), $u]));
        $this->assertCount(2, Cache::get($key));
        $response = $this->invoke($service, 'guardIpSpread', [$this->request('198.51.100.10'), $u]);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('fixture-not-a-customer-token', $u->token);
    }

    public function test_rule_priority_is_preserved_with_one_query_per_instance(): void
    {
        $this->rule('ua_cli_fetch', 'no_nodes', 10, 5);
        $preferred = $this->rule('ua_blacklist', 'no_nodes', 10, 1);
        $newest = $this->rule('ua_cli_fetch', 'no_nodes', 10, 1);
        $service = new SubscriptionRuleService();
        DB::enableQueryLog(); DB::flushQueryLog();
        $this->assertSame($newest->id, $this->invoke($service, 'firstEnabledRule', [['ua_cli_fetch', 'ua_blacklist']])->id);
        $this->assertSame($preferred->id, $this->invoke($service, 'firstEnabledRule', [['ua_blacklist']])->id);
        $this->assertNull($this->invoke($service, 'firstEnabledRule', [['ip_spread']]));
        $this->assertCount(1, DB::getQueryLog()); DB::disableQueryLog();
        $newest->enabled = 0; $newest->save();
        $this->assertSame($preferred->id, $this->invoke(new SubscriptionRuleService(), 'firstEnabledRule', [['ua_cli_fetch', 'ua_blacklist']])->id);
    }

    public function test_known_clients_still_work_and_blocked_requests_are_not_empty_successes(): void
    {
        foreach (['ua_scanner', 'ua_cli_fetch', 'ua_api_fetch', 'ua_browser', 'ua_social', 'ua_vendor', 'empty_user_agent'] as $type) $this->rule($type);
        $u = $this->user(); $before = $u->getAttributes();
        foreach (['Clash/1', 'mihomo/1', 'Shadowrocket/1', 'sing-box/1', 'Surge/1', 'Loon/1', 'Stash/1',
            'Quantumult X/1', 'V2rayN/1', 'V2rayNG/1', 'Hiddify/1', 'Karing/1', 'Go-http-client/1.1'] as $ua) {
            $this->assertNull((new SubscriptionRuleService())->guardSubscribe($this->request('198.51.100.9', $ua), $u), $ua);
        }
        foreach (['curl/8', 'wget/1', 'python-requests/2', 'Postman/1', 'axios/1', 'Censys', 'Shodan',
            'Mozilla/5.0 Chrome/125', 'Telegram', ''] as $ua) {
            $response = (new SubscriptionRuleService())->guardSubscribe($this->request('198.51.100.9', $ua), $u);
            $this->assertSame(403, $response->getStatusCode(), $ua);
            $this->assertNotSame('', $response->getContent());
        }
        $this->assertSame($before, $u->getAttributes());
    }

    public function test_v2rayng_with_core_version_is_not_a_different_app(): void
    {
        $this->rule('flag_ua_mismatch', 'no_nodes');
        $service = new SubscriptionRuleService();
        $u = $this->user();
        foreach ([
            ['v2rayNG/1.9 sing-box/1.11.15', 'v2rayng', null],
            ['v2rayNG/1.10 (sing-box/1.12)', 'V2RayNG', null],
            ['sing-box/1.12', 'v2rayng', 403],
            ['v2rayNG/1.9 sing-box/1.11.15', 'clash', 403],
            ['Shadowrocket/2.2', 'v2rayng', 403],
            ['Clash Party/1.8', 'shadowrocket', 403],
        ] as [$agent, $flag, $expected]) {
            $r = $this->request('198.51.100.10', $agent);
            $r->query->set('flag', $flag);
            $this->assertSame($expected, $service->guardSubscribe($r, $u)?->getStatusCode(), $agent);
        }
        $this->assertSame(4, SubscriptionRuleLog::forRiskAnalysis()->count());
    }

    public function test_exit_audit_separates_results_without_marking_an_ai_decision(): void
    {
        $this->rule('ip_multi_user', 'ai_review', 1);
        $service = new SubscriptionRuleService();
        $u = $this->user();
        (new NodeExitIpService())->observe($this->request(), 'v2node', 1);
        $explain = new \App\Modules\Security\SubscriptionRuleExplanationService();
        foreach ([
            ['GET', 403, 'denied', [], 'exit:http:403'],
            ['GET', 503, 'pending', [], 'exit:http:503'],
            ['GET', 200, '', [], 'exit:no_nodes'],
            ['GET', 200, '', [1], 'exit:empty'],
            ['GET', 200, 'fixture', [1], 'exit:generated'],
            ['GET', 200, 'fixture', [1], 'exit:generated'],
            ['HEAD', 200, '', [1], 'exit:probe'],
            ['GET', null, '', [1], 'exit:unknown'],
        ] as [$method, $status, $body, $nodes, $expected]) {
            $r = $this->request();
            $r->setMethod($method);
            $this->assertNull($service->guardSubscribe($r, $u));
            $r->attributes->set('subscription_response_audit', ['eligible_nodes'=>$nodes]);
            $service->recordNodeExitResult($r, $u, $status === null ? null : response($body, $status));
            $log = SubscriptionRuleLog::orderByDesc('id')->firstOrFail();
            $this->assertSame($expected, $log->matched_value);
            $this->assertSame('audit', $log->action);
            $this->assertNull($log->ai_decision);
            $this->assertNull($log->ai_score);
            $this->assertSame('recorded', $explain->explain($log)['status']);
        }
        $this->assertSame(7, SubscriptionRuleLog::count());
        $this->assertSame(0, SubscriptionRuleLog::forRiskAnalysis()->count());
        $log->matched_value = '198.51.100.9';
        $log->ai_decision = 'allow';
        $log->ai_score = 0;
        $log->ai_reason = 'legacy';
        $view = $explain->explain($log);
        $this->assertSame('recorded', $view['status']);
        $this->assertNull($view['ai_decision']);
        $this->assertNull($view['risk_score']);
        $this->assertSame('', $view['ai_reason']);
        $this->assertStringContainsString('没有确认', $view['advice']);
    }

    public function test_node_exit_bypass_does_not_skip_user_agent_checks(): void
    {
        $this->rule('ip_multi_user', 'no_nodes', 1);
        $this->rule('ua_cli_fetch');
        $r = $this->request(); $u = $this->user();
        (new NodeExitIpService())->observe($r, 'v2ray', 1);
        Cache::put('SUB_RULE_IP_USERS_' . md5('198.51.100.9'), [1 => time(), 2 => time()], 600);
        $this->assertNull((new SubscriptionRuleService())->guardSubscribe($r, $u));
        $this->assertSame(403, (new SubscriptionRuleService())->guardSubscribe($this->request('198.51.100.9', 'curl/8'), $u)->getStatusCode());
    }

    public function test_switching_exits_does_not_count_toward_spread_or_hide_real_sources(): void
    {
        $this->rule('ip_spread', 'no_nodes', 5);
        $this->rule('ip_multi_user', 'no_nodes', 5);
        $u = $this->user();
        $before = $u->getAttributes();
        $key = 'SUB_RULE_IP_SPREAD_' . $u->id . '_' . $u->token;
        $service = new SubscriptionRuleService();
        $exits = new NodeExitIpService();
        $ordinary = [];
        foreach (range(1, 5) as $i) $ordinary['198.51.100.' . $i] = time() - 10;
        Cache::put($key, $ordinary + ['203.0.113.1' => time() - 5], 600);
        foreach (range(1, 9) as $i) {
            $ip = '203.0.113.' . $i;
            $exits->observe($this->request($ip), 'v2node', $i);
            $via = $this->request('192.0.2.10', 'Clash', ['X-Forwarded-For' => $ip]);
            $this->assertNull($service->guardSubscribe($via, $u));
            $this->assertSame($i - 1, SubscriptionRuleLog::where('reason', 'node_exit_ip_bypass')->count());
            $service->recordNodeExitResult($via, $u, response('', 403));
            $this->assertSame($ordinary, Cache::get($key));
        }
        $this->assertSame(9, SubscriptionRuleLog::where('reason', 'node_exit_ip_bypass')->count());
        $this->assertSame(0, SubscriptionRuleLog::forRiskAnalysis()->count());
        $this->assertSame(403, $service->guardSubscribe($this->request('198.51.100.6'), $u)->getStatusCode());
        $this->assertSame('ip_spread', SubscriptionRuleLog::forRiskAnalysis()->sole()->rule_type);
        $this->assertSame($before, $u->getAttributes());
    }

    public function test_spread_alone_rejects_spoofed_headers_and_stale_node_reports(): void
    {
        $this->rule('ip_spread', 'no_nodes', 1);
        $u = $this->user();
        $service = new SubscriptionRuleService();
        $node = $this->request('203.0.113.20');
        (new NodeExitIpService())->observe($node, 'v2node', 10);
        $this->assertNull($service->guardSubscribe($node, $u));
        $key = 'SUB_RULE_IP_SPREAD_' . $u->id . '_' . $u->token;
        $this->assertFalse(Cache::has($key));
        $direct = $this->request('198.51.100.9', 'Clash', ['X-Forwarded-For'=>'203.0.113.20']);
        $this->assertNull($service->guardSubscribe($direct, $u));
        $this->assertSame(['198.51.100.9'], array_keys(Cache::get($key)));
        $cacheKey = 'SUB_RULE_NODE_HEARTBEAT_V2:v2node:10';
        $report = Cache::get($cacheKey);
        $report['last_seen_at'] = time() - 130;
        Cache::put($cacheKey, $report, 60);
        $this->assertNull($service->guardSubscribe($node, $u));
        $this->assertSame('grace', (new NodeExitIpService())->snapshot()['records'][0]['source']);
        $report['last_seen_at'] = time() - 181;
        Cache::put($cacheKey, $report, 60);
        $this->assertSame(403, $service->guardSubscribe($node, $u)->getStatusCode());
    }

    public function test_frequency_limit_still_applies_to_node_exits(): void
    {
        $this->rule('ip_spread', 'no_nodes', 1);
        $this->rule('pull_frequency', 'no_nodes', 1);
        $u = $this->user();
        $service = new SubscriptionRuleService();
        $r = $this->request('203.0.113.20');
        (new NodeExitIpService())->observe($r, 'v2node', 10);
        $this->assertNull($service->guardSubscribe($r, $u));
        $this->assertSame(429, $service->guardSubscribe($r, $u)->getStatusCode());
        $this->assertSame('pull_frequency', SubscriptionRuleLog::sole()->rule_type);
    }

    public function test_exit_audits_never_displace_real_ai_history_or_enter_batch_samples(): void
    {
        $u = $this->user();
        $rule = $this->rule('node_alive_ip_over_limit', 'ai_review', 8);
        $ai = new StubSubscriptionAi();
        foreach (range(1, 12) as $i) {
            SubscriptionRuleLog::create(['rule_type'=>'ip_spread', 'user_id'=>$u->id,
                'reason'=>$i === 1 ? null : 'ip_spread', 'action'=>'ai_review', 'user_agent'=>'Clash']);
        }
        foreach (range(1, 15) as $i) {
            SubscriptionRuleLog::create(['rule_type'=>'ip_multi_user', 'user_id'=>$u->id,
                'reason'=>'node_exit_ip_bypass', 'action'=>'audit', 'user_agent'=>'exit-only-fixture']);
        }
        $payload = $this->invoke($ai, 'buildRealtimePayload', [$this->request(), $u, $rule, $rule->type, '']);
        $this->assertSame(12, $payload['user_snapshot']['recent_rule_hits']);
        $this->assertSame(['ip_spread'=>12], array_count_values(array_column($payload['recent_same_user_hits'], 'rule_type')));
        $logs = SubscriptionRuleLog::with('rule')->orderByDesc('id')->get();
        $this->assertCount(27, $logs);
        $batch = $this->invoke($ai, 'buildLogPayload', [$logs]);
        $this->assertSame(12, $batch['sample_count']);
        $this->assertSame(['ip_spread'=>12], $batch['top_rules']);
        $this->assertStringNotContainsString('exit-only-fixture', json_encode([$payload, $batch]));
        $this->assertStringNotContainsString('node_exit_ip_bypass', json_encode([$payload, $batch]));
    }

    public function test_only_exit_audits_produce_an_empty_ai_analysis(): void
    {
        config(['v2board.ai_risk_enable'=>true, 'v2board.ai_risk_api_key'=>'fixture-only']);
        SubscriptionRuleLog::create(['rule_type'=>'ip_multi_user','user_id'=>77,
            'reason'=>'node_exit_ip_bypass','action'=>'audit']);
        $response = (new SubscriptionRuleController())->aiAnalyze($this->request());
        $this->assertSame(0, $response->getOriginalContent()['data']['sample_count']);
        $this->assertSame(1, SubscriptionRuleLog::count());
    }

    public function test_all_historical_client_exceptions_are_shared_with_ai(): void
    {
        $all = (new \ReflectionClass(SubscriptionRuleService::class))->getConstant('GOOD_UA');
        $all[] = 'Go-http-client';
        $ai = new AiRiskService();
        $rule = $this->rule('untrusted_proxy_header', 'ai_review');
        foreach ($all as $ua) {
            $this->assertTrue(SubscriptionRuleService::knownProxyUserAgent($ua . '/1.0'), $ua);
            $this->assertTrue($this->invoke($ai, 'hasProxyClientUa', [$ua . '/1.0']), $ua);
            $result = $ai->reviewSubscriptionRequest($this->request('198.51.100.9', $ua . '/1.0'), $this->user(), $rule, 'fixture');
            $this->assertFalse($result['block'], $ua);
        }
        foreach (['curl/8', 'python-requests/2', 'Chrome/100', ''] as $ua) {
            $this->assertFalse(SubscriptionRuleService::knownProxyUserAgent($ua), $ua);
        }
    }

    public function test_mobile_churn_and_small_household_do_not_reach_user_mutations(): void
    {
        $this->rule('node_alive_ip_over_limit', 'ai_review', 8);
        $service = new SubscriptionRuleService();
        $sets = [range(1, 30), range(1, 30)];
        foreach ($sets as $index => $addresses) {
            $alive = array_map(fn ($n) => ($index === 0 || $n < 16 ? '223.104.' : '183.12.') . $n . '.1_1', $addresses);
            $this->assertNull($service->guardNodeAliveIp($this->request('198.51.100.9', 'Go-http-client/1.1'), 77,
                ['fixture' => ['aliveips' => $alive]], count($alive), 'v2ray', 1));
        }
        // No user table exists: reaching a user lookup or secret reset would fail this fixture.
        $this->assertSame(0, DB::table('v2_subscription_rule_log')->count());
    }

    public function test_configured_ai_review_never_short_circuits_to_a_local_verdict(): void
    {
        $service = new StubSubscriptionAi();
        config(['v2board.ai_risk_enable' => true, 'v2board.ai_risk_api_key' => 'fixture-only']);
        $service->reply = '{"decision":"allow","risk_score":12,"reason":"fixture"}';
        $types = ['ua_scanner', 'ua_cli_fetch', 'ua_api_fetch', 'empty_user_agent', 'ua_browser',
            'ua_social', 'header_browser_context', 'direct_ip_host', 'head_method_probe',
            'converter_query', 'untrusted_proxy_header'];
        foreach ($types as $i => $type) {
            $result = $service->reviewSubscriptionRequest(
                $this->request('198.51.100.9', 'curl/8'), $this->user(), $this->rule($type, 'ai_review'), 'fixture'
            );
            $this->assertSame($i + 1, $service->calls, $type);
            $this->assertSame('allow', $result['decision'], $type);
            $this->assertFalse($result['block'], $type);
            $this->assertSame(12, $result['risk_score'], $type);
        }
    }

    public function test_ai_budget_cache_and_global_slots_preserve_fallback(): void
    {
        config(['v2board.ai_risk_enable' => true, 'v2board.ai_risk_api_key' => 'fixture-only']);
        $service = new StubSubscriptionAi(); $r = $this->request(); $u = $this->user(); $rule = $this->rule('ip_spread', 'ai_review');
        $prefix = 'AI_SUB_REVIEW_SLOT_' . hash('sha256', base_path()) . '_';
        $a = Cache::lock($prefix . '0', 15); $b = Cache::lock($prefix . '1', 15);
        $this->assertTrue($a->get()); $this->assertTrue($b->get());
        $busy = $service->reviewSubscriptionRequest($r, $u, $rule, 'fixture');
        $this->assertSame('pending', $busy['decision']);
        $this->assertFalse($busy['block']); $this->assertSame(0, $service->calls);
        $a->release(); $b->release();
        $result = $service->reviewSubscriptionRequest($r, $u, $rule, 'fixture');
        $this->assertTrue($result['block']); $this->assertSame(1, $service->calls); $this->assertSame(5, $service->budget);
        $cached = $service->reviewSubscriptionRequest($r, $u, $rule, 'fixture');
        $this->assertTrue($cached['cached']); $this->assertSame(1, $service->calls);
        $this->assertTrue($a->get()); $this->assertTrue($b->get()); $a->release(); $b->release();
    }

    public function test_ai_failure_releases_slots_and_does_not_expose_upstream_errors(): void
    {
        config(['v2board.ai_risk_enable' => true, 'v2board.ai_risk_api_key' => 'fixture-only']);
        $s = new StubSubscriptionAi(); $s->fail = true;
        $result = $s->reviewSubscriptionRequest($this->request(), $this->user(), $this->rule('ip_spread', 'ai_review'), 'fixture');
        $this->assertSame('pending', $result['decision']);
        $this->assertFalse($result['block']); $this->assertStringNotContainsString('sensitive', $result['reason']);
        $a = Cache::lock('AI_SUB_REVIEW_SLOT_' . hash('sha256', base_path()) . '_0', 15);
        $this->assertTrue($a->get()); $a->release();
    }

    public function test_duplicate_inflight_review_does_not_wait_one_and_a_half_seconds(): void
    {
        config(['v2board.ai_risk_enable' => true, 'v2board.ai_risk_api_key' => 'fixture-only']);
        $r = $this->request(); $u = $this->user(); $rule = $this->rule('ip_spread', 'ai_review');
        $s = new StubSubscriptionAi();
        $config = $this->invoke($s, 'openAiConfig', [(array)config('v2board', [])]);
        $key = $this->invoke($s, 'subscriptionReviewCacheKey', [$r, $u, $rule, 'fixture', '', $config]);
        Cache::put($key . '_INFLIGHT', 'another-owner', 20);
        $start = microtime(true); $s = new StubSubscriptionAi();
        $result = $s->reviewSubscriptionRequest($r, $u, $rule, 'fixture');
        $this->assertSame('pending', $result['decision']);
        $this->assertSame(0, $s->calls);
        $this->assertFalse($result['block']); $this->assertLessThan(.5, microtime(true)-$start);
        $this->assertSame('another-owner', Cache::get($key . '_INFLIGHT'));
    }
}

class StubSubscriptionAi extends AiRiskService
{
    public int $calls = 0;
    public int $budget = 0;
    public string $reply = '{"decision":"block","risk_score":95,"reason":"fixture"}';
    public bool $fail = false;

    protected function callModel(array $config, array $messages, $timeout, $maxTokens)
    {
        $this->calls++; $this->budget = $timeout;
        if ($this->fail) throw new \RuntimeException('sensitive upstream error');
        return $this->reply;
    }
}
