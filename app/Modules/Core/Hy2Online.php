<?php
namespace App\Modules\Core;

use App\Models\User;
use App\Modules\Security\SubscriptionRuleService;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class Hy2Online
{
    private static function interval(string $setting): int
    {
        $seconds = (int) config('v2board.' . $setting, 60);
        return $seconds > 0 ? max(5, $seconds) : 60;
    }

    private static function legacyKey(int $uid, string $generation): string
    {
        return 'hy2:reset:' . DB::connection()->getDatabaseName() . ':' . $uid . ':' . $generation;
    }

    private function ticketKey(int $node): string
    {
        return 'hy2:slots:' . DB::connection()->getDatabaseName() . ':' . $node;
    }

    // A one-use fence prevents a timed-out full report from undoing a later grant.
    public function ticket(int $node): string
    {
        $ticket = bin2hex(random_bytes(16));
        if (!Cache::put($this->ticketKey($node), $ticket, 60)) abort(503, 'Slot fence unavailable');
        return $ticket;
    }

    private static function normalizeIp($ip): string
    {
        if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new HttpException(422, 'Invalid online IP');
        }
        $packed = inet_pton($ip);
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) $packed = substr($packed, 12);
        return inet_ntop($packed);
    }

    public function claim(int $node, array $groups, array $data): bool
    {
        $uid = $data['uid'] ?? null;
        $generation = $data['generation'] ?? null;
        if (count($data) !== 3 || !is_int($uid) || $uid < 1 || $uid > 4294967295
            || !is_string($generation) || !preg_match('/\A[a-f0-9]{64}\z/', $generation)) {
            throw new HttpException(422, 'Invalid slot request');
        }
        $ip = self::normalizeIp($data['ip'] ?? null);
        return DB::transaction(function () use ($node, $groups, $uid, $generation, $ip) {
            // Same order as snapshot replacement. The user lock arbitrates the last
            // free address across nodes, including when there are no online rows yet.
            DB::table('v2_server_v2node')->where('id', $node)->lockForUpdate()->first(['id']);
            $user = DB::table('v2_user')->where('id', $uid)->whereIn('group_id', $groups)
                ->where('banned', 0)->whereRaw('u + d < transfer_enable')->lockForUpdate()
                ->first(['uuid', 'device_limit', 'expired_at']);
            $now = now()->timestamp;
            if (!$user || ($user->expired_at !== null && $user->expired_at < $now)
                || !hash_equals(hash('sha256', $user->uuid), $generation)) return false;
            $all = $local = [];
            $rows = DB::table('v2_hy2_online')->where('user_id', $uid)->where('expires_at', '>=', $now)
                ->lockForUpdate()->get(['node_id', 'ips']);
            foreach ($rows as $row) {
                $ips = array_fill_keys(json_decode($row->ips, true, 4, JSON_THROW_ON_ERROR), true);
                $all += $ips;
                if ((int)$row->node_id === $node) $local = $ips;
            }
            if (!isset($all[$ip]) && $user->device_limit > 0 && count($all) >= $user->device_limit) return false;
            $local[$ip] = true;
            if (count($local) > 256) return false;
            Cache::forget($this->ticketKey($node));
            DB::table('v2_hy2_online')->updateOrInsert(['node_id' => $node, 'user_id' => $uid], [
                'ips' => json_encode(array_keys($local)), 'observed_at' => $now,
                'expires_at' => $now + max(60, self::interval('server_push_interval') * 2 + 15),
            ]);
            return true;
        }, 3);
    }

    public static function resetCredentials(User $user): bool
    {
        return DB::transaction(function () use ($user) {
            $user->uuid = Helper::guid(true);
            $user->token = Helper::guid();
            if (!$user->save()) return false;
            DB::table('v2_hy2_online')->where('user_id', $user->id)->delete();

            // Legacy nodes cannot identify the session generation. Allow one pull and one push
            // to drain. A rollback leaves an unreachable cache key, never a ban on the old UUID.
            $key = self::legacyKey($user->id, hash('sha256', $user->uuid));
            $seconds = self::interval('server_pull_interval') + self::interval('server_push_interval') + 15;
            if (!Cache::put($key, true, $seconds)) {
                throw new \RuntimeException('Unable to secure online reset');
            }
            return true;
        }, 3);
    }

    // Called inside the replacement transaction. Shared user locks serialize with UUID resets,
    // but independent nodes can still report the same users concurrently.
    private function staleReports(array $generations): array
    {
        $stale = [];
        ksort($generations, SORT_NUMERIC);
        foreach (array_chunk($generations, 500, true) as $chunk) {
            $users = DB::table('v2_user')->whereIn('id', array_keys($chunk))->orderBy('id')
                ->sharedLock()->pluck('uuid', 'id');
            $legacy = [];
            foreach ($chunk as $uid => $sent) {
                $uuid = (string) ($users[$uid] ?? '');
                $current = hash('sha256', $uuid);
                if ($sent !== null) {
                    if ($uuid === '' || !hash_equals($current, $sent)) $stale[] = $uid;
                } elseif ($uuid !== '') {
                    $legacy[self::legacyKey($uid, $current)] = $uid;
                }
            }
            if ($legacy) {
                foreach (Cache::many(array_keys($legacy)) as $key => $blocked) {
                    if ($blocked) $stale[] = $legacy[$key];
                }
            }
        }
        return $stale;
    }

    public function replace(Request $request, int $node, array $data): int
    {
        if (count($data) > 10000) throw new HttpException(413, 'Too many online users');
        $reports = $generations = [];
        $interval = self::interval('server_push_interval');
        $observed=now()->timestamp;
        // Keep one missed heartbeat plus jitter, without prolonging stale entries on every read.
        $ttl = max(60, $interval * 2 + 15);
        foreach ($data as $uid => $ips) {
            if (!is_int($uid) || $uid < 1 || $uid > 4294967295 || !is_array($ips)) {
                throw new HttpException(422, 'Invalid online user');
            }
            $generation = null;
            if (!array_is_list($ips)) {
                $generation = $ips['generation'] ?? null;
                if (count($ips) !== 2 || !is_string($generation) || !preg_match('/\A[a-f0-9]{64}\z/', $generation)
                    || !is_array($ips['ips'] ?? null) || !array_is_list($ips['ips'])) {
                    throw new HttpException(422, 'Invalid online report');
                }
                $ips = $ips['ips'];
            }
            if (count($ips) > 256) throw new HttpException(422, 'Too many online addresses');
            $generations[$uid] = $generation;
            $normalized = [];
            foreach ($ips as $ip) {
                $normalized[self::normalizeIp($ip)] = true;
            }
            if (!$normalized) continue;
            $reports[$uid] = ['node_id' => $node, 'user_id' => $uid,
                'ips' => json_encode(array_keys($normalized)), 'observed_at'=>$observed, 'expires_at' => $observed + $ttl];
        }
        $ticket = $request->header('X-Hy2-Slot-Ticket');
        [$rows, $count] = DB::transaction(function () use ($node, $reports, $generations, $observed, $ticket) {
            // Serialize full replacement for one node; different nodes never overwrite each other.
            DB::table('v2_server_v2node')->where('id', $node)->lockForUpdate()->first();
            if ($ticket !== null) {
                if (!preg_match('/\A[a-f0-9]{32}\z/', $ticket)
                    || !hash_equals((string)Cache::get($this->ticketKey($node)), $ticket)) {
                    throw new HttpException(409, 'Expired slot ticket');
                }
                Cache::forget($this->ticketKey($node));
            }
            $stale = $this->staleReports($generations);
            $rows = array_diff_key($reports, array_flip($stale));
            // A late old-generation entry must not erase a fresh connection for this user.
            $existing = DB::table('v2_hy2_online')->where('node_id', $node);
            $existing->whereNotIn('user_id', $stale)->delete();
            foreach (array_chunk($rows, 250) as $chunk) DB::table('v2_hy2_online')->insert($chunk);
            $count = $stale ? DB::table('v2_hy2_online')->where('node_id', $node)
                ->where('expires_at', '>=', $observed)->count() : count($rows);
            return [$rows, $count];
        }, 3);
        $expired=DB::table('v2_hy2_online')->where('expires_at','<',$observed)->limit(250)->get(['node_id','user_id']);
        if ($expired->isNotEmpty()) {
            DB::table('v2_hy2_online')->where('expires_at','<',$observed)->where(function ($q) use ($expired) {
                foreach ($expired as $row) $q->orWhere(fn ($pair) => $pair->where('node_id',$row->node_id)->where('user_id',$row->user_id));
            })->delete();
        }
        if (!DB::table('v2_subscription_rule')->where('type', 'node_alive_ip_over_limit')->where('enabled', 1)->exists()) return $count;
        $rules=app(SubscriptionRuleService::class);
        foreach (array_chunk(array_column($rows,'user_id'),500) as $ids) {
            $states=$this->states($ids);
            foreach ($ids as $id) {
                $state=$states[$id];
                $rules->guardNodeAliveIp($request,$id,$state,$state['alive_ip'],'v2node',$node);
            }
        }
        return $count;
    }

    public function states(array $ids): array
    {
        $states = []; $ips = [];
        foreach (DB::table('v2_hy2_online')->whereIn('user_id', $ids)->where('expires_at', '>=', now()->timestamp)->cursor() as $row) {
            $list = json_decode($row->ips, true, 4, JSON_THROW_ON_ERROR);
            foreach ($list as $ip) $ips[$row->user_id][$ip] = true;
            $states[$row->user_id]['v2node' . $row->node_id] = ['aliveips' => $list, 'lastupdateAt' => $row->observed_at];
        }
        foreach ($ids as $id) $states[$id]['alive_ip'] = count($ips[$id] ?? []);
        return $states;
    }

    private function userState(int $uid): array
    {
        return $this->states([$uid])[$uid];
    }

    public function counts(array $groups): array
    {
        $users = DB::table('v2_user')->whereIn('group_id', $groups)->where('device_limit', '>', 0)->select('id');
        $ips = [];
        foreach (DB::table('v2_hy2_online')->whereIn('user_id', $users)->where('expires_at', '>=', now()->timestamp)->cursor() as $row) {
            foreach (json_decode($row->ips, true, 4, JSON_THROW_ON_ERROR) as $ip) $ips[$row->user_id][$ip] = true;
        }
        return array_map('count', $ips);
    }
}
