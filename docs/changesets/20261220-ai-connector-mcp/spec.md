# 社内AIコネクター(Claude / ChatGPT)向けMCPサーバーの強化(SSO連携・OAuth準拠・ツール遅延ロード)

ステータス: レビュー中

## 変更要望(原文)
- 「MCPサーバーの要件をまとめました。ただし、AIに作ってもらったプランなので、必ずしもこの通りに作るとは判断しかねています。現行実装を確認して何をするかまとめてください」(`flow-office：社内AIカスタムコネクター連携 実装指示書`を添付。以下「指示書」)
- 「ドキュメントファイルは現行の管理方法に合わせてください。また、現行ドキュメントがある場合はそれを改変してください。Aは案1、Bは最初から有効化、cはどちらでも良いです。分かりやすい方法を採用してください。ツール群は遅延ロードをお願いします。遅延ロードの要件は記載されていますか?」
  - A=ユーザー認証方式: 案1(`mcp/`の認可画面からbackendのSSOログインへつなぎ、トークンの貼り付けをなくす)
  - B=更新系(打刻等): 最初から有効化
  - C=ツール名: 既存名を維持するか新名にするか(どちらでもよい。分かりやすい方を採用)

## 背景・目的
社員が自分の会社アカウントでClaude・ChatGPTのカスタムコネクターからflow-officeの勤怠操作を使えるようにする。現行の`mcp/`は動作しているが、(1)社員にbackendの個人連携トークンを貼り付けさせる、(2)OAuthの`resource`検証・S256限定・失効・DCR制限などが不足する、(3)全ツール(約35個)が`tools/list`に載る。指示書の方針のうち現行実装と整合するものを採用し、整合しないもの(`laravel/mcp`+Passportへの置換等)は採用しない。

## 現状(As-Is)
- `mcp/`(独立Laravel 13)。`laravel/mcp`・Passportは未使用。`league/oauth2-server` 9で認可コード+PKCE・refresh・DCRを自前実装(`mcp/app/Providers/OAuthServiceProvider.php`、`mcp/app/Http/Controllers/OAuth/*`、`mcp/app/Mcp/OAuth/*`)。
- MCPエンドポイント: `POST /`(`McpController`、JSON-RPC。`initialize`は`2025-06-18`固定)。Bearer検証は`EnsureMcpAccessToken`(401+`WWW-Authenticate`に`resource_metadata`のみ)。
- 人間の識別: `/link`でbackendのSanctum個人連携トークン(`POST /api/users/me/integrations`で発行)を貼り付け→`mcp_users`/`mcp_user_backend_tokens`(暗号化保存)(`LinkBackendTokenController`)。同意画面は`AuthorizeController`+`resources/views/oauth/authorize`。
- メタデータ(`MetadataController`): `code_challenge_methods_supported`に`plain`を含む。`resource`は`config('app.url')`。パス付きの`/.well-known/oauth-protected-resource/mcp`・revoke・`offline_access`は無い。DCRは無制限。access token TTL既定60分(`config/mcp.php`)。
- ツール: `ToolRegistry`が35個を登録し`tools/list`で全件返す(`McpController::toolsList`)。`toolsCall`はOAuthスコープ→入力検証→`/access/me`でFeature/Permission確認→`Tool::handle`の順。annotations(readOnlyHint等)は無い。
- backend: Entra ID SSO(`/api/auth/microsoft/*`、docs/06)、個人連携API`/api/users/me/integrations`(docs/25 UC-I001〜I003、`IntegrationController`)、`GET /api/access/me`。
- ドキュメント: `docs/25-usecases-integrations-mcp.md`(UC-I001〜I003・MCP責務・ツール一覧)、`mcp/README.md`、`mcp/CLAUDE.md`、`docs/26`(インポート)。指示書の`docs/ai-connectors/`は既存の管理方法に無いため**新設しない**(下記「ドキュメントへの影響」)。
- 指示書の「遅延ロード」の記載: §7.1のみ。「クライアントがネイティブで遅延ロードすることを前提としない」「初期は通常のtools/list/tools/call。ツールが増えたときだけcompact版(検索+詳細+実行)を検討」「任意コード実行の汎用ツールは禁止」「過度なaction enum・汎用executeは認可・注釈が不明確になるため避ける」。**具体的な設計・受入条件は無い**。本変更セットで具体化する(論点4)。

