<?php

namespace App\Modules\Core;

use App\Services\ServerService;
use App\Modules\Security\SubscriptionClientIp;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class NodeExitIpService
{
    private const CACHE_KEY = 'SUB_RULE_NODE_EXIT_IPS';
    private const REFRESH_SECONDS = 120;
    private const GRACE_SECONDS = 60;
    private const INDEX_KEY = 'SUB_RULE_NODE_INDEX_V2';
    private const NODE_PREFIX = 'SUB_RULE_NODE_HEARTBEAT_V2:';
    private const CLOUDFLARE_IPV4_CIDRS = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22'
    ];

    public static function isWebsiteNode($name): bool
    {
        return (bool)preg_match('~https?://|www\.|官网|网址|网站|发布页~iu', (string)$name);
    }

    private static function ipv4($ip): ?string
    {
        if (!is_string($ip)) return null;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return $ip;
        // A dual-stack socket can report an IPv4 peer as ::ffff:a.b.c.d.
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            return inet_ntop(substr($packed, 12));
        }
        return null;
    }

    public function observe(Request $request, $nodeType, $nodeId, $nodeName = '', $nodeHost = '')
    {
        if (self::isWebsiteNode($nodeName)) return null;
        $ip = $this->sourceIp($request, $nodeHost);
        if (!$ip) {
            return null;
        }

        $now = time();
        $nodeKey = (string)$nodeType . ':' . (string)$nodeId;
        $cacheKey = self::NODE_PREFIX . $nodeKey;
        $previous = Cache::get($cacheKey);
        $node = [
            'node_type' => (string)$nodeType,
            'node_id' => (string)$nodeId,
            'node_name' => (string)$nodeName,
            'last_seen_at' => $now,
        ];
        $record = $node + [
            'ip' => $ip,
            'nodes' => [$nodeKey => $node],
            'proxy_ip' => self::ipv4(SubscriptionClientIp::peer($request)) ?? '',
            'first_seen_at' => ($previous['ip'] ?? null) === $ip ? ($previous['first_seen_at'] ?? $now) : $now,
        ];

        // Heartbeats replace only their own node. The catalog contains keys, never IPs.
        Cache::put($cacheKey, $record, self::REFRESH_SECONDS + self::GRACE_SECONDS + 1);
        $index = Cache::get(self::INDEX_KEY, []);
        if (!isset($index[$nodeKey])) {
            try {
                Cache::lock(self::INDEX_KEY . ':lock', 5)->block(2, function () use ($nodeKey, $cacheKey) {
                    $index = Cache::get(self::INDEX_KEY, []);
                    if (isset($index[$nodeKey])) return;
                    if ($index) {
                        $live = Cache::many(array_values($index));
                        $index = array_filter($index, static fn ($key) => isset($live[$key]));
                    }
                    $index[$nodeKey] = $cacheKey;
                    Cache::forever(self::INDEX_KEY, $index);
                });
            } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
                // A later heartbeat can retry registration without breaking node sync.
            }
        }
        return $record;
    }

    public function reportedIpSet(): array
    {
        return array_fill_keys(array_column($this->records(), 'ip'), true);
    }

    public function isNodeExitIp($ip, ?array $reportedIps = null)
    {
        $ip = self::ipv4($ip);
        if (!$ip) return false;
        $reportedIps ??= $this->reportedIpSet();
        return isset($reportedIps[$ip]);
    }

    public function snapshot()
    {
        $records = array_values($this->withConfiguredNodeIps($this->records()));
        usort($records, function ($a, $b) {
            return (int)($b['last_seen_at'] ?? 0) <=> (int)($a['last_seen_at'] ?? 0);
        });

        $ips = [];
        $nodes = [];
        $lastSeenAt = 0;
        $reportedIps = [];
        $graceIps = [];
        $reportedNodes = [];
        foreach ($records as $record) {
            if (!empty($record['ip'])) {
                $ips[$record['ip']] = true;
                if (!empty($record['reported'])) {
                    $reportedIps[$record['ip']] = true;
                    if ($record['source'] === 'grace') $graceIps[$record['ip']] = true;
                }
            }
            if (!empty($record['nodes']) && is_array($record['nodes'])) {
                foreach ($record['nodes'] as $nodeKey => $node) {
                    $nodes[$nodeKey] = true;
                    if (!empty($node['reported'])) {
                        $reportedNodes[$nodeKey] = true;
                    }
                }
            } elseif (!empty($record['node_type']) || !empty($record['node_id'])) {
                $nodeKey = implode(':', [(string)($record['node_type'] ?? ''), (string)($record['node_id'] ?? '')]);
                $nodes[$nodeKey] = true;
                if (!empty($record['reported'])) {
                    $reportedNodes[$nodeKey] = true;
                }
            }
            $lastSeenAt = max($lastSeenAt, (int)($record['last_seen_at'] ?? 0));
        }

        return [
            'refresh_seconds' => self::REFRESH_SECONDS,
            'grace_seconds' => self::GRACE_SECONDS,
            'grace_ip_count' => count($graceIps),
            'ip_count' => count($ips),
            'node_count' => count($nodes),
            'reported_ip_count' => count($reportedIps),
            'reported_node_count' => count($reportedNodes),
            'pending_ip_count' => max(0, count($ips) - count($reportedIps)),
            'pending_node_count' => max(0, count($nodes) - count($reportedNodes)),
            'last_seen_at' => $lastSeenAt,
            'records' => $records
        ];
    }

    private function withConfiguredNodeIps(array $records)
    {
        $records = $this->markReportedRecords($records);

        try {
            $servers = (new ServerService())->getAllServers();
        } catch (\Throwable $e) {
            return $records;
        }

        return $this->mergeConfiguredServers($records, $servers);
    }

    private function mergeConfiguredServers(array $records, array $servers): array
    {
        $parents = [];
        foreach ($servers as $server) {
            if (($server['type'] ?? '') === 'v2node' && empty($server['parent_id'])) {
                $parents[$server['id']] = $server['name'] ?? '';
            }
        }
        foreach ($servers as $server) {
            if (!$this->isShownServer($server) || self::isWebsiteNode($server['name'] ?? '')) {
                continue;
            }

            $nodeType = (string)($server['type'] ?? '');
            $nodeId = (string)($server['id'] ?? '');
            $nodeName = $server['name'] ?? $nodeId;
            // A displayed line supplies the host; its parent owns the heartbeat.
            if ($nodeType === 'v2node' && !empty($server['parent_id']) && isset($parents[$server['parent_id']])) {
                $nodeId = (string)$server['parent_id'];
                $nodeName = $parents[$nodeId] ?: $nodeName;
                if (self::isWebsiteNode($nodeName)) continue;
            }
            if ($nodeType === '' || $nodeId === '') {
                continue;
            }

            $nodeKey = implode(':', [$nodeType, $nodeId]);
            $nodeHost = $this->serverHost($server);
            $ip = $this->nodeHostIp($nodeHost);
            if (!$ip) {
                continue;
            }

            $key = 'ip:' . $ip;
            $record = isset($records[$key]) && is_array($records[$key]) ? $records[$key] : [];
            $nodes = isset($record['nodes']) && is_array($record['nodes']) ? $record['nodes'] : [];
            if (!isset($nodes[$nodeKey])) {
                $nodes[$nodeKey] = [
                    'node_type' => $nodeType,
                    'node_id' => $nodeId,
                    'node_name' => (string)$nodeName,
                    'node_host' => $nodeHost,
                    'reported' => false,
                    'last_seen_at' => 0
                ];
            }

            $reported = !empty($record['reported']);
            $records[$key] = [
                'ip' => $ip,
                'node_type' => $reported ? (string)($record['node_type'] ?? $nodeType) : $nodeType,
                'node_id' => $reported ? (string)($record['node_id'] ?? $nodeId) : $nodeId,
                'node_name' => $this->nodeSummary($nodes),
                'nodes' => $nodes,
                'proxy_ip' => $reported ? (string)($record['proxy_ip'] ?? '') : '未上报',
                'reported' => $reported,
                'source' => $reported ? $record['source'] : 'dns',
                'first_seen_at' => (int)($record['first_seen_at'] ?? 0),
                'last_seen_at' => (int)($record['last_seen_at'] ?? 0)
            ];
        }

        return $records;
    }

    private function markReportedRecords(array $records)
    {
        $freshSince = time() - self::REFRESH_SECONDS;
        foreach ($records as $key => $record) {
            if (!is_array($record)) {
                continue;
            }
            $record['reported'] = true;
            if (!empty($record['nodes']) && is_array($record['nodes'])) {
                foreach ($record['nodes'] as $nodeKey => $node) {
                    if (is_array($node)) {
                        $node['reported'] = true;
                        $record['nodes'][$nodeKey] = $node;
                    }
                }
            }
            $record['source'] = $record['last_seen_at'] >= $freshSince ? 'report' : 'grace';
            $records[$key] = $record;
        }

        return $records;
    }

    private function isShownServer($server)
    {
        return is_array($server) && (!array_key_exists('show', $server) || (int)$server['show'] === 1);
    }

    private function serverHost(array $server)
    {
        foreach ([
            $server['host'] ?? '',
            $server['server_name'] ?? '',
            $server['listen_ip'] ?? '',
        ] as $host) {
            $host = trim((string)$host);
            if ($host !== '' && $host !== '0.0.0.0' && $host !== '::') {
                return $host;
            }
        }

        return '';
    }

    private function records(): array
    {
        $now = time();
        $cutoff = $now - self::REFRESH_SECONDS - self::GRACE_SECONDS;
        $index = Cache::get(self::INDEX_KEY, []);
        $values = Cache::many([...array_values($index), self::CACHE_KEY]);
        $active = [];
        foreach ($index as $nodeKey => $cacheKey) {
            $record = $values[$cacheKey] ?? null;
            if (is_array($record) && ($record['last_seen_at'] ?? 0) >= $cutoff) {
                $active[$nodeKey] = $record;
            }
        }

        // Read old heartbeats during rollout only. Never refresh the old key or
        // resurrect the former IP of a node which has already switched.
        foreach ((array)($values[self::CACHE_KEY] ?? []) as $record) {
            if (!is_array($record) || empty($record['ip'])) continue;
            $nodes = $record['nodes'] ?? [($record['node_type'] ?? '') . ':' . ($record['node_id'] ?? '') => $record];
            foreach ($nodes as $nodeKey => $node) {
                if (isset($index[$nodeKey]) || !is_array($node) || ($node['last_seen_at'] ?? 0) < $cutoff) continue;
                if (($active[$nodeKey]['last_seen_at'] ?? 0) >= $node['last_seen_at']) continue;
                $active[$nodeKey] = array_replace($record, $node, ['nodes' => [$nodeKey => $node]]);
            }
        }
        return $this->mergeByIp($active);
    }

    private function mergeByIp(array $records)
    {
        $merged = [];
        foreach ($records as $record) {
            if (!is_array($record) || empty($record['ip'])) {
                continue;
            }

            $ip = self::ipv4($record['ip']);
            if (!$ip) continue;
            $key = 'ip:' . $ip;
            $current = isset($merged[$key]) && is_array($merged[$key]) ? $merged[$key] : [];
            $nodes = isset($current['nodes']) && is_array($current['nodes']) ? $current['nodes'] : [];

            if (!empty($record['nodes']) && is_array($record['nodes'])) {
                foreach ($record['nodes'] as $nodeKey => $node) {
                    if (is_array($node) && !self::isWebsiteNode($node['node_name'] ?? '')) {
                        $nodes[$nodeKey] = $node;
                    }
                }
            } elseif (!empty($record['node_type']) || !empty($record['node_id'])) {
                if (self::isWebsiteNode($record['node_name'] ?? '')) continue;
                $nodeKey = implode(':', [(string)($record['node_type'] ?? ''), (string)($record['node_id'] ?? '')]);
                $nodes[$nodeKey] = [
                    'node_type' => (string)($record['node_type'] ?? ''),
                    'node_id' => (string)($record['node_id'] ?? ''),
                    'node_name' => (string)($record['node_name'] ?? ''),
                    'last_seen_at' => (int)($record['last_seen_at'] ?? 0)
                ];
            }

            if (!$nodes) continue;
            $lastSeenAt = max((int)($current['last_seen_at'] ?? 0), (int)($record['last_seen_at'] ?? 0));
            $useLatest = (int)($record['last_seen_at'] ?? 0) >= (int)($current['last_seen_at'] ?? 0);
            $merged[$key] = [
                'ip' => $ip,
                'node_type' => $useLatest ? (string)($record['node_type'] ?? '') : (string)($current['node_type'] ?? ''),
                'node_id' => $useLatest ? (string)($record['node_id'] ?? '') : (string)($current['node_id'] ?? ''),
                'node_name' => $this->nodeSummary($nodes),
                'nodes' => $nodes,
                'proxy_ip' => $useLatest ? (self::ipv4($record['proxy_ip'] ?? '') ?? '') : ($current['proxy_ip'] ?? ''),
                'first_seen_at' => min((int)($current['first_seen_at'] ?? $record['first_seen_at'] ?? time()), (int)($record['first_seen_at'] ?? time())),
                'last_seen_at' => $lastSeenAt
            ];
        }

        return $merged;
    }

    private function nodeSummary(array $nodes)
    {
        $names = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $name = trim((string)($node['node_name'] ?? ''));
            if ($name === '') {
                $name = trim((string)($node['node_id'] ?? ''));
            }
            if ($name !== '') {
                $names[$name] = true;
            }
        }

        $names = array_keys($names);
        if (!$names) {
            return '-';
        }

        $summary = implode(' / ', array_slice($names, 0, 2));
        if (count($names) > 2) {
            $summary .= ' 等' . count($names) . '个';
        }

        return $summary;
    }

    private function sourceIp(Request $request, $nodeHost = '')
    {
        $proxyIp = SubscriptionClientIp::peer($request);
        if ($proxyIp === '') return null;
        $ip = $proxyIp;
        if (SubscriptionClientIp::trusted($proxyIp, self::CLOUDFLARE_IPV4_CIDRS)) {
            $ip = SubscriptionClientIp::resolve($request, self::CLOUDFLARE_IPV4_CIDRS);
            if ($ip === $proxyIp) $ip = '';
        }

        // Never allowlist a proxy or pick a different hop from the forwarding chain.
        // For an IPv6 heartbeat use only the node host from panel configuration.
        return self::ipv4($ip) ?? $this->nodeHostIp($nodeHost);
    }

    private function nodeHostIp($nodeHost)
    {
        $nodeHost = trim((string)$nodeHost);
        if (in_array($nodeHost, ['', '0.0.0.0', '1.1.1.1'], true)) {
            return null;
        }

        if (filter_var($nodeHost, FILTER_VALIDATE_IP)) {
            return self::ipv4($nodeHost);
        }

        if (!filter_var($nodeHost, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) return null;
        $ips = Cache::remember('SUB_RULE_NODE_A:' . sha1($nodeHost), 15,
            static fn () => @gethostbynamel($nodeHost) ?: []);
        return self::ipv4($ips[0] ?? null);
    }

}
