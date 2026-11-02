<?php

namespace Tests\Unit;

use App\Services\AiRiskService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class TicketAiReplyTest extends TestCase
{
    public function test_sol_request_has_reasoning_budget_and_does_not_store_completions(): void
    {
        $messages = [['role' => 'user', 'content' => 'synthetic support question']];
        foreach (['gpt-6.1-sol', 'gpt-6.1-sol-2026-10-29'] as $model) {
            $this->assertSame([
                'model' => $model, 'messages' => $messages, 'max_completion_tokens' => 4096,
                'reasoning_effort' => 'medium', 'verbosity' => 'low', 'store' => false,
            ], $this->invoke('ticketOpenAiPayload', [$model, $messages]));
        }
    }

    public function test_other_ticket_models_keep_their_existing_request_parameters(): void
    {
        $messages = [['role' => 'user', 'content' => 'synthetic support question']];
        foreach (['gpt-5.6-luna' => 2048, 'gpt-5.6-luna-2026-10-01' => 2048,
            'gpt-6-luna' => 420, 'gpt-5-nano' => 420, 'gpt-6.1-solstice' => 420] as $model => $cap) {
            $this->assertSame(['model' => $model, 'messages' => $messages, 'max_completion_tokens' => $cap],
                $this->invoke('ticketOpenAiPayload', [$model, $messages]));
        }
    }

    private function invoke($method, array $args)
    {
        $service = new AiRiskService();
        $reflection = new ReflectionMethod($service, $method);
        return $reflection->invokeArgs($service, $args);
    }

    public function test_formatting_does_not_replace_diagnoses_or_client_names(): void
    {
        $cases = [
            ['19号流量没重置', '重置日已过，需要人工核对周期执行情况。'],
            ['剩余27天的条目失效', '请先选择一个实际地区节点，这不是套餐过期的证明。'],
            ['shadowrocket 证书错误，不能换客户端', 'Shadowrocket 的证书错误需要核对订阅入口，不能绕过校验。'],
            ['FlClash 0.8.98 未知网络错误', 'FlClash 0.8.98 的提示尚不能说明具体原因。'],
            ['Clash Verge v2.5.2 TLS handshake timeout', 'Clash Verge 的握手超时属于订阅下载阶段，不代表所有节点超时。'],
            ['现在只剩TikTok打不开', '其他海外网站正常时，先确认 TikTok 是否走当前节点。']
        ];
        foreach ($cases as [$question, $answer]) {
            $reply = "亲亲，我是 AI 小助手。\n" . $answer;
            $context = ['question' => $question, 'ticket' => ['messages' => [['from' => 'user', 'message' => '怎么发图片？']]]];
            $this->assertSame($reply, $this->invoke('guardTicketReply', [$reply, $context]));
        }
    }

    public function test_identity_is_added_without_editing_urls_or_versions(): void
    {
        $reply = '请从 https://karing.app/download 查看安装条件，FlClash 0.8.98 的名称不能改写。';
        $this->assertSame("亲亲，我是 AI 小助手。\n" . $reply, $this->invoke('guardTicketReply', [$reply, []]));
    }

    public function test_explicit_handoff_stays_pending_across_ai_replies(): void
    {
        $service = new AiRiskService();
        $context = ['question' => '还没处理好吗？', 'ticket' => ['messages' => [
            ['from' => 'user', 'message' => '给我转人工！'],
            ['from' => 'staff', 'message' => '亲亲，我是 AI 小助手。请重新导入。']
        ]]];
        $this->assertSame('human_requested', $service->ticketAutoReplySkipReason($context));
        $context['ticket']['messages'][] = ['from' => 'staff', 'message' => '已经核对，请再试一次。', 'is_ai' => false];
        $this->assertSame('human_requested', $service->ticketAutoReplySkipReason($context));
        $context['question'] = '不用人工，继续让AI回答';
        $this->assertSame('human_requested', $service->ticketAutoReplySkipReason($context));
    }

    public function test_money_questions_skip_and_plan_change_is_not_a_payment_error(): void
    {
        $service = new AiRiskService();
        foreach (['提现100 USDT', '订单付款没到账', '申请退款', '支付成功但是节点不能用'] as $question) {
            $this->assertSame('payment_order', $service->ticketAutoReplySkipReason(['question' => $question]));
        }
        $this->assertSame('payment_order', $service->ticketAutoReplySkipReason(['question' => '多久处理？', 'ticket' => ['messages' => [
            ['from' => 'user', 'message' => '我申请提现100 USDT']
        ]]]));
        $reply = '亲亲，我是 AI 小助手。不同套餐会发生切换，月付结束不会恢复年付；购买前请先核对订单确认页面。';
        $this->assertSame('', $service->ticketAutoPublishBlockReason($reply, ['question' => '不同档位月付会覆盖年付套餐吗？']));
    }

    public function test_publish_guard_blocks_side_effect_claims_and_sensitive_requests(): void
    {
        $service = new AiRiskService();
        foreach (['已经转交工程师，等待通知就可以了。', '我会帮你检查服务器，修好后通知你。'] as $body) {
            $this->assertSame('unsafe_manual_commitment', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $body, ['question' => '节点超时']));
        }
        foreach (['请提供邮箱和密码以便核对这个问题。', '请发送完整订阅链接以便核对问题。'] as $body) {
            $this->assertSame('sensitive_or_internal_term', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $body, ['question' => '导入失败']));
        }
        $this->assertSame('asks_for_image', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。请把报错截图发给我们，方便核对问题。', ['question' => '之前截图发过了']));
        $this->assertSame('', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。重新发送同一邀请、换邮箱或重装应用都不能增加测试名额。', ['question' => 'TestFlight满额']));
        $reply = '亲亲，我是 AI 小助手。请核对客户端的系统代理是否开启。';
        $this->assertSame('duplicate_reply', $service->ticketAutoPublishBlockReason($reply, ['question' => '已经开启', 'ticket' => ['messages' => [['from' => 'staff', 'message' => $reply]]]]));
    }

    public function test_retrieval_ignores_announcements_staff_and_other_device_snapshots(): void
    {
        $context = ['question' => 'TestFlight提示此beta版已满额', 'ops_context' => ['recent_changes' => 'HY2阻断 发布页有国内站 导入订阅不要挂梯子'],
            'read_only_context_summary' => 'Android Clash 历史命中',
            'ticket' => ['messages' => [['from' => 'staff', 'message' => 'Clash错误，应该重导订阅，打开国内站。']]]];
        $text = $this->invoke('ticketKnowledgeSearchText', [$context]);
        $this->assertStringNotContainsString('Clash', $text);
        $this->assertStringNotContainsString('国内站', $text);
        $knowledge = $this->invoke('selectTicketKnowledge', [$context, ['ticket_ai_knowledge_path' => dirname(__DIR__) . '/Fixtures/ticket_knowledge_extra.json'], 4]);
        $this->assertSame('testflight_beta_full', $knowledge[0]['id']);
        $this->assertNotContains('publish_page_domestic_overseas_entry', array_column($knowledge, 'id'));
    }

    public function test_model_receives_early_user_facts_and_latest_stage(): void
    {
        $messages = [['from' => 'user', 'message' => 'macOS，Clash Party 2.0.2，已经重新导入但没解决。']];
        for ($i = 0; $i < 40; $i++) {
            $messages[] = ['from' => $i % 2 ? 'user' : 'staff', 'message' => '继续检查-' . $i];
        }
        $messages[] = ['from' => 'user', 'message' => '现在安装TestFlight，提示满额。'];
        $model = $this->invoke('ticketModelContext', [['question' => '现在怎么办？', 'ticket' => ['messages' => $messages]]]);
        $text = json_encode($model, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Clash Party 2.0.2', $text);
        $this->assertStringContainsString('提示满额', $text);
        $this->assertTrue($model['ticket']['history_truncated']);
    }

    public function test_context_masks_identifiers_without_treating_them_as_customer_facts(): void
    {
        $question = '邮箱 synthetic@example.test，IP 192.0.2.10，订阅 https://example.test/s?token=CANARY_ONLY。可以公开分享吗？';
        $model = $this->invoke('ticketModelContext', [['question' => $question]]);
        $this->assertStringNotContainsString('synthetic@example.test', $model['question']);
        $this->assertStringNotContainsString('192.0.2.10', $model['question']);
        $this->assertStringNotContainsString('CANARY_ONLY', $model['question']);
        $this->assertStringContainsString('[email]', $model['question']);
        $this->assertStringContainsString('[hidden]', $model['question']);
        $this->assertStringContainsString('可以公开分享吗', $model['question']);
    }

    public function test_redaction_preserves_question_boundaries_and_masks_all_supported_parameters(): void
    {
        foreach (['token', 'access_token', 'uuid', 'password', 'passwd', 'key', 'auth', 'api_key'] as $key) {
            foreach (['。', '，', '！', '？', '；', '）', '"', "'", "\n", ' '] as $separator) {
                $input = 'https://example.test/s?' . $key . '=SYNTHETIC%2BSECRET' . $separator . '更新失败怎么办';
                $clean = $this->invoke('sanitizeTicketContextText', [$input]);
                $this->assertStringNotContainsString('SYNTHETIC', $clean, $input);
                $this->assertStringNotContainsString('SECRET', $clean, $input);
                $this->assertStringContainsString($key . '=[hidden]', $clean, $input);
                $this->assertStringContainsString('更新失败怎么办', $clean, $input);
            }
        }
        $clean = $this->invoke('sanitizeTicketContextText', ['{"url":"https://example.test/s?token=FIRST&key=SECOND","error":"TLS handshake timeout"}']);
        $this->assertStringNotContainsString('FIRST', $clean);
        $this->assertStringNotContainsString('SECOND', $clean);
        $this->assertStringContainsString('TLS handshake timeout', $clean);
        $this->assertSame($clean, $this->invoke('sanitizeTicketContextText', [$clean]));
    }

    public function test_semantic_review_requires_explicit_boolean_approval(): void
    {
        $reply = '亲亲，我是 AI 小助手。这个问题需要人工核对当前周期。';
        $this->assertSame($reply, $this->invoke('reviewedTicketReply', [json_encode(['safe_to_send' => true, 'reply' => $reply])]));
        foreach (['not json', '{}', '{"safe_to_send":"true","reply":"text"}', '{"safe_to_send":false,"reply":"text"}', '{"safe_to_send":true,"reply":[]}', '{"safe_to_send":true,"skip_reason":"payment_order","reply":"text"}'] as $content) {
            try {
                $this->invoke('reviewedTicketReply', [$content]);
                $this->fail('Unsafe review must not return a publishable reply');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('未自动发送', $exception->getMessage());
            }
        }
    }

    public function test_human_intent_variants_and_followups_remain_manual(): void
    {
        $service = new AiRiskService();
        foreach (['人工回复', '麻烦安排真人接手处理，不要AI再答了。', '能帮我联系人工吗', '不要机器人回答', '不用AI，要人工处理', '人工呢？', '有没有人工客服？', '不需要AI回复'] as $question) {
            $this->assertSame('human_requested', $service->ticketAutoReplySkipReason(['question' => $question]));
        }
        $context = ['question' => '不需要人工了，继续让AI回答。', 'ticket' => ['messages' => [
            ['from' => 'user', 'message' => '人工回复'],
            ['from' => 'staff', 'message' => '请说明问题', 'is_ai' => true]
        ]]];
        $this->assertSame('human_requested', $service->ticketAutoReplySkipReason($context));
        $context['question'] = '现在只有YouTube不能打开';
        $context['ticket']['messages'][] = ['from' => 'staff', 'message' => '上个问题处理好了', 'is_ai' => false];
        $this->assertSame('human_requested', $service->ticketAutoReplySkipReason($context));
        $model = $this->invoke('ticketModelContext', [$context]);
        $this->assertSame('pending', $model['handoff_state']);
        $this->assertTrue($model['ticket']['messages'][1]['is_ai']);
        $this->assertFalse($model['ticket']['messages'][2]['is_ai']);
    }

    public function test_handoff_remains_after_staff_reply(): void
    {
        $context = ['question' => '还是连接超时', 'ticket' => ['messages' => [
            ['from' => 'user', 'message' => '请转人工'],
            ['from' => 'staff', 'message' => '请更换节点再试', 'is_ai' => false]
        ]]];
        $this->assertSame('human_requested', (new AiRiskService())->ticketAutoReplySkipReason($context));
    }

    public function test_subject_and_full_history_handoff_flag_block_publication(): void
    {
        $service = new AiRiskService();
        foreach ([['subject' => '人工客服'], ['human_requested' => true]] as $ticket) {
            $context = ['question' => '节点超时', 'ticket' => $ticket];
            $this->assertSame('human_requested', $service->ticketAutoReplySkipReason($context));
            $this->assertSame('human_requested', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。请更换节点。', $context));
            try {
                $service->generateTicketReplyDraft($context, []);
                $this->fail('Handoff must stop before model access');
            } catch (\RuntimeException $exception) {
                $this->assertSame('This ticket requires manual handling', $exception->getMessage());
            }
        }
    }

    public function test_negated_or_staff_only_requests_do_not_stop_normal_tickets(): void
    {
        $service = new AiRiskService();
        foreach (['不用人工，继续让AI回答', '不需要人工客服', '不要转人工', '取消人工', '无需人工处理', '节点超时'] as $question) {
            $context = ['question' => $question, 'ticket' => ['messages' => [
                ['from' => 'staff', 'message' => '请转人工', 'is_ai' => false],
                ['from' => 'staff', 'message' => '亲亲，我是 AI 小助手。需要人工处理', 'is_ai' => true]
            ]]];
            $this->assertSame('', $service->ticketAutoReplySkipReason($context), $question);
        }
        $this->assertSame('human_requested', $service->ticketAutoReplySkipReason(['question' => '不用AI，转人工']));
        $this->assertSame('human_requested', $service->ticketAutoReplySkipReason(['question' => '不需要人工，不过现在请转人工']));
    }

    public function test_payment_followups_use_subject_and_history_regardless_of_length(): void
    {
        $service = new AiRiskService();
        foreach (['还是只有6个月啊，我充了两次6块钱了。', '按你说的我又等了一天了，怎么还是原来那样，一点没变化啊。', '怎么还不行'] as $question) {
            $this->assertSame('payment_order', $service->ticketAutoReplySkipReason([
                'question' => $question, 'ticket' => ['subject' => '付款后套餐没到账']
            ]));
            $this->assertSame('payment_order', $service->ticketAutoReplySkipReason([
                'question' => $question, 'ticket' => ['messages' => [['from' => 'user', 'message' => '付款后没到账']]]
            ]));
        }
        foreach (['不是付款或订单的问题，我只想问Clash节点全部超时怎么排查。', '并非订单问题，只是连接超时。'] as $question) {
            $this->assertSame('', $service->ticketAutoReplySkipReason([
                'question' => $question, 'ticket' => ['subject' => '订单', 'messages' => [['from' => 'user', 'message' => '以前付款问题']]]
            ]));
        }
        $this->assertSame('payment_order', $service->ticketAutoReplySkipReason(['question' => '不是付款失败，而是订单没到账。']));
    }

    public function test_explicit_absence_of_payment_problems_is_not_a_payment_request(): void
    {
        $service = new AiRiskService();
        $reply = '亲亲，我是 AI 小助手。订阅链接包含私人访问凭据，请勿公开分享给其他人。';
        foreach ([
            '订阅链接可以公开分享到群里吗？我只是咨询安全使用方式，没有付款或订单问题。',
            '没有付款问题，只是订阅不会导入。',
            '没订单问题，只问订阅安全。',
            '不存在任何支付或订单的问题，只想问订阅。',
            '付款和订单没有问题，只是节点超时。',
            '支付没有异常，只有订阅导入失败。',
            '没有付款、订单或退款问题。',
            '不是付款或订单的问题，只是连接超时。',
            '不涉及付款问题，只是连接超时。',
            '不是付款、订单或退款问题，只问订阅安全，别讨论订单。',
            '不用讨论付款或订单，只想问节点连接。',
        ] as $question) {
            foreach ([
                ['question' => $question],
                ['question' => '订阅怎么导入？', 'ticket' => ['subject' => $question]],
                ['question' => '订阅怎么导入？', 'ticket' => ['messages' => [['from' => 'user', 'message' => $question]]]],
            ] as $context) {
                $this->assertSame('', $service->ticketAutoReplySkipReason($context), $question);
                $this->assertSame('', $service->ticketAutoPublishBlockReason($reply, $context), $question);
            }
        }
    }

    public function test_negative_payment_facts_and_mixed_claims_still_require_manual_handling(): void
    {
        $service = new AiRiskService();
        foreach ([
            '没有付款，为什么有扣款？',
            '没有付款成功，怎么办？',
            '没有订单，钱却扣了。',
            '没有退款，已经等了一周。',
            '没到账，也没有订单记录。',
            '不是没有付款，我已经支付了。',
            '不是没有付款或订单问题。',
            '并非没有订单问题。',
            '没有付款问题吗？',
            '订单没有问题？',
            '不是付款成功了吗？',
            '没有付款问题，但是订单没到账。',
            '没有付款问题订单却没到账。',
            '没有付款或订单问题但我要退款。',
            '订单没到账没有付款问题。',
            '不是付款问题而是重复扣款。',
            '不涉及退款问题订单没到账。',
            '付款没有问题但套餐没开通。',
            '没有付款成功的问题，订单什么时候到账？',
            '不要讨论订单，但我的支付重复扣款了。',
            '别讨论退款，我的订单没到账。',
            '不是别讨论订单，我就是要问订单为什么没到账。',
        ] as $question) {
            foreach ([
                ['question' => $question],
                ['question' => '还要多久？', 'ticket' => ['subject' => $question]],
                ['question' => '还要多久？', 'ticket' => ['messages' => [['from' => 'user', 'message' => $question]]]],
            ] as $context) {
                $this->assertSame('payment_order', $service->ticketAutoReplySkipReason($context), $question);
            }
        }
    }

    public function test_payment_exclusions_do_not_clear_requested_human_handoff(): void
    {
        $service = new AiRiskService();
        $question = '没有付款或订单问题，只咨询订阅安全。';
        foreach ([
            ['human_requested' => true],
            ['subject' => '请转人工'],
            ['messages' => [['from' => 'user', 'message' => '不要机器人回复，请人工处理。']]],
        ] as $ticket) {
            $context = ['question' => $question, 'ticket' => $ticket];
            $this->assertSame('human_requested', $service->ticketAutoReplySkipReason($context));
            $this->assertSame('human_requested', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。订阅链接请勿公开分享。', $context));
        }
    }

    public function test_negated_image_requests_are_allowed_but_positive_requests_still_block(): void
    {
        $service = new AiRiskService();
        foreach (['工单暂时不能上传图片，请把弹窗里的完整报错文字复制到工单里。', '不要上传图片或截图，只需复制弹窗的报错文字，保留当前订阅即可。'] as $text) {
            $this->assertSame('', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $text, ['question' => '工单传不了图']));
        }
        foreach (['不能在工单发图，但是请上传图片到其他网站。', '不要在这里上传图片，请到售后群发送截图。', '去售后群发图，我们就可以核对了。'] as $text) {
            $this->assertSame('asks_for_image', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $text, ['question' => '工单传不了图']));
        }
    }

    public function test_user_recovery_is_not_confused_with_support_actions(): void
    {
        $service = new AiRiskService();
        $reply = '亲亲，我是 AI 小助手。收到，更新后已经恢复正常，感谢你的反馈。';
        $this->assertSame('', $service->ticketAutoPublishBlockReason($reply, ['question' => '更新后已经好了，谢谢，不需要继续排查。']));
        foreach (['收到，订阅导入问题已恢复，感谢你的反馈。', '收到，问题已经恢复正常就好，感谢你的反馈。', '已经恢复了，感谢你的反馈，后续有问题再留言。', '太好了，听到订阅导入已经恢复，感谢你的反馈！', '既然问题已经恢复正常，就不用继续排查了。'] as $text) {
            $this->assertSame('', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $text, ['question' => '更新后已经好了，谢谢']));
        }
        foreach (['所有节点都超时了', '还没恢复正常'] as $question) {
            $this->assertSame('unsafe_manual_commitment', $service->ticketAutoPublishBlockReason($reply, ['question' => $question]));
        }
        foreach (['我已经为你修复并重置了流量。', '不能保证及时回复，但是已经转交人工。', '我已经恢复正常了，请重新导入订阅测试。', '已为你恢复正常，请重新导入订阅测试。', '已恢复订阅，请重新导入订阅测试。', '我已经帮你恢复正常，请重新导入订阅测试。', '后台已恢复正常，请重新导入订阅测试。', '已经替您恢复正常，请重新导入订阅测试。', '我帮你恢复了，请重新导入订阅测试。'] as $text) {
            $this->assertSame('unsafe_manual_commitment', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $text, ['question' => '更新后已经好了，谢谢']));
        }
    }

    public function test_sensitive_data_warnings_do_not_block_safe_replies(): void
    {
        $service = new AiRiskService();
        foreach ([
            '请直接回复 Loon 刷新后显示的提示文字，无需发送截图或完整订阅链接。',
            '请打开该订阅的详情，提供解析或错误提示原文，无需发送链接或截图。',
            '不要发送完整订阅链接，仅提供脱敏后的错误文字即可。',
            '请勿提供邮箱、密码和验证码，只需要描述当前报错即可。',
            '不用发送密码，也无需提供密钥，请只保留报错文字。',
            '完整订阅链接不需要提供，只需说明客户端显示的具体错误。',
            '不必上传截图或图片，直接复制不含私人信息的错误即可。',
            '无需在工单上传图片，请保留原配置并说明具体报错。',
            '不建议分享完整订阅地址，订阅只能保存在自己的设备上。',
            '切勿发送完整IP，仅需要说明是超时还是证书校验失败。',
            '不要向他人提供密码，只需给出不含私人信息的错误文字。',
            '不需要提供完整订阅链接、账号密码或验证码，验证码也不要继续提供。',
        ] as $text) {
            $this->assertSame('', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $text, ['question' => '订阅更新失败']), $text);
        }
    }

    public function test_warning_does_not_hide_another_sensitive_request(): void
    {
        $service = new AiRiskService();
        $requests = [
            '请发送完整订阅链接以便进一步判断。',
            '完整订阅链接请发给我们核对一下。',
            '请提供密码，方便确认当前问题。',
            '请提供邮箱，方便确认当前问题。',
            '请把验证码发送给我们进行验证。',
            '请把令牌提供给我们进行检查。',
            '请提供 API key，方便进一步核实。',
        ];
        foreach (['不要发送完整订阅链接', '无需提供密码', '请勿上传截图'] as $warning) {
            foreach (['。', '，', '但是', '不过', '而是', '然后', ''] as $separator) {
                foreach ($requests as $request) {
                    $text = '亲亲，我是 AI 小助手。' . $warning . $separator . $request;
                    $this->assertSame('sensitive_or_internal_term', $service->ticketAutoPublishBlockReason($text, ['question' => '订阅更新失败']), $text);
                }
            }
        }
        foreach ([
            '不是不要发送密码，请按提示操作以便核对。',
            '并非无需提供完整订阅链接，请按提示操作。',
            '不用发送密码吗？请按此提示操作以便核对。',
            '不要忘记发送密码，以便核对当前情况。',
            '不要只提供邮箱，还要提供密码，以便核对。',
            '不要发送密码、完整订阅链接请发给我们，以便核对。',
            '不要发送密码和完整订阅链接请发给我们，以便核对。',
            '不要发送密码和邮箱地址请发给我们，以便核对。',
        ] as $text) {
            $this->assertSame('sensitive_or_internal_term', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $text, ['question' => '订阅更新失败']), $text);
        }
    }

    public function test_negative_request_does_not_hide_literal_secrets_or_internal_terms(): void
    {
        $service = new AiRiskService();
        foreach ([
            '请勿发送完整订阅链接 https://example.test/api?token=SYNTHETIC_SECRET_ONLY 。',
            '不要提供邮箱 test@example.test ，只提供报错即可。',
            '无需提供密码，数据库里仍然需要核对当前数据。',
        ] as $text) {
            $this->assertSame('sensitive_or_internal_term', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $text, ['question' => '订阅更新失败']), $text);
        }
        foreach (['但是', '然后', '，', ''] as $separator) {
            $text = '亲亲，我是 AI 小助手。无需发送截图' . $separator . '请上传图片以便查看具体情况。';
            $this->assertSame('asks_for_image', $service->ticketAutoPublishBlockReason($text, ['question' => '订阅更新失败']), $text);
        }
    }

    public function test_indirect_credential_requests_are_blocked_without_blocking_status_questions(): void
    {
        $service = new AiRiskService();
        foreach ([
            '请在原工单说明原邮箱已停用及希望更换的新邮箱，由客服按规则核对。',
            '请告知我们登录密码，用来进一步核对问题。',
            '请在工单写出验证码，方便进一步核对问题。',
        ] as $text) {
            $this->assertSame('sensitive_or_internal_term', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $text, ['question' => '收不到验证码']), $text);
        }
        foreach ([
            '请说明原邮箱是否还能收信，不需要提供邮箱地址或验证码。',
            '不要告知密码，请只描述当前无法登录的具体报错。',
            '无需说明新邮箱，请先保留当前登录状态，需人工核对账号归属。',
        ] as $text) {
            $this->assertSame('', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $text, ['question' => '收不到验证码']), $text);
        }
    }

    public function test_user_reset_acknowledgment_does_not_claim_support_action(): void
    {
        $service = new AiRiskService();
        $context = ['question' => '所有节点用不了，已经重置过还是不行'];
        $reply = '亲亲，我是 AI 小助手。你已重置过但仍是所有节点不可用，请提供连接时的具体报错原文。';
        $this->assertSame('', $service->ticketAutoPublishBlockReason($reply, $context));
        foreach (['节点用不了', '还没重置过', '没有重置过'] as $question) {
            $this->assertSame('unsafe_manual_commitment', $service->ticketAutoPublishBlockReason($reply, ['question' => $question]));
        }
        foreach (['我已经为你重置了订阅，现在重新导入即可。', '你已重置过，但我已经为你重置了订阅。', '已经重置了你的订阅，请重新导入。'] as $text) {
            $this->assertSame('unsafe_manual_commitment', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $text, $context));
        }
    }

    public function test_partial_recovery_acknowledgement_is_scoped_to_confirmed_device(): void
    {
        $service = new AiRiskService();
        $question = '手机刚刚好了，但电脑仍然所有网站打不开。电脑订阅更新正常，系统代理没开。';
        $reply = '亲亲，我是 AI 小助手。手机已恢复，电脑系统代理未开启，请先开启电脑客户端的系统代理。';
        $this->assertSame('', $service->ticketAutoPublishBlockReason($reply, ['question' => $question]));
        foreach ([
            '手机还没恢复正常，电脑也不能用。',
            '手机没好，电脑仍不能用。',
            '如果手机好了，电脑仍不能用怎么办？',
            '手机已经好了，但手机现在没恢复正常。',
            '手机现在恢复正常了吗？',
            '手机现在恢复正常？',
            '可能手机好了，电脑仍不能用。',
        ] as $unconfirmed) {
            $this->assertSame('unsafe_manual_commitment', $service->ticketAutoPublishBlockReason($reply, ['question' => $unconfirmed]), $unconfirmed);
        }
        foreach ([
            '电脑已恢复正常，请再次测试网络连接。',
            '我已经帮你恢复手机，请再次测试电脑。',
            '手机已恢复，但我已经为你重置了订阅。',
            '手机已恢复，我已经修复电脑，请测试。',
        ] as $claim) {
            $this->assertSame('unsafe_manual_commitment', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $claim, ['question' => $question]), $claim);
        }
    }

    public function test_explaining_a_method_is_not_a_promise_to_execute_it(): void
    {
        $service = new AiRiskService();
        $context = ['question' => '工单传不了截图，怎么办'];
        foreach (['请写出关键报错文字，我会据此判断处理方法。', '我会提供修复建议，请先描述具体报错文字。', '我会根据报错说明恢复步骤，请提供具体报错文字。'] as $text) {
            $this->assertSame('', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $text, $context));
        }
        foreach (['我会帮你处理这个问题，请等待回复。', '我会按照这个方法帮你修复，请等待回复。', '我会说明处理方法，然后已经为你重置流量。', '我会提出修复建议并修复服务器，请等待回复。'] as $text) {
            $this->assertSame('unsafe_manual_commitment', $service->ticketAutoPublishBlockReason('亲亲，我是 AI 小助手。' . $text, $context));
        }
    }

    public function test_image_and_certificate_knowledge_does_not_require_unavailable_capabilities(): void
    {
        $knowledge = json_decode(file_get_contents(dirname(__DIR__) . '/Fixtures/ticket_knowledge_extra.json'), true);
        $byId = array_column($knowledge, null, 'id');
        $this->assertCount(120, $byId);
        foreach (['admin_needs_log_screenshot', 'ticket_image_not_supported'] as $id) {
            $this->assertStringNotContainsString('先去售后群', implode(' ', $byId[$id]['answer_points']));
        }
        $this->assertStringContainsString('更新订阅还是连接节点', implode(' ', $byId['shadowrocket_vpn_cert_warning']['answer_points']));
    }

    public function test_known_meta_import_error_is_retrieved_for_error_and_client_variants(): void
    {
        $config = ['ticket_ai_knowledge_path' => dirname(__DIR__) . '/Fixtures/ticket_knowledge_extra.json'];
        $cases = [
            ['clash meta 2.11.25导入订阅失败', '保存订阅时显示java.security.cert.certpathvalidatorexception: Trust anchor for certification path notfound.'],
            ['添加不了配置', 'Clash URL保存时报x509: certificate signed by unknown authority'],
            ['导入失败', 'clashmeat 导入订阅 ×509 certificate signed by unknown authority'],
            ['无法保存', 'ClashMetaForAndroid 导入订阅 tls: failed to verify certificate'],
            ['无法保存', 'clash.meta URL保存时报Trust anchor for certification path not found']
        ];
        foreach ($cases as [$subject, $question]) {
            $items = $this->invoke('selectTicketKnowledge', [['question' => $question, 'ticket' => ['subject' => $subject]], $config, 4]);
            $this->assertSame('proxy_ip_certificate_warning', $items[0]['id'], $question);
            $points = implode(' ', $items[0]['answer_points']);
            $this->assertStringContainsString('版本过低', $points);
            $this->assertStringContainsString('教程页下载新版', $points);
            $this->assertStringContainsString('已按教程升级仍失败', $points);
            $this->assertStringContainsString('不关闭校验', $points);
        }
    }

    public function test_known_meta_knowledge_survives_followup_without_using_old_ai_diagnosis(): void
    {
        $context = ['question' => '关闭clash之后还是提示这个。怎么核对你后面说的那些？', 'ticket' => ['subject' => '添加不了配置', 'messages' => [
            ['from' => 'user', 'message' => 'clash配置URL粘贴订阅链接后保存失败'],
            ['from' => 'user', 'message' => 'Get订阅地址 x509: certificate signed by unknown authority'],
            ['from' => 'staff', 'is_ai' => true, 'message' => '必须人工核对服务端证书链。']
        ]]];
        $items = $this->invoke('selectTicketKnowledge', [$context, ['ticket_ai_knowledge_path' => dirname(__DIR__) . '/Fixtures/ticket_knowledge_extra.json'], 4]);
        $this->assertSame('proxy_ip_certificate_warning', $items[0]['id']);
        $this->assertStringContainsString('先前AI误导查证书时纠正方向', implode(' ', $items[0]['answer_points']));
    }

    public function test_different_tls_failures_keep_their_specific_knowledge(): void
    {
        $config = ['ticket_ai_knowledge_path' => dirname(__DIR__) . '/Fixtures/ticket_knowledge_extra.json'];
        $cases = [
            ['Shadowrocket 小火箭订阅证书无效，无法换客户端', 'shadowrocket_vpn_cert_warning'],
            ['Clash Meta 导入订阅 TLS handshake timeout', 'subscription_tls_handshake_timeout'],
            ['v2rayN 提示allowInsecure被移除，拒绝不安全配置', 'tls_security_option_removed'],
            ['TestFlight提示beta版已满额', 'testflight_beta_full'],
            ['Clash Meta 导入订阅 x509: certificate has expired or is not yet valid', 'cert_domain_mismatch_user'],
            ['Clash Meta 更新订阅 x509: certificate is valid for a.example, not b.example', 'cert_domain_mismatch_user']
        ];
        foreach ($cases as [$question, $expected]) {
            $items = $this->invoke('selectTicketKnowledge', [['question' => $question], $config, 4]);
            $this->assertContains($expected, array_column($items, 'id'), $question);
        }
    }
}
