# flow-office MCP サーバー

docs/25-usecases-integrations-mcp.md「MCPサーバーの責務」の実装。ClaudeなどのAIアプリへ
勤怠操作用ツールをアプリのルート(`/`。マウントパスそのものがMCPのURL。JSON-RPC 2.0、Streamable HTTP)で提供する。

`backend/`とは完全に独立したLaravelアプリ(別の`composer.json`・別のDB)であり、
**勤怠計算ロジックはここに実装しない**。すべて`backend/`のLaravel APIをHTTP経由で
呼び出すクライアントであり、`backend/`のDBには一切アクセスしない。認証・認可・労働時間
計算・休日判定・締め判定・承認ルールはすべてbackend側の責務(docs/03-architecture.md 3.5/3.7)。

## アーキテクチャ

`laravel/mcp`(MCPサーバー・遅延ロード)と`laravel/passport`(OAuth2認可サーバー。内部は
`league/oauth2-server`)を使う。自前のJSON-RPC・OAuth実装は持たない。

```
AIクライアント (Claude / Muse 等)
  │ 1. 未認証で POST {MCP URL} → 401 + WWW-Authenticate(resource_metadata)
  │ 2. GET /.well-known/oauth-protected-resource, /.well-known/oauth-authorization-server
  │ 3. (DCR有効時のみ) POST /oauth/register  / 事前登録クライアントならスキップ
  │ 4. ブラウザで GET /oauth/authorize (+PKCE S256)
  ▼
mcp/  未ログイン → GET /oauth/login → 署名付きrequest(JWT)つきで
  │   backendのフロントエンド承認ページ(MCP_FRONTEND_LINK_URL)へ
  ▼
フロントエンド承認ページ(flow-officeへSSOログイン済み。許可項目を選んで承認/キャンセル)
  │   → GET /oauth/link/callback?code=<ワンタイムコード>  (キャンセル時は ?error=access_denied)
  ▼
mcp/  POST {backend}/integrations/mcp-link/exchange (X-Mcp-Link-Secret) で個人連携トークンを受け取り
  │   mcp_user_backend_tokens(暗号化・クライアントごと)へ保存。許可範囲はmcp/に保存しない
  │   → 元の /oauth/authorize へ戻り、認可コードをクライアントへ → POST /oauth/token
  ▼
AIクライアント → POST {MCP URL} (Bearer: Passportのアクセストークン 15分 / refresh 30日)
  │   mcp/がユーザー×クライアントのbackend連携トークンを解決して
  ▼
backend/ (Sanctum Bearer。Feature/Permission/業務ルールの判断はすべてここ)
```

- 認可は**毎回承認ページを通る**(同意の使い回しなし)。連携トークンはクライアントごとに保存され、
  同じ社員でもクライアントAとBで許可範囲(backendトークンのability)・backendトークンは別。
- OAuthのscopeは`mcp:use`のみ。実際にできる操作はbackendの連携トークンの許可範囲(`/access/me`の`token_scopes`)で決まり、
  ツール一覧(`shouldRegister`)と実行時の両方で確認する。さらに実行時にbackend `/access/me` の
  Feature/Permissionも再確認する。
- 許可項目(`config/mcp.php` の `scopes`)は backend の連携スコープ一覧と同じキーにする(backend
  `McpScopeCatalogMatchesTest` で一致を確かめる)。読み取りスコープ `notifications:self:read`(自分の通知を閲覧する)・
  `tasks:self:read`(自分の申請・タスクを閲覧する)は登録のみで、まだどのツールも要求しない(段階3の`get_my_overview`等で使う)。
- 失効するのは、backendが**401**を返したとき、**403かつ`error_code=account_inactive`**(退職・停止・無効化)のとき、
  または**`/access/me`が403**のとき(`BackendSession::needsRevocation`。1か所で判定する)。失効すると、そのユーザー×クライアントの
  Passportトークンを失効し、HTTP 401(`invalid_token`)を返す。refresh時の確認(`BackendLinkChecker`)も同じ条件で`invalid_grant`にする。