## 設計前提の検証
- 正データと派生データ: `mcp/`のDB(`oauth_*`、`mcp_users`、`mcp_user_backend_tokens`、インポート・下書き)は`mcp/`内に閉じる(原則9・docs/26)。勤怠の正データはbackendのみ。新設する`mcp/`側の監査ログは`mcp/`の技術的な記録で業務の正データではない。
- 連携の登録は既存の`application_integrations`+イベント`application_integration.registered`(docs/25 UC-I001)を正とする。新設するワンタイム連携コード(`mcp_link_codes`、backend)は、ハッシュとnonceを持つ**認証手続きの保持領域**(有効2分・1回限り)で、業務の判断は持たない。ただし「誰がどのスコープでMCP連携を許可したか」は権限に関わる判断なので、`mcp_link_codes`だけに残さず、発行を`AuthorizeMcpLink`コマンド→イベント`application_integration.link_authorized`として`stored_events`に記録する(原則18。設計レビュー指摘5)。連携の成立(トークン発行・`application_integrations`行)は交換時の1つのCommandで行い、`stored_events`に記録する(原則1・17)。
- 定義と実態: docs/25の「MCP認可」は「紐付けたbackendの個人連携Sanctumトークンを使う」と書き、実態もそうなっている。差は無い。ただしdocs/25 UC-I001手順5〜8の「ユーザーが画面でスコープを選び、平文トークンを一度だけ返す」は、MCP経由の登録ではワンタイムコード方式に変わるため改変する。
- イベントの意味: 既存の`application_integration.registered`(連携の成立)・`revoked`に加え、`application_integration.link_authorized`(許可操作の監査)を1つ追加する。
- 横展開: 休暇・経費等のドメイン画面は変更しない。本人向けの連携一覧画面(docs/25「アプリ・MCP連携管理画面」)は、MCP経由の連携も同じ一覧に出るため追加の画面は不要(クライアント名・最終利用・停止は既存画面で足りる)。
- 廃止・統合: `/link`の貼り付け画面とmcp側の独自同意画面を廃止する。使用箇所は`mcp/routes/web.php`・`LinkBackendTokenController`・`resources/views/oauth/{link,authorize,scope-error}`・`mcp/README.md`の「前提」節・docs/25・テスト(`tests/Feature/Oauth/AuthorizationFlowTest`)。実装時に`grep`で全て洗い出し、取り除く。
- 設計原則17: backendの新入口は、コード発行=1回の技術記録の作成(Commandなし)、交換=1つのCommand(連携登録)とする。
- 設計原則11・9: `mcp/`に勤怠ロジックを置かない。遅延ロードの`run_*_tool`も既存のツール実行経路(スコープ→入力検証→`/access/me`→backend API)をそのまま通す。
- 項目名の論理名: 新設画面(backendのMCP連携承認ページ)の表示は日本語。スコープは`config/mcp.php`の日本語説明を使い、物理名(スコープ文字列)を生表示しない。

## 仕様検討

### 論点1: 採用する全体方針(指示書との差分)
- 選択肢:
  - A. 指示書どおり`laravel/mcp`+Passportへ置換する。
  - B. 現行の`mcp/`(`league/oauth2-server`)を維持し、不足を補う。
- 決定: B。
- 理由: 指示書自身が「動いている既存実装があるなら再利用、パッケージ入替は必須でない」としている。Passportの`mcp:use`単一スコープは現行の11スコープ+backendトークンのスコープ制限と合わない。置換は既存の下書き・インポート機能の回帰リスクが大きい。
- 未確定・要確認事項: なし

### 論点2: ユーザー認証(A案1の具体化)
- 選択肢:
  - A. `/oauth/authorize`からbackendのフロントエンド(SSOログイン済みセッション)へ遷移し、承認後、ワンタイムコードをブラウザ経由で`mcp/`に渡し、`mcp/`がサーバー間でbackendと交換してSanctum連携トークンを受け取る。
  - B. 承認後、平文トークンをリダイレクトで`mcp/`へ渡す。
  - C. backendにOAuthサーバーを新設する。
- 決定: A。
- 理由: Bはブラウザ履歴・ログに平文トークンが残る。Cはdocs/25が「backendに認可サーバーを追加しない」と定めている。Aなら既存のEntra ID SSOとSanctum基盤を再利用でき、社員はトークン・Client IDを入力しない。
- 仕様:
  1. MCPクライアント→`mcp/`の`GET /oauth/authorize`。`league`で要求を検証(クライアント・redirect URI完全一致・`code_challenge`S256・`resource`)。
  2. `mcp/`が要求を署名付きの`request`(クライアント名・要求スコープ・期限10分・nonce)にして、フロントエンドの`/mcp-link`(設定`MCP_FRONTEND_LINK_URL`)へリダイレクトする。
  3. フロントエンド`/mcp-link`(新規ページ。未ログインなら既存のSSOログインへ→戻る)が、クライアント名・許可される操作(日本語)・「他の社員の勤怠には触れない」旨を表示し、「許可する」でbackend`POST /api/users/me/integrations/mcp-link-codes`(`request`を送る)を呼ぶ。
  4. backendは本人認証・要求スコープが本人のFeature/Permissionの範囲かを確認し、ワンタイムコード(ランダム64桁、ハッシュ保存、有効2分、1回限り)を作って`mcp/`のコールバックURL付きで返す。ブラウザが`mcp/`の`GET /oauth/link/callback?code=…`へ遷移する。
  5. `mcp/`はサーバー間で`POST {backend}/api/integrations/mcp-link/exchange`(共有シークレットヘッダー`X-Mcp-Link-Secret`+コード)を呼ぶ。backendはコードを条件付き更新で消費し、**1つのCommand**で`application_integrations`行(`client_type=mcp_client`、`client_name`=クライアント名)・Sanctumトークン・イベント`application_integration.registered`を作り、トークンと社員情報(メール・表示名)を返す。
  6. `mcp/`は既存の`mcp_users`/`mcp_user_backend_tokens`へ保存し、`league`の認可を承認済みで完了して認可コードをMCPクライアントのredirect URIへ返す。
