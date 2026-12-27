<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Http\Responses\InternalApiError;
use App\Models\McpAuditLog;
use App\Models\McpClient;
use App\OAuth\ClientDeleter;
use App\OAuth\ClientNotEditableException;
use App\OAuth\ClientRegistrar;
use App\OAuth\ClientValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/**
 * OAuthクライアントの管理内部API(/internal/clients)。backendの管理画面から呼ぶ。
 * 認証は EnsureAdminSecret(X-Mcp-Admin-Secret)。エラーは {message, error_code}。
 * 対象は失効していない認可コードグラントのクライアント(McpClient::scopeAdministrable)。
 */
class OAuthClientController extends Controller
{
    /** GET /internal/clients → 200 {data: [...]}(名前昇順・同名は client_id 昇順。ページングなし) */
    public function index(): JsonResponse
    {
        $clients = McpClient::query()->administrable()->orderBy('name')->orderBy('id')->get();

        return response()->json(['data' => $clients->map(fn (McpClient $client) => $this->present($client))->values()]);
    }

    /** POST /internal/clients → 201 クライアント + client_secret(機密のみ。このレスポンスだけ) */
    public function store(Request $request, ClientRegistrar $registrar): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string'],
            'redirect_uris' => ['required', 'array'],
            'redirect_uris.*' => ['string'],
            'is_confidential' => ['required', 'boolean'],
        ]);
        if ($validator->fails()) {
            return InternalApiError::validationFailed($validator->errors()->toArray());
        }

        try {
            $client = $registrar->register(
                (string) $request->input('name'),
                (array) $request->input('redirect_uris'),
                (bool) $request->boolean('is_confidential'),
            );
        } catch (ClientValidationException $e) {
            return InternalApiError::validationFailed($e->errors);
        }

        McpAuditLog::recordClientOperation(McpAuditLog::TOOL_OAUTH_CLIENT_REGISTERED, (string) $client->getKey(), $client->name);

        return response()->json([
            ...$this->present($client),
            'client_secret' => $client->confidential() ? $client->plainSecret : null,
        ], 201);
    }

    /** PATCH /internal/clients/{id} → 200 クライアント(secretなし)。存在しない→404、DCR由来→422 */
    public function update(Request $request, string $id, ClientRegistrar $registrar): JsonResponse
    {
        $client = McpClient::query()->administrable()->whereKey($id)->first();
        if ($client === null) {
            return InternalApiError::response('Client not found.', 'client_not_found', 404);
        }
        if ($client->dynamically_registered) {
            return InternalApiError::response('This client was registered dynamically and cannot be edited.', 'client_not_editable', 422);
        }

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string'],
            'redirect_uris' => ['required', 'array'],
            'redirect_uris.*' => ['string'],
        ]);
        if ($validator->fails()) {
            return InternalApiError::validationFailed($validator->errors()->toArray());
        }

        try {
            $registrar->update($client, (string) $request->input('name'), (array) $request->input('redirect_uris'));
        } catch (ClientValidationException $e) {
            return InternalApiError::validationFailed($e->errors);
        } catch (ClientNotEditableException) {
            return InternalApiError::response('This client was registered dynamically and cannot be edited.', 'client_not_editable', 422);
        }

        McpAuditLog::recordClientOperation(McpAuditLog::TOOL_OAUTH_CLIENT_UPDATED, (string) $client->getKey(), $client->name);

        return response()->json($this->present($client->refresh()));
    }

    /** DELETE /internal/clients/{id} → 204(存在しなくても204) */
    public function destroy(string $id, ClientDeleter $deleter): Response
    {
        $client = McpClient::query()->administrable()->whereKey($id)->first();
        if ($client !== null) {
            $clientId = (string) $client->getKey();
            $name = $client->name;
            $deleter->delete($clientId);
            McpAuditLog::recordClientOperation(McpAuditLog::TOOL_OAUTH_CLIENT_DELETED, $clientId, $name);
        }

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function present(McpClient $client): array
    {
        return [
            'client_id' => (string) $client->getKey(),
            'name' => $client->name,
            'redirect_uris' => array_values($client->redirect_uris),
            'is_confidential' => $client->confidential(),
            'token_endpoint_auth_method' => $client->token_endpoint_auth_method,
            'registration_type' => $client->dynamically_registered ? 'dynamic' : 'pre_registered',
            'created_at' => $client->created_at?->toIso8601String(),
        ];
    }
}
