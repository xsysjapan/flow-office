<?php

namespace App\Http\Controllers\Api;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\UntrustMcpClient;
use App\Http\Controllers\Controller;
use App\Models\McpTrustedClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

/**
 * UC-I005: 管理画面「AI連携の設定」の「認定アプリ」一覧と認定の解除(権限`mcp_client.trust`)。
 * 認定の付与は連携の許可画面(`McpLinkController::certify`)で行う。
 */
#[OA\Tag(name: 'API・MCP連携', description: '個人API・MCP連携の登録・停止/削除')]
class McpClientTrustController extends Controller
{
    #[OA\Get(
        path: '/admin/mcp-clients/certified',
        operationId: 'admin.mcpClients.certified',
        summary: '組織が認定しているMCPクライアントの一覧(UC-I005。権限 mcp_client.trust)',
        tags: ['API・MCP連携'],
        responses: [new OA\Response(response: 200, description: '認定中のクライアント(client_id・client_name・redirect_host・trusted_by_user_id・trusted_by_user_name・trusted_at)')],
    )]
    public function index(): JsonResponse
    {
        $rows = McpTrustedClient::query()->orderBy('trusted_at')->orderBy('client_id')->get();

        return response()->json(['data' => $rows->map(fn (McpTrustedClient $row) => [
            'client_id' => $row->client_id,
            'client_name' => $row->client_name,
            'redirect_host' => $row->redirect_host,
            'trusted_by_user_id' => $row->trusted_by_user_id,
            'trusted_by_user_name' => $row->trusted_by_user_name,
            'trusted_at' => $row->trusted_at?->toIso8601String(),
        ])->values()]);
    }

    #[OA\Post(
        path: '/admin/mcp-clients/{clientId}/uncertify',
        operationId: 'admin.mcpClients.uncertify',
        summary: 'MCPクライアントの認定を解除する(UC-I005。権限 mcp_client.trust。未認定でも204)',
        description: '解除しても既存の連携は止まらない(新しい許可は未検証扱いになる)。既存の連携は「API・MCP連携」で停止する。',
        tags: ['API・MCP連携'],
        parameters: [new OA\Parameter(name: 'clientId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [new OA\Response(response: 204, description: '解除した(または元から未認定)')],
    )]
    public function uncertify(Request $request, string $clientId, CommandBus $commandBus): Response
    {
        $commandBus->dispatch(new UntrustMcpClient(
            clientId: $clientId,
            untrustedByUserId: $request->user()->id,
        ));

        return response()->noContent();
    }
}
