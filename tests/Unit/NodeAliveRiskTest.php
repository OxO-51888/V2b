<?php

namespace Tests\Unit;

use App\Models\SubscriptionRule;
use App\Services\AiRiskService;
use App\Services\SubscriptionRuleService;
use Illuminate\Support\Facades\Cache;
use ReflectionMethod;
use Tests\TestCase;

class NodeAliveRiskTest extends TestCase
{
    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    public function test_mobile_carrier_addresses_share_one_network_group(): void
    {
        $evidence = $this->invoke(
            new SubscriptionRuleService(),
            'buildNodeAliveEvidence',
            [[
                'node-a' => [
                    'aliveips' => [
                        '223.104.68.1_1',
                        '223.104.77.2_2',
                        '223.104.79.3_3',
                        '223.104.86.4_4',
                        '223.104.68.5_5',
                        '223.104.77.6_6',
                        '223.104.79.7_7',
                        '223.104.86.8_8',
                        '223.104.68.9_9',
                    ],
                ],
            ]]
        );

        $this->assertSame(9, $evidence['ip_count']);
        $this->assertSame(1, $evidence['network_group_count']);
        $this->assertSame(['223.104.0.0/16'], $evidence['network_groups']);
    }

    public function test_ipv6_addresses_are_grouped_by_64_bit_prefix(): void
    {
        $evidence = $this->invoke(
            new SubscriptionRuleService(),
            'buildNodeAliveEvidence',
            [[
                'node-a' => [
                    'aliveips' => [
                        '2001:db8:1234:5678::1_1',
                        '2001:db8:1234:5678::2_2',
                        '2001:db8:1234:5679::1_3',
                    ],
                ],
            ]]
        );

        $this->assertSame(3, $evidence['ip_count']);
        $this->assertSame(2, $evidence['network_group_count']);
    }

    public function test_full_five_minutes_not_three_calendar_buckets(): void
    {
        $service = new SubscriptionRuleService();
        $check = fn ($t) => $this->invoke($service, 'advanceNodeAliveState', [71001, 81001, ['a','b','c'], $t]);
        foreach ([119,120,240,359,418] as $t) {
            $state = $check($t);
            $this->assertSame($t - 119, $state['duration_seconds']);
            $this->assertSame(0, $state['stable_network_group_count']);
        }
        $this->assertSame(3, $check(419)['stable_network_group_count']);
        $this->assertSame(300, $check(419)['duration_seconds']);
    }

    public function test_recovery_or_a_gap_breaks_the_streak(): void
    {
        $service = new SubscriptionRuleService();
        $check = fn ($t, $g = ['a','b','c']) => $this->invoke($service, 'advanceNodeAliveState', [71002, 81002, $g, $t]);
        $check(1200);
        $this->assertSame(120, $check(1320)['duration_seconds']);
        $this->assertSame(0, $check(1441)['duration_seconds']);
        $this->assertNull($check(1442, []));
        $this->assertSame(0, $check(1443)['duration_seconds']);
        $this->assertNull($check(1444, ['a','b']));
        $this->assertSame(0, $check(1445)['duration_seconds']);
    }

    public function test_network_groups_must_persist_across_every_report(): void
    {
        $service = new SubscriptionRuleService();
        $check = fn ($t, $g) => $this->invoke($service, 'advanceNodeAliveState', [71003, 81003, $g, $t]);
        $check(0, ['a','b','c','d']);
        $check(100, ['a','b','d']);
        $check(200, ['a','b','c']);
        $state = $check(300, ['a','b','c','d']);
        $this->assertSame(2, $state['stable_network_group_count']);
        $this->assertSame(100, $state['duration_seconds']);
        $check(400, ['a','b','c']);
        $this->assertSame(300, $check(500, ['a','b','c'])['duration_seconds']);
    }

    public function test_node_reset_requires_block_and_score_together(): void
    {
        $service = new AiRiskService();
        foreach ([['allow',100,90,false],['allow',90,90,false],['block',89,90,false],
                  ['block',94,95,false],['block',90,90,true]] as [$decision,$score,$threshold,$blocked]) {
            $reply = json_encode(['decision'=>$decision,'risk_score'=>$score]);
            $result = $this->invoke($service, 'parseDecision', [$reply, $threshold, true]);
            $this->assertSame($blocked, $result['block']);
            $this->assertSame($blocked ? 'block' : 'allow', $result['decision']);
        }
    }

    public function test_node_alive_ai_threshold_is_never_lower_than_90(): void
    {
        $rule = new SubscriptionRule();
        $rule->type = 'node_alive_ip_over_limit';

        $score = $this->invoke(
            new AiRiskService(),
            'blockScoreForRule',
            [['ai_risk_block_score' => 80], $rule]
        );

        $this->assertSame(90, $score);
    }

    public function test_ai_block_below_threshold_is_allowed(): void
    {
        $decision = $this->invoke(
            new AiRiskService(),
            'parseDecision',
            ['{"decision":"block","risk_score":85,"reason":"风险偏高"}', 90]
        );

        $this->assertFalse($decision['block']);
        $this->assertSame('allow', $decision['decision']);
        $this->assertSame(85, $decision['risk_score']);
    }

    public function test_historical_72_score_block_is_allowed(): void
    {
        $decision = $this->invoke(
            new AiRiskService(),
            'parseDecision',
            ['{"decision":"block","risk_score":72,"reason":"网络地址变化"}', 90]
        );

        $this->assertFalse($decision['block']);
        $this->assertSame('allow', $decision['decision']);
        $this->assertSame(72, $decision['risk_score']);
    }

    public function test_ai_block_at_threshold_is_enforced(): void
    {
        $decision = $this->invoke(
            new AiRiskService(),
            'parseDecision',
            ['{"decision":"block","risk_score":90,"reason":"多网络持续异常"}', 90]
        );

        $this->assertTrue($decision['block']);
        $this->assertSame('block', $decision['decision']);
    }

    public function test_reset_cooldown_can_only_be_acquired_once(): void
    {
        $service = new SubscriptionRuleService();

        $this->assertTrue($this->invoke($service, 'acquireNodeAliveResetCooldown', [81004]));
        $this->assertFalse($this->invoke($service, 'acquireNodeAliveResetCooldown', [81004]));
        $this->assertTrue($this->invoke($service, 'isNodeAliveResetCoolingDown', [81004]));
    }

    private function invoke($object, $method, array $arguments = [])
    {
        $reflection = new ReflectionMethod($object, $method);
        return $reflection->invokeArgs($object, $arguments);
    }
}
