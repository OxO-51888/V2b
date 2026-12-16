<?php

namespace App\Modules\Security;

class SubscriptionLogPrivacy
{
    public static function text($value, array $secrets, int $length): string
    {
        $text = (string)$value;
        foreach ($secrets as $secret) {
            if (!is_string($secret) || $secret === '') continue;
            $text = str_replace([$secret, rawurlencode($secret)], '[redacted]', $text);
        }
        $text = preg_replace('/([?&](?:token|access_token|key|password|uuid)=)[^\s&#]*/i', '$1[redacted]', $text);
        return mb_strcut(preg_replace('/[\x00-\x1f\x7f]/', ' ', $text), 0, $length, 'UTF-8');
    }

    public static function referer($value): string
    {
        $parts = parse_url((string)$value);
        if (!is_array($parts) || !isset($parts['host']) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true)) return '';
        return substr($parts['scheme'] . '://' . $parts['host'], 0, 512);
    }
}