- セキュリティ仕様(設計レビュー指摘2・3・9・10・11):
  - 署名付き`request`: HS256、鍵は`MCP_LINK_REQUEST_KEY`(`X-Mcp-Link-Secret`とは**別の鍵**。backend・mcpで共有)。alg固定(`none`・他alg拒否)。署名対象は`client_id`・`client_name`・`redirect_uri`・要求スコープ・`state`の再導出に必要な`auth_request_id`・`nonce`・`callback`(mcpの`/oauth/link/callback`の完全なURL)・`exp`(10分)。
  - nonceの束縛(ログインCSRF対策): `mcp/`は`/oauth/authorize`でnonceを自分のセッション(+DBの`oauth_pending_authorizations`、10分)に保存する。backendはコード発行時にnonceを`mcp_link_codes.nonce`に結び付け、交換時にmcpが送るnonceと一致しなければ拒否する。`/oauth/link/callback`は、セッションのnonceとcodeの交換結果が一致する場合のみ進める。nonceは1回限り(`mcp_link_codes`のnonce列にunique)。
  - リダイレクト先: backendが返す`redirect_url`は、署名済み`request`内の`callback`のみ(backendは`MCP_LINK_CALLBACK_ALLOWED`の許可リストとも完全一致で照合)。キャンセル時の`access_denied`も、`mcp/`が`auth_request_id`から保存済みの検証済みredirect URIを再導出して返す(フロントが渡すURLは使わない)。
  - `/mcp-link`の同意画面には、`client_name`が自己申告であること、redirect先のホスト名、「flow-officeにログインしているのはあなた自身です」を表示する。
  - スコープ: 社員が外したスコープは、交換レスポンスの`granted_scopes`で`mcp/`がOAuthスコープを再計算し(要求と交差)、認可コードに載せる。`profile:self:read`は常に付与され、画面で外せない(説明付きで常時チェック・無効表示)。
  - コード交換の比較は`hash_equals`、条件付き更新で並行交換を排除(1つだけ成功)。
- 判定の置き場所(原則9・17): コード発行は**Command`AuthorizeMcpLink`**を1回dispatchする(Handlerが本人の`/access/me`の範囲で要求スコープを検証し、`mcp_link_codes`を作り、監査用イベント`application_integration.link_authorized`を同一トランザクションで`stored_events`へ記録)。`mcp_link_codes`はコードのハッシュとnonceを持つ技術的な保持領域であり、「誰がどのスコープで許可したか」は上記イベントが正(原則18に従い業務イベントとして管理)。交換は既存`RegisterIntegration`(`registeredByUserId`=本人)を使うCommand`ExchangeMcpLinkCode`で、コード消費(`used_at`)と登録を同一トランザクションで行う。`RegisterIntegration`に操作経路`mcp`を渡す項目が無い場合は追加し(操作経路はdocs/25「操作主体・操作経路の監査」)、`docs/17-events.md`にイベントを追記する。
- 同意画面は`/mcp-link`に一本化する(mcp側の独自同意画面は廃止)。
- 継続的な有効性: `mcp/`はrefresh時と`/access/me`呼び出しでbackendが401を返したら、そのアクセストークン・refreshトークン系列を失効し401(`invalid_token`)を返す。これにより退職・無効化・連携停止(UC-I003)・Entraアカウント無効化が効く。backendが401を返したら失効+401。403(`EnsureActiveAccount`の退職・無効化)も同様に失効+401(`invalid_token`)にする。5xx・タイムアウトは失効せず、MCPのtool errorとして返す。
- 未確定・要確認事項: なし

### 論点3: OAuth準拠の補強
- 選択肢:
  - A. 指示書のP0(事前登録)・P1(CIMD・DCR)を全て今回実装する。
  - B. 必須の安全性(resource・S256・失効・Discovery・DCR制限)と事前登録を今回実装し、CIMD・RFC 9207・mTLSは後続にする。