- **無効化中の403(`error_code=integration_disabled`)・ブロック中の403(`error_code=client_blocked`)は、呼び先が`/access/me`でも失効しない**(`needsRevocation`で最優先に判定。
  理由コードは`BackendSession::linkStopReason`。例外は`BackendLinkStoppedException`(`errorCode`で理由を区別し、文言を分ける)。
  `client_blocked`は、OAuth2クライアントを管理者がブロックしたとき。「このOAuth2クライアントは管理者によってブロックされています。解除されるまで利用できません。管理者に連絡してください。」を返す)。
  利用者が有効化すれば同じトークンで再開できる。ツール呼び出しは「この連携は無効化されています。flow-officeの『API・MCP連携』で有効化してください。」の
  ツールエラー(監査は`forbidden`。`backend_status=403`・`backend_path`付き。`revoked`は残さない)。refresh時の確認は通す(リフレッシュを通し、
  次のツール呼び出しで無効化の文言になる)。確認(`/access/me`)が無効化を返したときは、権限が分からないため業務ツールを全て一覧・検索に出し、呼び出しは専用文言のツールエラーで止める(backendへは送らない。失効はしない)。確認が5xx・到達不能のときは従来どおり一覧から外す。
  一括反映(`bulk_update_attendance_days`等)の書き込み中に無効化されたときは、その日を`REJECTED`(`code=INTEGRATION_DISABLED`)にし、以降は`NOT_ATTEMPTED`で止める(下書きは`NEEDS_REVIEW`。結果は冪等キーにキャッシュしない)。
- それ以外の403(機能停止・権限不足・ルート固有のability不足)は、そのツールのエラー(`isError`)として返すだけで、連携は失効しない。
  5xx・接続失敗・タイムアウトも失効しない。タイムアウトは`BackendUnreachableException`で、確認(`/access/me`)は接続3秒・全体8秒、
  本体は接続5秒・全体20秒(`config/mcp.php`の`backend_*timeout*`)。文言は操作の種類で分ける(`docs/25`)。
- 失効したとき(`TokenRevoker`を通る全経路。ツール呼び出し・tools/list・リフレッシュ時)は、backendへ`POST {backend}/integrations/mcp-link/revoke`で
  通知する(`reason=token_revoked`。本文は`integration_id`・`reason`・`owner_email`のみ。`X-Mcp-Link-Secret`で認証)。通知はレスポンス送出後に送り、
  失敗しても失効は成立する。失敗した通知は`pending_integration_revocations`に残り、`mcp:retry-revocation-notices`(5分ごと)が再送する
  (2xxで完了・422は破棄・それ以外は再送。バックオフ5分〜最大60分、12回で破棄してreport)。再接続で旧連携が置き換わるときは`reason=replaced`(`replaced_by`付き)を送る。
  タイムアウトは`MCP_REVOCATION_NOTICE_CONNECT_TIMEOUT_SECONDS`(既定3)・`MCP_REVOCATION_NOTICE_TIMEOUT_SECONDS`(既定5)。
  確認SQL・既知の限界は`docs/27-release-runbook.md`の「MCP連携が401になったとき」⑩。
- 失効の記録は`mcp_audit_logs`に`result='revoked'`で1リクエスト1行残す(`backend_status`・`backend_path`付き。365日保持)。
  調査手順は`docs/27-release-runbook.md`の「MCP連携が401になったとき」。
- PKCEは`S256`のみ(`plain`・method省略は拒否)。デバイスコード・client_credentials・password
  グラントは無効。
- DCR(動的クライアント登録)は既定で無効(`MCP_DCR_ENABLED=false`)。有効にする場合は
  `MCP_DCR_ENABLED=true`にする。`MCP_REDIRECT_DOMAINS`(前方一致・`*`禁止)は次のとおり扱う。
  - **未設定**(この行を書かない・コメントアウト): 既定のオリジン `https://claude.ai`・`https://claude.com`・`https://chatgpt.com`・`https://agent.meta.ai`(定数は`config/mcp.php`)。
  - **空文字**(`MCP_REDIRECT_DOMAINS=`): 許可なし(どのredirect URIも登録できない)。未設定とは別の意味になるため、既定を使うなら行ごと外す。
  - **値あり**: その値だけを許可(既定は使われない。例 `https://agent.meta.ai,https://claude.ai`)。
  Claude・ChatGPTの既定オリジンのコールバックURIは想定値で実機未確認(`docs/25`の表)。
  本番はGitHub Actionsの`setup-mcp-env`(`dcr_enabled=true`・`redirect_domains`は任意。docs/28 2.3.1)で設定する。
  DCRで作られたクライアントの信頼の状態は、backend側の自動信頼ルール(リダイレクトURLごと。初期は未信頼)で決まり、同意は毎回表示される。
  `mcp:register-client`で作る事前登録のクライアントは、初回の接続で自動的に信頼済みになり、DCR有効時も併用できる。DCR無効時は`registration_endpoint`を広告しない。
  mcpは信頼の判定をせず、署名クレーム`verified`(事前登録かどうか)をbackendへの初回の記録の入力として渡すだけ。
