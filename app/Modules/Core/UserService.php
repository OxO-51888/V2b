<?php

namespace App\Modules\Core;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\SubscriptionRule;
use App\Models\User;

class UserService
{
    private function calcResetDayByMonthFirstDay()
    {
        $today = date('d');
        $lastDay = date('d', strtotime('last day of +0 months'));
        return $lastDay - $today;
    }

    private function calcResetDayByExpireDay(int $expiredAt)
    {
        $day = date('d', $expiredAt);
        $today = date('d');
        $lastDay = date('d', strtotime('last day of +0 months'));
        if ((int)$day >= (int)$today && (int)$day >= (int)$lastDay) {
            return $lastDay - $today;
        }
        if ((int)$day >= (int)$today) {
            return $day - $today;
        }

        return $lastDay - $today + $day;
    }

    private function calcResetDayByYearFirstDay(): int
    {
        $nextYear = strtotime(date("Y-01-01", strtotime('+1 year')));
        return (int)(($nextYear - time()) / 86400);
    }

    private function calcResetDayByYearExpiredAt(int $expiredAt): int
    {
        $md = date('m-d', $expiredAt);
        $nowYear = strtotime(date("Y-{$md}"));
        $nextYear = strtotime('+1 year', $nowYear);
        if ($nowYear > time()) {
            return (int)(($nowYear - time()) / 86400);
        }
        return (int)(($nextYear - time()) / 86400);
    }

    public function getResetDay(User $user)
    {
        if (!isset($user->plan)) {
            if ($user->plan_id === NULL) return null;
            $user->plan = Plan::find($user->plan_id);
        }
        if ($user->expired_at <= time() || $user->expired_at === NULL) return null;
        // if reset method is not reset
        if ($user->plan->reset_traffic_method === 2) return null;
        switch (true) {
            case ($user->plan->reset_traffic_method === NULL): {
                $resetTrafficMethod = config('v2board.reset_traffic_method', 0);
                switch ((int)$resetTrafficMethod) {
                    // month first day
                    case 0:
                        return $this->calcResetDayByMonthFirstDay();
                    // expire day
                    case 1:
                        return $this->calcResetDayByExpireDay($user->expired_at);
                    // no action
                    case 2:
                        return null;
                    // year first day
                    case 3:
                        return $this->calcResetDayByYearFirstDay();
                    // year expire day
                    case 4:
                        return $this->calcResetDayByYearExpiredAt($user->expired_at);
                }
                break;
            }
            case ($user->plan->reset_traffic_method === 0): {
                return $this->calcResetDayByMonthFirstDay();
            }
            case ($user->plan->reset_traffic_method === 1): {
                return $this->calcResetDayByExpireDay($user->expired_at);
            }
            case ($user->plan->reset_traffic_method === 2): {
                return null;
            }
            case ($user->plan->reset_traffic_method === 3): {
                return $this->calcResetDayByYearFirstDay();
            }
            case ($user->plan->reset_traffic_method === 4): {
                return $this->calcResetDayByYearExpiredAt($user->expired_at);
            }
        }
        return null;
    }

    public function getResetPeriod(User $user)
    {
        if ($user->plan_id === NULL) return null;
        $plan = Plan::find($user->plan_id);
        if ($user->expired_at <= time() || $user->expired_at === NULL) return null;
        // if reset method is not reset
        if ($plan->reset_traffic_method === 2) return null;
        switch (true) {
            case ($plan->reset_traffic_method === NULL) : {
                $resetTrafficMethod = config('v2board.reset_traffic_method', 0);
                switch ((int)$resetTrafficMethod) {
                    case 0:
                        return 1;
                    case 1:
                        return 30;
                    case 2:
                        return null;
                    case 3:
                        return 12;
                    case 4:
                        return 365;
                }
                break;
            }
            case ($plan->reset_traffic_method === 0): {
                return 1;
            }
            case ($plan->reset_traffic_method === 1): {
                return 30;
            }
            case ($plan->reset_traffic_method === 2): {
                return null;
            }
            case ($plan->reset_traffic_method === 3): {
                return 12;
            }
            case ($plan->reset_traffic_method === 4): {
                return 365;
            }
        }    
        return null;
    }