- 決定: B。
- 理由: ClaudeはDCRも事前登録も使える。現行DCRを制限して許可し、事前登録クライアントを`config/mcp.php`で追加できれば両サービスに接続できる。CIMDは導入ライブラリが未対応で、SSRF対策等の新規実装が大きいため後続。
- 仕様:
  - 認可・トークン要求の`resource`(RFC 8707)を必須にし、MCPリソースURI(`MCP_RESOURCE_URL`、環境設定。Hostヘッダーから生成しない)と完全一致しなければ拒否する。発行するJWTの`aud`にMCPリソースURIを入れ、`EnsureMcpAccessToken`で`aud`を検証する(別リソース向け・`aud`無しは401)。
  - `code_challenge_methods_supported`は`['S256']`のみ。`plain`はlibrary設定でも拒否する。
  - Discovery: `/.well-known/oauth-protected-resource`と`/.well-known/oauth-protected-resource/mcp`の両方を返す。`resource`はMCPリソースURI。`scopes_supported`と`bearer_methods_supported=['header']`を含める。401の`WWW-Authenticate`に`scope`を付ける。
  - `offline_access`: メタデータの`scopes_supported`に載せ、要求されたらrefresh tokenを発行する(refreshは実装済み。`offline_access`の有無でなく常に発行している現状に合わせ、要求無しでも発行する場合はその旨をdocs/25に書く)。
  - 失効: `POST /oauth/revoke`(RFC 7009)を追加する。metadataに`revocation_endpoint`を載せる。連携停止(backendの`revoke`)後は上記の401判定で効く。
  - DCR: `registration`を残す(互換)。`redirect_uris`は許可リスト(`config/mcp.php`の`allowed_redirect_uris`: Claudeの`https://claude.ai/api/mcp/auth_callback`、ChatGPTの`https://chatgpt.com/connector_platform_oauth_redirect`と`https://chatgpt.com/connector/oauth/*`の完全一致パターン、ローカル開発用`http://localhost`/`127.0.0.1`)のみ許可し、それ以外は`invalid_redirect_uri`で拒否。`throttle:10,1`。`client_name`は255字・redirect_uris最大5件。`oauth_clients`は最大1000件(超過は登録拒否)、`mcp:prune-clients`で90日間トークン未発行のクライアントを削除。redirect URIは正規化せず**文字列の完全一致**(ChatGPTの接続固有URIは`https://chatgpt.com/connector/oauth/`+`[A-Za-z0-9_-]+`の正規表現全体一致のみ。`..`・クエリ・フラグメント付きは拒否)。環境設定`MCP_DCR_ENABLED=false`で登録ルートとmetadataの広告を外せる。
  - 事前登録クライアント: `config/mcp.php`の`preregistered_clients`(client_id・名前・redirect URI)を`ClientRepository`が参照する(公開クライアント+PKCE。Secretは扱わない)。
  - access token TTLは既定15分(`MCP_OAUTH_ACCESS_TOKEN_TTL_MINUTES`)、refresh30日。refresh tokenはローテーションし、使用済みの再利用は拒否する(`league`の標準動作を確認し、足りなければ`RefreshTokenRepository`で実装)。
  - 実現方法の検証(設計レビュー指摘4): `vendor/`で`league/oauth2-server`のソース(`AuthCodeGrant`・`AccessTokenTrait::convertToJWT`・`RefreshTokenGrant`・PKCE検証)を読み、`resource`・`aud`・S256限定・refresh再利用検知が拡張点(サブクラス・`enableCodeChallengeVerifier`相当・`AccessTokenEntity`/`RefreshTokenRepository`)で実現できるかを**実装の最初の作業(スパイク)**として確かめ、結果を実装結果に記録する。標準で足りず自作が必要な場合(resourceを認可コードに載せる、JWTの`aud`を上書きする、refresh再利用時に系列全体を失効する)は、`league`をサブクラス化して実装し、暗号処理は自作しない。サブクラスでも実現できないと分かったときは実装を止めてユーザーに報告する。
  - サブパスマウント(設計レビュー指摘6): 本番のMCP URLは`https://<host>/flow-office/mcp`(JSON-RPCは`mcp/`のルート`/`)。RFC 9728のパス付きPRMは`https://<host>/.well-known/oauth-protected-resource/flow-office/mcp`にあたるため、ホストルート直下に置く必要がある。PRMは`mcp/`が`/.well-known/oauth-protected-resource`(root形式)で返し、パス付き形式はApacheの`.htaccess`/Caddyfile(`scripts/tunnel/Caddyfile`)のrewriteで`mcp/`へ転送する(docs/27のランブックに追記)。401の`WWW-Authenticate`の`resource_metadata`は実際に到達できるURLを`MCP_RESOURCE_METADATA_URL`で設定する。`MCP_RESOURCE_URL`は`https://<host>/flow-office/mcp`。
  - 既存トークンの切替(設計レビュー指摘12): `aud`検証とTTL短縮のリリースで、既存の発行済みOAuthトークンは全て401になり、全社員が再接続になる。許容する(本機能は未展開・pilot前のため)。リリース前に周知し、docs/27のランブックに「`/link`方式の旧`mcp_users`・旧トークンの扱い(`mcp:prune-legacy`で`oauth_access_tokens`/`oauth_refresh_tokens`を失効、`mcp_user_backend_tokens`は再接続時に上書き)」を追記する。
  - Webログインのセッション認証・Sanctum・既存backendのトークン動作は変更しない(`mcp/`内で完結)。
- 未確定・要確認事項: なし

### 論点4: ツールの遅延ロード
- 選択肢:
  - A. クライアントのネイティブな遅延ロードに任せる(サーバー側は変えない)。
  - B. 領域ごとにツールを束ねる(例: `attendance(operation=…)`)。
  - C. `tools/list`には少数の「入口ツール」と頻用ツールだけを載せ、残りは検索で見つけ、詳細を取得して実行する(サーバー側の遅延ロード)。
