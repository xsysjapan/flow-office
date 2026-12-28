<?php

namespace App\Http\Controllers\OAuth;

use App\Models\McpAuditLog;
use App\Models\McpClient;
use App\OAuth\ClientRegistrar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Throwable;

/**
 * DCR(POST /oauth/register, RFC 7591)。laravel/mcp の標準コントローラに、登録の記録を加える。
 *
 * - 標準の処理は、要求された token_endpoint_auth_method・grant_types を検証せず、常に公開クライアント
 *   (応答の token_endpoint_auth_method=none)・grant_types=authorization_code,refresh_token で登録する
 *   (RFC 7591 §3.2.1。要求と違う値を返してよい)。この置き換えは標準の処理のまま行う。
 * - redirect URIは許可オリジンを設けず、ClientRegistrar の形式の規則(https・localhostのみhttp・フラグメント不可・件数・重複)で検証する。
 * - 成功(201)と拒否(400。不正なredirect URI等)の両方を mcp_audit_logs に tool_name='dcr_register' で残す。
 *   要求された認証方式・グラントと、応答で付与した値を detail に残す(Museなど新しいクライアントの要求を把握するため)。
 *   シークレット・本文全体は残さない。値は固定の英字・記号だけを通す。
 */
class RegisterClientController extends OAuthRegisterController
{
    /** 応答で付与する認証方式・グラント(標準の処理の値。DCRは公開クライアントだけを作る)。 */
    private const GRANTED_AUTH = 'none';

    private const GRANTED_GRANTS = 'authorization_code,refresh_token';

    private const AUDIT_AUTH_MAX_LENGTH = 40;

    private const AUDIT_GRANTS_MAX_LENGTH = 80;

    public function __invoke(Request $request): JsonResponse
    {
        $response = $this->redirectUriRejection($request) ?? parent::__invoke($request);

        if ($response->getStatusCode() === 201) {
            $this->recordRegistration($request, $response);
        }

        if ($response->getStatusCode() === 400) {
            $this->recordRejection($request);
        }

        return $response;
    }

    /** redirect_uris の形式が不正なら 400(invalid_redirect_uri)。配列でないなど他の不備は標準の検証に任せる。 */
    private function redirectUriRejection(Request $request): ?JsonResponse
    {
        $uris = $request->input('redirect_uris');
        if (! is_array($uris) || $uris === []) {
            return null;
        }

        $errors = app(ClientRegistrar::class)->validateRedirectUris($uris);
        if ($errors === []) {
            return null;
        }

        return response()->json([
            'error' => 'invalid_redirect_uri',
            'error_description' => (string) (reset($errors)[0] ?? 'redirect_uri is invalid.'),
        ], 400);
    }

    private function recordRegistration(Request $request, JsonResponse $response): void
    {
        try {
            $clientId = $response->getData(true)['client_id'] ?? null;
            $client = is_string($clientId) || is_int($clientId) ? McpClient::query()->find($clientId) : null;

            $name = $client?->name ?? $this->requestedName($request);
            $uri = $client === null ? $this->firstRedirectUri($request) : ($client->redirect_uris[0] ?? null);

            McpAuditLog::query()->create([
                'client_id' => $clientId === null ? null : mb_substr((string) $clientId, 0, 64),
                'tool_name' => 'dcr_register',
                'result' => McpAuditLog::RESULT_SUCCESS,
                'client_name' => $name === null ? null : mb_substr($name, 0, 255),
                'redirect_host' => $this->hostOf($uri),
                'detail' => $this->detail($request),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function recordRejection(Request $request): void
    {
        try {
            McpAuditLog::query()->create([
                'tool_name' => 'dcr_register',
                'result' => McpAuditLog::RESULT_FORBIDDEN,
                'client_name' => $this->requestedName($request),
                'redirect_host' => $this->hostOf($this->firstRedirectUri($request)),
                'detail' => $this->detail($request),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function requestedName(Request $request): ?string
    {
        $name = $request->input('client_name', $request->input('name'));

        return is_string($name) ? mb_substr($name, 0, 255) : null;
    }

    private function firstRedirectUri(Request $request): ?string
    {
        $uris = $request->input('redirect_uris');
        $first = is_array($uris) ? ($uris[0] ?? null) : null;

        return is_string($first) ? $first : null;
    }

    private function hostOf(?string $uri): ?string
    {
        $host = $uri === null ? null : parse_url($uri, PHP_URL_HOST);

        return is_string($host) ? mb_substr($host, 0, 255) : null;
    }

    /** detail: requested_auth=<要求値|なし>; granted_auth=none; requested_grants=<カンマ区切り|なし>; granted_grants=authorization_code,refresh_token */
    private function detail(Request $request): string
    {
        return sprintf(
            'requested_auth=%s; granted_auth=%s; requested_grants=%s; granted_grants=%s',
            $this->auditAuth($request->input('token_endpoint_auth_method')),
            self::GRANTED_AUTH,
            $this->auditGrants($request->input('grant_types')),
            self::GRANTED_GRANTS,
        );
    }

    private function auditAuth(mixed $value): string
    {
        if (! is_string($value)) {
            return 'なし';
        }

        return $this->auditToken($value, self::AUDIT_AUTH_MAX_LENGTH) ?? 'なし';
    }

    private function auditGrants(mixed $value): string
    {
        $items = is_array($value) ? $value : [$value];
        $tokens = [];
        foreach ($items as $item) {
            $token = is_string($item) ? $this->auditToken($item, self::AUDIT_GRANTS_MAX_LENGTH) : null;
            if ($token !== null) {
                $tokens[] = $token;
            }
        }

        $joined = implode(',', $tokens);

        return $joined === '' ? 'なし' : mb_substr($joined, 0, self::AUDIT_GRANTS_MAX_LENGTH);
    }

    /** 英字・数字・`_,:.-` だけを残す(他は捨てる)。残らなければ null。 */
    private function auditToken(string $value, int $maxLength): ?string
    {
        $clean = preg_replace('/[^A-Za-z0-9_,:.\-]/', '', $value) ?? '';

        return $clean === '' ? null : mb_substr($clean, 0, $maxLength);
    }
}
