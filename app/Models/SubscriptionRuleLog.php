<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionRuleLog extends Model
{
    public const NODE_EXIT_BYPASS = 'node_exit_ip_bypass';
    public const NODE_OBSERVATION = 'node_alive_observation';

    public function scopeForRiskAnalysis($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('reason')->orWhereNotIn('reason', [self::NODE_EXIT_BYPASS, self::NODE_OBSERVATION]);
        });
    }

    protected $table = 'v2_subscription_rule_log';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'rule_id' => 'integer',
        'user_id' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp'
    ];

    // Keep the original reason visible to the policy, AI and user explanation code.
    public function getReasonAttribute($value)
    {
        return is_string($value) ? explode('|reset:', $value, 2)[0] : $value;
    }

    public function getResetResultAttribute()
    {
        return explode('|reset:', (string)($this->attributes['reason'] ?? ''), 2)[1] ?? null;
    }

    public function recordResetResult(string $result): void
    {
        try {
            $reason = $this->getRawOriginal('reason');
            $tagged = $reason . '|reset:' . $result;
            if (!$reason || strlen($tagged) > 64 || str_contains($reason, '|reset:')) return;
            static::whereKey($this->getKey())->where('reason', $reason)->update(['reason' => $tagged]);
        } catch (\Throwable $ignored) {
            // An audit write must never change the outcome of an already attempted reset.
        }
    }

    public function rule()
    {
        return $this->belongsTo(SubscriptionRule::class, 'rule_id', 'id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
}
