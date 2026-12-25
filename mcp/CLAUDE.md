# mcp/

`backend/`とは完全に独立したLaravelアプリ(別の`composer.json`・別のDB)。ClaudeなどのAI
アプリへ勤怠操作ツールをMCP(JSON-RPC 2.0, Streamable HTTP)で提供する。認可はOAuth2
(Dynamic Client Registration対応)。詳細な設計は `mcp/README.md` と
`docs/25-usecases-integrations-mcp.md` を参照(このファイルでは要約のみ)。

**勤怠計算ロジック・労働時間計算・休日判定・締め判定・承認ルールはここに実装しない**。
すべて`backend/`のAPIをHTTP経由で呼び出すクライアントであり、`backend/`のDBには一切
アクセスしない(設計原則11)。

## セットアップ

```
cd mcp
composer install
cp .env.example .env && php artisan key:generate
php artisan passport:keys       # OAuth2アクセストークン署名用のRSA鍵ペアを生成する
touch database/database.sqlite
php artisan migrate
php artisan mcp:register-client "Claude" "https://claude.ai/api/mcp/auth_callback"   # 事前登録(検証済み)クライアント
php artisan serve --port=8090
php artisan test
```

環境変数(`MCP_ENABLED`・`MCP_FRONTEND_LINK_URL`・`MCP_LINK_SHARED_SECRET`・`MCP_LINK_REQUEST_KEY`・`MCP_ADMIN_SHARED_SECRET`(管理内部API `/internal/clients`。未設定=404)・
`MCP_DCR_ENABLED`・`MCP_REDIRECT_DOMAINS`・`MCP_ALLOWED_ORIGINS`・`MCP_BACKEND_API_BASE_URL`等)は
`.env.example`と`mcp/README.md`を参照。
DCR(`MCP_DCR_ENABLED`)は既定で無効。有効にすると`/oauth/register`が開き、許可したオリジン配下のredirect URIだけを受け付ける。許可オリジンは`MCP_REDIRECT_DOMAINS`が未設定のとき既定(`config/mcp.php`: claude.ai・claude.com・chatgpt.com・agent.meta.ai。実機未確認のものを含む)、空文字は許可なし、値ありはその値だけ(既定は使わない)
(未検証クライアント扱い・スロットル・未使用クライアントの削除あり)。本番の有効化は`setup-mcp-env`ワークフローで行う(docs/28 2.3.1)。

## ディレクトリ構成

```
app/
├── Mcp/Servers/         FlowOfficeServer(直接公開10ツール+ToolSearchで遅延ロード33ツール)
├── Mcp/Tools/           MCPツール本体(1ツール1クラス、FlowOfficeToolを継承)。中身はbackend/ APIへのHTTP呼び出し
├── Mcp/Support/         BackendSession(backendトークン解決・ツール宣言のFeature/Permission確認・監査・失効判定
│                        (needsRevocation: 401・403+account_inactive・/access/meの403のみ失効。403+integration_disabledは失効しない))、
│                        BackendApiClient(タイムアウトは BackendUnreachableException)、
│                        AttendanceDraftDayApplier(月次下書きへの一括反映。書き込みタイムアウトは UNKNOWN_RESULT)、
│                        LinkRequestSigner(署名付きrequest)、BackendLinkExchange、
│                        IntegrationRevocationNotifier(backendへの失効・置換の通知。送信はレスポンス後。失敗は再送待ちへ)等
├── OAuth/Grants/        PKCE S256限定の認可コードグラント、backend確認つきrefreshグラント
├── Http/Controllers/OAuth/  認可(/oauth/authorize)・login・link/callback・DCR・PRM
├── Http/Middleware/     EnsureMcpEnabled(503)、EnsureTokenNotRevoked(401)、EnsureAdminSecret(内部管理API: 404/401)
├── Http/Controllers/Internal/  OAuthClientController(/internal/clients: OAuthクライアントの一覧・登録・変更・削除。backendの管理画面から呼ぶ)
├── OAuth/               ClientRegistrar(名前・redirect URIの検証と作成・更新。CLIと内部APIで共有)、ClientDeleter(トークン失効・クライアント削除)
├── Console/Commands/    mcp:register-client, mcp:prune-audit-logs, mcp:prune-clients, mcp:retry-revocation-notices
└── Models/              McpUser, McpClient, McpUserBackendToken, McpAuditLog, PendingIntegrationRevocation,
                          attendance_import_sessions等(docs/26参照)

routes/api.php   MCP・/oauth/token・DCR・well-known  routes/web.php  /oauth/authorize・login・link/callback
database/        mcp/自身のDBのmigrations(backend/のDBとは無関係)。テーブルの用途・カラムは
                 docs/25「mcp/のDBテーブル」節(定義の正はmigrations)
```

