<?php

return [
    /*
     * backend/ のAPIベースURL。mcp/はこのAPIのクライアントとしてのみ動作し、
     * backend/のDBには一切アクセスしない(CLAUDE.md 設計原則9)。
     */
    'backend_api_base_url' => env('MCP_BACKEND_API_BASE_URL', 'http://localhost:8000/api/'),

    /*
     * backend/ への呼び出しのタイムアウト(秒)。本体の呼び出し(ツール実行)は接続5秒・全体20秒。
     * 確認(/access/me・リフレッシュ時のbackend確認)は probe の値(接続3秒・全体8秒)を使う。
     * 接続失敗・タイムアウトは BackendUnreachableException になる(連携は失効させない)。
     */
    'backend_timeout_seconds' => (int) env('MCP_BACKEND_TIMEOUT_SECONDS', 20),
    'backend_connect_timeout_seconds' => (int) env('MCP_BACKEND_CONNECT_TIMEOUT_SECONDS', 5),
    'backend_probe_timeout_seconds' => (int) env('MCP_BACKEND_PROBE_TIMEOUT_SECONDS', 8),
    'backend_probe_connect_timeout_seconds' => (int) env('MCP_BACKEND_PROBE_CONNECT_TIMEOUT_SECONDS', 3),

    /*
     * MCPエンドポイント(Streamable HTTP)の内部パス。既定は'/'(サブパスにマウントした場合、
     * マウントパスそのものがMCPのURLになる。例: https://host/flow-office/mcp)。
     * '/'はサブパス配置+route:cacheの組み合わせでPOSTが405になる既知の問題があるため、
     * route:cacheを使う場合は'/mcp'等に変える(その場合の外部URLは .../flow-office/mcp/mcp になる)。
     */
    'path' => env('MCP_PATH', '/'),

    /*
     * 全体停止スイッチ。falseのとき、MCP・OAuthの全エンドポイントが503を返す
     * (App\Http\Middleware\EnsureMcpEnabled)。権限・許可の判断は持たない。
     */
    'enabled' => (bool) env('MCP_ENABLED', true),

    /*
     * SSO承認(backendのフロントエンドの承認ページ)への連携。docs/changesets/20261220-ai-connector-mcp
     * 「インターフェース契約」。link_request_key は署名付きrequest(JWT HS256)の鍵、
     * link_shared_secret はbackendの交換API(X-Mcp-Link-Secret)の共有シークレット。2つは別の値にする。
     */
    'frontend_link_url' => env('MCP_FRONTEND_LINK_URL', 'http://localhost:5173/flow-office/mcp-link'),
    'link_request_key' => env('MCP_LINK_REQUEST_KEY'),
    'link_shared_secret' => env('MCP_LINK_SHARED_SECRET'),
    'link_nonce_ttl_minutes' => 10,
    'link_request_ttl_minutes' => 10,

    'oauth' => [
        'access_token_ttl_minutes' => (int) env('MCP_OAUTH_ACCESS_TOKEN_TTL_MINUTES', 15),
        'refresh_token_ttl_days' => (int) env('MCP_OAUTH_REFRESH_TOKEN_TTL_DAYS', 30),
    ],

    /*
     * DCR(動的クライアント登録, RFC 7591)。既定は無効。
     * redirect_domains は DCR で許可するredirect URIのオリジン。前方一致で、各エントリの末尾に'/'が付けて比較される。
     * 環境変数 MCP_REDIRECT_DOMAINS が「未設定(null)」のときは既定のオリジン(主要AIサービス)を使い、
     * 設定されているとき(空文字を含む)はその値だけを使う(空文字=許可なし)。'*'・http://(localhost除く)・パス付きは
     * 運用の入力(setup-mcp-env)で拒否する。laravel/mcp の既定は '*' (全開放)のため、ここで必ず上書きする。
     * env() は config ファイル内でのみ使う(config:cache 後は config ファイル以外の env() が null を返すため)。
     */
    'dcr_enabled' => (bool) env('MCP_DCR_ENABLED', false),
    'redirect_domains' => (function (): array {
        $defaults = [
            'https://claude.ai',
            'https://claude.com',
            'https://chatgpt.com',
            'https://agent.meta.ai',
        ];
        $configured = env('MCP_REDIRECT_DOMAINS');

        if ($configured === null) {
            return $defaults;
        }

        return array_values(array_filter(array_map('trim', explode(',', (string) $configured))));
    })(),
    'custom_schemes' => [],

    /*
     * MCPエンドポイントが許可するOriginヘッダー(laravel/mcp の ValidateOrigin。APP_URLのオリジンと
     * localhostは常に許可)。カンマ区切り。Originが付かないリクエスト(サーバー間通信等)は対象外。
     */
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_ALLOWED_ORIGINS', ''))))),

    /*
     * OAuth認可サーバーのissuer(RFC 8414)。nullのときはurl('/')(=APP_URL)。サブパス配置でも
     * 公開URLと一致させるため、Hostヘッダーからは生成しない(AppServiceProviderでAPP_URLを強制する)。
     */
    'authorization_server' => env('MCP_AUTHORIZATION_SERVER'),

    /*
     * 遅延ロード(ToolSearch)の上限。1回のexecute_toolsで実行できる呼び出し数は3まで。
     */
    'tool_search' => [
        'max_tool_calls' => 3,
        'max_output_bytes' => 65_536,
    ],

    /*
     * 確認フロー(AI推定値をユーザーが確認してから確定させるか)。mcp/の方針であり、backend/の仕様ではない
     * (App\UseCases\Policy\ConfirmationPolicy)。値は direct(既定: 未確認チェックを行わない。AI推定値は即時反映)か
     * draft_confirm(未確認の重要項目があれば拒否)。それ以外の値は例外になる。
     */
    'confirmation' => [
        'submit_monthly_attendance' => env('MCP_CONFIRM_SUBMIT', 'direct'),
    ],

    /*
     * 監査ログ(mcp_audit_logs)・未使用のDCRクライアントの保持日数。
     */
    'audit_log_retention_days' => 90,
    'audit_revoked_retention_days' => 365,
    'unused_client_retention_days' => 90,

    /*
     * laravel/mcp のMCPクライアント機能(外部MCPサーバーへ接続する側)は使わない。
     */
    'clients' => [],

    /*
     * backendの許可項目(承認ページで社員が選ぶ)。backend/ の integration_scopes (docs/16-database-schema.md、
     * App\Models\IntegrationScopeType)と同じ文字列をそのまま使う。OAuthのscopeは `mcp:use` 1つだけで、
     * この一覧は署名付きrequest(JWT)のscopesとして承認ページへ渡す。許可範囲の正はbackendの連携トークンの
     * ability(`/access/me` の `token_scopes`)で、ツールごとの認可(FlowOfficeTool)はそれと照合する。
     */
    'scopes' => [
        'profile:self:read' => '自分のプロフィールを閲覧する',
        'attendance:self:read' => '自分の勤怠を閲覧する',
        'attendance:self:clock' => '自分の打刻を行う',
        'attendance:self:draft' => '自分の月次勤怠下書きを作成・編集する',
        'attendance:self:update' => '自分の日次勤怠を編集する',
        'attendance:self:validate' => '自分の月次勤怠下書きを検証する',
        'attendance:self:submit' => '自分の月次勤怠を提出する',
        'leave:self:read' => '自分の休暇(有給・特別休暇・代休)を閲覧する',
        'leave:self:create' => '自分の有給・特別休暇を申請する',
        'schedule:self:read' => '自分の勤務予定を閲覧する',
        'report:self:import' => '作業報告書を取り込む',
        'approver:search' => '承認者候補(氏名・所属)を検索する',
        'notifications:self:read' => '自分の通知を閲覧する',
        'tasks:self:read' => '自分の申請・タスクを閲覧する',
    ],
];
