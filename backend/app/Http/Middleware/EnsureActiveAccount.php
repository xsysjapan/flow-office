<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $principal = $request->user();
        if ($principal instanceof User) {
            $accountStatus = $principal->account_status ?? $principal->newQuery()->whereKey($principal->getKey())->value('account_status');
            if (! in_array($accountStatus, ['active', 'leave'], true)) {
                // MCP連携が退職・無効化を機械的に判定するため error_code を付ける(変更セット 20261223-mcp-revocation-policy)。
                return response()->json(['message' => 'このアカウントは現在利用できません。', 'error_code' => 'account_inactive'], 403);
            }
        }

        return $next($request);
    }
}
