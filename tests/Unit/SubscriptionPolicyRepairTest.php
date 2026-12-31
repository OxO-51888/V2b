<?php

namespace Tests\Unit;

use App\Http\Controllers\V1\Admin\SubscriptionRuleController;
use App\Models\SubscriptionRule;
use App\Models\SubscriptionRuleLog;
use App\Modules\Security\SubscriptionRuleExplanationService;
use App\Models\User;
use App\Modules\Security\AiRiskService;
use App\Modules\Security\SubscriptionResponseAudit;
use App\Modules\Security\SubscriptionRuleService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class SubscriptionPolicyRepairTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite', 'database.connections.sqlite.database'=>':memory:',
            'cache.default'=>'array', 'v2board.ai_risk_enable'=>false]);
        DB::purge('sqlite');
        Schema::create('v2_subscription_rule', function (Blueprint $t) {
            $t->increments('id');
            foreach (['type','name','action','remark','condition_value'] as $c) $t->string($c)->nullable();
            foreach (['enabled','sort','created_at','updated_at'] as $c) $t->integer($c)->default(0);
        });
        Schema::create('v2_subscription_rule_log', function (Blueprint $t) {
            $t->increments('id');
            foreach (['rule_id','user_id','created_at','updated_at','ai_score'] as $c) $t->integer($c)->nullable();
            foreach (['token_hash','rule_type','action','reason','matched_value','client_ip','proxy_ip','x_forwarded_for',
                'user_agent','path','method','flag','referer','accept','ai_decision','ai_reason'] as $c) $t->text($c)->nullable();
        });
        Schema::create('v2_user', function (Blueprint $t) {
            $t->increments('id'); $t->string('token'); $t->string('uuid');
            $t->integer('created_at')->nullable(); $t->integer('updated_at')->nullable();
        });
        Schema::create('v2_hy2_online', function (Blueprint $t) {
            $t->unsignedInteger('user_id');
        });
    }

    protected function tearDown(): void { Cache::flush(); parent::tearDown(); }
    private function invoke($object, $method, array $args = []) { return (new ReflectionMethod($object, $method))->invokeArgs($object, $args); }
    private function user(): User
    {
        $user = new User();
        $user->token = 'fixture-secret-token';
        $user->uuid = 'fixture-secret-uuid';
        $user->save();
        return $user;
    }
    private function request(string $ua='Clash/1.0'): Request
    {
        $r=Request::create('https://fixture.example/subscribe','GET',[],[],[],['REMOTE_ADDR'=>'198.51.100.9']);
        $r->headers->set('User-Agent',$ua); return $r;
    }
    private function rule(string $type, string $action, int $limit=1): SubscriptionRule
    {
        return SubscriptionRule::create(['type'=>$type,'name'=>$type,'action'=>$action,'condition_value'=>$limit,'enabled'=>1]);
    }
    private function nodeEvidence(SubscriptionRule $rule, User $u): array
    {
        $s=new SubscriptionRuleService(); $ips=[];
        foreach (range(1,16) as $i) $ips[]=['192.0.2.','198.51.100.','203.0.113.'][$i%3].$i.'_1';
        $data=['fixture'=>['aliveips'=>$ips]];
        $e=$this->invoke($s,'buildNodeAliveEvidence',[$data]);
        foreach ([300,240,180,120,60] as $offset) $this->invoke($s,'advanceNodeAliveState',[$rule->id,$u->id,$e['network_groups'],time()-$offset]);
        $s->guardNodeAliveIp($this->request('Go-http-client/1.1'),$u->id,$data,16,'v2node',1);
        return $data;
    }

    private function report(SubscriptionRule $rule, User $u, int $count=12, int $groups=6, int $duration=900): void
    {
        $ips = array_map(fn ($n) => '10.'.($n % $groups).'.1.'.$n, range(1,$count));
        $data = [['aliveips'=>$ips],['aliveips'=>array_reverse($ips)]];
        $s = new SubscriptionRuleService();
        $e = $this->invoke($s,'buildNodeAliveEvidence',[$data]);
        $now = time();
        for ($offset=$duration; $offset>0; $offset-=60) {
            $this->invoke($s, 'advanceNodeAliveState', [$rule->id,$u->id,$e['network_groups'],
                $now-$offset,$ips,hash('sha256',$u->token),$rule->condition_value]);
        }
        $s->guardNodeAliveIp($this->request('Go-http-client/1.1'),$u->id,$data,2*$count,'v2node',1);
    }

    private function fakeReview(): RepairFixtureAi
    {
        config(['v2board.ai_risk_enable'=>true,'v2board.ai_risk_api_key'=>'fixture-only','v2board.ai_risk_block_score'=>80]);
        $ai = new RepairFixtureAi();
        $ai->reply='{"decision":"block","risk_score":100,"reason":"fixture"}';
        app()->instance(AiRiskService::class,$ai);
        return $ai;
    }

    public function test_seven_observed_patterns_and_weak_direct_reset_only_record(): void
    {
        $ai=$this->fakeReview();
        $rule=$this->rule('node_alive_ip_over_limit','ai_review',8);
        foreach ([[12,3,300],[10,9,300],[9,5,300],[9,6,900],[9,8,309],[15,9,301],[9,6,300],
                  [11,11,1200],[30,5,1200],[12,6,600],[12,6,900]] as $i=>[$ips,$groups,$duration]) {
            if ($i===10) $rule->update(['condition_value'=>14]);
            $u=$this->user();
            $this->report($rule,$u,$ips,$groups,$duration);
            if ($i===10) {
                $this->assertFalse(SubscriptionRuleLog::where('user_id',$u->id)->exists());
                continue;
            }
            $log=SubscriptionRuleLog::where('user_id',$u->id)->sole();
            $this->assertSame('audit',$log->action);
            $this->assertSame(SubscriptionRuleLog::NODE_OBSERVATION,$log->reason);
            $this->assertNull($log->reset_result);
            $this->assertSame('recorded',(new SubscriptionRuleExplanationService())->explain($log)['status']);
            $this->assertSame('fixture-secret-token',$u->refresh()->token);
            $this->assertSame('fixture-secret-uuid',$u->uuid);
        }
        $rule->update(['action'=>'reset_subscribe','condition_value'=>8]);
        $this->nodeEvidence($rule,$u);
        $this->assertSame('fixture-secret-token',$u->refresh()->token);
        $this->assertSame(0,$ai->calls);
        $this->assertSame(0,SubscriptionRuleLog::forRiskAnalysis()->count());
        $this->assertSame(0,$this->invoke($ai,'buildLogPayload',[SubscriptionRuleLog::all()])['sample_count']);
    }

    public function test_current_row_and_repeated_episode_are_not_past_evidence(): void
    {
        $ai=$this->fakeReview();
        $rule=$this->rule('node_alive_ip_over_limit','ai_review',8);
        $u=$this->user();
        $ai->reply='{"decision":"allow","risk_score":99}';
        $this->report($rule,$u);
        $this->assertSame([],$ai->payload['recent_same_user_hits']);
        $log=SubscriptionRuleLog::sole();
        $this->assertSame('allow',$log->ai_decision);
        $this->assertStringContainsString('stable_ips_15m=12 reset_groups=6',$ai->payload['current_hit']['matched_value']);
        $base=['rule_type'=>$rule->type,'user_id'=>$u->id,'reason'=>$rule->type,'action'=>'ai_review',
            'token_hash'=>hash('sha256',$u->token)];
        $other='episode=ab12345678901234';
        foreach ([$other,$other] as $entry) SubscriptionRuleLog::create($base+['matched_value'=>$entry]);
        SubscriptionRuleLog::create(['token_hash'=>'old','matched_value'=>'episode=cd12345678901234']+$base);
        $current=SubscriptionRuleLog::create($base+['matched_value'=>$log->matched_value]);
        SubscriptionRuleLog::create($base+['matched_value'=>'episode=ef12345678901234']);
        $payload=$this->invoke($ai,'buildRealtimePayload',[$this->request(),$u,$rule,$rule->type,$current->matched_value,$current->id]);
        $this->assertSame(1,$payload['user_snapshot']['recent_rule_hits']);
        $this->assertSame($other,$payload['recent_same_user_hits'][0]['matched_value']);
        $this->assertSame('fixture-secret-token',$u->refresh()->token);
    }

    public function test_normal_subscription_history_excludes_only_current_and_later_ids_even_with_equal_times(): void
    {
        $ai=$this->fakeReview(); $u=$this->user();
        $rule=$this->rule('ua_cli_fetch','ai_review');
        SubscriptionRuleLog::create(['user_id'=>$u->id,'rule_type'=>'ip_spread','reason'=>'ip_spread','created_at'=>time()]);
        $r=(new SubscriptionRuleService())->guardSubscribe($this->request('curl/8.1'),$u);
        $this->assertSame(403,$r->getStatusCode());
        $this->assertSame(['ip_spread'],array_column($ai->payload['recent_same_user_hits'],'rule_type'));
        $this->assertSame(1,$ai->payload['user_snapshot']['recent_rule_hits']);
    }

    public function test_ai_needs_explicit_block_and_strict_score_before_rotating_both_credentials(): void
    {
        $rule=$this->rule('node_alive_ip_over_limit','ai_review',8);
        foreach ([['allow',100,80,false],['block',94,80,false],['block',95,98,false],['block',95,80,true]] as [$decision,$score,$floor,$reset]) {
            $u=$this->user();$ai=$this->fakeReview();
            config(['v2board.ai_risk_block_score'=>$floor]);
            $ai->reply=json_encode(['decision'=>$decision,'risk_score'=>$score]);
            $this->report($rule,$u);
            $this->assertSame(1,$ai->calls);
            $this->assertSame($reset?'ok':null,SubscriptionRuleLog::where('user_id',$u->id)->sole()->reset_result);
            $this->assertSame($reset,$u->refresh()->token!=='fixture-secret-token');
            $this->assertSame($reset,$u->uuid!=='fixture-secret-uuid');
        }
    }

    public function test_recovery_during_review_invalidates_the_decision(): void
    {
        $rule=$this->rule('node_alive_ip_over_limit','ai_review',8);
        $ai=$this->fakeReview(); $u=$this->user();
        $ai->during=function () use ($u) {
            (new SubscriptionRuleService())->guardNodeAliveIp($this->request(),$u->id,[],0,'v2node',1);
        };
        $this->report($rule,$u);
        $this->assertSame('stale',SubscriptionRuleLog::sole()->reset_result);
        $this->assertSame('fixture-secret-token',$u->refresh()->token);
    }

    public function test_manual_rotation_during_review_is_not_overwritten_or_charged_a_cooldown(): void
    {
        $rule=$this->rule('node_alive_ip_over_limit','ai_review',8);
        $ai=$this->fakeReview(); $u=$this->user();
        $ai->during=function () use ($u) {
            DB::table('v2_user')->where('id',$u->id)->update(['token'=>'manual-token','uuid'=>'manual-uuid']);
        };
        $this->report($rule,$u);
        $this->assertSame('stale',SubscriptionRuleLog::sole()->reset_result);
        $this->assertSame('manual-token',$u->refresh()->token);
        $this->assertSame('manual-uuid',$u->uuid);
        $this->assertFalse($this->invoke(new SubscriptionRuleService(),'isNodeAliveResetCoolingDown',[$u->id]));
    }

    public function test_rule_disabled_during_review_prevents_rotation(): void
    {
        $rule=$this->rule('node_alive_ip_over_limit','ai_review',8);
        $ai=$this->fakeReview(); $u=$this->user();
        $ai->during=fn () => $rule->update(['enabled'=>0]);
        $this->report($rule,$u);
        $this->assertSame('stale',SubscriptionRuleLog::sole()->reset_result);
        $this->assertSame('fixture-secret-token',$u->refresh()->token);
        $this->assertSame('fixture-secret-uuid',$u->uuid);
    }

    public function test_eight_ips_do_not_trigger_and_unavailable_ai_keeps_strong_case_pending(): void
    {
        $rule=$this->rule('node_alive_ip_over_limit','ai_review',8);
        $ai=$this->fakeReview(); $u=$this->user();
        (new SubscriptionRuleService())->guardNodeAliveIp($this->request(),$u->id,
            [['aliveips'=>array_map(fn ($n) => '10.'.$n.'.0.1',range(1,8))]],8,'v2node',1);
        $this->assertSame(0,SubscriptionRuleLog::count());
        $this->assertSame(0,$ai->calls);
        $ai->fail=true;
        $this->report($rule,$u);
        $this->assertSame('pending',SubscriptionRuleLog::sole()->ai_decision);
        $this->assertNull(SubscriptionRuleLog::sole()->reset_result);
        $this->assertSame('fixture-secret-token',$u->refresh()->token);
        $this->assertSame('fixture-secret-uuid',$u->uuid);
    }

    public function test_admin_save_preserves_the_configured_node_threshold_and_action(): void
    {
        foreach (['audit','no_nodes','ai_review','reset_subscribe'] as $action) {
            $params=$this->invoke(new SubscriptionRuleController(),'normalizeRuleParams',[
                ['type'=>'node_alive_ip_over_limit','condition_value'=>25,'action'=>$action,'enabled'=>1], 'node_alive_ip_over_limit']);
            $this->assertSame(25,$params['condition_value']); $this->assertSame($action,$params['action']);
        }
    }

    public function test_frequency_audit_does_not_block_or_rotate_and_rule_edits_clear_old_blocks(): void
    {
        $rule=$this->rule('pull_frequency','audit'); $u=$this->user();
        foreach(range(1,5) as $i) $this->assertNull((new SubscriptionRuleService())->guardSubscribe($this->request(),$u));
        $this->assertSame('audit',DB::table('v2_subscription_rule_log')->value('action'));
        $rule->update(['action'=>'no_nodes']);
        $this->assertNull((new SubscriptionRuleService())->guardSubscribe($this->request(),$u));
        $this->assertSame(429,(new SubscriptionRuleService())->guardSubscribe($this->request(),$u)->getStatusCode());
        $rule->update(['action'=>'audit']);
        $this->assertNull(SubscriptionRuleService::blockedPullResponseForToken($u->token));
        $this->assertSame('fixture-secret-token',$u->refresh()->token);
    }

    public function test_frequency_config_controls_review_even_for_a_known_client(): void
    {
        config(['v2board.ai_risk_enable'=>true, 'v2board.ai_risk_api_key'=>'fixture-only']);
        app()->instance(AiRiskService::class, $ai = new RepairFixtureAi());
        $u = $this->user();
        $r = $this->request('mihomo.party/v1.8.7 (clash.meta)');
        $r->query->set('flag', 'meta');
        $rule = $this->rule('pull_frequency', 'no_nodes');
        $guard = fn () => (new SubscriptionRuleService())->guardSubscribe($r, $u);
        $this->assertNull($guard());
        $this->assertSame(429, $guard()->getStatusCode());
        $this->assertSame(0, $ai->calls);
        $rule->update(['action'=>'ai_review']);
        $this->assertNull($guard());
        $this->assertNull($guard());
        $this->assertSame(1, $ai->calls);
    }

    public function test_configured_action_is_executed_and_logged_for_each_request_shape(): void
    {
        config(['v2board.ai_risk_enable'=>true, 'v2board.ai_risk_api_key'=>'fixture-only', 'v2board.ai_risk_block_score'=>80]);
        app()->instance(AiRiskService::class, $ai = new RepairFixtureAi());
        $u = $this->user();
        $requests = [
            'direct_ip_host' => $this->request(),
            'head_method_probe' => $this->request('Fixture/1'),
            'ua_browser' => $this->request('Mozilla/5.0'),
            'ua_social' => $this->request('WeChat/1'),
            'header_browser_context' => $this->request('Fixture/1'),
            'flag_ua_mismatch' => $this->request('Shadowrocket/1'),
        ];
        $requests['direct_ip_host']->headers->set('Host', '198.51.100.10');
        $requests['head_method_probe']->setMethod('HEAD');
        $requests['header_browser_context']->headers->set('sec-fetch-mode', 'navigate');
        foreach ($requests as $type => $request) {
            $request->query->set('flag', 'clash');
            $rule = $this->rule($type, 'audit');
            foreach ([
                ['audit', null, null], ['no_nodes', null, 403],
                ['ai_review', 'pending', 503], ['ai_review', 'allow', null],
                ['no_nodes', null, 403], ['ai_review', 'block', 403],
                ['reset_subscribe', null, 403],
            ] as [$action, $verdict, $status]) {
                $case = "$type $action $verdict";
                $rule->update(['action'=>$action]);
                $ai->fail = $verdict === 'pending';
                $ai->reply = $verdict === 'block' ? '{"decision":"block","risk_score":98}' : '{"decision":"allow","risk_score":0}';
                $expectedCalls = $ai->calls + (int)($action === 'ai_review');
                $old = [$u->token, $u->uuid];
                $before = DB::table('v2_subscription_rule_log')->count();
                $response = (new SubscriptionRuleService())->guardSubscribe($request, $u);
                $this->assertSame($status, $response?->getStatusCode(), $case);
                $this->assertSame($expectedCalls, $ai->calls, $case);
                $this->assertSame($before + 1, DB::table('v2_subscription_rule_log')->count(), $case);
                $log = DB::table('v2_subscription_rule_log')->orderByDesc('id')->first();
                $this->assertSame([$type, $action, $verdict], [$log->rule_type, $log->action, $log->ai_decision], $case);
                $u->refresh();
                $this->assertSame($action === 'reset_subscribe', $old[0] !== $u->token, $case);
                $this->assertSame($action === 'reset_subscribe', $old[1] !== $u->uuid, $case);
            }
            $rule->delete();
        }
    }

    public function test_busy_ip_window_never_overwrites_or_resets_and_recovers_after_release(): void
    {
        $u = $this->user();
        $r = $this->request();
        $rule = $this->rule('ip_spread', 'reset_subscribe');
        $key = 'SUB_RULE_IP_SPREAD_' . $u->id . '_' . $u->token;
        $existing = ['198.51.100.8'=>time()];
        Cache::put($key, $existing, 600);
        $lock = Cache::lock('SUB_RULE_WINDOW_LOCK_' . hash('sha256', $key), 10);
        $this->assertTrue($lock->get());
        $guard = fn () => (new SubscriptionRuleService())->guardSubscribe($r, $u);
        try {
            $retry = $guard();
            $this->assertSame(503, $retry->getStatusCode());
            $this->assertSame('1', $retry->headers->get('Retry-After'));
            $rule->update(['action'=>'audit']);
            $this->assertNull($guard());
            $this->assertSame($existing, Cache::get($key));
            $this->assertSame(0, DB::table('v2_subscription_rule_log')->count());
        } finally {
            $lock->release();
        }
        $this->assertNull($guard());
        $this->assertCount(2, Cache::get($key));
        $this->assertSame('audit', DB::table('v2_subscription_rule_log')->sole()->action);
        $this->assertSame('fixture-secret-token', $u->refresh()->token);
        $this->assertSame('fixture-secret-uuid', $u->uuid);
    }

    public function test_shared_ip_deduplicates_users_and_only_new_active_members_exceed_limit(): void
    {
        $r = $this->request();
        $rule = $this->rule('ip_multi_user', 'no_nodes', 2);
        $u = $this->user();
        $key = 'SUB_RULE_IP_USERS_' . md5('198.51.100.9');
        Cache::put($key, [90=>time()-600, 91=>time()+100, 92=>time()-5], 600);
        $service = new SubscriptionRuleService();
        $this->assertNull($service->guardSubscribe($r, $u));
        $this->assertNull($service->guardSubscribe($r, $u));
        $this->assertSame([92, $u->id], array_keys(Cache::get($key)));
        $this->assertSame(403, $service->guardSubscribe($r, $this->user())->getStatusCode());
        $this->assertSame('no_nodes', DB::table('v2_subscription_rule_log')->sole()->action);
        $rule->update(['action'=>'audit']);
        $this->assertNull((new SubscriptionRuleService())->guardSubscribe($r, $u));
        $this->assertSame('audit', DB::table('v2_subscription_rule_log')->orderByDesc('id')->value('action'));
    }

    public function test_audit_aliases_never_invoke_ambiguous_request_ai_or_block(): void
    {
        foreach (['audit','record','notify_admin'] as $action) {
            $rule=$this->rule('ua_browser',$action); $r=$this->request('Mozilla/5.0'); $r->query->set('flag','clash');
            $this->assertNull((new SubscriptionRuleService())->guardSubscribe($r,$this->user())); $rule->delete();
        }
        $this->assertSame(0,DB::table('v2_subscription_rule_log')->whereNotNull('ai_decision')->count());
    }

    public function test_node_limit_is_honored_and_audit_never_rotates_even_above_fifteen_ips(): void
    {
        $rule=$this->rule('node_alive_ip_over_limit','audit',100); $u=$this->user();
        $this->nodeEvidence($rule,$u); $this->assertSame(0,DB::table('v2_subscription_rule_log')->count());
        $rule->update(['condition_value'=>8]); $this->nodeEvidence($rule,$u);
        $this->assertSame('audit',DB::table('v2_subscription_rule_log')->value('action'));
        $this->assertSame('fixture-secret-token',$u->refresh()->token); $this->assertSame('fixture-secret-uuid',$u->uuid);
    }

    public function test_node_no_nodes_only_denies_subscriptions_and_disabled_rule_clears_the_deny(): void
    {
        $rule=$this->rule('node_alive_ip_over_limit','no_nodes',8); $u=$this->user();
        $this->nodeEvidence($rule,$u);
        $this->assertSame('fixture-secret-token',$u->refresh()->token);
        $this->assertSame(403,(new SubscriptionRuleService())->guardSubscribe($this->request(),$u)->getStatusCode());
        $rule->update(['enabled'=>0]);
        $this->assertNull((new SubscriptionRuleService())->guardSubscribe($this->request(),$u));
    }

    public function test_explicit_node_rotation_retains_the_existing_cooldown(): void
    {
        $rule=$this->rule('node_alive_ip_over_limit','reset_subscribe',8); $u=$this->user();
        $this->report($rule,$u); $this->assertNotSame('fixture-secret-token',$u->refresh()->token);
        $before=$u->token; $rule->update(['sort'=>1]); $this->report($rule,$u);
        $this->assertSame($before,$u->refresh()->token);
    }

    public function test_busy_subscription_returns_retry_and_never_resets_node_credentials(): void
    {
        config(['v2board.ai_risk_enable'=>true,'v2board.ai_risk_api_key'=>'fixture-only']);
        $prefix='AI_SUB_REVIEW_SLOT_'.hash('sha256',base_path()).'_';
        $a=Cache::lock($prefix.'0',15); $b=Cache::lock($prefix.'1',15); $a->get(); $b->get();
        try {
            $this->rule('pull_frequency','ai_review'); $u=$this->user();
            $s=new SubscriptionRuleService(); $s->guardSubscribe($this->request(),$u);
            $r=$s->guardSubscribe($this->request(),$u);
            $this->assertSame(503,$r->getStatusCode()); $this->assertSame('5',$r->headers->get('Retry-After'));
            $this->assertStringContainsString('no-store',$r->headers->get('Cache-Control'));
            $node=$this->rule('node_alive_ip_over_limit','ai_review',8); $this->report($node,$u);
            $this->assertSame('fixture-secret-token',$u->refresh()->token);
            $this->assertSame(2,DB::table('v2_subscription_rule_log')->where('ai_decision','pending')->count());
        } finally { $a->release(); $b->release(); }
    }

    public function test_ai_failure_is_not_cached_as_allow_and_policy_changes_do_not_reuse_decisions(): void
    {
        config(['v2board.ai_risk_enable'=>true,'v2board.ai_risk_api_key'=>'fixture-only']);
        $s=new RepairFixtureAi(); $u=$this->user(); $r=$this->request(); $rule=$this->rule('ip_spread','ai_review');
        $s->fail=true; $this->assertSame('pending',$s->reviewSubscriptionRequest($r,$u,$rule,'fixture')['decision']);
        $s->fail=false; $this->assertSame('allow',$s->reviewSubscriptionRequest($r,$u,$rule,'fixture')['decision']);
        $this->assertSame(2,$s->calls);
        $this->assertTrue($s->reviewSubscriptionRequest($r,$u,$rule,'fixture')['cached']);
        $rule->update(['condition_value'=>9]); $s->reviewSubscriptionRequest($r,$u,$rule,'fixture');
        $this->assertSame(3,$s->calls);
        config(['v2board.ai_risk_block_score'=>95]); $s->reviewSubscriptionRequest($r,$u,$rule,'fixture');
        $this->assertSame(4,$s->calls);
    }

    public function test_invalid_ai_json_is_pending_not_a_cached_allow(): void
    {
        config(['v2board.ai_risk_enable'=>true,'v2board.ai_risk_api_key'=>'fixture-only']);
        $s=new RepairFixtureAi(); $s->reply='{}'; $u=$this->user(); $rule=$this->rule('ip_spread','ai_review');
        $this->assertSame('pending',$s->reviewSubscriptionRequest($this->request(),$u,$rule,'fixture')['decision']);
        $s->reply='{"decision":"allow","risk_score":0}';
        $this->assertSame('allow',$s->reviewSubscriptionRequest($this->request(),$u,$rule,'fixture')['decision']);
        $this->assertSame(2,$s->calls);
    }

    public function test_missing_key_when_enabled_is_pending_but_explicitly_disabled_ai_preserves_behavior(): void
    {
        config(['v2board.ai_risk_enable'=>true,'v2board.ai_risk_api_key'=>'']);
        $s=new RepairFixtureAi(); $u=$this->user(); $rule=$this->rule('ip_spread','ai_review');
        $this->assertSame('pending',$s->reviewSubscriptionRequest($this->request(),$u,$rule,'fixture')['decision']);
        config(['v2board.ai_risk_enable'=>false]);
        $this->assertSame('allow',$s->reviewSubscriptionRequest($this->request(),$u,$rule,'fixture')['decision']);
        $this->assertSame(0,$s->calls);
    }

    public function test_response_receipt_is_private_and_does_not_claim_client_delivery_or_unsupported_nodes(): void
    {
        $r=$this->request(); $u=$this->user(); $body='fixture-private-payload';
        SubscriptionResponseAudit::prepare($r,[['type'=>'vless','id'=>12,'host'=>'fixture-private-node']], 'unknown-'.$u->token);
        $record=SubscriptionResponseAudit::receipt($r,$u,response($body));
        $this->assertSame(hash('sha256',$body),$record['response_sha256']);
        $this->assertSame([['type'=>'vless','id'=>12]],$record['eligible_nodes']);
        $this->assertSame('general',$record['client']);
        foreach ([$body,$u->token,$u->uuid,'fixture-private-node'] as $secret) $this->assertStringNotContainsString($secret,json_encode($record));
        foreach ([403,429,503] as $status) $this->assertNull(SubscriptionResponseAudit::receipt($r,$u,response($body,$status)));
        $this->assertNull(SubscriptionResponseAudit::receipt($r,$u,response('')));
        $r->setMethod('HEAD'); $this->assertNull(SubscriptionResponseAudit::receipt($r,$u,response($body)));
    }

    public function test_rule_logs_redact_tokens_uuid_and_referer_credentials(): void
    {
        $this->rule('ua_cli_fetch','audit'); $u=$this->user(); $r=$this->request('curl '.$u->token.' '.$u->uuid);
        $r->headers->set('Referer','https://fixture.example/path?token=other-secret&key=another-secret');
        (new SubscriptionRuleService())->guardSubscribe($r,$u);
        $log=(array)DB::table('v2_subscription_rule_log')->first();
        foreach ([$u->token,$u->uuid,'other-secret','another-secret'] as $secret) $this->assertStringNotContainsString($secret,json_encode($log));
        $this->assertSame('https://fixture.example',$log['referer']);
    }
}

class RepairFixtureAi extends AiRiskService
{
    public array $payload=[];
    public ?\Closure $during=null;
    public bool $fail=false;
    public int $calls=0;
    public string $reply='{"decision":"allow","risk_score":0,"reason":"fixture"}';
    protected function callModel(array $config,array $messages,$timeout,$maxTokens)
    {
        $this->calls++;
        $this->payload=json_decode($messages[1]['content'],true);
        if ($this->during) ($this->during)();
        if ($this->fail) throw new \RuntimeException('fixture-upstream-secret');
        return $this->reply;
    }
}
