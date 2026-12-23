<?php

namespace App\Http\Controllers\Api;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RevokeIntegrationOnMcpNotice;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * mcpが自分の連携トークンを失効したこと(`token_revoked`)・再接続で旧連携を置き換えたこと(`replaced`)を、
 * サーバー間で通知する(changesets/20261223-integration-revocation-sync 決定4・5)。`McpLinkExchangeController`と同じ
 * `X-Mcp-Link-Secret`の共有シークレットだけで認証する。
 *
 * 1回の呼び出しで`RevokeIntegrationOnMcpNotice`を1つdispatchするだけ(原則17)。判定はHandlerにある。
 * 該当しない通知(存在しない・失効済み・別の持ち主・メール不一致など)も204で応答し、変更しない。
 * 持ち主のメールはログ・イベントに出さない。
 */
class McpLinkRevokeController extends Controller
{
    #[OA\Post(
        path: '/integrations/mcp-link/revoke',
        operationId: 'integrations.mcpLinkRevoke',
        summary: 'mcpの連携の失効を通知する(サーバー間。changesets/20261223-integration-revocation-sync)',
        tags: ['API・MCP連携'],
        parameters: [new OA\Parameter(name: 'X-Mcp-Link-Secret', in: 'header', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['integration_id', 'reason', 'owner_email'],
            properties: [
                new OA\Property(property: 'integration_id', type: 'string'),
                new OA\Property(property: 'reason', type: 'string', enum: ['token_revoked', 'replaced']),
                new OA\Property(property: 'owner_email', type: 'string', description: 'mcpの連携の持ち主のメール。大文字小文字を無視して照合する'),
                new OA\Property(property: 'replaced_by', type: 'string', nullable: true, description: 'reasonがreplacedのとき必須。新しい連携のID'),
            ],
        )),
        responses: [
            new OA\Response(response: 204, description: '受理(該当しない通知も204で、変更はしない)'),
            new OA\Response(response: 401, description: 'シークレット不正'),
            new OA\Response(response: 422, description: '入力の形が不正(reasonの許可外・replaced_byの欠落など)'),
        ],
    )]
    public function revoke(Request $request, CommandBus $commandBus): Response
    {
        $secret = (string) config('mcp_link.shared_secret');
        $given = (string) $request->header('X-Mcp-Link-Secret', '');
        if ($secret === '' || ! hash_equals($secret, $given)) {
            abort(401, 'Unauthorized.');
        }

        $data = $request->validate([
            'integration_id' => ['required', 'string'],
            'reason' => ['required', Rule::in(['token_revoked', 'replaced'])],
            'owner_email' => ['required', 'string', 'max:320'],
            'replaced_by' => ['required_if:reason,replaced', 'nullable', 'string'],
        ]);

        $commandBus->dispatch(new RevokeIntegrationOnMcpNotice(
            integrationId: $data['integration_id'],
            reason: $data['reason'],
            ownerEmail: $data['owner_email'],
            replacedBy: $data['replaced_by'] ?? null,
        ));

        return response()->noContent();
    }
}