- 決定: C。
- 理由: Aは指示書が「前提にしない」と明記し、Claude/ChatGPTのどちらでも保証されない。Bはactionのenumが大きくなり、認可・注釈(readOnlyHint等)が曖昧になる(指示書§7.1)。Cなら、実ツール定義を変えず、`tools/list`のサイズを大きく減らせる。
- 仕様:
  - `tools/list`に載せるのは次の**8個**: 
    - 入口ツール4個: `find_tools`(検索)・`describe_tools`(詳細)・`run_read_tool`(参照系の実行)・`run_write_tool`(更新系の実行)
    - 頻用ツール4個(従来の定義のまま): `get_my_attendance_day`・`get_my_attendance_month`・`clock_in`・`clock_out`
  - `find_tools(query?, category?)`: 呼び出し元のOAuthスコープとFeature/Permissionで**実際に使えるツールだけ**を、`name`・`summary`(1行)・`category`(profile/attendance/clock/draft/import)・`read_only`で返す。最大件数50(全体が35個のため実質全件。`query`・`category`で絞る用途)、`query`はname・summaryの部分一致。入力schemaは返さない。
  - `describe_tools(names[])`: 最大5件。指定ツールの`description`・`inputSchema`・`read_only`を返す(使えないツールは`not_available`)。
  - `run_read_tool(name, arguments)`: `read_only=true`のツールだけ実行する。`run_write_tool(name, arguments)`: `read_only=false`のツールだけ実行する。どちらも**既存の実行経路**(OAuthスコープ→入力検証→`/access/me`のFeature/Permission→`Tool::handle`)を共通クラス`ToolInvoker`に切り出して通す。入口ツール自体の呼び出しも監査ログ(論点6)に実ツール名で記録する。
  - annotations: `find_tools`/`describe_tools`/`run_read_tool`・頻用の参照ツールは`readOnlyHint=true`。`run_write_tool`は`readOnlyHint=false`・`destructiveHint=true`・`openWorldHint=false`(提出・削除・取消を含むため保守的に。クライアントの確認動作を引き出す)。更新系を危険度で分けるため、入口は更新系を2つに分ける: `run_write_tool`(下書き・提出・取消・削除・インポート反映。`destructiveHint=true`)。打刻4個(`clock_in`/`start_break`/`end_break`/`clock_out`)は個別ツールのまま、頻用の2個(`clock_in`・`clock_out`)を`tools/list`に載せ、`start_break`・`end_break`は`run_write_tool`ではなく`find_tools`で見つけて直接`tools/call`する(打刻は`readOnlyHint=false`・`destructiveHint=false`・`idempotentHint=false`。`run_write_tool`は打刻ツールを拒否し、`not_a_write_tool_for_this_entry`ではなく直接呼び出しを案内するエラーを返す)。
  - 直接の`tools/call`: 登録済みの実ツール名への直接呼び出しは従来どおり動作する(古い定義を保持するクライアント向け)。未許可なら同じ拒否になる。`tools/list`に無い名前の呼び出しを拒否するクライアント(ChatGPT等の可能性)では直接呼び出しが使えないため、実機検証前は`run_*_tool`経由を正の経路とし、打刻の`start_break`/`end_break`が直接呼べない場合は頻用ツールへ昇格する(検証状況の表に記録)。
  - `Tool`契約に`category()`・`summary()`・`readOnly()`・`core()`を追加する(35個全て)。汎用の任意コード実行ツールは作らない。
  - `tools/list`のJSONサイズを実測し、従来(全35個。サイズ比較用の基準は`mcp/tests/fixtures/tools-list-full.json`として、実装時にスナップショットを保存する)の**25%以下**にする。頻用ツールの`inputSchema`が大きく25%を超える場合は、頻用ツールを入口に寄せて数を減らす(受け入れ条件は25%以下)。実測値を`docs/25`と実装結果に記録する(クライアント内部のプロンプトトークン削減率は観測できないため推測で報告しない)。
- 未確定・要確認事項: なし

### 論点5: 更新系(打刻・下書き・提出)の有効化(B)
- 選択肢:
  - A. 指示書どおり読み取りだけ先に有効化し、更新系は別フェーズ(許可設定OFF)。
  - B. 最初から現行の更新系ツールも有効化する(ユーザー指示)。
- 決定: B。ただし次を維持・追加する。
- 理由: ユーザー指示。現行の更新系はスコープ・Feature・Permissionの三重の制限、backend APIの業務ルール、サーバー時刻での打刻、月次提出が「ユーザーが明示的に申請を指示した時点のみ」というdocs/26の規則で守られている。
- 仕様:
  - 社員は`/mcp-link`で許可するスコープを選べる(参照のみ/参照+打刻/すべて)。既定は「参照のみ」ではなく**要求されたスコープ全て**を表示し、不要なものを外せる。
  - 全体OFFの管理者スイッチ(`system_settings`の非業務設定`mcp_integration_enabled`、既定true、管理者専用API。更新時に監査用イベントを`stored_events`へ同一トランザクションで記録。原則1)。falseのとき、コード発行・交換を422、`mcp/`のMCP呼び出しを503(backendの`GET /api/integrations/mcp-link/status`を共有シークレットで呼ぶ。キャッシュは10秒。そのため「即時」は最大10秒の遅延を許容する)にする。
  - 打刻の二重防止・順序判定は既存のbackend(UC-A001〜A004)に任せる。`mcp/`の打刻ツールは同一ツール・同一入力の短時間(10秒)の再送を`mcp/`側で抑止しない(業務判定をbackendに置く原則11)。
  - 本人のWeb確認画面(指示書のprepare方式)は今回は作らない。対象外(後続)。
