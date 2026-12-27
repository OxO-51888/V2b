<?php

namespace App\Modules\ClientGateway;

/** Project only unconditional subscription lists, never the whole proxy configuration. */
final class SubscriptionRoutingPolicy
{
    private const MAX_TEMPLATE = 2097152;
    private const MAX_ITEMS = 4096;
    private const MAX_BYTES = 196608;

    public static function changedSince(string $known): ?array
    {
        $file = base_path('resources/rules/custom.sing-box.json');
        if (!is_file($file)) return null;
        $bytes = file_get_contents($file, false, null, 0, self::MAX_TEMPLATE + 1);
        if ($bytes === false || strlen($bytes) > self::MAX_TEMPLATE) return null;
        // Long-lived workers keep only the latest projection. Hash the bytes
        // rather than mtime so a rollback or same-second edit is visible.
        static $cache = null;
        $key = hash('sha256', $bytes);
        if (($cache['key'] ?? null) !== $key) {
            $cache = ['key' => $key, 'policy' => self::extract($bytes)];
        }
        $policy = $cache['policy'];
        return $policy && $policy['sha256'] !== $known ? $policy : null;
    }

    private static function extract(string $bytes): ?array
    {
        $rules = json_decode($bytes, false, 64, JSON_THROW_ON_ERROR)->route->rules ?? null;
        if (!is_array($rules)) return null;
        $groups = ['reject' => [], 'proxy' => [], 'cidrs' => []];
        $count = 0;
        $hasNetworks = false;
        foreach ($rules as $rule) {
            if (!is_object($rule)) return null;
            $reject = ($rule->action ?? '') === 'reject';
            $proxy = ($rule->outbound ?? '') === '节点选择';
            if (!$reject && !$proxy) continue;
            if (!property_exists($rule, 'domain_suffix') && !property_exists($rule, 'ip_cidr')) continue;
            // Dropping a port, process, inversion, etc. would make a conditional
            // rule apply to unrelated traffic. Refuse the entire new revision.
            $field = property_exists($rule, 'domain_suffix') ? 'domain_suffix' : 'ip_cidr';
            $allowed = $reject ? ['action', 'domain_suffix'] : ['action', 'outbound', $field];
            if (array_diff(array_keys((array) $rule), $allowed)
                || ($proxy && ($rule->action ?? 'route') !== 'route')
                || !is_array($rule->$field)) return null;
            $group = $reject ? 'reject' : ($field === 'ip_cidr' ? 'cidrs' : 'proxy');
            if ($group === 'cidrs') $hasNetworks = true;
            foreach ($rule->$field as $value) {
                if (++$count > self::MAX_ITEMS || !is_string($value)
                    || isset($groups['reject'][$value]) || isset($groups['proxy'][$value]) || isset($groups['cidrs'][$value])
                    || !($group === 'cidrs' ? self::network($value) : self::domain($value))) return null;
                $groups[$group][$value] = true;
            }
        }
        if (!$hasNetworks || !$groups['reject'] || !$groups['proxy']) return null;
        $lists = array_map('array_keys', $groups);
        $canonical = json_encode(array_values($lists), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($canonical) > self::MAX_BYTES) return null;
        return ['schemaVersion' => 1, 'sha256' => hash('sha256', $canonical)] + $lists;
    }

    private static function domain(string $host): bool
    {
        if (strlen($host) > 253 || !str_contains($host, '.')) return false;
        $labels = explode('.', $host);
        foreach ($labels as $label) {
            if (!preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $label)) return false;
        }
        return (bool) preg_match('/[a-z]/', end($labels));
    }

    private static function network(string $network): bool
    {
        if (!preg_match('~\A([a-f0-9:.]{1,45})/([1-9][0-9]{0,2})\z~', $network, $matches)) return false;
        $bits = (int) $matches[2];
        $v6 = str_contains($matches[1], ':');
        if ($v6 && str_contains($matches[1], '.')) return false;
        return ($v6 ? ($bits >= 16 && $bits <= 128) : ($bits >= 8 && $bits <= 32))
            && filter_var($matches[1], FILTER_VALIDATE_IP, $v6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4) !== false;
    }
}
