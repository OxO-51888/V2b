<?php

namespace Tests\Unit;

use App\Http\Controllers\V1\Admin\SubscriptionRuleController;
use App\Models\SubscriptionRule;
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
        foreach ([240,120] as $offset) $this->invoke($s,'advanceNodeAliveState',[$rule->id,$u->id,$e['network_groups'],time()-$offset]);
        $s->guardNodeAliveIp($this->request('Go-http-client/1.1'),$u->id,$data,16,'v2node',1);
        return $data;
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
        $this->nodeEvidence($rule,$u); $this->assertNotSame('fixture-secret-token',$u->refresh()->token);
        $before=$u->token; $rule->update(['sort'=>1]); $this->nodeEvidence($rule,$u);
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
            $node=$this->rule('node_alive_ip_over_limit','ai_review',8); $this->nodeEvidence($node,$u);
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
    public bool $fail=false;
    public int $calls=0;
    public string $reply='{"decision":"allow","risk_score":0,"reason":"fixture"}';
    protected function callModel(array $config,array $messages,$timeout,$maxTokens)
    {
        $this->calls++;
        if ($this->fail) throw new \RuntimeException('fixture-upstream-secret');
        return $this->reply;
    }
}
