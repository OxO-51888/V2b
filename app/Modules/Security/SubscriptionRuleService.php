<?php

namespace App\Modules\Security;

use App\Modules\Security\AiRiskService;
use App\Services\NodeExitIpService;

use App\Models\SubscriptionRule;
use App\Models\SubscriptionRuleLog;
use App\Models\User;
use App\Modules\Core\Hy2Online;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class SubscriptionRuleService
{
    private ?\Illuminate\Database\Eloquent\Collection $enabledRules = null;
    private const NODE_ALIVE_AI_REVIEW_LIMIT = 8;
    private const NODE_ALIVE_MIN_NETWORK_GROUPS = 3;
    private const NODE_ALIVE_REQUIRED_SECONDS = 300;
    private const NODE_ALIVE_MAX_GAP = 120;
    private const NODE_ALIVE_RESET_COOLDOWN = 86400;
    private const NODE_RESET_MIN_IPS = 12;
    private const NODE_RESET_MIN_GROUPS = 6;
    private const NODE_RESET_SECONDS = 900;
    public const NODE_RESET_AI_SCORE = 95;
    private const PULL_FREQUENCY_BLOCK_SECONDS = 300;
    private const PULL_FREQUENCY_MAX_BLOCK_SECONDS = 86400;
    private const PULL_FREQUENCY_STRIKE_TTL = 86400;
    private const PULL_FREQUENCY_ESCALATE_ATTEMPTS_PER_MINUTE = 60;
    private const PULL_FREQUENCY_BLOCK_KEY = 'SUB_RULE_PULL_TOKEN_BLOCK_';
    private const PULL_FREQUENCY_STRIKE_KEY = 'SUB_RULE_PULL_TOKEN_STRIKES_';
    private const PULL_FREQUENCY_ATTEMPT_KEY = 'SUB_RULE_PULL_TOKEN_ATTEMPTS_';
    private const PULL_FREQUENCY_ESCALATE_KEY = 'SUB_RULE_PULL_TOKEN_ESCALATE_';

    private const GOOD_UA = SubscriptionClientUserAgent::KNOWN;

    private const SCANNER_UA = [
        'censys',
        'censysinspect',
        'shodan',
        'zgrab',
        'masscan',
        'nmap',
        'nikto',
        'sqlmap',
        'nuclei',
        'httpx',
        'wafw00f',
        'dirsearch',
        'gobuster',
        'feroxbuster',
        'acunetix',
        'nessus',
        'openvas',
        'netsparker',
        'arachni',
    ];

    private const SOCIAL_UA = [
        'wechat',
        'weixin',
        'qq',
        'qqbrowser',
        'tim',
        'tencent',
        'telegram',
        'discord',
        'facebook',
        'instagram',
        'whatsapp',
        'messenger',
        'line',
        'twitter',
        'x.com',
        'reddit',
        'douyin',
        'aweme',
        'toutiao',
        'kuaishou',
        'xiaohongshu',
        'xhs',
        'weibo',
        'bilibili',
    ];

    private const BROWSER_UA = [
        'mozilla',
        'chrome',
        'crios',
        'safari',
        'firefox',
        'edge',
        'edg',
        'opera',
        'opr',
        'brave',
        'vivaldi',
        'duckduckgo',
        'ucbrowser',
        'sogoumobilebrowser',
        '360browser',
        'baidubrowser',
        'maxthon',
    ];

    private const CLI_FETCH_UA = [
        'curl',
        'wget',
        'httpie',
        'aria2',
        'powershell',
    ];

    private const API_FETCH_UA = [
        'bang2013',
        'python-requests',
        'python-urllib',
        'aiohttp',
        'java/',
        'java-http-client',
        'apache-httpclient',
        'okhttp',
        'go-http-client',
        'postman',
        'insomnia',
        'node-fetch',
        'axios',
        'undici',
        'reqwest',
    ];

    private const CONVERTER_UA = [
        'subconverter',
        'sub-store',
        'substore',
        'subweb',
        'subscription-userinfo',
    ];

    private const VENDOR_UA = [
        'miui',
        'xiaomi',
        'huawei',
        'honor',
        'harmonyos',
        'oppo',
        'vivo',
        'oneplus',
        'smartisan',
        'alipay',
        'taobao',
        'tmall',
        'jd',
        'jingdong',
        'pinduoduo',
        'pdd',
        'unionpay',
        'baidu',
        'baiduboxapp',
        'meituan',
        'dianping',
        'eleme',
    ];

    private const CONVERTER_QUERY_KEYS = [
        'target',
        'url',
        'config',
        'upload',
        'upload_path',
        'emoji',
        'append_type',
        'include',
        'exclude',
        'rename',
        'filter_script',
        'sort_script',
        'ruleset',
        'groups',
    ];

    public function guardSubscribe(Request $request, User $user)
    {
        $nodeBlock = Cache::get('SUB_RULE_NODE_DENY_' . self::pullFrequencyTokenHash($user->token));
        if (is_array($nodeBlock) && ($nodeBlock['revision'] ?? '') === SubscriptionRule::policyRevision()) {
            return $this->deniedResponse();
        }
        $frequencyResponse = $this->guardPullFrequency($request, $user);
        if ($frequencyResponse) {
            return $frequencyResponse;
        }

        // Both IP rules use the same request-scoped snapshot even if a heartbeat expires mid-request.
        $reportedIps = $this->firstEnabledRule(['ip_spread', 'ip_multi_user'])
            ? (new NodeExitIpService())->reportedIpSet() : [];
        $ipResponse = $this->guardIpSpread($request, $user, $reportedIps);
        if ($ipResponse) {
            return $ipResponse;
        }

        $ipMultiUserResponse = $this->guardIpMultiUser($request, $user, $reportedIps);
        if ($ipMultiUserResponse) {
            return $ipMultiUserResponse;
        }

        $contextResponse = $this->guardRequestContext($request, $user);
        if ($contextResponse) {
            return $contextResponse;
        }

        $shapeResponse = $this->guardRequestShape($request, $user);
        if ($shapeResponse) {
            return $shapeResponse;
        }

        return $this->guardUserAgent($request, $user);
    }

    public static function blockedPullResponseForToken($token)
    {
        $token = (string)$token;
        if ($token === '') {
            return null;
        }

        $state = self::pullFrequencyBlockState($token);
        if (!$state) {
            return null;
        }

        self::recordBlockedPullAttempt($token, $state);
        $state = self::pullFrequencyBlockState($token) ?: $state;
        $retryAfter = max(1, (int)$state['blocked_until'] - time());

        return self::pullFrequencyBlockedResponse($retryAfter);
    }

    public function guardNodeAliveIp(Request $request, $userId, array $aliveData, $aliveIpCount, $nodeType, $nodeId)
    {
        $rule = $this->firstEnabledRule(['node_alive_ip_over_limit']);
        if (!$rule) {
            return null;
        }

        $evidence = $this->buildNodeAliveEvidence($aliveData);
        $aliveIpCount = $evidence['ip_count'] > 0
            ? $evidence['ip_count']
            : (int)$aliveIpCount;
        $limit = max(1, (int)($rule->condition_value ?? self::NODE_ALIVE_AI_REVIEW_LIMIT));
        $overLimit = $aliveIpCount > $limit && $evidence['network_group_count'] >= self::NODE_ALIVE_MIN_NETWORK_GROUPS;
        $action = $this->normalizeAction($rule->action);
        $canReset = in_array($action, ['ai_review', 'reset_subscribe'], true);
        $candidate = $canReset && $overLimit && $aliveIpCount >= self::NODE_RESET_MIN_IPS
            && $evidence['network_group_count'] >= self::NODE_RESET_MIN_GROUPS;
        $user = $candidate ? User::find((int)$userId) : null;
        $state = $this->advanceNodeAliveState(
            (int)$rule->id,
            (int)$userId,
            $overLimit ? $evidence['network_groups'] : [],
            null,
            $user ? $evidence['ips'] : [],
            $user ? hash('sha256', (string)$user->token) : '',
            $limit
        );
        if (!$state || $state['duration_seconds'] < self::NODE_ALIVE_REQUIRED_SECONDS) {
            return null;
        }

        $user ??= User::find((int)$userId);
        if (!$user) {
            return null;
        }

        $dedupeKey = 'SUB_RULE_NODE_ALIVE_' . $rule->id . '_' . $user->id . '_' . SubscriptionRule::policyRevision();
        $observe = $canReset && !$state['reset_ready'];
        if ($observe) $dedupeKey .= ':observe';
        if (!Cache::add($dedupeKey, time(), 600)) {
            return null;
        }

        $matchedValue = $this->summarizeAliveIps(
            $aliveData,
            $aliveIpCount,
            (string)$nodeType,
            (string)$nodeId,
            $limit,
            $action,
            $evidence,
            $state
        );
        if ($observe) {
            $this->logHit($rule, $request, $user, SubscriptionRuleLog::NODE_OBSERVATION, $matchedValue, 'audit');
            return null;
        }
        return $this->applyNodeAction($rule, $request, $user, 'node_alive_ip_over_limit', $matchedValue, $state);
    }

    private function guardPullFrequency(Request $request, User $user)
    {
        $rule = $this->firstEnabledRule(['pull_frequency']);
        if (!$rule) {
            return null;
        }

        $blockedResponse = self::blockedPullResponseForToken($user->token);
        if ($blockedResponse) {
            return $blockedResponse;
        }

        $limit = (int)($rule->condition_value ?: 30);
        $identity = self::pullFrequencyTokenHash($user->token);
        $key = 'SUB_RULE_PULL_COUNT_' . $user->id . '_' . $identity . '_' . SubscriptionRule::policyRevision();
        Cache::add($key, 0, 300);
        $count = Cache::increment($key);

        if (self::pullFrequencyThresholdExceeded($count, $limit)) {
            if ($this->normalizeAction($rule->action) !== 'no_nodes') {
                return $this->applyAction($rule, $request, $user, 'pull_frequency', sprintf('count_5m=%d;limit_5m=%d', $count, $limit));
            }
            $state = self::startPullFrequencyBlock($user->token);
            $matchedValue = sprintf(
                'count_5m=%d;limit_5m=%d;strike=%d;block_seconds=%d',
                $count,
                $limit,
                $state['strike'],
                $state['block_seconds']
            );
            $this->logHit($rule, $request, $user, 'pull_frequency', $matchedValue, 'no_nodes');

            return self::pullFrequencyBlockedResponse($state['block_seconds']);
        }

        return null;
    }

    private static function pullFrequencyThresholdExceeded($count, $limit)
    {
        return (int)$count > max(1, (int)$limit);
    }

    private static function startPullFrequencyBlock($token)
    {
        $tokenHash = self::pullFrequencyTokenHash($token);
        $strikeKey = self::PULL_FREQUENCY_STRIKE_KEY . $tokenHash;
        $strike = max(1, (int)Cache::get($strikeKey, 1));
        Cache::put($strikeKey, $strike, self::PULL_FREQUENCY_STRIKE_TTL);

        $blockSeconds = self::pullFrequencyBlockSeconds($strike);
        $state = [
            'revision' => SubscriptionRule::policyRevision(),
            'blocked_until' => time() + $blockSeconds,
            'strike' => $strike,
            'block_seconds' => $blockSeconds,
        ];
        Cache::put(self::PULL_FREQUENCY_BLOCK_KEY . $tokenHash, $state, $blockSeconds);

        return $state;
    }

    private static function pullFrequencyBlockState($token)
    {
        $key = self::PULL_FREQUENCY_BLOCK_KEY . self::pullFrequencyTokenHash($token);
        $state = Cache::get($key);

        if ($state === null || $state === false) {
            return null;
        }

        if (is_numeric($state)) {
            $state = [
                'blocked_until' => (int)$state,
                'strike' => 1,
                'block_seconds' => max(1, (int)$state - time()),
            ];
        }

        if (!is_array($state)) {
            Cache::forget($key);
            return null;
        }

        if (($state['revision'] ?? '') !== SubscriptionRule::policyRevision()) {
            Cache::forget($key);
            return null;
        }

        if ((int)($state['blocked_until'] ?? 0) <= time()) {
            Cache::forget($key);
            return null;
        }

        return $state;
    }

    private static function recordBlockedPullAttempt($token, array $state)
    {
        $tokenHash = self::pullFrequencyTokenHash($token);
        $minute = intdiv(time(), 60);
        $attemptKey = self::PULL_FREQUENCY_ATTEMPT_KEY . $tokenHash . '_' . $minute;
        Cache::add($attemptKey, 0, 120);
        $attempts = (int)Cache::increment($attemptKey);
        if ($attempts <= self::PULL_FREQUENCY_ESCALATE_ATTEMPTS_PER_MINUTE) {
            return;
        }

        $escalateKey = self::PULL_FREQUENCY_ESCALATE_KEY . $tokenHash . '_' . $minute;
        if (!Cache::add($escalateKey, true, 120)) {
            return;
        }

        $strikeKey = self::PULL_FREQUENCY_STRIKE_KEY . $tokenHash;
        Cache::add($strikeKey, max(1, (int)($state['strike'] ?? 1)), self::PULL_FREQUENCY_STRIKE_TTL);
        $strike = max(2, (int)Cache::increment($strikeKey));
        Cache::put($strikeKey, $strike, self::PULL_FREQUENCY_STRIKE_TTL);

        $blockSeconds = self::pullFrequencyBlockSeconds($strike);
        $blockedUntil = max((int)$state['blocked_until'], time() + $blockSeconds);
        Cache::put(self::PULL_FREQUENCY_BLOCK_KEY . $tokenHash, [
            'revision' => $state['revision'],
            'blocked_until' => $blockedUntil,
            'strike' => $strike,
            'block_seconds' => $blockSeconds,
        ], max(1, $blockedUntil - time()));
    }

    private static function pullFrequencyBlockSeconds($strike)
    {
        $power = max(0, min(20, (int)$strike - 1));

        return min(
            self::PULL_FREQUENCY_MAX_BLOCK_SECONDS,
            self::PULL_FREQUENCY_BLOCK_SECONDS * (2 ** $power)
        );
    }

    private static function pullFrequencyTokenHash($token)
    {
        return hash('sha256', (string)$token);
    }

    private static function pullFrequencyBlockedResponse($retryAfter)
    {
        return response('Too Many Requests', 429, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'Retry-After' => (string)max(1, (int)$retryAfter),
        ]);
    }

    private function guardIpSpread(Request $request, User $user, ?array $reportedIps = null)
    {
        $rule = $this->firstEnabledRule(['ip_spread']);
        if (!$rule) {
            return null;
        }

        $limit = (int)($rule->condition_value ?: 8);
        $key = 'SUB_RULE_IP_SPREAD_' . $user->id . '_' . $user->token;
        $exits = new NodeExitIpService();
        $reportedIps ??= $exits->reportedIpSet();
        $ip = $this->clientIp($request);
        $isExit = $exits->isNodeExitIp($ip, $reportedIps);
        $count = $this->updateIpWindow($key, $isExit ? null : $ip, $reportedIps);
        if ($isExit) {
            return null;
        }
        if ($count === null) {
            return $this->ipWindowBusy($rule);
        }

        if ($count > $limit) {
            return $this->applyAction($rule, $request, $user, 'ip_spread');
        }

        return null;
    }

    private function guardIpMultiUser(Request $request, User $user, array $reportedIps)
    {
        $rule = $this->firstEnabledRule(['ip_multi_user']);
        if (!$rule) {
            return null;
        }

        $ip = $this->clientIp($request);
        if (!$ip) {
            return null;
        }

        if ((new NodeExitIpService())->isNodeExitIp($ip, $reportedIps)) {
            $request->attributes->set('subscription_exit_rule', $rule);
            return null;
        }

        $limit = (int)($rule->condition_value ?: 6);
        $key = 'SUB_RULE_IP_USERS_' . md5($ip);
        $count = $this->updateIpWindow($key, $user->id);
        if ($count === null) {
            return $this->ipWindowBusy($rule);
        }

        if ($count > $limit) {
            return $this->applyAction($rule, $request, $user, 'ip_multi_user', $ip);
        }

        return null;
    }

    // Serialize only the rolling-window update. Never hold this lock during AI or reset work.
    private function updateIpWindow(string $key, $member, ?array $reportedIps = null): ?int
    {
        $lock = Cache::lock('SUB_RULE_WINDOW_LOCK_' . hash('sha256', $key), 5);
        try {
            return $lock->betweenBlockedAttemptsSleepFor(10)->block(1, function () use ($key, $member, $reportedIps) {
                $members = Cache::get($key, []);
                if (!is_array($members)) {
                    $members = [];
                }
                $now = time();
                $previousCount = count($members);
                $exits = $reportedIps === null ? null : new NodeExitIpService();
                foreach ($members as $id => $lastSeen) {
                    if (!is_numeric($lastSeen) || $lastSeen <= $now - 600 || $lastSeen > $now
                        || ($exits && $exits->isNodeExitIp($id, $reportedIps))) {
                        unset($members[$id]);
                    }
                }
                if ($member !== null && $member !== '') {
                    $members[$member] = $now;
                } elseif (count($members) === $previousCount) {
                    return $previousCount;
                }
                return Cache::put($key, $members, 600) ? count($members) : null;
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            return null;
        }
    }

    private function ipWindowBusy(SubscriptionRule $rule)
    {
        if ($this->normalizeAction($rule->action) === 'audit') {
            return null;
        }
        return response('订阅检查繁忙，请稍后重试', 503, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'Retry-After' => '1',
        ]);
    }

    public function recordNodeExitResult(Request $request, User $user, $response): void
    {
        $rule = $request->attributes->get('subscription_exit_rule');
        if (!$rule instanceof SubscriptionRule) return;
        $request->attributes->remove('subscription_exit_rule');

        try {
            // Only deduplicate identical outcomes: a retry can succeed after a denial.
            $result = $this->nodeExitResult($request, $response);
            $key = 'SUB_RULE_NODE_EXIT_BYPASS_' . $rule->id . '_' . $user->id . '_'
                . md5((string)$this->clientIp($request)) . '_' . $result;
            if (Cache::add($key, time(), 120)) {
                $this->logHit($rule, $request, $user, SubscriptionRuleLog::NODE_EXIT_BYPASS, $result, 'audit');
            }
        } catch (Throwable $e) {
            // A failed audit must never change a subscription response or mask its exception.
        }
    }

    private function nodeExitResult(Request $request, $response): string
    {
        if ($response instanceof Response && $response->getStatusCode() !== 200) {
            return 'exit:http:' . $response->getStatusCode();
        }
        if ($response === null) return 'exit:unknown';
        if (!$request->isMethod('GET')) return 'exit:probe';
        $context = $request->attributes->get('subscription_response_audit');
        if (!isset($context['eligible_nodes'])) return 'exit:unknown';
        if (!$context['eligible_nodes']) return 'exit:no_nodes';
        $body = $response instanceof Response ? $response->getContent() : $response;
        if (!is_string($body)) return 'exit:unknown';
        return $body === '' ? 'exit:empty' : 'exit:generated';
    }

    private function guardRequestContext(Request $request, User $user)
    {
        if ($this->hasForwardedHeader($request) && !$this->canTrustForwardedHeaders($request)) {
            $response = $this->applyFirstEnabledRule(['untrusted_proxy_header'], $request, $user, 'untrusted_proxy_header', $this->forwardedFor($request));
            if ($response) {
                return $response;
            }
        }

        $converterKey = $this->firstPresentQueryKey($request, self::CONVERTER_QUERY_KEYS);
        if ($converterKey) {
            $response = $this->applyFirstEnabledRule(['converter_query'], $request, $user, 'converter_query', $converterKey);
            if ($response) {
                return $response;
            }
        }

        if ($this->hasBrowserContextHeader($request) && !$this->isKnownProxyClient($request)) {
            $response = $this->applyFirstEnabledRule(['header_browser_context'], $request, $user, 'header_browser_context', $this->browserContextHeader($request));
            if ($response) {
                return $response;
            }
        }

        $mismatch = $this->flagUserAgentMismatch($request);
        if ($mismatch) {
            return $this->applyFirstEnabledRule(['flag_ua_mismatch'], $request, $user, 'flag_ua_mismatch', $mismatch);
        }

        return null;
    }

    private function guardRequestShape(Request $request, User $user)
    {
        $hostIssue = $this->directIpHost($request);
        if ($hostIssue) {
            $response = $this->applyFirstEnabledRule(['direct_ip_host'], $request, $user, 'direct_ip_host', $hostIssue);
            if ($response) {
                return $response;
            }
        }

        if (in_array(strtoupper((string)$request->method()), ['HEAD', 'OPTIONS'], true) && !$this->isKnownProxyClient($request)) {
            $response = $this->applyFirstEnabledRule(['head_method_probe'], $request, $user, 'head_method_probe', $request->method());
            if ($response) {
                return $response;
            }
        }

        return null;
    }

    private function guardUserAgent(Request $request, User $user)
    {
        $ua = strtolower((string)$request->header('User-Agent', ''));

        if (trim($ua) === '') {
            return $this->applyFirstEnabledRule(['empty_user_agent'], $request, $user, 'empty_user_agent');
        }

        $scanner = $this->firstNeedle($ua, self::SCANNER_UA);
        if ($scanner) {
            return $this->applyFirstEnabledRule(['ua_scanner', 'ua_api_fetch', 'ua_blacklist'], $request, $user, 'ua_scanner', $scanner);
        }

        if ($this->containsAny($ua, self::GOOD_UA)) {
            return null;
        }

        $social = $this->firstNeedle($ua, self::SOCIAL_UA);
        if ($social) {
            return $this->applyFirstEnabledRule(['ua_social', 'ua_blacklist'], $request, $user, 'ua_social', $social);
        }

        $converter = $this->firstNeedle($ua, self::CONVERTER_UA);
        if ($converter) {
            return $this->applyFirstEnabledRule(['ua_converter', 'ua_blacklist'], $request, $user, 'ua_converter', $converter);
        }

        $cli = $this->firstNeedle($ua, self::CLI_FETCH_UA);
        if ($cli) {
            return $this->applyFirstEnabledRule(['ua_cli_fetch', 'ua_blacklist'], $request, $user, 'ua_cli_fetch', $cli);
        }

        $api = $this->firstNeedle($ua, self::API_FETCH_UA);
        if ($api) {
            if ($api === 'go-http-client') {
                return null;
            }
            return $this->applyFirstEnabledRule(['ua_api_fetch', 'ua_blacklist'], $request, $user, 'ua_api_fetch', $api);
        }

        $browser = $this->firstNeedle($ua, self::BROWSER_UA);
        if ($browser) {
            return $this->applyFirstEnabledRule(['ua_browser', 'ua_blacklist'], $request, $user, 'ua_browser', $browser);
        }

        $vendor = $this->firstNeedle($ua, self::VENDOR_UA);
        if ($vendor) {
            return $this->applyFirstEnabledRule(['ua_vendor', 'ua_blacklist'], $request, $user, 'ua_vendor', $vendor);
        }

        return null;
    }

    private function isKnownProxyClient(Request $request)
    {
        return self::knownProxyUserAgent((string)$request->header('User-Agent', ''));
    }

    public static function knownProxyUserAgent(string $ua): bool
    {
        return SubscriptionClientUserAgent::known($ua);
    }

    private function containsAny($value, array $needles)
    {
        foreach ($needles as $needle) {
            if (strpos($value, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    private function firstNeedle($value, array $needles)
    {
        foreach ($needles as $needle) {
            if (strpos($value, $needle) !== false) {
                return $needle;
            }
        }
        return null;
    }

    private function applyFirstEnabledRule(array $types, Request $request, User $user, $reason, $matchedValue = '')
    {
        $rule = $this->firstEnabledRule($types);
        if (!$rule) {
            return null;
        }

        return $this->applyAction($rule, $request, $user, $reason, $matchedValue);
    }

    private function firstEnabledRule(array $types)
    {
        $this->enabledRules ??= SubscriptionRule::where('enabled', 1)
            ->orderBy('sort', 'ASC')
            ->orderBy('id', 'DESC')
            ->get();
        return $this->enabledRules->first(fn ($rule) => in_array($rule->type, $types, true));
    }

    private function deniedResponse()
    {
        return response('Access Denied', 403, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    private function applyAction(SubscriptionRule $rule, Request $request, User $user, $reason, $matchedValue = '')
    {
        $action = $this->normalizeAction($rule->action);
        $log = $this->logHit($rule, $request, $user, $reason, $matchedValue, $action);

        switch ($action) {
            case 'ai_review':
                return $this->applyAiReviewAction($log, $rule, $request, $user, $reason, $matchedValue);
            case 'reset_subscribe':
                $this->resetAndRecord($user, $log);
                return $this->deniedResponse();

            case 'no_nodes':
                return $this->deniedResponse();

            case 'audit':
            case 'record':
            default:
                return null;
        }
    }

    private function applyNodeAction(SubscriptionRule $rule, Request $request, User $user, $reason, $matchedValue, array $state)
    {
        $action = $this->normalizeAction($rule->action);
        if (
            $action === 'reset_subscribe'
            && $this->isNodeAliveResetCoolingDown($user->id)
        ) {
            return null;
        }

        $log = $this->logHit($rule, $request, $user, $reason, $matchedValue, $action);

        if (in_array($action, ['ai_review', 'reset_subscribe'], true) && (!$log || !$state['reset_ready'])) {
            return null;
        }
        if ($action === 'ai_review') {
            $decision = app(AiRiskService::class)->reviewSubscriptionRequest($request, $user, $rule, $reason, $matchedValue, $log->id);
            $this->updateAiDecisionLog($log, $decision);
            if (($decision['decision'] ?? '') === 'pending') {
                Cache::put('SUB_RULE_NODE_ALIVE_' . $rule->id . '_' . $user->id . '_' . SubscriptionRule::policyRevision(), time(), 5);
            }
            if (($decision['decision'] ?? '') === 'block' && !empty($decision['block'])
                && ($decision['risk_score'] ?? 0) >= max(self::NODE_RESET_AI_SCORE, (int)config('v2board.ai_risk_block_score', 80))) {
                $this->resetNodeAliveSecret($user, $log, $state);
            }
            return null;
        }

        if ($action === 'reset_subscribe') {
            $this->resetNodeAliveSecret($user, $log, $state);
        }
        if ($action === 'no_nodes') {
            Cache::put('SUB_RULE_NODE_DENY_' . self::pullFrequencyTokenHash($user->token), [
                'revision' => SubscriptionRule::policyRevision(),
            ], 600);
        }

        return null;
    }

    private function normalizeAction($action)
    {
        if (in_array($action, ['empty_subscription', 'block', 'rate_limit'], true)) {
            return 'no_nodes';
        }
        if (in_array($action, ['record', 'notify_admin'], true)) {
            return 'audit';
        }
        return $action;
    }

    private function applyAiReviewAction($log, SubscriptionRule $rule, Request $request, User $user, $reason, $matchedValue = '')
    {
        $decision = app(AiRiskService::class)->reviewSubscriptionRequest($request, $user, $rule, $reason, $matchedValue, $log?->id);
        $this->updateAiDecisionLog($log, $decision);
        if (($decision['decision'] ?? '') === 'pending') {
            return response('订阅安全审核暂未完成，请稍后更新订阅', 503, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
                'Retry-After' => '5',
            ]);
        }
        if (!empty($decision['block'])) {
            return $this->deniedResponse();
        }
        return null;
    }

    private function resetUserSecret(User $user)
    {
        return Hy2Online::resetCredentials($user);
    }

    private function buildNodeAliveEvidence(array $aliveData)
    {
        $ips = [];
        $networkGroups = [];
        $nodeCount = 0;
        foreach ($aliveData as $nodeData) {
            if (!is_array($nodeData) || empty($nodeData['aliveips']) || !is_array($nodeData['aliveips'])) {
                continue;
            }
            $nodeCount++;
            foreach ($nodeData['aliveips'] as $ipNode) {
                $ip = explode('_', (string)$ipNode)[0];
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    $ips[$ip] = true;
                    $networkGroup = $this->networkGroup($ip);
                    if ($networkGroup) {
                        $networkGroups[$networkGroup] = true;
                    }
                }
            }
        }

        return [
            'ips' => array_keys($ips),
            'ip_count' => count($ips),
            'network_groups' => array_keys($networkGroups),
            'network_group_count' => count($networkGroups),
            'node_count' => $nodeCount
        ];
    }

    private function networkGroup($ip)
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);
            return $parts[0] . '.' . $parts[1] . '.0.0/16';
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = @inet_pton($ip);
            if ($packed !== false) {
                return bin2hex(substr($packed, 0, 8)) . '/64';
            }
        }

        return null;
    }

    private function advanceNodeAliveState($ruleId, $userId, array $networkGroups, $now = null,
        array $ips = [], string $generation = '', int $limit = 8)
    {
        $now = $now === null ? time() : (int)$now;
        $key = $this->nodeAliveStateKey($ruleId, $userId);
        $groups = array_unique($networkGroups);
        $overLimit = count($groups) >= self::NODE_ALIVE_MIN_NETWORK_GROUPS;
        if (!$overLimit && !Cache::has($key)) return null;

        try {
            return Cache::lock($key . ':lock', 3)->block(1, function () use ($key, $now, $groups, $overLimit, $ips, $generation, $limit) {
                if (!$overLimit) {
                    Cache::forget($key);
                    return null;
                }
                $state = Cache::get($key, []);
                $last = (int)($state['last_seen'] ?? 0);
                if ($last > $now || $now - $last > self::NODE_ALIVE_MAX_GAP) $state = [];

                // Keep start times only for groups present on every intervening report.
                // The third oldest group determines when all three have lasted five minutes.
                $since = [];
                foreach ($groups as $group) {
                    $since[$group] = $state['since'][$group] ?? $now;
                }
                asort($since, SORT_NUMERIC);
                $started = array_values($since)[self::NODE_ALIVE_MIN_NETWORK_GROUPS - 1];
                $stable = array_filter($since, static fn ($at) => $now - $at >= self::NODE_ALIVE_REQUIRED_SECONDS);
                // A changing pool of addresses can keep the group count high. Require
                // the same addresses on every sample, within one credential generation.
                $ipSince = $stableGroups = [];
                $stableCount = 0;
                $sameGeneration = $generation !== '' && ($state['generation'] ?? '') === $generation;
                foreach ($ips as $ip) {
                    $packed = inet_pton($ip);
                    $id = hash('sha256', $generation . $packed);
                    $first = $sameGeneration ? ($state['ip_since'][$id] ?? $now) : $now;
                    $ipSince[$id] = $first;
                    if ($now - $first >= self::NODE_RESET_SECONDS) {
                        $stableCount++;
                        // Collapse IPv6 subnets within one /48 for reset decisions only.
                        $stableGroups[bin2hex(substr($packed, 0, strlen($packed) === 4 ? 2 : 6))] = true;
                    }
                }
                $ready = $stableCount >= max(self::NODE_RESET_MIN_IPS, $limit + 1)
                    && count($stableGroups) >= self::NODE_RESET_MIN_GROUPS;
                $episode = $ready ? ($state['episode'] ?? bin2hex(random_bytes(8))) : null;
                $next = ['last_seen' => $now, 'since' => $since, 'ip_since' => $ipSince,
                    'generation' => $generation, 'episode' => $episode];
                if (!Cache::put($key, $next, self::NODE_ALIVE_MAX_GAP + 1)) return null;
                return [
                    'episode' => $episode,
                    'state_key' => $key,
                    'reset_ready' => $ready,
                    'stable_ips' => $stableCount,
                    'reset_groups' => count($stableGroups),
                    'duration_seconds' => $now - $started,
                    'stable_network_groups' => array_keys($stable),
                    'stable_network_group_count' => count($stable),
                ];
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            Cache::forget($key);
            return null;
        }
    }

    private function nodeAliveStateKey($ruleId, $userId)
    {
        return 'SUB_RULE_NODE_ALIVE_V3_' . (int)$ruleId . '_' . (int)$userId . '_' . SubscriptionRule::policyRevision();
    }

    private function nodeAliveResetCooldownKey($userId)
    {
        return 'SUB_RULE_NODE_ALIVE_RESET_COOLDOWN_' . (int)$userId;
    }

    private function isNodeAliveResetCoolingDown($userId)
    {
        return Cache::has($this->nodeAliveResetCooldownKey($userId));
    }

    private function acquireNodeAliveResetCooldown($userId)
    {
        return Cache::add(
            $this->nodeAliveResetCooldownKey($userId),
            time(),
            self::NODE_ALIVE_RESET_COOLDOWN
        );
    }

    private function resetAndRecord(User $user, ?SubscriptionRuleLog $log): bool
    {
        $done = false;
        try {
            $done = $this->resetUserSecret($user);
            return $done;
        } finally {
            $log?->recordResetResult($done ? 'ok' : 'failed');
        }
    }

    private function resetNodeAliveSecret(User $user, SubscriptionRuleLog $log, array $state)
    {
        // The AI call may have overlapped recovery, a rule edit, or a manual rotation.
        $stateKey = $this->nodeAliveStateKey($log->rule_id, $user->id);
        $current = Cache::get($stateKey, []);
        if ($stateKey !== $state['state_key'] || !$state['episode']
            || ($current['episode'] ?? null) !== $state['episode']
            || ($current['generation'] ?? '') !== $log->token_hash
            || time() - ($current['last_seen'] ?? 0) > self::NODE_ALIVE_MAX_GAP) {
            $log->recordResetResult('stale');
            return false;
        }
        $key = $this->nodeAliveResetCooldownKey($user->id);
        if (!$this->acquireNodeAliveResetCooldown($user->id)) {
            $log?->recordResetResult('cooldown');
            return false;
        }

        try {
            $done = $user->getConnection()->transaction(function () use ($user, $log) {
                $fresh = User::whereKey($user->id)->lockForUpdate()->first();
                if (!$fresh || $fresh->token !== $user->token || $fresh->uuid !== $user->uuid) {
                    $log->recordResetResult('stale');
                    return false;
                }
                return $this->resetAndRecord($fresh, $log);
            }, 3);
            if (!$done) {
                Cache::forget($key);
                return false;
            }
        } catch (Throwable $exception) {
            Cache::forget($key);
            throw $exception;
        }

        return true;
    }

    private function summarizeAliveIps(
        array $aliveData,
        $aliveIpCount,
        $nodeType,
        $nodeId,
        $limit,
        $action,
        array $evidence = [],
        array $state = []
    )
    {
        if (empty($evidence)) {
            $evidence = $this->buildNodeAliveEvidence($aliveData);
        }
        $samples = array_slice($evidence['network_groups'] ?? [], 0, 5);
        $proof = sprintf('stable_ips_15m=%d reset_groups=%d episode=%s',
            $state['stable_ips'] ?? 0, $state['reset_groups'] ?? 0, $state['episode'] ?? '-');
        return substr(sprintf(
            'alive_ip=%d network_groups=%d stable_groups=%d duration_seconds=%d limit=%d %s action=%s node=%s%s sample_groups=%s',
            (int)$aliveIpCount,
            (int)($evidence['network_group_count'] ?? 0),
            (int)($state['stable_network_group_count'] ?? 0),
            (int)($state['duration_seconds'] ?? 0),
            (int)$limit,
            $proof,
            (string)$action,
            $nodeType,
            $nodeId,
            implode(',', $samples)
        ), 0, 255);
    }

    private function logHit(SubscriptionRule $rule, Request $request, User $user, $reason, $matchedValue = '', $action = null)
    {
        try {
            $clean = static fn ($value, $length) => SubscriptionLogPrivacy::text($value, [(string)$user->token, (string)$user->uuid], $length);
            return SubscriptionRuleLog::create([
                'rule_id' => $rule->id,
                'user_id' => $user->id,
                'token_hash' => hash('sha256', (string)$user->token),
                'rule_type' => $rule->type,
                'action' => $action ?: $rule->action,
                'reason' => $reason,
                'matched_value' => $clean($matchedValue, 255),
                'client_ip' => substr((string)$this->clientIp($request), 0, 45),
                'proxy_ip' => substr((string)$this->proxyIp($request), 0, 45),
                'x_forwarded_for' => $clean($this->forwardedFor($request), 255),
                'user_agent' => $clean($request->header('User-Agent', ''), 512),
                'path' => $clean('/' . ltrim($request->path(), '/'), 255),
                'method' => substr((string)$request->method(), 0, 16),
                'flag' => $clean($request->input('flag', ''), 64),
                'referer' => $clean(SubscriptionLogPrivacy::referer($request->header('referer', '')), 512),
                'accept' => $clean($request->header('accept', ''), 255),
                'created_at' => time(),
                'updated_at' => time(),
            ]);
        } catch (Throwable $exception) {
            return null;
        }
    }

    private function updateAiDecisionLog($log, array $decision)
    {
        if (!$log) {
            return;
        }

        try {
            $log->ai_decision = $decision['decision'] ?? null;
            $log->ai_score = $decision['risk_score'] ?? null;
            $log->ai_reason = isset($decision['reason']) ? substr((string)$decision['reason'], 0, 255) : null;
            $log->save();
        } catch (Throwable $exception) {
            return;
        }
    }

    private function clientIp(Request $request)
    {
        return SubscriptionClientIp::resolve($request);
    }

    private function proxyIp(Request $request)
    {
        return SubscriptionClientIp::peer($request);
    }

    private function forwardedFor(Request $request)
    {
        return (string)$request->header('X-Forwarded-For', '');
    }

    private function hasForwardedHeader(Request $request)
    {
        return (bool)($request->header('X-Forwarded-For') || $request->header('X-Real-IP') || $request->header('CF-Connecting-IP'));
    }

    private function canTrustForwardedHeaders(Request $request)
    {
        return SubscriptionClientIp::trusted(SubscriptionClientIp::peer($request));
    }

    private function firstPresentQueryKey(Request $request, array $keys)
    {
        foreach ($keys as $key) {
            if ($request->query->has($key)) {
                return $key;
            }
        }
        return null;
    }

    private function hasBrowserContextHeader(Request $request)
    {
        return (bool)($request->header('sec-fetch-site')
            || $request->header('sec-fetch-mode')
            || $request->header('sec-fetch-dest')
            || $request->header('sec-fetch-user')
            || $request->header('referer'));
    }

    private function browserContextHeader(Request $request)
    {
        foreach (['sec-fetch-site', 'sec-fetch-mode', 'sec-fetch-dest', 'sec-fetch-user', 'referer'] as $header) {
            if ($request->header($header)) {
                return $header;
            }
        }
        return '';
    }

    private function flagUserAgentMismatch(Request $request)
    {
        $flagValue = (string)$request->input('flag', '');
        $flag = $this->detectClient($flagValue);
        $agent = trim((string)$request->header('User-Agent', ''));
        $ua = $this->detectClient($agent);
        // v2rayNG identifies the app first and can append its sing-box core version.
        if ($ua === 'singbox' && strcasecmp(trim($flagValue), 'v2rayng') === 0
            && preg_match('~^v2rayng(?:/|\s|$)~i', $agent)
            && preg_match('~\bsing[- ]?box\b~i', $agent)) {
            $ua = 'v2ray';
        }
        if (!$flag || !$ua || $flag === $ua) {
            return null;
        }

        return $flag . '!=' . $ua;
    }

    private function directIpHost(Request $request)
    {
        $host = strtolower(trim((string)$request->getHost()));
        if (!$host) {
            return 'empty_host';
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $host;
        }
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return $host;
        }
        return null;
    }

    private function detectClient($value)
    {
        $value = strtolower($value);
        $map = [
            'clash' => ['clash', 'mihomo', 'metacubex'],
            'singbox' => ['sing-box', 'singbox', 'hiddify', 'sfa', 'sfi'],
            'shadowrocket' => ['shadowrocket'],
            'quantumult' => ['quantumult', 'quanx'],
            'surge' => ['surge'],
            'loon' => ['loon'],
            'stash' => ['stash'],
            'flowz' => ['flowz'],
            'v2ray' => ['v2ray', 'v2rayn', 'v2rayng', 'qv2ray'],
            'surfboard' => ['surfboard'],
        ];
        foreach ($map as $client => $needles) {
            if ($this->containsAny($value, $needles)) {
                return $client;
            }
        }
        return null;
    }
}
