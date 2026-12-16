<?php

namespace App\Modules\Security;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class SubscriptionResponseAudit
{
    public static function prepare(Request $request, array $servers, string $client): void
    {
        $nodes = [];
        foreach ($servers as $server) {
            $type = (string)($server['type'] ?? '');
            if (!preg_match('/^[a-z0-9_-]{1,24}$/i', $type)) $type = 'unknown';
            $nodes[] = ['type' => $type, 'id' => (int)($server['id'] ?? 0)];
        }
        usort($nodes, static fn ($a, $b) => [$a['type'], $a['id']] <=> [$b['type'], $b['id']]);
        $request->attributes->set('subscription_response_audit', [
            'client' => self::clientFamily($client),
            // These are eligible input nodes, not a claim that every client supports them.
            'eligible_nodes' => $nodes,
            'eligible_set_sha256' => hash('sha256', json_encode($nodes)),
        ]);
    }

    public static function record(Request $request, User $user, $response): void
    {
        try {
            $record = self::receipt($request, $user, $response);
            if ($record === null) return;
            Log::build([
                'driver' => 'daily', 'path' => storage_path('logs/subscription-responses.log'),
                'days' => 7, 'permission' => 0600, 'locking' => true,
            ])->info('subscription_response_generated', $record);
        } catch (Throwable $exception) {
            // Audit storage failure must not invalidate an otherwise valid subscription.
            try {
                if (Cache::add('SUB_RESPONSE_AUDIT_FAILED', true, 300)) {
                    Log::warning('Subscription response audit unavailable');
                }
            } catch (Throwable $ignored) {
            }
        }
    }

    public static function receipt(Request $request, User $user, $response): ?array
    {
        $context = $request->attributes->get('subscription_response_audit');
        $status = $response instanceof Response ? $response->getStatusCode() : 200;
        $body = $response instanceof Response ? $response->getContent() : $response;
        if (!$context || !$request->isMethod('GET') || $status !== 200 || !is_string($body) || $body === '') return null;

        return $context + [
            'created_at' => time(), 'user_id' => (int)$user->id,
            'token_hash' => hash('sha256', (string)$user->token),
            'client_ip' => SubscriptionClientIp::resolve($request),
            'method' => 'GET', 'status' => 200,
            'response_bytes' => strlen($body), 'response_sha256' => hash('sha256', $body),
        ];
    }

    private static function clientFamily(string $client): string
    {
        $client = strtolower($client);
        foreach (['shadowrocket', 'sing-box', 'hiddify', 'v2rayng', 'v2rayn', 'v2raytun',
            'quantumult', 'surfboard', 'surge', 'loon', 'stash', 'passwall', 'ssrplus',
            'sagernet', 'nyanpasu', 'verge', 'clash', 'meta'] as $family) {
            if (str_starts_with($client, $family)) return $family;
        }
        return 'general';
    }
}
