<?php

namespace App\Http\Controllers\Api;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Http\Controllers\Controller;
use App\Support\TokenAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class EffectiveAccessController extends Controller
{
    #[OA\Get(
        path: '/access/me',
        operationId: 'access.me',
        summary: '自分の実効Feature・Permission・現在のトークンのスコープを取得する',
        description: '`token_scopes`は現在のトークンのability。通常のログイン(フルアクセス)は`["*"]`、連携の限定トークンはその許可する操作の配列。MCPは実行時にこれで許可を照合する。',
        tags: ['認証'],
        responses: [
            new OA\Response(response: 200, description: 'features・permissions・global_permissions・explanation・token_scopes'),
            new OA\Response(response: 403, description: 'アカウントが利用できない(退職・無効化・停止・承認待ち)。本文に`error_code: "account_inactive"`を含む。機能・権限不足の403には`error_code`は付かない'),
        ],
    )]
    public function __invoke(Request $request, EffectiveAccessResolver $resolver): JsonResponse
    {
        return response()->json([
            'features' => $resolver->features($request->user()),
            'permissions' => $resolver->permissions($request->user()),
            'global_permissions' => $resolver->permissions($request->user())->filter(fn (string $permission) => $resolver->hasGlobalPermission($request->user(), $permission))->values(),
            'explanation' => $resolver->explain($request->user()),
            'token_scopes' => $this->tokenScopes($request),
        ]);
    }

    /**
     * 現在のトークンのability。フルアクセスは`["*"]`。
     *
     * @return array<int, string>
     */
    private function tokenScopes(Request $request): array
    {
        if (TokenAccess::hasFullAccess($request)) {
            return ['*'];
        }

        return array_values($request->user()->currentAccessToken()->abilities);
    }
}