- 未確定・要確認事項: なし

### 論点6: 監査ログ・管理
- 選択肢:
  - A. backendの`stored_events`に全MCP呼び出しを記録する。
  - B. `mcp/`のDBに技術的な監査ログ(`mcp_audit_logs`)を持ち、業務状態の変更はbackendのイベント(操作経路=`mcp`)に任せる。
- 決定: B。
- 理由: 業務の変更はbackendのCommand→イベントで既に記録される(docs/25「操作主体・操作経路の監査」)。読み取りまで`stored_events`に入れると業務の履歴を汚す。`mcp/`はbackendのDBにアクセスしない。
- 仕様: `mcp_audit_logs`(`id`・`request_id`・`mcp_user_id`・`oauth_client_id`・`tool_name`(入口ツール経由なら実ツール名)・`result`(success/forbidden/invalid_input/backend_error)・`protocol_version`・`created_at`)。Bearer・トークン・入力値の本文・休暇理由等は保存しない。保持90日(`mcp:prune-audit-logs`コマンドをスケジュール)。社員向けの「最終利用」(`application_integrations.last_used_at`)は現状どこでも更新されていない(設計レビュー指摘1)。backendのSanctum個人連携トークンの認証時に`last_used_at`を技術的に更新する(`personal_access_tokens.last_used_at`は既定で更新されるため、`ApplicationIntegrationResource`は`personal_access_tokens.last_used_at`を返す。Projection書き換えは行わない)。
- クライアント別ON/OFF・役割/所属別許可は今回対象外(既存のFeature/Permission(`/access/me`)が役割・所属別の許可を既に担う)。
- 未確定・要確認事項: なし

### 論点7: MCPプロトコル・ツール名
- 選択肢(プロトコル): A. 複数版を宣言。B. 動作を確認した`2025-06-18`のみ宣言し、`MCP-Protocol-Version`ヘッダーを検証。
- 決定(プロトコル): B。理由: 2025-11-25・2026-07-28の実クライアントは未検証で、指示書も「動作した版だけを記録」としている。`initialize`は要求版が未対応なら`2025-06-18`を返す。ヘッダーが未対応版なら400。`Origin`が付いたリクエストは`MCP_ALLOWED_ORIGINS`(既定は空)に含まれる場合のみ許可し、それ以外は403(Originを付けない通常のサーバー間通信・MCP Inspector(CLI)は影響しない。ブラウザ上のクライアントが必要なときは設定で追加する)。Claude・ChatGPTでOriginが付くかは実機検証で確認し、付く場合は許可リストに追加して検証状況の表に記録する。
- 選択肢(ツール名): A. 指示書の新名(`get_my_work_context`等)へ改名。B. 既存名を維持。
- 決定(ツール名): B。理由: 既存名はdocs/25・26・テストと一致し、AIにも意味が分かる。遅延ロードの入口ツール4個だけが新規。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)

### backend(Laravel)
- 新テーブル`mcp_link_codes`(認証手続きの保持領域): `id`・`code_hash`(unique)・`user_id`・`client_name`・`scopes`(json)・`expires_at`・`used_at`・`created_at`。マイグレーション・`docs/16-database-schema.md`に「技術的な記録(原則18の例外)」と明記。
- `POST /api/users/me/integrations/mcp-link-codes`(本人認証・`throttle:10,1`): body `request`(署名付き)と許可スコープ。`AuthorizeMcpLink`コマンドを1回dispatch(署名・期限・callback許可リスト・nonceの重複を検証、要求スコープを本人の`/access/me`の範囲で検証、コード発行、イベント記録)し、`{redirect_url}`を返す。
- `POST /api/integrations/mcp-link/exchange`(`X-Mcp-Link-Secret`認証): `code`を条件付き更新(`used_at is null and expires_at > now`)で消費。`ExchangeMcpLinkCode`コマンドを1回dispatch(Handlerが既存`RegisterIntegration`の登録処理を再利用、操作経路=`mcp`、コード消費と登録は同一トランザクション)。レスポンスは`token`・`email`・`name`・`granted_scopes`。コードの再利用・期限切れ・不一致は422。
- `GET /api/integrations/mcp-link/status`(共有シークレット認証): `{enabled: bool}`。
- 管理者API: `system_settings.mcp_integration_enabled`の更新(専用の管理者権限・監査イベント)。
- 既存の`/api/users/me/integrations*`は変更しない(後方互換)。
- テスト(PHPUnit、SQLite): コードの発行・交換の正常、再利用・期限切れ・別ユーザー・スコープ範囲外・全体OFF・共有シークレット誤り、交換で`registered`が、発行で`link_authorized`が、それぞれ1回だけ`stored_events`に記録される、nonce不一致・再利用の拒否(原則16)、連携停止(`revoke`)後に既存トークンが401になること。

