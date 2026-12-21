<?php

namespace App\Mcp\Support;

use App\Http\Middleware\EnsureTokenNotRevoked;
use App\Models\McpAuditLog;
use App\Models\McpUser;
use App\Models\McpUserBackendToken;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

/**
 * 1回のMCPリクエストの間だけ生きる(scoped)コンテキスト。認証ユーザー(Passportのauth:apiガード)×
 * 現在のOAuthクライアントから、backendの個人連携トークン(mcp_user_backend_tokens)を解決し、
 * backend `/access/me` のFeature/Permissionを1リクエストにつき1回だけ取得する。
 * ツールの一覧(shouldRegister)・実行時の再確認・監査ログ・backend 401/403時の失効がここを通る。
 */
class BackendSession
{
    private bool $linkResolved = false;

    private ?McpUserBackendToken $link = null;

    private ?BackendApiClient $client = null;

    private bool $accessResolved = false;

    /** @var array<string, mixed>|null */
    private ?array $access = null;

    private ?int $authFailureStatus = null;

    private readonly string $requestId;

    public function __construct(private readonly TokenRevoker $revoker)
    {
        $this->requestId = (string) Str::uuid();
    }

    public function requestId(): string
    {
        return $this->requestId;
    }

    public function user(): ?McpUser
    {
        $user = Auth::guard('api')->user();

        return $user instanceof McpUser ? $user : null;
    }

    public function clientId(): ?string
    {
        $clientId = $this->user()?->currentAccessToken()?->oauth_client_id;

        return $clientId === null ? null : (string) $clientId;
    }

    public function link(): ?McpUserBackendToken
    {
        if (! $this->linkResolved) {
            $this->linkResolved = true;
            $user = $this->user();
            $clientId = $this->clientId();
            $this->link = $user === null || $clientId === null ? null : McpUserBackendToken::query()
                ->where('mcp_user_id', $user->getKey())
                ->where('passport_client_id', $clientId)
                ->first();
        }

        return $this->link;
    }

    public function client(): ?BackendApiClient
    {
        if ($this->client === null && ($link = $this->link()) !== null) {
            $this->client = new BackendApiClient(
                $link->getPlainToken(),
                function (int $status): void {
                    $this->authFailureStatus = $status;
                },
            );
        }

        return $this->client;
    }

    /**
     * backend `/access/me`(features・permissions)。取得できなければnull(5xx・タイムアウト等。
     * 401/403の場合は失効対象として記録する)。
     *
     * @return array<string, mixed>|null
     */
    public function access(): ?array
    {
        if (! $this->accessResolved) {
            $this->accessResolved = true;
            try {
                $this->access = $this->client()?->get('/access/me');
            } catch (Throwable) {
                $this->access = null;
            }
        }

        return $this->access;
    }

    /**
     * この連携の許可範囲(backendの現在のトークンのability。`/access/me` の `token_scopes`)。
     * キーが無い・`["*"]`・文字列以外を含む・取得できない場合はnull(旧backendや想定外のトークンを含む。
     * その場合はツールを出さず、実行も拒否する。旧方式(granted_scopes)へのフォールバックは持たない)。
     *
     * @return string[]|null
     */
    public function tokenScopes(): ?array
    {
        $access = $this->access();
        if ($access === null || ! array_key_exists('token_scopes', $access)) {
            return null;
        }

        $scopes = $access['token_scopes'];
        if (! is_array($scopes) || ! array_is_list($scopes) || in_array('*', $scopes, true)) {
            return null;
        }
        foreach ($scopes as $scope) {
            if (! is_string($scope)) {
                return null;
            }
        }

        return $scopes;
    }

    /**
     * backendの現在のFeature・Permissionでそのスコープを使えるか(旧McpController::hasEffectiveAccess)。
     *
     * @param  string[]  $requiredScopes
     * @param  array<string, mixed>  $access
     */
    public function hasEffectiveAccess(array $requiredScopes, array $access): bool
    {
        $features = $access['features'] ?? [];
        $permissions = $access['permissions'] ?? [];

        foreach ($requiredScopes as $scope) {
            if (! str_starts_with($scope, 'attendance:')) {
                continue;
            }
            $requiredFeature = str_ends_with($scope, ':clock')
                ? 'attendance.clock'
                : (str_ends_with($scope, ':read') ? null : 'attendance.timesheet');
            if (($requiredFeature !== null && ! in_array($requiredFeature, $features, true))
                || ($requiredFeature === null && ! array_intersect(['attendance.entry', 'attendance.timesheet'], $features))) {
                return false;
            }
            $permission = str_ends_with($scope, ':read') ? 'attendance.read' : 'attendance.update';
            if (! in_array($permission, $permissions, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * backendの現在のFeatureに、その機能が含まれるか(`/access/me` の features)。取得できなければfalse。
     * 持たない機能のAPIを呼ぶとbackendが403を返し連携が失効するため、呼ぶ前にここで確かめる。
     */
    public function hasFeature(string $feature): bool
    {
        $features = $this->access()['features'] ?? [];

        return is_array($features) && in_array($feature, $features, true);
    }

    public function authFailureStatus(): ?int
    {
        return $this->authFailureStatus;
    }

    /**
     * backendが401/403を返していたら、このユーザー×クライアントのPassportトークンを失効し、
     * レスポンスを401(invalid_token)に差し替えるようEnsureTokenNotRevokedへ伝える。
     * DBトランザクションの外から呼ぶこと。
     */
    public function revokeIfBackendRejected(): bool
    {
        if ($this->authFailureStatus === null) {
            return false;
        }

        $user = $this->user();
        $clientId = $this->clientId();
        if ($user !== null && $clientId !== null) {
            $this->revoker->revoke((int) $user->getKey(), $clientId);
        }
        request()->attributes->set(EnsureTokenNotRevoked::ATTRIBUTE, true);

        return true;
    }

    public function protocolVersion(): ?string
    {
        $request = request();
        $header = $request->header('MCP-Protocol-Version');
        if (is_string($header) && $header !== '') {
            return substr($header, 0, 20);
        }

        $params = $request->json('params');
        $meta = is_array($params) ? ($params['_meta']['io.modelcontextprotocol/protocolVersion'] ?? null) : null;

        return is_string($meta) ? substr($meta, 0, 20) : null;
    }

    public function audit(string $toolName, string $result): void
    {
        try {
            McpAuditLog::query()->create([
                'request_id' => $this->requestId,
                'mcp_user_id' => $this->user()?->getKey(),
                'client_id' => $this->clientId(),
                'tool_name' => $toolName,
                'result' => $result,
                'protocol_version' => $this->protocolVersion(),
            ]);
        } catch (Throwable $e) {
            // 監査ログの書き込み失敗でツール呼び出し自体は失敗させない。
            report($e);
        }
    }
}
