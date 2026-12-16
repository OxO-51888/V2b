<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class SubscriptionRule extends Model
{
    public static function policyRevision(): string
    {
        return (string) Cache::get('SUB_RULE_POLICY_REVISION', 'policy-v2');
    }

    protected static function booted(): void
    {
        $invalidate = static function (): void {
            Cache::forever('SUB_RULE_POLICY_REVISION', bin2hex(random_bytes(16)));
        };
        static::saved($invalidate);
        static::deleted($invalidate);
    }

    protected $table = 'v2_subscription_rule';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'enabled' => 'integer',
        'condition_value' => 'integer',
        'sort' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp'
    ];
}