- `MCP_ENABLED=false`のとき、MCP・OAuthの全ルートが503。
- 監査ログ`mcp_audit_logs`(ツール名・結果・プロトコルバージョン・backendの失敗のステータスとパス等。トークン・入力内容は記録しない)は
  90日で削除(`result='revoked'`の行は365日。`mcp:prune-audit-logs`)。トークンが90日間未発行のDCRクライアントも削除(`mcp:prune-clients`)。
  どちらも日次でスケジュールされる(`routes/console.php`。cronで`schedule:run`を実行する)。
  backendへ送れなかった連携の失効通知の再送は`mcp:retry-revocation-notices`(5分ごと。`pending_integration_revocations`)。

## 作業報告書インポート・月次勤怠下書き(docs/26参照)のデータ保持

作業報告書から月次勤怠を作成する機能(docs/26-usecases-monthly-import.md)の下書き・
インポートセッションのデータは、**mcp/自身のDBにのみ保持し、backend/には一切書き込まない**。
MCP連携特有の一時的な業務(下書き作成・差異照合・AI推定値の出所管理)をbackend/の本来の
勤怠データベースに持ち込まないため(CLAUDE.mdの設計原則9)。

- `attendance_import_sessions` / `attendance_import_items` / `monthly_attendance_drafts` /
  `field_provenances` — いずれもmcp/自身のDB(`mcp_users`・`mcp_user_backend_tokens`・`mcp_audit_logs`と
  同じ場所)に持つテーブル。用途はdocs/26、mcp/のテーブル全体の用途・カラムはdocs/25の「mcp/のDBテーブル」節を参照
  (docs/26はカラム定義を持たないため、カラムの正は`database/migrations/`)
- ユーザーが「申請して」と明示的に指示した時点でのみ、`mcp/`がbackend/の既存API
  (日次編集の一括版・UC-A008月次提出)を呼び出し、backend/側の正データ
  (`attendance_days`/`attendance_months`)を作成する。それ以外は`mcp/`のDB内で完結し、
  backend/はこの機能専用のテーブル・エンドポイントを一切持たない

## セットアップ

```
cd mcp
composer install
cp .env.example .env && php artisan key:generate
php artisan passport:keys       # アクセストークン署名用のRSA鍵ペア(storage/oauth-*.key)を生成する
touch database/database.sqlite  # ローカル開発はsqlite
php artisan migrate
php artisan mcp:register-client "Claude" "https://claude.ai/api/mcp/auth_callback"   # 事前登録のクライアント
php artisan serve --port=8090
php artisan test
```

`mcp:register-client {name} {redirect_uri}`はクライアントIDを表示する(redirect URIはカンマ区切りで複数可)。
DCRに対応しないAIクライアントや、個人がアプリを登録して個別実装のアプリから使う場合は、
この事前登録クライアント(公開クライアント・PKCE S256)でOAuth認可コードフローを行う。

環境変数(`.env.example`参照):

| 変数 | 内容 |
| --- | --- |
| `MCP_ENABLED` | `false`で全ルート503(既定true) |
| `MCP_BACKEND_API_BASE_URL` | backend/のAPIベースURL |
| `MCP_FRONTEND_LINK_URL` | フロントエンドの承認ページURL(例 `https://host/flow-office/mcp-link`) |
| `MCP_LINK_SHARED_SECRET` | backendの交換APIの共有シークレット(backend側と同じ値) |
| `MCP_LINK_REQUEST_KEY` | 承認ページへ渡す署名付きrequest(HS256)の鍵(フロントエンドの検証側と同じ値)。上と別の値にする |
| `MCP_ADMIN_SHARED_SECRET` | OAuthクライアントの管理内部API(`/internal/clients`)の共有シークレット(backend側の`MCP_ADMIN_SHARED_SECRET`と同じ値)。`MCP_LINK_SHARED_SECRET`とは別の値。未設定なら内部APIは404 |
| `MCP_DCR_ENABLED` / `MCP_REDIRECT_DOMAINS` | DCRの有効化(既定無効)と許可するredirect URIのオリジン(カンマ区切り)。未設定=既定の4オリジン、空文字=許可なし、値あり=その値だけ |
| `MCP_ALLOWED_ORIGINS` | MCPエンドポイントが許可するOrigin(カンマ区切り。APP_URL・localhostは常に許可) |
| `MCP_CONFIRM_SUBMIT` | 月次勤怠の申請時の確認フロー。`direct`(既定: 未確認のAI推定値で申請を止めない)か`draft_confirm`(未確認の重要項目が残る間は申請を拒否)。docs/26参照 |
| `MCP_OAUTH_ACCESS_TOKEN_TTL_MINUTES` / `MCP_OAUTH_REFRESH_TOKEN_TTL_DAYS` | 既定15分 / 30日 |
| `MCP_PATH` | MCPエンドポイントの内部パス(既定`/`) |
| `APP_URL` | 公開URL。サブパス配置ならそれを含める(issuer・resource・各エンドポイントがこれに固定される) |