    public function getNewPeriodImpact(User $user): ?array
    {
        if (!$user->plan_id || $user->expired_at === null || $user->expired_at <= time()) {
            return null;
        }
        // Reset-day lookup attaches the plan; preview must not mutate the account model.
        $preview = clone $user;
        $preview->plan = Plan::find($user->plan_id);
        if (!$preview->plan) {
            return null;
        }
        $days = $this->getResetDay($preview);
        $period = $this->getResetPeriod($preview);
        if ($days === null || !in_array($period, [1, 30, 12, 365], true)) {
            return null;
        }
        if ($period === 1 || $period === 12) {
            $days = $period = $period === 1 ? 30 : 365;
        }
        if ($days <= 0) {
            $days = $period;
        }
        $expires = (int) $user->expired_at - $days * 86400;
        $enoughTime = ($period + 1) * 86400 < $user->expired_at - time();
        $method = (int) ($preview->plan->reset_traffic_method ?? config('v2board.reset_traffic_method', 0));
        return [
            'deduct_days' => (int) $days,
            'current_expired_at' => (int) $user->expired_at,
            'new_expired_at' => $expires,
            'new_expired_date' => date('Y-m-d', $expires),
            'next_reset_date' => $enoughTime ? $this->nextResetDate($method, $expires, time()) : null,
            'has_enough_time' => $enoughTime,
        ];
    }

    private function nextResetDate(int $method, int $expires, int $now): ?string
    {
        if (!in_array($method, [0, 1, 3, 4], true)) {
            return null;
        }
        $today = (new \DateTimeImmutable('@' . $now))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))->setTime(0, 0);
        $monthly = $method === 0 || $method === 1;
        $base = $monthly ? $today->modify('first day of this month') : $today->setDate((int) $today->format('Y'), 1, 1);
        // Match reset:traffic, including short months and the final 25-day exclusion.
        // A leap-day anniversary can be eight years away across a non-leap century.
        for ($offset = 0; $offset < ($monthly ? 2 : 9); $offset++) {
            $cycle = $base->modify('+' . $offset . ($monthly ? ' months' : ' years'));
            $year = (int) $cycle->format('Y');
            $month = $monthly ? (int) $cycle->format('n') : ($method === 3 ? 1 : (int) date('n', $expires));
            $day = $method === 0 || $method === 3 ? 1 : (int) date('j', $expires);
            if ($method === 1) {
                $day = min($day, (int) $cycle->format('t'));
            }
            if (!checkdate($month, $day, $year)) {
                continue;
            }
            $candidate = $cycle->setDate($year, $month, $day);
            $timestamp = $candidate->getTimestamp();
            if ($timestamp <= $today->getTimestamp() || $timestamp >= $expires) {
                continue;
            }
            if ($method === 1 && $timestamp >= $expires - 2160000) {
                return null;
            }
            return $candidate->format('Y-m-d');
        }
        return null;
    }

    public function isAvailable(User $user)
    {
        if (!$user->banned && $user->transfer_enable && ($user->expired_at > time() || $user->expired_at === NULL)) {
            return true;
        }
        return false;
    }

    public function getAvailableUsers()
    {
        return User::whereRaw('u + d < transfer_enable')
            ->where(function ($query) {
                $query->where('expired_at', '>=', time())
                ->orWhereNull('expired_at');
            })
            ->where('banned', 0)
            ->get();
    }

    public function getDeviceLimitedUsers()
    {
        $query = User::whereRaw('u + d < transfer_enable')
            ->where(function ($query) {
                $query->where('expired_at', '>=', time())
                ->orWhereNull('expired_at');
            })
            ->where('banned', 0)
            ->select('id');

        $nodeOnlineRuleEnabled = SubscriptionRule::where('type', 'node_alive_ip_over_limit')
            ->where('enabled', 1)
            ->exists();

        if (!$nodeOnlineRuleEnabled) {
            $query->where('device_limit','>', 0);
        }

        return $query->get();
    }

    public function getUnAvailbaleUsers()
    {
        return User::where(function ($query) {
            $query->where('expired_at', '<', time())
                ->orWhere('expired_at', 0);
        })
            ->where(function ($query) {
            $query->where('plan_id', NULL)
                ->orWhere('transfer_enable', 0);
        })
            ->get();
    }

    public function getUsersByIds($ids)
    {
        return User::whereIn('id', $ids)->get();
    }

    public function getAllUsers()
    {
        return User::all();
    }

    public function addBalance(int $userId, int $balance):bool
    {
        $user = User::lockForUpdate()->find($userId);
        if (!$user) {
            return false;
        }
        $user->balance = $user->balance + $balance;
        if ($user->balance < 0) {
            return false;
        }
        if (!$user->save()) {
            return false;
        }
        return true;
    }

    public function isNotCompleteOrderByUserId(int $userId): bool
    {
        return Order::where('user_id', $userId)
            ->whereIn('status', [0, 1])
            ->exists();
    }

    public function trafficFetch(array $server, string $protocol, array $data)
    {
        TrafficFetchJob::dispatch($data, $server, $protocol);
        StatUserJob::dispatch($data, $server, $protocol, 'd');
        StatServerJob::dispatch($data, $server, $protocol, 'd');
    }

    public static function getMaxId()
    {
        return User::max('id');
    }
}