### frontend(React)
- 新ページ`/mcp-link`(`frontend/src/pages/integrations/McpLinkPage`。`add-page`・`add-api-hook`スキルに従う): 署名付き`request`をクエリで受け取り、クライアント名・許可スコープ(チェックボックス、日本語名)を表示、「許可する」「キャンセル」。キャンセルはOAuthの`access_denied`として`mcp/`へ戻す。未ログインは既存のSSOログイン後に戻る。エラー・読み込み・権限なしの状態は`ui-interaction-patterns`に従う。
- story・Vitest・E2E(該当specのみ。モックOIDCでログイン→承認→戻る導線を1本)。

### mcp
- `AuthorizeController`: 検証後に署名付き`request`を作りフロントエンドへリダイレクト。`/oauth/link/callback`でコード交換→`McpUser`保存→`completeAuthorizationRequest`。`/link`と独自同意画面を削除。
- `EnsureMcpAccessToken`: `aud`検証、`WWW-Authenticate`に`scope`、全体OFFの503、backend 401時の失効。
- `MetadataController`・ルート: 論点3の内容(S256のみ、`/mcp`パス付きPRM、`revocation_endpoint`、`scopes_supported`、DCRの広告は設定による)。`TokenController`に`resource`検証、`POST /oauth/revoke`。
- `ClientRegistrationController`: 許可リスト・throttle・件数制限。`ClientRepository`: 事前登録クライアント。
- `McpController`: `initialize`の版交渉、`MCP-Protocol-Version`・`Origin`検証、`ToolInvoker`の切り出し、入口ツール4個の追加、`tools/list`を論点4の8個に。`Tool`契約に`category/summary/readOnly/core`、annotationsを追加(35個全て)。
- `mcp_audit_logs`マイグレーション・書込み・`mcp:prune-audit-logs`。
- 設定: `config/mcp.php`・`.env.example`に`MCP_RESOURCE_URL`・`MCP_FRONTEND_LINK_URL`・`MCP_LINK_SHARED_SECRET`・`MCP_DCR_ENABLED`・`MCP_ALLOWED_ORIGINS`等。
- テスト(`mcp/tests/Feature`、`Http::fake()`でbackendをモック): T01(401+正規PRM)、T02(PKCE S256フルフロー)、T03(PKCEなし/plain/code再利用/redirect不一致)、T04(`resource`不一致・`aud`不一致・期限切れ・別署名)、T05(refresh成功・ローテーション再利用拒否・backend 401で失効)、T07(連携停止・全体OFF)、T08(版交渉・ヘッダー)、T09(不正JSON・未知ツール・入力不正)、T10(読み取りで書き込みAPIを呼ばない)、T14(ログに秘密情報が無い)、T15(DCRの許可リスト・throttle・件数上限・無効時の非広告)、コード交換の悪用(並行の二重交換で1つだけ成功、別nonce・別ユーザー・期限切れ・`X-Mcp-Link-Secret`誤り、署名`alg=none`・期限切れの`request`)。採用しない指示書テスト項目: T06(社員A/B・別会社の分離はbackendのSanctum+Policyが担い、mcp側は`Http::fake`で本人のトークンしか使わないことのみ確認)、T11〜T13(prepare方式は対象外)、T16・T17(CIMD・RFC 9207は対象外)、T18は回帰テスト全件で代替。遅延ロード: `tools/list`が8個・サイズ≤25%、`find_tools`がスコープ・Feature外を出さない、`describe_tools`・`run_read_tool`が書き込みツールを拒否、`run_write_tool`が参照ツールを拒否、未許可ツールを`run_*`でも直接`tools/call`でも拒否、直接`tools/call`の互換。

## 受け入れ条件
- 社員がClaude/ChatGPTのコネクターから接続するとき、flow-officeのSSOログインと許可ボタンだけで連携でき、トークン・Client IDを入力しない(ステージングの手動確認。外部サービスの実機検証は未実施として記録し、実施済みと書かない)。
- 未認証のMCPアクセスが401+`WWW-Authenticate`(`resource_metadata`・`scope`)で、PRMから認可サーバーのmetadataを辿れる。
- `resource`・`aud`不一致、PKCE不備・`plain`、code再利用、redirect不一致、refresh再利用が拒否される。連携停止・退職・無効化・全体OFFで既存トークンが即時に使えなくなる。
- DCRが許可リスト外のredirectを拒否し、連打を制限する。
- `tools/list`が8個で、JSONサイズが従来の25%以下。`find_tools`→`describe_tools`→`run_*_tool`で全35ツールを呼べ、認可は直接呼び出しと同じ。
- 更新系(打刻・下書き・提出)が最初から有効で、スコープ・Feature・Permission・backendの業務ルールで守られる。
- 全体OFFは最大10秒で効く。連携の最終利用日時が一覧に出る。
- 上記のbackend・mcpのPHPUnitと、変えたfrontend画面のVitest・E2E(該当specのみ)が全てPASSする。既存の`backend`・`mcp`のテストが回帰しない。
- `docs/25`・`mcp/README.md`・`mcp/CLAUDE.md`・`docs/16`・`docs/06`等が実装と一致している。