共有シークレット・署名鍵は本番ではHTTPS前提で、ログや画面に出さない。

`.env`の`MCP_BACKEND_API_BASE_URL`を、動作させたい`backend/`のURLに合わせる
(既定値 `http://localhost:8000/api/`)。

## 使い方(AIクライアント)と画面遷移

1. AIクライアントにMCPサーバーのURL(例 `https://host/flow-office/mcp`)を登録する。
2. クライアントがブラウザを開き、flow-officeのSSOログイン(未ログインの場合)→
   承認ページ(クライアント名・信頼の状態・許可項目のチェック。全て選択も可)へ遷移する。
3. 「承認」でクライアントへ戻り、以後ツールが使える。「キャンセル」ならクライアントへ`access_denied`で戻る。
4. 承認は接続のたびに必ず行う。許可項目を変えたい・接続を止めたい場合は、アプリ連携画面で
   連携を無効化する(backend側が401を返すため、mcp/のトークンも次回の利用時に失効する)。

旧来の「個人連携トークンを`/link`画面へ貼り付ける」手順は廃止した。

## OAuthクライアントの管理内部API(/internal/clients)

backendの管理画面(`/admin/oauth-clients`)から、OAuth2クライアント(連携アプリ)を登録・変更・削除するための
内部API。クライアントの正はこのmcp/のDB(Passport)。backendはこのAPIを`MCP_ADMIN_BASE_URL`(backendの`.env`)経由で呼ぶ。
設計: `docs/changesets/20261224-admin-oauth-client-management/spec.md`(docs/25・docs/27も参照)。

| メソッド・パス | 内容 | 成功 |
| --- | --- | --- |
| `GET /internal/clients` | 一覧(失効していない認可コードグラントのクライアントのみ。名前昇順・同名はclient_id昇順。ページングなし) | 200 `{data: [...]}` |
| `POST /internal/clients` | 登録。body `{name, redirect_uris: [...], is_confidential: bool}` | 201 クライアント+`client_secret` |
| `PATCH /internal/clients/{id}` | 名前とredirect URIの変更。body `{name, redirect_uris}`。種別・シークレットは変えない | 200 クライアント(secretなし) |
| `DELETE /internal/clients/{id}` | 削除(トークン・認可コード・backend連携トークンを失効・削除し、クライアントをハード削除) | 204(存在しなくても204) |

- 認証: ヘッダ `X-Mcp-Admin-Secret` を `MCP_ADMIN_SHARED_SECRET` と定数時間比較(`hash_equals`)。欠落・不一致は401。
  未設定なら全て404(`admin_api_disabled`)。`MCP_ENABLED=false`は503。スロットルは`throttle:30,1`(IP単位。認証より前)。
- エラーは全て `{message, error_code}`。422の`validation_failed`は`errors`(項目名 => メッセージ。`redirect_uris.0`等)を加える。
  `error_code`: `unauthorized`(401)・`admin_api_disabled`(404)・`client_not_found`(404。PATCHの存在しないid)・
  `client_not_editable`(422。DCR由来をPATCH)・`validation_failed`(422)・`temporarily_unavailable`(503)。
- クライアント1件の形: `{client_id, name, redirect_uris: [...], is_confidential: bool, token_endpoint_auth_method: "none"|"client_secret_basic", registration_type: "pre_registered"|"dynamic", created_at}`。
  `token_endpoint_auth_method`は種別から決まる(公開=`none`、機密=`client_secret_basic`。DCRは常に`none`)。
  `registration_type=dynamic`(DCR由来)は削除のみ可能(編集不可)。
- `client_secret`は**POSTの成功応答だけ**に出る(機密のみ文字列。公開は`null`)。DBにはハッシュだけを保存する。再表示・再発行はしない。
- 登録したクライアントは事前登録(DCRではない。初回の接続で自動的に信頼済みになる)。`is_confidential=true`は機密クライアント(`/oauth/token`で`client_secret`とPKCEの`code_verifier`の両方が必要)。
- 監査: 成功時のみ `mcp_audit_logs` に `oauth/client_registered`・`oauth/client_updated`・`oauth/client_deleted`
  (client_id と名前をdetailに残す)。シークレット・リクエスト本文・redirect URIの全文は記録しない。
  **操作者は記録しない**(誰が行ったかはbackendの`stored_events`が正)。
