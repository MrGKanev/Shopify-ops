<?php

namespace App\Http\Middleware;

use App\Models\McpAccessToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMcpToken
{
    /**
     * MCP clients are AI agents: tool descriptions, errors and validation messages are kept in English regardless of the UI locale.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();
        $token = is_string($bearer) && str_starts_with($bearer, 'ops_')
            ? McpAccessToken::query()->with(['user', 'store'])->where('token_hash', hash('sha256', $bearer))->where('expires_at', '>', now())->first()
            : null;
        $user = $token?->user;
        if ($token === null || $user === null || $token->store === null
            || ! $user->can('run-audits') || ! $user->stores()->whereKey($token->store_id)->exists()) {
            return response()->json(['error' => 'Invalid or expired MCP token.'], 401);
        }
        app()->setLocale('en');
        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('activeStore', $token->store);
        $request->attributes->set('mcpToken', $token);
        $token->update(['last_used_at' => now()]);

        return $next($request);
    }
}
