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
 * ツールの一覧(shouldRegister)・実行時の再確認・監査ログ・失効(revokeIfBackendRejected)がここを通る。
 *
 * 失効の判定は needsRevocation() の1箇所だけで行う。失効するのは backendが401、または403かつ
 * error_code=account_inactive、または /access/me が403のとき。それ以外の403・5xx・タイムアウトでは失効しない。
 * 無効化中・ブロック中の403(error_code=integration_disabled・client_blocked)は、パスが /access/me でも失効しない
 * (有効化・ブロック解除で再開できる)。
 */
class BackendSession
{
    /** backendの連携の無効化(利用者・管理者が連携を止めた)。403の error_code。 */
    public const STOP_INTEGRATION_DISABLED = 'integration_disabled';

    /** backendのOAuth2クライアントのブロック(管理者が止めた)。403の error_code。 */
    public const STOP_CLIENT_BLOCKED = 'client_blocked';

    private bool $linkResolved = false;

    private ?McpUserBackendToken $link = null;

    private ?BackendApiClient $client = null;

    private ?BackendApiClient $probeClient = null;

    private bool $accessResolved = false;

    /** @var array<string, mixed>|null */
    private ?array $access = null;

    private bool $accessUnreachable = false;

    /** 最初のbackendの失敗(どのステータスでも)。監査の backend_status・backend_path に使う。 @var array{status: int, path: string}|null */
    private ?array $firstFailure = null;

    /** 失効の契機になったbackendの失敗(needsRevocation が真のもの)。 @var array{status: int, path: string}|null */
    private ?array $rejection = null;

    /** このリクエストで失効の記録(TokenRevoker・revoked行)を済ませたか。1リクエストにつき1回だけ。 */
    private bool $revocationRecorded = false;

    /** backendが連携を止めている(無効化・ブロック。403の error_code)と返した理由。失効はしない(有効化・解除で再開できる)。 */
    private ?string $linkStopReason = null;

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

    /** ツール本体の呼び出し用(本体のタイムアウト値)。 */
    public function client(): ?BackendApiClient
    {
        if ($this->client === null && ($link = $this->link()) !== null) {
            $this->client = $this->newClient($link, false);
        }

        return $this->client;
    }

    /** 確認用(/access/me。確認のタイムアウト値)。 */
    private function probeClient(): ?BackendApiClient
    {
        if ($this->probeClient === null && ($link = $this->link()) !== null) {
            $this->probeClient = $this->newClient($link, true);
        }

        return $this->probeClient;
    }

    private function newClient(McpUserBackendToken $link, bool $probe): BackendApiClient
    {
        return new BackendApiClient(
            $link->getPlainToken(),
            function (int $status, string $path, mixed $body): void {
                $this->recordFailure($status, $path, $body);
            },
            $probe,
        );
    }

    /**
     * backend `/access/me`(features・permissions)。取得できなければnull(5xx・タイムアウト・失効対象の拒否等)。
     * 接続失敗・タイムアウトの場合は accessUnreachable() が真になる。
     *
     * @return array<string, mixed>|null
     */
    public function access(): ?array
    {
        if (! $this->accessResolved) {
            $this->accessResolved = true;
            try {
                $this->access = $this->probeClient()?->get('/access/me');
            } catch (BackendUnreachableException) {
                $this->accessUnreachable = true;
                $this->access = null;
            } catch (Throwable) {
                $this->access = null;
            }
        }

        return $this->access;
    }