- 削除の失効はmcp側だけで行い、backendへの失効通知は送らない(backendは`mcp_client.deleted`を受けて連携を削除する)。

### redirect URIの検証規則

`ClientRegistrar`(管理APIとCLI `mcp:register-client` が共有)。backend側のFormRequestも同じ規則を持つ(変えるときは両方)。

| 項目 | 規則(許可) | 不可の例 |
| --- | --- | --- |
| スキーム | `https`。`http`はホストが完全一致で`localhost`・`127.0.0.1`・`[::1]`のときだけ | `http://agent.example/cb`、`http://localhost.evil.com/cb`、`myapp://cb`、`javascript:...` |
| ユーザー情報 | 不可 | `https://a@evil/cb` |
| フラグメント | 不可(`#`を含む) | `https://x/cb#frag` |
| ワイルドカード | 不可(`*`) | `https://*.x/cb` |
| バックスラッシュ・空白・制御文字 | 不可 | `https://x\cb` |
| パスの`..` | 不可(パーセントデコード後も判定) | `https://x/../y` |
| 件数 | 1〜10件 | 0件・11件以上 |
| 長さ | 各2048文字以内 | |
| 重複 | 正規化後(スキーム・ホストの小文字化、既定ポートの除去、空パスは`/`)で不可 | `https://a.example/cb` と `HTTPS://A.EXAMPLE/cb` |
| 名前 | 前後の空白を除いて1〜255文字 | 空、空白のみ、256文字以上 |

同名の登録は許可する(一覧で区別できるよう、client_idを表示する)。

## Claude / MCPクライアントへの登録

MCPのURLは、アプリのマウントパスそのもの(ローカルでは `http://localhost:8090/`)。
DCRに対応するクライアントは、DCRを有効にした場合に限りURLを指定するだけで自己登録・OAuth認可が行われる
(既定は無効。無効のときは事前登録クライアントを使う)。

discoveryメタデータ(RFC 8414 / RFC 9728)は以下で取得できる(ホストのルートからも届くようプロキシで転送する)。

- `GET /.well-known/oauth-authorization-server`
- `GET /.well-known/oauth-protected-resource`

### devcontainer上でmcp/を動かす

`.devcontainer/start.sh`(`docker compose up`単体で使う場合)は`backend`・`frontend`に加えて
`mcp`もセットアップ・起動する(`php artisan serve --port=8090`)。VS Code Dev Containersで
開いた場合は自動起動しないため、`postStartCommand`の案内通り手動で起動する。

```
cd mcp
php artisan serve --host=0.0.0.0 --port=8090
```

### frontend/backend/mcpをまとめてngrokで公開する(/flow-office配下)

実際のMCPクライアント(Claude等)からDynamic Client Registration・OAuth2認可コードフローを
インターネット経由でテストしたい場合など、本番(`docs/27-release-runbook.md`)と同じ
`/flow-office/`(frontend)・`/flow-office/api`(backend)・`/flow-office/mcp`(mcp)の
パス構成のまま、ngrokで公開できる。

Caddy・ngrokは**devcontainerの中ではなくホスト側(Mac)のターミナル**で起動する
(`docker compose`がbackend/frontend/mcpの各ポートをすでに`127.0.0.1`へ公開しているため、
ホスト側のCaddyから直接届く)。

前提(初回のみ、ホスト側で):

```
brew install caddy ngrok
ngrok config add-authtoken <自分のngrokアカウントのトークン>
```

以下を実行すると、ngrokトンネルを張ったうえで、割り当てられた公開URLを環境変数として
`docker compose up --build`にそのまま渡して起動する。backend・frontend・mcpは最初から
`/flow-office`配下の公開URL向け設定で立ち上がるため、以前のように起動後にfrontend/mcpを
手動で再起動する必要はない。

```
scripts/start-ngrok.sh
```

MCPクライアントへの登録URLは `https://xxxx.ngrok-free.app/flow-office/mcp` になる。
mcpのJSON-RPCエンドポイントの実体はアプリのルート(`/`)なので、マウントパスそのものが
そのままエンドポイントになり、`resource`/`issuer`メタデータもこのURLと一致する
(`scripts/tunnel/Caddyfile`参照。`APP_URL`に公開URLを設定すること)。`route:cache`はサブパス+`MCP_PATH=/`の
組み合わせでPOSTが405になる既知の問題があるため使わない(使う場合は`MCP_PATH=/mcp`にし、外部URLは`.../mcp/mcp`になる)。

Ctrl+Cで`docker compose`・ngrok・Caddyをまとめて終了する。

