<?php

namespace App\Http\Controllers\Api;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\ChangeMcpDestinationRefreshPolicy;
use App\Domain\Integration\Commands\TrustMcpDestination;
use App\Domain\Integration\Commands\UntrustMcpDestination;
use App\Domain\Integration\Support\McpRefreshTokenPolicy;
use App\Http\Controllers\Controller;
use App\Models\McpTrustedDestination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

/**
 * 管理画面「AI連携の設定」の「認定した接続先」(リダイレクトURI単位の認定)の管理API(docs/changesets/20261227-trusted-destination 決定E)。
 * 権限は全社(global)の`mcp_client.trust`(ルートで判定)。1回の呼び出しで1つのCommandを発行する(原則17)。
 */
#[OA\Tag(name: 'API・MCP連携', description: '個人API・MCP連携の登録・停止/削除')]
class McpDestinationController extends Controller
{
    #[OA\Get(
        path: '/admin/mcp-destinations',
        operationId: 'admin.mcpDestinations.index',
        summary: '組織が認定している接続先(リダイレクトURI)の一覧(権限 mcp_client.trust)',
        description: '認定の古い順。接続先は、そのURIから接続するアプリ(クライアント)全てに、更新の扱いを適用する。',
        tags: ['API・MCP連携'],
        responses: [new OA\Response(response: 200, description: '認定した接続先の一覧(data)')],
    )]
    public function index(): JsonResponse
    {
        $rows = McpTrustedDestination::query()->orderBy('trusted_at')->orderBy('destination_id')->get();

        return response()->json(['data' => $rows->map(fn (McpTrustedDestination $row) => $this->present($row))->values()]);
    }

    #[OA\Post(
        path: '/admin/mcp-destinations',
        operationId: 'admin.mcpDestinations.store',
        summary: '接続先(リダイレクトURI)を組織として認定する(権限 mcp_client.trust)',
        description: 'URLは https(localhost・127.0.0.1 の http は可)・クエリ・フラグメント・ワイルドカードなし・2048字以内。認定済みのURLは何もせず200(設定は上書きしない)。新しく認定したら201。',
        tags: ['API・MCP連携'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['redirect_uri', 'label'], properties: [
            new OA\Property(property: 'redirect_uri', type: 'string', description: '接続先のURL(完全一致で判定する。パスまで含める)'),
            new OA\Property(property: 'label', type: 'string', description: '管理用の名前(メモ)'),
            new OA\Property(property: 'refresh_token_policy', type: 'string', enum: ['rotate', 'reuse'], description: '既定 rotate。reuse=更新用の鍵を入れ替えない(規格から外れる例外)'),
        ])),
        responses: [
            new OA\Response(response: 201, description: '新しく認定した(data)'),
            new OA\Response(response: 200, description: '既に認定済み(data。設定は変えない)'),
            new OA\Response(response: 422, description: 'URLの規則違反・入力の検証エラー'),
        ],
    )]
    public function store(Request $request, CommandBus $commandBus): JsonResponse
    {
        $data = $request->validate([
            'redirect_uri' => ['required', 'string', 'max:2048'],
            'label' => ['required', 'string', 'max:255'],
            'refresh_token_policy' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', McpRefreshTokenPolicy::values())],
        ]);

        $result = $commandBus->dispatch(new TrustMcpDestination(
            redirectUri: $data['redirect_uri'],
            label: $data['label'],
            refreshTokenPolicy: $data['refresh_token_policy'] ?? McpRefreshTokenPolicy::ROTATE,
            trustedByUserId: $request->user()->id,
        ));

        $row = McpTrustedDestination::query()->whereKey($result['destination_id'])->firstOrFail();

        return response()->json(['data' => $this->present($row)], $result['created'] ? 201 : 200);
    }

    #[OA\Patch(
        path: '/admin/mcp-destinations/{destinationId}',
        operationId: 'admin.mcpDestinations.update',
        summary: '認定した接続先の更新の扱いを変える(権限 mcp_client.trust。未認定は422)',
        description: '変更は次の更新から効く(入れ替えなし→入れ替えるに戻すと、次の更新から入れ替わる)。同じ値なら何もしない。',
        tags: ['API・MCP連携'],
        parameters: [new OA\Parameter(name: 'destinationId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['refresh_token_policy'], properties: [
            new OA\Property(property: 'refresh_token_policy', type: 'string', enum: ['rotate', 'reuse']),
        ])),
        responses: [
            new OA\Response(response: 200, description: '変更後(data)'),
            new OA\Response(response: 422, description: '未認定の接続先・入力の検証エラー'),
        ],
    )]
    public function update(Request $request, string $destinationId, CommandBus $commandBus): JsonResponse
    {
        $data = $request->validate([
            'refresh_token_policy' => ['required', 'string', 'in:'.implode(',', McpRefreshTokenPolicy::values())],
        ]);

        $commandBus->dispatch(new ChangeMcpDestinationRefreshPolicy(
            destinationId: $destinationId,
            refreshTokenPolicy: $data['refresh_token_policy'],
            changedByUserId: $request->user()->id,
        ));

        $row = McpTrustedDestination::query()->whereKey($destinationId)->firstOrFail();

        return response()->json(['data' => $this->present($row)]);
    }

    #[OA\Delete(
        path: '/admin/mcp-destinations/{destinationId}',
        operationId: 'admin.mcpDestinations.destroy',
        summary: '接続先の認定を解除する(権限 mcp_client.trust。未認定でも204)',
        description: '解除しても既存の連携は止まらない。次の更新から、この接続先による扱い(入れ替えなし)が無くなる。既存の連携は「API・MCP連携」で停止する。',
        tags: ['API・MCP連携'],
        parameters: [new OA\Parameter(name: 'destinationId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [new OA\Response(response: 204, description: '解除した(または元から未認定)')],
    )]
    public function destroy(Request $request, string $destinationId, CommandBus $commandBus): Response
    {
        $commandBus->dispatch(new UntrustMcpDestination(
            destinationId: $destinationId,
            untrustedByUserId: $request->user()->id,
        ));

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(McpTrustedDestination $row): array
    {
        return [
            'destination_id' => $row->destination_id,
            'redirect_uri' => $row->redirect_uri,
            'label' => $row->label,
            'refresh_token_policy' => $row->refresh_token_policy,
            'trusted_by_user_id' => $row->trusted_by_user_id,
            'trusted_by_user_name' => $row->trusted_by_user_name,
            'trusted_at' => $row->trusted_at?->toIso8601String(),
        ];
    }
}
