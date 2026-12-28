<?php

namespace App\Http\Controllers\Api;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\BlockOAuthClient;
use App\Domain\Integration\Commands\UnblockOAuthClient;
use App\Domain\Integration\Services\ApplicationClientTrustPolicy;
use App\Domain\Integration\Services\OAuthClientAccessResolver;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * 管理者によるOAuth2クライアントのブロック・ブロック解除(権限`oauth_client.trust`(全社)。ルートで判定。
 * docs/changesets/20261227-oauth-client-trust 論点5)。ブロックは信頼とは別の軸で、連携の無効化・クライアントの削除とも別の状態。
 * 1回の呼び出しで1つのCommandを発行する(原則17)。
 */
#[OA\Tag(name: 'OAuth2クライアント', description: 'OAuth2クライアントの信頼・リフレッシュトークンの更新方式(ログイン済みの全ユーザー。自分が関わるクライアントに限る)')]
class OAuthClientBlockController extends Controller
{
    #[OA\Post(
        path: '/admin/oauth-clients/{clientId}/block',
        operationId: 'admin.oauthClients.block',
        summary: 'OAuth2クライアントをブロックする(権限 oauth_client.trust)',
        description: 'ブロック中は、新しい許可を拒否し(422 error_code=client_blocked)、既存の連携のAPI・MCPの呼び出しを403(error_code=client_blocked)で止める。トークンは失効させず、更新(リフレッシュ)は通り、解除で再接続なしに元に戻る。信頼の状態は変えない。すでにブロック中なら何もせず200。client_idの無い旧い連携はブロックできない。',
        tags: ['OAuth2クライアント'],
        parameters: [new OA\Parameter(name: 'clientId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [new OA\Property(property: 'note', type: 'string', nullable: true, maxLength: 500)])),
        responses: [
            new OA\Response(response: 200, description: 'data: OAuth2クライアントの状態'),
            new OA\Response(response: 403, description: '権限 oauth_client.trust が無い'),
            new OA\Response(response: 404, description: '存在しないclient_id'),
        ],
    )]
    public function block(Request $request, string $clientId, OAuthClientAccessResolver $resolver, CommandBus $commandBus, ApplicationClientTrustPolicy $policy): JsonResponse
    {
        $data = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $context = $resolver->resolveForAdmin($clientId);

        $commandBus->dispatch(new BlockOAuthClient($clientId, $request->user()->id, $context, $data['note'] ?? null));

        return response()->json(['data' => $policy->stateOf($clientId, $context->redirectUris, $context->preRegistered, $context->clientName)->toArray()]);
    }

    #[OA\Delete(
        path: '/admin/oauth-clients/{clientId}/block',
        operationId: 'admin.oauthClients.unblock',
        summary: 'OAuth2クライアントのブロックを解除する(権限 oauth_client.trust)',
        description: 'ブロック中でなければ何もせず200。連携の無効化は解除しない(別の状態)。',
        tags: ['OAuth2クライアント'],
        parameters: [new OA\Parameter(name: 'clientId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [new OA\Property(property: 'note', type: 'string', nullable: true, maxLength: 500)])),
        responses: [
            new OA\Response(response: 200, description: 'data: OAuth2クライアントの状態'),
            new OA\Response(response: 403, description: '権限 oauth_client.trust が無い'),
            new OA\Response(response: 404, description: '存在しないclient_id'),
        ],
    )]
    public function unblock(Request $request, string $clientId, OAuthClientAccessResolver $resolver, CommandBus $commandBus, ApplicationClientTrustPolicy $policy): JsonResponse
    {
        $data = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $context = $resolver->resolveForAdmin($clientId);

        $commandBus->dispatch(new UnblockOAuthClient($clientId, $request->user()->id, $context, $data['note'] ?? null));

        return response()->json(['data' => $policy->stateOf($clientId, $context->redirectUris, $context->preRegistered, $context->clientName)->toArray()]);
    }
}