## ツール一覧と遅延ロード

docs/25-usecases-integrations-mcp.md「MCPツール一覧」に対応する全43ツール(承認者候補の検索`list_approver_candidates`を含む)。`tools/list`には
直接公開の業務ツール10個+標準の`search_tools`・`execute_tools`の計12個だけを出し
(全ツールを出した場合の40%以下。絶対上限は5500バイト。現状は5280バイト。`LazyLoadingTest`が実装から全ツール一覧を組み立てて比較する。フィクスチャは無い)、残りの33ツールは
`search_tools`で検索して`execute_tools`(1回3件まで)で実行する(laravel/mcpのToolSearch)。

- 直接公開(10): `get_my_attendance_day`, `get_my_attendance_month`, `clock_in`, `clock_out`,
  `submit_monthly_attendance`, `cancel_monthly_attendance_submission`,
  `delete_attendance_day_draft`, `apply_import_to_monthly_draft`, `delete_attendance_punch`, `approve_request`
- 遅延ロード(33): 読み取り系(`get_my_profile`, `get_my_overview`, `get_my_attendance_events`, `get_my_work_schedule`,
  `get_my_calendar`, `get_my_leave_requests`, `get_my_leave_balance`, `get_my_monthly_summary`, `get_my_monthly_attendance_status`)、承認者候補(`list_approver_candidates`)、
  休憩(`start_break`, `end_break`)、日次編集(`create_attendance_day_draft`, `update_attendance_day_draft`,
  `bulk_update_attendance_days`)、月次(`create_monthly_attendance_draft`, `list_my_monthly_attendance_drafts`,
  `get_monthly_attendance_draft`, `validate_monthly_attendance`, `list_attendance_draft_fields`,
  `confirm_attendance_draft_field`)、インポート(`create_attendance_import_session`,
  `upload_attendance_import_data`, `preview_attendance_import`, `compare_import_with_existing_attendance`,
  `get_attendance_import_status`)、打刻の訂正(`correct_attendance_punch`)、休暇(`request_leave`, `cancel_leave_request`)、
  承認(`list_pending_approvals`, `get_approval_request`, `return_request`, `reject_request`)
- 破壊的操作(提出・取消・削除・下書き反映・承認)は直接公開し、遅延ロードにしない(`IsDestructive`)。注釈を付けない
  (`IsDestructive(false)`)更新ツール(休暇の申請・取消、打刻の訂正、差戻し・却下)は、ツール一覧の上限を守るため遅延ロードに置く。
- 各ツールにアノテーション(`IsReadOnly`/`IsDestructive`等)を付ける。読み取りはbackendのGETのみ呼ぶ。

**時刻指定の打刻と訂正・削除**(変更セット `20261224-punch-time-specified`): 打刻4ツールは任意の`punched_at`(ISO8601・オフセット必須)と
`work_date`を受ける。`punched_at`を指定すると`POST /attendance-punches`(時刻指定)で記録し、`attendance.entry`が無い会社は案内を返す
(宣言は`attendance.clock`のまま。`ToolRouteRequirementsTest`の`FEATURES_CHECKED_IN_RUN`で例外を記録)。`correct_attendance_punch`・
`delete_attendance_punch`は`attendance:self:punch_correct`。訂正・削除の`reason`は任意(利用者が言った場合だけ利用者の言葉で入れ、
AIが推測・作文しない。無ければ本文に含めない)。未来時刻はMCPでは拒否しない(backendへそのまま送る)。

**休暇の申請・取消**(変更セット `20261224-mcp-leave-requests`): `request_leave`は`kind`(paid・special・compensatory・shift_swap)で項目を検証してから、
直接申請`POST /{kind}/requests`を呼ぶ。backendが`error_code=approval_required`(承認必須の会社)で拒否したときだけ、`approver_user_id`が
あれば`/{kind}/requests/workflow`で申請し直し、無ければ`list_approver_candidates`で探す案内を返す(文言には依存しない)。
`requiredFeatures`は宣言せず、`kind`に応じて`/access/me`の機能(`paid_leave.requests`・`workflow.requests`)を呼ぶ前に確かめる。
スコープは`leave:self:create`。

**承認**(変更セット `20261224-mcp-approvals`): `list_pending_approvals`・`get_approval_request`(`approvals:self:read`、読み取り)と
`approve_request`(直接公開・`IsDestructive`)・`return_request`・`reject_request`(`approvals:self:decide`)。全て`requiredPermissions=[approval.execute]`・
`requiredFeatures=[workflow.requests]`。ただし`get_approval_request`は、backendの`GET /workflow-requests/{id}`が権限を要求しないが承認者だけに
見せるために`approval.execute`を宣言する(`ToolRouteRequirementsTest`の`PERMISSIONS_DECLARED_BEYOND_ROUTES`で例外を記録)。
backendの403は「承認者本人だけが承認・差戻し・却下できます」の案内に変換し、422はメッセージをそのまま返す。