    /** `/access/me` の確認が接続失敗・タイムアウトだったか(応答が無かった。操作は行っていない)。 */
    public function accessUnreachable(): bool
    {
        return $this->accessUnreachable;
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
     * backendの現在のFeature・Permissionが、ツールの宣言(requiredFeatures・requiredPermissions)を全て満たすか。
     * スコープ名からの推定はしない。宣言の無いツール(空配列)は検査しない。
     *
     * @param  string[]  $requiredFeatures
     * @param  string[]  $requiredPermissions
     * @param  array<string, mixed>  $access
     */
    public function hasEffectiveAccess(array $requiredFeatures, array $requiredPermissions, array $access): bool
    {
        $features = is_array($access['features'] ?? null) ? $access['features'] : [];
        $permissions = is_array($access['permissions'] ?? null) ? $access['permissions'] : [];

        return array_diff($requiredFeatures, $features) === []
            && array_diff($requiredPermissions, $permissions) === [];
    }

    /**
     * backendの現在のFeatureに、その機能が含まれるか(`/access/me` の features)。取得できなければfalse。
     * 持たない機能のAPIを呼ぶとbackendが403を返すため、呼ぶ前にここで確かめる(403は失効しないが、
     * 案内を返すために事前に判定する)。
     */
    public function hasFeature(string $feature): bool
    {
        $features = $this->access()['features'] ?? [];

        return is_array($features) && in_array($feature, $features, true);
    }

    /**
     * backendの失敗が、連携(Passportトークン)の失効を要するか。失効するのは次のいずれかのみ。
     * - 401(トークン無効・期限切れ)
     * - 403かつ本文の error_code が account_inactive(退職・無効化・停止。再承認で復帰する)
     * - 403かつ呼び先が /access/me(アカウント状態・ability不足。時間では回復しないため再接続させる)
     * それ以外の403(機能停止・権限不足のルート)・5xx・タイムアウトは失効しない。
     * 無効化中・ブロック中の403(error_code=integration_disabled・client_blocked)は、呼び先が /access/me でも失効しない
     * (最優先で判定。利用者が有効化・管理者が解除すれば同じトークンで再開できるため)。
     * 失効の判定はこのメソッドだけで行う(リフレッシュ時の確認 BackendLinkChecker も同じものを使う)。
     */
    public static function needsRevocation(int $status, string $path, mixed $body): bool
    {
        if ($status === 401) {
            return true;
        }

        if ($status !== 403) {
            return false;
        }

        if (self::isLinkStopped($status, $body)) {
            return false;
        }

        if (is_array($body) && ($body['error_code'] ?? null) === 'account_inactive') {
            return true;
        }

        return ltrim($path, '/') === 'access/me';
    }

    /**
     * backendが連携を止めている(無効化・ブロック)として拒否した理由コード。403かつ本文の error_code が
     * STOP_INTEGRATION_DISABLED・STOP_CLIENT_BLOCKED のどちらかのときだけ、そのコードを返す。それ以外はnull。
     * backend の EnsureIntegrationEnabled・ブロックの認可層が返す。
     */
    public static function linkStopReason(int $status, mixed $body): ?string
    {
        if ($status !== 403 || ! is_array($body)) {
            return null;
        }

        $code = $body['error_code'] ?? null;

        return in_array($code, [self::STOP_INTEGRATION_DISABLED, self::STOP_CLIENT_BLOCKED], true) ? $code : null;
    }

    public static function isLinkStopped(int $status, mixed $body): bool
    {
        return self::linkStopReason($status, $body) !== null;
    }

    /** このリクエストでbackendが連携を止めている(無効化・ブロック)と返した理由(確認の応答が無いときのツールの文言に使う)。 */
    public function linkStopped(): ?string
    {
        return $this->linkStopReason;
    }

    private function recordFailure(int $status, string $path, mixed $body): void
    {
        $failure = ['status' => $status, 'path' => McpAuditLog::normalizeBackendPath($path) ?? ''];

        $this->firstFailure ??= $failure;

        $this->linkStopReason ??= self::linkStopReason($status, $body);

        if ($this->rejection === null && self::needsRevocation($status, $path, $body)) {
            $this->rejection = $failure;
        }
    }

    /**
     * backendが連携を拒否していた(needsRevocation)なら、このユーザー×クライアントのPassportトークンを失効し、
     * 連携行を削除し、revoked の監査行を1行だけ記録する。2回目以降の呼び出しは何もしない(戻り値は同じ)。
     * レスポンスを401(invalid_token)に差し替えるようEnsureTokenNotRevokedへ伝える。
     * DBトランザクションの外から呼ぶこと。
     *
     * @param  string  $toolName  監査に残すツール名(tools/list・search_tools・実ツール名)
     */
    public function revokeIfBackendRejected(string $toolName): bool
    {
        if ($this->rejection === null) {
            return false;
        }

        if (! $this->revocationRecorded) {
            $this->revocationRecorded = true;

            $user = $this->user();
            $clientId = $this->clientId();
            if ($user !== null && $clientId !== null) {
                $this->revoker->revoke((int) $user->getKey(), $clientId);
            }

            McpAuditLog::recordRevocation(
                $user === null ? null : (int) $user->getKey(),
                $clientId,
                $toolName,
                $this->requestId,
                $this->rejection['status'],
                $this->rejection['path'],
            );

            request()->attributes->set(EnsureTokenNotRevoked::ATTRIBUTE, true);
        }

        return true;
    }

    /**
     * ツール一覧・検索の判定(shouldRegister)で失効が起きたときの監査上のツール名。
     * tools/list の中での判定は 'tools/list'、search_tools・execute_tools の中での判定は 'search_tools'。
     */
    public function listingToolName(): string
    {
        return request()->json('method') === 'tools/list' ? 'tools/list' : 'search_tools';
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

    /**
     * 監査行を1つ書く。backendの最初の失敗があれば backend_status・backend_path を付ける。
     * このリクエストで失効の記録(revoked)を書いた後は何も書かない(forbidden等を重ねない)。
     */
    public function audit(string $toolName, string $result): void
    {
        if ($this->revocationRecorded) {
            return;
        }

        try {
            McpAuditLog::query()->create([
                'request_id' => $this->requestId,
                'mcp_user_id' => $this->user()?->getKey(),
                'client_id' => $this->clientId(),
                'tool_name' => $toolName,
                'result' => $result,
                'protocol_version' => $this->protocolVersion(),
                'backend_status' => $this->firstFailure['status'] ?? null,
                'backend_path' => $this->firstFailure['path'] ?? null,
            ]);
        } catch (Throwable $e) {
            // 監査ログの書き込み失敗でツール呼び出し自体は失敗させない。
            report($e);
        }
    }
}
