<?php

namespace App\Http\Controllers\Api;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Http\Controllers\Controller;
use App\Models\ApplicationIntegration;
use App\Models\McpLinkCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * UC-I004: mcp/がワンタイムコードを連携トークンへ交換する、サーバー間の認証手続き
 * (`X-Mcp-Link-Secret`の共有シークレットのみで認証)。業務の状態変更ではない(連携の成立は
 * `AuthorizeMcpLink`が`application_integration.registered`で記録済み)ためCommandにしない。
 * トークン・コード・シークレットはログに出さない。
 */
class McpLinkExchangeController extends Controller
{
    #[OA\Post(
        path: '/integrations/mcp-link/exchange',
        operationId: 'integrations.mcpLinkExchange',
        summary: 'MCP連携のワンタイムコードを連携トークンへ交換する(サーバー間。UC-I004)',
        tags: ['API・MCP連携'],
        parameters: [new OA\Parameter(name: 'X-Mcp-Link-Secret', in: 'header', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['code', 'nonce'], properties: [new OA\Property(property: 'code', type: 'string'), new OA\Property(property: 'nonce', type: 'string'), new OA\Property(property: 'replace_integration_id', type: 'string', nullable: true)])),
        responses: [new OA\Response(response: 200, description: 'token・integration_id・email・name・granted_scopes'), new OA\Response(response: 401, description: 'シークレット不正'), new OA\Response(response: 422, description: 'コード不正・再利用・期限切れ・nonce不一致')],
    )]
    public function exchange(Request $request, CommandBus $commandBus): JsonResponse
    {
        $secret = (string) config('mcp_link.shared_secret');
        $given = (string) $request->header('X-Mcp-Link-Secret', '');
        if ($secret === '' || ! hash_equals($secret, $given)) {
            abort(401, 'Unauthorized.');
        }

        $data = $request->validate([
            'code' => ['required', 'string'],
            'nonce' => ['required', 'string'],
            'replace_integration_id' => ['nullable', 'string'],
        ]);

        $invalid = fn () => ValidationException::withMessages(['code' => 'コードが無効または期限切れです。']);
        $codeHash = hash('sha256', $data['code']);

        return DB::transaction(function () use ($data, $codeHash, $invalid, $commandBus): JsonResponse {
            $pending = McpLinkCode::query()
                ->where('code_hash', $codeHash)->where('nonce', $data['nonce'])
                ->whereNull('used_at')->where('expires_at', '>', now())
                ->with('integration')
                ->first();
            if ($pending === null || $pending->integration === null) {
                throw $invalid();
            }
            $integration = $pending->integration;

            // 旧連携の停止は、同じユーザーの連携に限る(別ユーザーの連携は、コードを消費する前に拒否する)。
            $replace = null;
            if (! empty($data['replace_integration_id'])) {
                $replace = ApplicationIntegration::query()->find($data['replace_integration_id']);
                if ($replace === null || $replace->owner_user_id !== $integration->owner_user_id || $replace->id === $integration->id) {
                    throw ValidationException::withMessages(['replace_integration_id' => '置き換え対象の連携が不正です。']);
                }
            }

            // 条件付きUPDATEで原子的に消費する(並行して交換された場合、片方だけが1行を更新できる)。
            $consumed = McpLinkCode::query()
                ->whereKey($pending->id)
                ->whereNull('used_at')->where('expires_at', '>', now())->where('nonce', $data['nonce'])
                ->update(['used_at' => now()]);
            if ($consumed !== 1) {
                throw $invalid();
            }

            $encrypted = McpLinkCode::query()->whereKey($pending->id)->value('encrypted_token');
            if ($encrypted === null) {
                throw $invalid();
            }
            $token = Crypt::decryptString($encrypted);
            McpLinkCode::query()->whereKey($pending->id)->update(['encrypted_token' => null]);

            if ($replace !== null && $replace->status === 'active') {
                $commandBus->dispatch(new RevokeIntegration(
                    integrationId: $replace->id,
                    revokedByUserId: $integration->owner_user_id,
                    reason: IntegrationRevocationReason::REPLACED,
                ));
            }

            $owner = $integration->owner;

            return response()->json(['data' => [
                'token' => $token,
                'integration_id' => $integration->id,
                'email' => $owner->email,
                'name' => $owner->name,
                'granted_scopes' => $integration->scopes()->pluck('scope')->values()->all(),
            ]]);
        });
    }
}