各ツールは、backend `/access/me` の`token_scopes`(連携トークンのability。許可範囲の正)を満たし、かつbackendの現在の
Feature/Permissionで使える場合だけ一覧・検索に出て、実行できる。`token_scopes`が無い・`["*"]`・取得できない場合は
一覧に出さず、実行は「一時的に確認できません」等のエラーになる(旧方式`granted_scopes`へのフォールバックは持たない)。
許可範囲を縮小しても連携は失効しない(縮小したツールは一覧から消え、実行は拒否される)。backendの403(機能停止・権限不足)でも失効しない(上記の失効の条件を参照)。
各ツールが呼ぶbackendルートの要件は、ツールの`requiredFeatures()`・`requiredPermissions()`で宣言し、`tests/Feature/Mcp/ToolRouteRequirementsTest`が契約フィクスチャ(`backend/tests/Contracts/mcp/tool_route_requirements.json`)と照合する
(宣言とルートの要件の差は、上の2つの例外表だけで許す)。
`ToolScopeCoverageTest`が、各ツールの`requiredScopes()`が呼び出すbackendエンドポイントの`ability:`を包含することを確かめる。
AIクライアント側のツール一覧は再取得が必要な場合がある(`tools/list_changed`は送らない)。

### ツールを追加・変更する手順

1. `app/Mcp/Tools/<区分>/`に`FlowOfficeTool`を継承したクラスを1つ作る(`requiredScopes()`・`rules()`・`run()`。
   アノテーション属性を付ける)。backendへの呼び出しは`BackendApiClient`経由のみ。
2. 遅延ロードなら`app/Mcp/Servers/FlowOfficeServer.php`の`ToolSearch::class`配列に、直接公開なら
   通常のツール配列に追加する。直接公開を増やす・説明文を長くすると`tools/list`が肥大する
   (`LazyLoadingTest`が検証する: 全ツール一覧の40%以下、絶対上限5500バイト以下)。破壊的操作は直接公開にする。
3. `tests/Feature/Mcp/`にテストを追加する(`Http::fake`でbackendをモック)。
4. 全ツール一覧の基準ファイル(フィクスチャ)は無い。`LazyLoadingTest`が`FlowOfficeServer`の登録リストと
   `tools/list`・`search_tools`の出力を照合するので、ツールを追加・変更してもフィクスチャの更新は不要。
   登録したのに直接公開にも検索にも出ないツール(未分類)はテストが落ちる。

### resource(RFC 8707)

認可(`/oauth/authorize`)とトークン(`/oauth/token`の authorization_code・refresh_token)で送られた`resource`を検査する。
設定`MCP_RESOURCE_ENFORCEMENT`は`off`・`log`・`enforce`(既定`log`。不正値は`log`)。`log`は拒否せず、`mcp_audit_logs`に
`tool_name='oauth/resource'`の行(`result`=match/mismatch、`detail`=受信値)を残す。`enforce`は認可と`authorization_code`を
`invalid_target`で拒否する(`refresh_token`は記録のみ)。`resource`が無い要求は検査しない。正規リソースURIは`App\OAuth\ResourceIndicator::resourceUri()`
(PRMの`resource`と同じ)。検査の本体は`App\OAuth\ResourceIndicatorValidator`、トークン側の前段は`App\Http\Middleware\ValidateTokenResource`。
実機の値を`log`で確認してから`enforce`にする(手順は`docs/27-release-runbook.md`)。

### 既知の制約

- RFC 7009(revokeエンドポイント)・CIMD(Client ID Metadata
  Documents)・RFC 9207(iss応答パラメータ)は未対応。backendの交換APIの`replace_integration_id`は送らない
  (認可の開始時に古いWebセッションを破棄するため、コード交換前に(mcp_user, クライアント)を特定できない)。
  再接続で旧連携が残る場合(通知が失敗した場合など)は、flow-officeの「API・MCP連携」画面の停止で整理する。

- `delete_attendance_day_draft` は月次下書き専用の削除APIがbackendに無いため、既存の
  日次勤怠削除(UC-A015、`DELETE /attendance/days/{id}`)を呼び出す。