## 効率的なコード参照

- 新しいMCPツールを追加/修正する場合は `app/Mcp/Tools/` の中の対応する1ファイルと、
  それが呼び出す `backend/routes/api.php` 側のエンドポイントだけを見れば足りる。
  `backend/app/Domain/` の実装詳細まで読み込む必要はない(mcp/はAPIクライアントに徹する)。
- OAuth周りの調査は `app/OAuth/`・`app/Http/Controllers/OAuth/`・`app/Mcp/Support/`(LinkRequestSigner等)に閉じる。ツール実装(`Mcp/Tools/`)を一緒に読む必要はない。
- 新規MCPツール追加のように1ファイルで完結する実装は、対象ツール名と呼び出し先の
  `backend/routes/api.php`エンドポイントを指定してgeneral-purposeサブエージェントに
  実装自体を委譲し、メインの会話コンテキストを消費させない(ルート`CLAUDE.md`参照)。

## 開発でよく使うパターン

`backend/`側のドメインロジック追加は`backend/CLAUDE.md`・`.claude/skills/`を参照。
ツールの説明・返却メッセージの文言は`.claude/skills/ui-writing`(`docs/35-ui-writing-guidelines.md` §4.5)に従う。
mcp/固有のスキルは現状なし。

## ツールの追加・変更

ツールが呼ぶbackendルートの要件は、`requiredFeatures()`・`requiredPermissions()`で宣言する(呼ぶルートの`feature`・`permissions`の和集合)。
宣言し忘れ・表の追加漏れは`tests/Feature/Mcp/ToolRouteRequirementsTest`が失敗させる(表`TOOL_ROUTES`にもツールとルートを追加する)。
直接公開か遅延ロードかを`FlowOfficeServer`で決める(破壊的操作は直接公開)。直接公開のツールを増やす・
説明を長くすると`tools/list`が肥大するので、`LazyLoadingTest`で確認する。`LazyLoadingTest`は全ツール一覧を
`tools/list`(直接公開)と`search_tools`(遅延)の出力から毎回組み立てて比較する。フィクスチャ(基準ファイル)は
無いので、ツールの追加・スキーマ変更時に更新するものは無い。確認する内容は、`tools/list`が全ツールの40%以下、
絶対上限5500バイト以下(定数`TOOLS_LIST_MAX_BYTES`)、登録済みの全ツールが直接公開か遅延のどちらか一方に出ること、
破壊的ツールは直接公開のみ。全ツールにアノテーション(読み取りは`IsReadOnly`)を付け、読み取りツールからbackendの
書き込みAPIを呼ばない。手順の詳細は`mcp/README.md`。

### ユースケース層(新規・変更するツールの規約。移行は触るツールから段階的に)
ツールの`run()`に業務の流れを書かない。薄いアダプタ(スキーマ・スコープ・入出力変換・`ToolFailure`)にし、流れは`app/UseCases/<領域>/`のユースケースクラスに置く。
ユースケースはポート(`BackendPort`・`DraftRepository`・`Clock`)にだけ依存し、`mcp/tests/UseCases/`でフェイクを差して直接テストする(MCPプロトコル・HTTP・DBを通さない)。
確認フロー(下書き→確認→確定か、直接確定か)はmcp/の方針として`ConfirmationPolicy`に分離し、backendの仕様にしない。
既定は直接確定(`MCP_CONFIRM_SUBMIT=direct`。未確認のAI推定値で止めない。原則11の改定)。`draft_confirm`にすると未確認の重要項目が残る間は申請を拒否する。
テストの層・契約フィクスチャの扱いは`.claude/skills/domain-test`の「MCP(mcp/)のユースケース層とテスト」と変更セット`20261220-mcp-scenario-tests-approver`を参照。

OAuthクライアントの管理内部API(`/internal/clients`・`X-Mcp-Admin-Secret`)とredirect URIの検証規則は`mcp/README.md`の「OAuthクライアントの管理内部API」節を参照。
検証の正は`App\OAuth\ClientRegistrar`(CLI `mcp:register-client`と共有)。redirect URIの規則を変えるときは`mcp/README.md`の表と`backend/`のFormRequestも同時に変える。
削除は`App\OAuth\ClientDeleter`(TokenRevokerは使わない。backendへ通知しない)。

既知の制約: RFC 8707(resource)・RFC 7009(revoke)・CIMD・RFC 9207は未対応。