## 対象外
- `laravel/mcp`・Passportへの置換、ツール名の改名・統廃合。
- CIMD、RFC 9207、mTLS・IP制限、Claudeの組織向けAuto-connect、ChatGPTのOIDC・確認済みドメイン制限。
- Muse対応(実機・契約の確認が前提)。
- prepare/本人Web確認方式、クライアント別ON/OFF、役割/所属別のMCP専用許可、管理者向けの利用履歴画面。
- 2025-06-18以外のプロトコル版、GET/SSE、セッションID。
- 既存`/link`方式の利用者の自動移行(再接続が必要)。
- 本番データでのpilot・組織への公開(管理者・会社の承認後に別途)。

## ドキュメントへの影響
指示書の`docs/ai-connectors/`(新設3ファイル)は、既存の管理方法(`docs/`の番号付きユースケース+`mcp/README.md`)に合わせ**新設せず**、既存ドキュメントを改変する。
- `docs/25-usecases-integrations-mcp.md`: UC-I001にMCPクライアント経由の連携登録(ワンタイムコード方式。手順5〜8の分岐)、「MCP認可」にresource/aud・S256・失効・DCR制限、「MCPツール一覧」に遅延ロード(入口ツール・頻用ツール・annotations)、「接続手順(管理者・社員)」(Claude・ChatGPT。指示書§1.1・1.2の手順を現行の画面名に合わせて要約)、「接続の検証状況」の表(自動テスト済み/実機未検証)を追加。アーキテクチャ・ADR(現行維持の判断・採用しなかった案)は「MCPサーバーの責務」に追記。
- `mcp/README.md`: アーキテクチャ図・「前提: 個人API/MCP連携トークンの発行」節(貼り付け手順)を新フローへ書き換え。環境変数・Claude/ChatGPTへの登録手順・エラー対応・ツール定義変更時の手順を追記。
- `mcp/CLAUDE.md`: ディレクトリ構成・要約を更新。
- `docs/16-database-schema.md`: `mcp_link_codes`(backend)・`mcp_audit_logs`(mcp)・`system_settings.mcp_integration_enabled`を追加。`docs/06-usecases-auth.md`: MCP連携承認ページからのSSOログイン後の戻りを追記。`docs/17-events.md`: `application_integration.link_authorized`を追加(`registered`の操作経路=`mcp`も明記)。`docs/27-release-runbook.md`: PRMのパス付きURLの転送設定・環境変数・旧トークンの失効手順を追記。
- `docs/changesets/README.md`: 一覧に追加。`docs/README.md`: 変更なし(新規ドキュメントを作らないため)。

## モック・アセット
なし(`/mcp-link`の画面モックは実装時にstoryで確認する)

## 実装対象
- `backend/`: migration・モデル・Controller・Handler(`app/Domain/Integration`等の既存の置き場所)・routes・OpenAPI・テスト。
- `frontend/`: `src/pages/integrations/`・`src/api/`・`src/hooks/`・route・story・test・e2e。
- `mcp/`: `app/Http/Controllers/{OAuth,Mcp,Auth}`・`app/Http/Middleware`・`app/Mcp/{Tools,Support,OAuth}`・`config/mcp.php`・migration・`routes/*`・views・tests。
- `docs/`: 上記。
- 実装は`implementer`に委譲する(backend・frontend・mcpは並列可。指示は`delegate-implementer`に従う)。完了レビューと`docs/delegation-reviews/`への記録はメインで行う。

## 検証方法
- `cd backend && php artisan test --filter=McpLink`(新規テスト)と、`php artisan test`(回帰)
- `cd mcp && php artisan test`
- `cd frontend && npx vitest run src/pages/integrations`、`npx playwright test e2e/<該当spec>`(変えた画面のみ)
- `tools/list`サイズ: テスト内で従来全件のJSONバイト数と比較。
- 外部サービスの実機検証(Claude・ChatGPT)は未実施として`docs/25`の検証状況の表に「未検証」と記載する。

## レビュー履歴
初版(2026-12-20)
- 2026-12-20 独立設計レビュー(general-purposeサブエージェント、13件)を反映: 1最終利用の更新経路、2・3・9署名鍵・nonce束縛・redirect検証、4league拡張可否のスパイク、5原則9/17/18に沿ったCommand化と`link_authorized`イベント・Command名の訂正、6サブパス時のPRM、7打刻の入口分離・直接呼び出しの互換記載・サイズ基準、8 403・5xxと全体OFFの10秒、10DCR件数上限・クライアント名の注意表示、11スコープ再計算・`profile:self:read`、12既存トークン失効、13テスト項目・Originの既定。いずれも上記に反映済み。前提は覆っていない(方針B・A案1・遅延ロードCは維持)ため、作り直しはしていない。

## 実装結果
未着手