- `get_my_leave_balance` は、backendの `GET /leave/balance/mine`(`leave:self:read`)を呼ぶ。応答(`data`: `paid`・`special`・`compensatory`)をそのまま返し、合計はmcpで計算しない。代休の仮付与(`is_provisional=true`)は月次勤怠を提出するまで確定しない付与で、`compensatory`の`provisional_remaining_days`・`provisional_remaining_minutes`が仮付与の残。`compensatory`の`total_remaining_*`と`provisional_remaining_*`は未充当を差し引いた値。`unallocated_days`・`unallocated_minutes`は付与へ充当されていない代休の合計(仮付与の休日出勤が未確定のため、または申請中のため)で、月次勤怠を提出して付与が確定すると充当される。代休の申請APIは確定付与が足りなくても申請を受け付け、`warnings`を返す。提出月内の代休が充当できないと月次勤怠の提出は拒否される(422)。休暇の機能(`paid_leave.requests`)を持たない会社では呼ばず、案内を返す。
- `get_my_leave_requests` は `kind` で種別を選ぶ(省略は `paid`)。`paid`・`special`・`compensatory`・`shift_swap` が、それぞれ `GET /paid-leave/requests/mine`・`GET /special-leave/requests/mine`・`GET /compensatory-leave/requests/mine`・`GET /shift-swap/requests/mine`(いずれも `leave:self:read`)を呼ぶ。不正な `kind` は検証エラーでbackendを呼ばない。`shift_swap` は `/access/me` の features に `workflow.requests` が無い会社では呼ばず、「この会社では振替休日の申請を利用できません。」の案内を返す(連携は失効させない)。`paid`・`special`・`compensatory` も `paid_leave.requests` が無い会社では同様に案内を返す。
- `get_my_overview` は、backendの `GET /me/overview` を呼ぶ。`include` は配列またはカンマ区切りの文字列で、`profile`・`today`・`month`・`leave`・`notifications`・`tasks` から選ぶ(省略時は許可のある全ブロック。backendへはカンマ区切りで送る)。不正な値は検証エラーでbackendを呼ばない。応答は加工せずそのまま返す。必要スコープは `profile:self:read` のみ。許可の無いブロックは backend が省いて `blocks_unavailable` に入れるため、縮小した連携でも403で失効しない。ブロックごとの追加の許可(backendが判定する。`McpLinkScopePolicy` と同じ判定)は次のとおり。

| ブロック | 追加の必要スコープ | Feature・Permission |
|---|---|---|
| profile | (なし) | (なし) |
| today | `attendance:self:read` | 勤怠の本人閲覧(`attendance.read,self`) |
| month | `attendance:self:read` | 勤怠の本人閲覧(`attendance.read,self`)・`attendance.timesheet` のFeature |
| leave | `leave:self:read` | `paid_leave.requests` のFeature |
| notifications | `notifications:self:read` | (なし) |
| tasks | `tasks:self:read` | 承認待ち件数は承認権限(`approval.execute`)。バックオフィス件数は `backoffice.tasks` のFeatureと `backoffice_task.execute` |

- `get_my_work_schedule`・`get_my_calendar` は、backendの `GET /employee-calendar-entries`(`user_id`=自分)を呼ぶ。
  `get_my_calendar` の `year`(任意・4桁、省略は今年)は1/1〜12/31の期間に変換する。会社カレンダー全体(`/work-calendars`)は
  限定トークンで読めず、backendにもルートが無いため呼ばない。
- 契約テスト: 上の呼び先の応答形は `backend/tests/Contracts/mcp/employee_calendar_entries__limited_token.json` を
  フェイクに使う(`ToolScopeCoverageTest` で呼び先ごとの ability が null でないことを確かめる)。
- `cancel_monthly_attendance_submission` はbackend未実装のため、常にエラーを返す
  (docs/26のPhase6以降で対応予定)。
- ファイル(Excel/PDF/画像等)の解析はClaude側で行う。このサーバーに汎用パーサは実装しない
  (`upload_attendance_import_data`は解析済みの構造化データのみを受け取る)。

## テスト

```
php artisan test
```

`tests/Feature/Oauth/`が認可フロー(SSO承認・PKCE・承認の都度要求・キャンセル・nonce・DCR・
refresh/失効・ディスカバリ・503・秘密情報がログに出ないこと)を、`tests/Feature/Mcp/`がプロトコル・遅延ロード・
ツール認可・監査ログ・月次下書きの業務フローを、`tests/Feature/Console/`が運用コマンドを検証する
(いずれも`Http::fake()`でbackendをモックする)。

実際に動いている`backend/`・フロントエンドに対する手動確認は、3つを起動して、MCPクライアントからの
接続(上の「使い方」の画面遷移)で行う。
