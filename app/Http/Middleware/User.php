<?php

namespace App\Http\Middleware;

use App\Services\AuthService;
use Closure;

class User
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $authorization = $request->input('auth_data') ?? $request->header('authorization');
        if (!$authorization) abort(403, '未登录或登陆已过期');

        $lookupFailed = false;
        $user = AuthService::decryptAuthData($authorization, $lookupFailed);
        if ($lookupFailed) abort(503, '暂时无法验证登录状态，请稍后重试');
        if (!$user) abort(403, '未登录或登陆已过期', ['X-Panel-Session' => 'expired']);
        $request->merge([
            'user' => $user
        ]);
        return $next($request);
    }
}
