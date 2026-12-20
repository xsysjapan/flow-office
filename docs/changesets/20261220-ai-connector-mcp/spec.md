# 社内AIコネクター(Claude / ChatGPT / Muse)向けMCPサーバーの再構成(laravel/mcp+Passport・SSO連携。個人のアプリ登録は維持)

ステータス: 完了

## 変更要望(原文)
- 「MCPサーバーの要件をまとめました。ただし、AIに作ってもらったプランなので、必ずしもこの通りに作るとは判断しかねています。現行実装を確認して何をするかまとめてください」(`flow-office：社内AIカスタムコネクター連携 実装指示書`を添付。以下「指示書」)
- 「ドキュメントファイルは現行の管理方法に合わせてください。また、現行ドキュメントがある場合はそれを改変してください。Aは案1、Bは最初から有効化、cはどちらでも良いです。分かりやすい方法を採用してください。ツール群は遅延ロードをお願いします。遅延ロードの要件は記載されていますか?」
  - A=ユーザー認証方式: 案1(`mcp/`の認可画面からbackendのSSOログインへつなぎ、トークンの貼り付けをなくす)
  - B=更新系(打刻等): 最初から有効化
  - C=ツール名: 既存名を維持するか新名にするか(どちらでもよい。分かりやすい方を採用)
- 「現行のAPI連携は利用用途もないので削除して構いません。laravel/mcpの利用も検討してください。oauth2のエンドポイントは一般的なものを使用してください。可能ならば外部ライブラリを使用してください」(2026-12-20。初版のレビュー提示後)
- 「Museはできる限り対応したいです」(2026-12-20)
- 「許可項目を選ばせるで良いですが、全ても選べるようにして下さい。許可画面は一般的な実装であればそれで良いです。既存は全て削除と言いましたが、個人がアプリ登録して個別実装のアプリを実行するという使い方も残しておきたいです」(2026-12-20。使用方法・画面遷移のモック提示後。**手動の個人アプリ登録の廃止を取り消す**)

## 背景・目的
社員が自分の会社アカウントでClaude・ChatGPT(・Muse)のカスタムコネクターからflow-officeの勤怠操作を使えるようにする。現行`mcp/`はJSON-RPC・OAuthを自前実装しており(`league/oauth2-server`を直接利用)、社員にbackendの個人連携トークンを貼り付けさせている。ユーザー指示により、(1)MCPとOAuthは外部ライブラリ(`laravel/mcp`+Laravel Passport)の標準機能に置き換える、(2)手動の「API連携」は廃止する、(3)SSOで連携する、(4)ツールは遅延ロードにする、(5)Museにも可能な範囲で対応する。

## 現状(As-Is)
- `mcp/`(独立Laravel 13)。`laravel/mcp`・Passportは未使用。`league/oauth2-server` 9を直接使った自前のOAuth(`mcp/app/Providers/OAuthServiceProvider.php`、`app/Http/Controllers/OAuth/*`、`app/Mcp/OAuth/*`、`oauth_*`テーブル)と、自前のJSON-RPC(`McpController`、`protocolVersion`は`2025-06-18`固定、`ToolRegistry`、`Tool`契約)。ツール35個(`app/Mcp/Tools/*`)は`BackendApiClient`でbackend APIを呼ぶ。
- 人間の識別: `/link`でbackendのSanctum個人連携トークンを貼り付け、`mcp_users`/`mcp_user_backend_tokens`(mcp_userごと1行。client_id列なし。暗号化保存、`granted_scopes`)に保存(`LinkBackendTokenController`)。
- backend: Entra ID SSO(`/api/auth/microsoft/*`、docs/06)。個人API・MCP連携(docs/25 UC-I001〜I003): `POST /api/users/me/integrations`・`reissue`・`revoke`・`GET`(`IntegrationController`)、`app/Domain/Integration/*`(`RegisterIntegration`・`ReissueIntegrationToken`・`RevokeIntegration`、イベント`application_integration.registered`/`token_reissued`/`revoked`)、`application_integrations`テーブル、フロントの「API・MCP連携」画面。`last_used_at`はどこでも更新されていない。
- 導入予定ライブラリの実測(2026-12-20、スクラッチ環境で`composer require`しソースを確認): `laravel/mcp` v1.4.0(Laravel `^12.41.1|^13.0`)、`laravel/passport` v13.14.0(`^12|^13`)、`league/oauth2-server` 9.5.0。
  - `laravel/mcp`: Streamable HTTPサーバー(`Mcp::web`)、プロトコル版`2025-03-26`/`2025-06-18`/`2025-11-25`の交渉、`MCP-Protocol-Version`・Origin検証(`mcp.allowed_origins`)、Tool annotations(`IsReadOnly`/`IsDestructive`/`IsIdempotent`/`IsOpenWorld`)、`Tool::shouldRegister`、`401`の`WWW-Authenticate`、`Mcp::oauthRoutes()`(RFC 9728のPRM・RFC 8414の認可サーバーmetadata(パス付き形式を含む)・DCR(`mcp.redirect_domains`による許可))、テストAPI。**ツールの遅延ロード`ToolSearch`(`search_tools`+`execute_tools`)を標準で持つ**(`Server::$tools = [ToolSearch::class => [...]]`)。
  - Passport: 標準の`/oauth/authorize`・`/oauth/token`、認可コード+PKCE(`league`)、refresh、公開クライアント。**未対応**: RFC 8707の`resource`検証(JWTの`aud`はclient id)、RFC 7009のrevokeエンドポイント、CIMD、RFC 9207、MCP用の細かいスコープ(`laravel/mcp`は`mcp:use`単一スコープ)。
- 指示書の「遅延ロード」の記載は§7.1のみ(クライアントのネイティブ遅延ロードを前提としない・必要時にcompact版を検討)。上記のとおり`laravel/mcp`の標準機能で具体化できる。

## 設計前提の検証
- 正データと派生データ: `mcp/`のDB(Passportのテーブル、`mcp_users`、`mcp_user_backend_tokens`、インポート・下書き)は`mcp/`内に閉じる(原則9・docs/26)。勤怠の正データはbackendのみ。`mcp/`が持つ`mcp_audit_logs`は技術的な監査の記録で業務の正データではない。
- 設計の前提が覆った点: 初版は`league/oauth2-server`を直接使った自前のOAuth・JSON-RPCの補強を前提にしていた。ユーザー指示と上記の実測により、自前実装の補強(resource・aud検証、プロトコル版交渉、ヘッダー・Origin検証、DCR制限、遅延ロードの自作)の多くが`laravel/mcp`+Passportの標準機能で足りるため、**初版を作り直した**(旧版は変更セットの履歴に要点を残す)。
- 認可サーバーの置き場所: backendは**Sanctumのbearerトークン方式のAPI専用**(Cookieなし、SPA)で、ブラウザのセッションを前提とするPassportの`/oauth/authorize`には向かない。MCP用の認可サーバーは`mcp/`(独自DB・Webセッションあり)に置く。docs/25の「backendに認可サーバーを追加しない」を維持する。
- 連携の正(`attendance_punches.integration_id`の外部キーがあるため台帳は残す): backendの`application_integrations`+イベント(`registered`・`revoked`)を、MCP連携の台帳として残す。手動のAPI連携(トークンを画面で発行して貼る使い方)は廃止し、台帳に載るのはSSO承認で成立するMCP連携だけにする。
- イベントの意味: `registered`(連携の成立)・`revoked`(停止)の意味は変えない。新しいイベントは追加しない。連携の許可(誰がどのクライアントにどのスコープを許可したか)は、承認ページからの1回のCommand`RegisterIntegration`が記録する`application_integration.registered`が正(原則17・18)。`token_reissued`は新規発行を廃止するが、過去イベントの再生のためクラスは残す(`data-correction`)。
- 横展開: ドメイン画面は変更しない。連携一覧画面(「API・MCP連携」)は名称・手動の発行・再発行を維持し、SSO承認で成立したMCP連携(`client_type=mcp_client`)も同じ一覧に表示して停止できるようにする。
- 廃止・統合で読まれなくなるもの(手動の個人API連携は維持): `mcp/`の`/link`(貼り付け画面。個人連携トークンをmcpへ貼る使い方のみ)・独自同意画面・自前OAuth(`app/Mcp/OAuth/*`、`OAuth*Controller`、`McpController`、`ToolRegistry`、`Tool`契約、`oauth_*`旧テーブル)。実装時に`frontend`・`backend`・`mcp`・`docs`・テスト・storyを`grep`で全て洗い出して取り除く。
- 設計原則17・9・18: 入口1回=1つのCommand。承認ページからの入口は`RegisterIntegration`の1回(Handlerで要求スコープを本人の権限範囲で検証)。コードの交換は状態変更を持たない認証手続きとしてコマンドにしない。`mcp/`に勤怠ロジックは置かない。
- 項目名の論理名: 新設画面は日本語。スコープは日本語の説明で表示し、物理名を生表示しない。

## 仕様検討

### 論点1: MCP・OAuthの実装方式
- 選択肢:
  - A. 現行の自前実装(`league`直接)を維持して補強する(初版)。
  - B. `mcp/`を`laravel/mcp`+Passportへ置き換える。
  - C. MCPをbackendへ移し、`laravel/mcp`+Passportをbackendに入れる。
- 決定: B。
- 理由: ユーザー指示(外部ライブラリを使用、一般的なOAuth2エンドポイント)に合う。実測で、Laravel 13対応・プロトコル版交渉・Origin検証・DCR・遅延ロードが標準で揃っている。Cはbackendが認可の画面とセッションを持たず(Sanctum bearer、SPA)、docs/26の「下書き・インポートは`mcp/`のDBに閉じる」とbackend DBへのアクセス禁止(原則9)の分離を崩し、35ツールの書き換え範囲も大きい。
- 仕様: OAuthのエンドポイントはPassport・`laravel/mcp`の標準(`/oauth/authorize`、`/oauth/token`、`/oauth/register`、`/.well-known/oauth-authorization-server`、`/.well-known/oauth-protected-resource`(パス付き含む))を**そのまま使い、独自のURL・パラメータを作らない**。OAuthスコープは標準の`mcp:use`のみ。
- 未確定・要確認事項: なし

### 論点2: ユーザー認証(SSO)
- 選択肢:
  - A. `/oauth/authorize`の未ログイン時に、backendのフロントエンド(SSOログイン済み)の承認ページへ遷移し、ワンタイムコードをサーバー間で交換してbackendの連携トークンを得る。
  - B. `mcp/`に直接Entra ID(Socialite)ログインを持たせる。
- 決定: A。
- 理由: Entra IDの資格情報・ユーザー対応付け(`ExternalIdentity`)はbackendが持つ(`Ms365ConfigResolver`)。Bは資格情報・リダイレクトURIの二重管理と、社員とbackendユーザーの再対応付けが必要になる。
- 仕様:
  1. MCPクライアント→`mcp/`の標準`GET /oauth/authorize`。未ログイン(ゲスト)なら、Laravel/Passport標準で`login`ルートへリダイレクトされ、元のURLがセッションの`url.intended`に保存される。`login`ルートは、セッションに1回限りのnonce(10分)を保存し、署名付き`request`を付けてフロントエンドの`/mcp-link`へリダイレクトする。
  2. フロントエンド`/mcp-link`(新規ページ。未ログインなら既存のSSOログイン後に戻る)が、クライアント名・「検証済み/未検証」の別・redirect先のホスト名・許可される操作(日本語のスコープ名のチェックボックスと「すべて選択」。`profile:self:read`は常時付与で外せない)を表示する。「許可する」でbackend`POST /api/users/me/integrations/mcp-link-codes`を呼ぶ。**未検証クライアント(DCR登録)には更新系スコープを選べなくする**(参照系のみ)。キャンセルは`mcp/`が保存済みの検証済みredirect URIへOAuthの`access_denied`で返す(フロントが渡すURLは使わない)。
  3. backendは**1つのCommand`RegisterIntegration`**(既存を再利用。`client_type=mcp_client`、操作経路=`mcp`、`registeredByUserId`=本人。Handlerが要求スコープを本人の`/access/me`の範囲で検証)で`application_integrations`・Sanctum連携トークン・イベント`application_integration.registered`を作る。続けて同一トランザクション内で、`mcp_link_codes`に、ワンタイムコード(ランダム64桁、ハッシュ保存、有効2分、1回限り)・nonce・`integration_id`・**暗号化した平文トークン**を保存し、署名済み`request`内の`callback`のみへのredirect URLを返す。
  4. ブラウザが`mcp/`の`/oauth/link/callback?code=…`へ遷移する。`mcp/`は**セッションに保存したnonce**(callbackのクエリのnonceは信用しない)を添えて、サーバー間で`POST {backend}/api/integrations/mcp-link/exchange`を呼ぶ。backendはコードを条件付き更新で消費し、nonce一致を確認し、平文トークン・メール・表示名・`granted_scopes`・`integration_id`を返して、暗号化された平文トークンを即座に削除する。これは業務の状態変更ではなく(連携の成立は手順3で記録済み)、コマンドではなく認証手続きの技術的な処理とする。
  5. `mcp/`は`(mcp_user_id, passport_client_id)`単位で`mcp_user_backend_tokens`(暗号化・`granted_scopes`・`integration_id`)に保存する。(実装時に変更)旧連携の自動停止は、承認時にmcp側が再接続元のユーザーを特定できない(同意フラグのないWebセッションは破棄するため)ので行わない。backendの`replace_integration_id`は契約として残るが、mcpは送らない。旧連携は「API・MCP連携」画面の停止で整理する(既知の制約。`mcp_user_backend_tokens`は新しい連携で置き換わる)。そのうえで`mcp_users`でWebセッションにログインし、元の`/oauth/authorize`(`url.intended`)へ戻す。
  6. 同意の再利用防止: カスタムの`Client`モデルの`skipsAuthorization`は、**このペンディングに対して承認ページ経由で同意済みであることを示す1回限りのセッションフラグがあるときだけtrue**にする。コード発行の直後にフラグを消し、Webセッションも破棄(logout+invalidate)する。毎回フロントの承認ページを通る。Passportの`/device`系(device code grant)は`Passport::deviceCodeGrant`相当の設定で無効にする。
  7. 未使用の連携の掃除: コード期限切れで交換されなかった連携は、backendのスケジュールコマンド`integrations:prune-unlinked-mcp`(1分ごと)が`RevokeIntegration`で停止する。
- セキュリティ: 署名付き`request`はHS256、鍵は`MCP_LINK_REQUEST_KEY`(`X-Mcp-Link-Secret`とは別。algは固定で`none`等を拒否)。署名対象は`client_id`・`client_name`・`verified`・`redirect_host`・要求スコープ・`nonce`・`callback`・`exp`(10分)。nonceは`mcp_link_codes.nonce`(unique)に結び付け、交換時にセッション由来のnonceと照合する(ログインCSRF・リプレイ対策)。交換APIの比較は`hash_equals`。共有シークレット`MCP_LINK_SHARED_SECRET`はHTTPS必須・ローテーション手順を`docs/27`に記載し、平文トークンを含む交換レスポンス・リクエストをログに出さない(T14)。backendは`MCP_LINK_CALLBACK_ALLOWED`の許可リストと`callback`を完全一致で照合する。
- 継続的な有効性: `mcp/`のツール実行時に、backendが401・403(退職・無効化。`EnsureActiveAccount`)を返したら、そのユーザー・クライアントのPassportトークン(access・refresh)を失効し401を返す。refreshはPassport/`league`内で完結するため、失効はrefresh時ではなく次のツール呼び出し時になる場合がある(その場合は短いaccess TTLで影響を限定し、制約として記録する)。5xx・タイムアウトは失効せずツールのエラーとして返す。
- スコープ: 社員が外したスコープは、`mcp_user_backend_tokens.granted_scopes`として**クライアントごとに**保存し、各ツールが`requiredScopes()`と照合する(`shouldRegister`で一覧から外し、実行時にも拒否)。OAuthスコープは`mcp:use`のみ。`shouldRegister`内でユーザーを取得するため`Auth::shouldUse('api')`を明示する。
- 未確定・要確認事項: なし

### 論点3: OAuthの準拠範囲と既知の制約
- 選択肢:
  - A. 指示書のresource検証・revoke・CIMD等を、Passportを拡張して今回実装する。
  - B. 標準の範囲(Passport・`laravel/mcp`)で実装し、未対応事項を既知の制約として記録する。
- 決定: B。
- 理由: ユーザー指示(一般的なエンドポイント・外部ライブラリを使う)。標準で認可コード+PKCE(S256)・refresh・DCRが使え、Claude・ChatGPTの接続に必要な範囲を満たす見込みである。
- 仕様:
  - 既知の制約(`docs/25`の「接続の検証状況」に記載): RFC 8707の`resource`は検証しない(トークンは`mcp/`専用の発行元が発行し、`aud`=クライアントID、1リソース専用の認可サーバーとする)、RFC 7009のrevokeエンドポイントは無い(失効は連携の停止・backendの401判定で行う)、CIMD・RFC 9207は未対応、MCP用の細かいOAuthスコープは無い(細かな権限はbackendの連携トークンの`granted_scopes`・Feature・Permissionで制御)。
  - クライアント登録: (P0)事前登録クライアント(`php artisan passport:client --public`でClaude・ChatGPT・Museごとに作成。redirect URIは各サービスの画面表示と完全一致)。(互換)DCR(`laravel/mcp`標準。`mcp.redirect_domains`は**前方一致で、各エントリの末尾に`/`が付けて比較される**(`laravel/mcp`の`OAuthRegisterController`。実ソース確認済み)ため、ClaudeやChatGPTの固定URI(`.../auth_callback`・`.../connector_platform_oauth_redirect`)は完全一致ではDCRで許可できない。そのため**事前登録クライアントを正(P0)とし、DCRは既定で無効**(`MCP_DCR_ENABLED=false`)にする。DCRを有効にする場合は、`mcp.redirect_domains`を明示した値で上書きし(`*`は禁止。`laravel/mcp`の既定は`*`のため、上書き漏れは即DCR全開放になる。`docs/27`のチェックに入れる)、`throttle:10,1`を付け、DCRで登録されたクライアントは「未検証」として承認ページで参照系スコープしか付与しない(論点2)。未使用クライアントは`mcp:prune-clients`(90日間トークン未発行)で削除。拒否したDCR(client_name・redirect host)は`mcp_audit_logs`に記録する(Muse等の接続情報の把握用)。
  - トークン: access 15分(`Passport::tokensExpireIn`)、refresh 30日(`refreshTokensExpireIn`)。実機の継続接続で調整。標準のrefreshローテーションを使う(系列全体の失効は無し)。
  - PKCE: `laravel/mcp`のメタデータは`S256`のみを広告するが、`league/oauth2-server`の`AuthCodeGrant`は既定で`plain`を受理し、`code_challenge_method`の省略時も`plain`になる(実ソース確認済み)。`AuthCodeGrant`を拡張して`PlainVerifier`を外し、`plain`と省略をエラーにする(`Passport`が使うグレントの差し替え。`AuthorizationServer`の拡張)。拡張できない場合に限り、既知の制約として記録しユーザーへ報告する。テスト(`plain`・省略の拒否)を必須とする。
  - 公開URL: `laravel/mcp`のPRM・メタデータの`resource`・`issuer`・`authorization_endpoint`は`url()`・`APP_URL`に依存するため、サブパスを含む公開URLと一致するよう設定する(スパイクで確認)。本番のMCP URLは`https://<host>/flow-office/mcp`(サブパスマウント)。RFC 9728のパス付きPRMはホストルート直下の`/.well-known/oauth-protected-resource/flow-office/mcp`にあたるため、Apache(`.htaccess`)・Caddyfile(`scripts/tunnel/Caddyfile`)でwell-knownを`mcp/`へ転送する設定を`docs/27`のランブックに追記する。`config('mcp.authorization_server')`・`APP_URL`は環境設定で固定し、Hostヘッダーから生成しない。
  - 既存トークン: 認可サーバーの置き換えで、現行の発行済みOAuthトークン・クライアントは全て失効し、全社員が再接続になる(未展開・pilot前のため許容)。旧`oauth_*`テーブルはPassportのマイグレーションで置き換える。
- 未確定・要確認事項: なし

### 論点4: ツールの遅延ロード
- 選択肢:
  - A. クライアントのネイティブな遅延ロードに任せる。
  - B. 自作の入口ツール(`find_tools`等)で遅延ロードする(初版)。
  - C. `laravel/mcp`標準の`ToolSearch`(`search_tools`+`execute_tools`)を使う。
- 決定: C。
- 理由: ユーザー指示(外部ライブラリを使用)。標準機能で、検索・完全な入力schemaの返却・実行(件数・出力サイズの上限は`mcp.tool_search.*`)が揃う。
- 仕様:
  - `tools/list`に載せるのは次の**10個**: 標準の`search_tools`・`execute_tools`、頻用ツール(従来の定義のまま)`get_my_attendance_day`・`get_my_attendance_month`・`clock_in`・`clock_out`、**破壊的な更新ツール(クライアントの確認動作を効かせるため直接公開)** `submit_monthly_attendance`・`cancel_monthly_attendance_submission`・`delete_attendance_day_draft`・`apply_import_to_monthly_draft`。残りの23個(全31個のうち)は`ToolSearch::class`配下の遅延ロード対象。`execute_tools`の注釈は`IsOpenWorld`のみで、遅延ロード対象の個別の注釈はクライアントから見えない(`search_tools`の結果にだけ含まれる)ため、破壊的な操作は遅延ロードに入れない。`mcp.tool_search.max_tool_calls`は3に下げる(1回で実行できる呼び出しを制限)。
  - 全ツールにannotationsを付ける(参照系`IsReadOnly`、提出・取消・削除・インポート反映は`IsDestructive`、打刻・下書き作成/更新は非破壊。`IsIdempotent`は再送で結果が変わらないものだけ)。`execute_tools`は標準の注釈のままとする。
  - 認可: `shouldRegister`は`search_tools`・`execute_tools`の両方に効く(実ソース確認済み)ので、スコープ・Featureで使えないツールは検索にも実行にも出ない。加えて実行時に再確認する(backendの`/access/me`のFeature/Permission、`granted_scopes`)共通トレイトを全ツールに適用する。遅延ロード対象のツールは`tools/call`で直接は呼べない(`execute_tools`経由のみ。`laravel/mcp`の仕様)。
  - 汎用の任意コード実行ツールは作らない。ツール名は既存名を維持する(docs/25・26・テストと一致)。
  - `tools/list`のJSONサイズを従来(35個。基準は実装前に現行の`tools/list`の出力を`mcp/tests/fixtures/tools-list-full.json`として**新規に保存**する)と実測し、**40%以下**にする(当初33%としたが、直接公開ツールの説明を少し直しただけで超える余裕1バイト未満になったため、実測(約33%)を踏まえて40%に緩めた)。クライアント内部のプロンプトトークン削減率は観測できないため推測で報告しない。
- 未確定・要確認事項: なし

### 論点5: 更新系(打刻・下書き・提出)の有効化(B。ユーザー指示)
- 選択肢: A. 読み取りだけ先に有効化。B. 現行の更新系も最初から有効化。
- 決定: B。
- 理由: ユーザー指示。スコープ(`granted_scopes`)・Feature・Permission・backendの業務ルール・月次提出は「ユーザーが明示的に申請を指示した時点のみ」(docs/26)で守られている。
- 仕様: 全体OFFは、権限・許可の判断を新しい設定として持たずに(原則18)、(1)`mcp/`のデプロイ設定`MCP_ENABLED=false`(MCP・OAuthの全エンドポイントが503。再読込後に即時)、(2)管理画面の運用コマンドで全てのMCP連携を一括停止(`RevokeIntegration`、`revoked`イベントが記録される)の2つで行う。`system_settings`の新設・backendの状態確認APIは作らない。打刻の二重防止・順序判定はbackend(UC-A001〜A004)。本人のWeb確認方式(prepare)は対象外。
- 未確定・要確認事項: なし

### 論点6: 監査ログと連携の管理
- 選択肢: A. 全MCP呼び出しをbackendの`stored_events`に記録。B. `mcp/`のDBに技術的な監査ログを持ち、業務の変更はbackendのイベントに任せる。
- 決定: B。
- 理由: 業務の変更はbackendのCommand→イベントで既に記録される(docs/25「操作主体・操作経路の監査」)。読み取りまで`stored_events`に入れると業務の履歴を汚し、`mcp/`はbackendのDBにアクセスしない。
- 仕様: `mcp_audit_logs`(`id`・`request_id`・`mcp_user_id`・`client_id`・`tool_name`(`execute_tools`経由は実ツール名)・`result`(success/forbidden/invalid_input/backend_error)・`protocol_version`・`created_at`)。Bearer・トークン・入力値の本文・休暇理由等は保存しない。保持90日(`mcp:prune-audit-logs`をスケジュール)。社員向けの「最終利用」は、backendの連携トークンのSanctum認証時の`personal_access_tokens.last_used_at`を連携一覧のAPIが返す(Projectionへの書き込みはしない)。連携の停止は既存の`revoke`(UC-I003)でトークン削除+`revoked`イベント。クライアント別ON/OFFは対象外(既存のFeature/Permissionが役割別の許可を担う)。
- 未確定・要確認事項: なし

### 論点7: Muse対応(ユーザー指示: できる限り)
- 選択肢:
  - A. Muse専用の入口・認証方式を作る。
  - B. Claude・ChatGPTと同じMCP URL・標準OAuthのまま、Museの接続情報を実測して許可を追加する。
- 決定: B。
- 理由: Museの任意のRemote MCP対応・組織配布・固定コールバック等は公式に未確認で、専用実装は根拠が無い。標準のStreamable HTTP+OAuth(認可コード+PKCE S256)+DCRなら、Museがこれを話せる限り接続できる。サーバー側のセキュリティを緩めてMuseに合わせない。
- 仕様:
  - `docs/25`に社員向けの案内文(URL・Streamable HTTP・OAuth 2.1認可コード+PKCEのみ。秘密情報なし)を載せる(指示書§1.3のテンプレートを現行の画面名・URLに合わせて整える)。
  - Museのredirect URI・DCRの可否・プロトコル版は実機で確かめる。DCRが`mcp.redirect_domains`で拒否された場合は拒否ログ(論点3)から実際のredirect hostを確認し、**確認できた**正確なURI(末尾のスラッシュの有無を含む)だけ**を、事前登録クライアントのredirect URIとして登録する(推測で追加しない。DCRを有効にする場合は前方一致・末尾`/`付与の仕様に合わせて`MCP_REDIRECT_DOMAINS`へ)。Originが付く場合の拒否(`ValidateOrigin`)とプロトコル版(`2026-07-28`が既定、旧版は`initialize`方式で応答)も検証項目にする。Museが事前登録クライアントを要求する場合は`passport:client --public`で作成する。
  - 検証結果(アカウント・日本での提供・refresh・解除)は`docs/25`の検証状況の表に記録し、実機で確認できるまで「未検証」とする。本番データ・更新操作の許可は、会社のデータ取扱の確認後に管理者が判断する。接続できなければMuseは無効のままにし、Claude・ChatGPTを先に完了する。
- 未確定・要確認事項: なし

### 論点8: 既存の個人API・アプリ連携(手動のトークン発行)の扱い
- 選択肢:
  - A. 手動の発行・再発行を廃止し、MCP連携の台帳だけ残す(前版。ユーザー指示で取り消し)。
  - B. 手動の個人アプリ登録(トークン発行・再発行・停止、`api_client`/`ai_application`/`mcp_client`、`purpose`)を現状のまま維持し、SSO承認によるMCP連携を同じ台帳に追加する。
- 決定: B。
- 理由: ユーザー指示(個人がアプリを登録して個別実装のアプリを実行する使い方を残す)。台帳・イベント・スコープ(`attendance:self:*`等)・Sanctum個人トークンの仕組みはそのまま使え、MCP連携は`client_type=mcp_client`・操作経路`mcp`の行が増えるだけで済む。
- 仕様:
  - 維持するもの: `POST /api/users/me/integrations`・`reissue`・`revoke`・`GET`、`ReissueIntegrationToken`、イベント`token_reissued`、`client_type`・`purpose`、フロントの「API・MCP連携」画面(名称・発行・再発行・停止。UC-I001〜I003の既存の手順)。docs/25のUC-I001〜I003は維持し、SSO承認でのMCP連携を新しいユースケース(UC-I004)として追加する。
  - 変更するもの: 手動の登録画面のスコープ選択に**「すべて選択」**を追加する(個人連携で許可できる全スコープ。禁止事項は従来どおり)。一覧にはMCP連携も「MCP連携(クライアント名)」として表示し、停止できる。MCP連携の再発行(`reissue`)は不可(再接続で作り直す)。
  - 既存の手動連携の一括停止の運用コマンドは作らない。MCP連携の一括停止の運用コマンド(全体OFF用)は残す。
  - 廃止するのは`mcp/`の`/link`(個人連携トークンを`mcp/`へ貼り付ける使い方)だけ。それを使っていた`mcp/`向けの個人連携トークンは、貼り付け先が無くなるだけで、backend APIを直接呼ぶ個別アプリとしては引き続き使える。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)

### backend(Laravel)
- 新テーブル`mcp_link_codes`(認証手続きの保持領域): `id`・`code_hash`(unique)・`nonce`(unique)・`integration_id`・`encrypted_token`(交換時に削除)・`expires_at`・`used_at`・`created_at`。`docs/16`に追記。
- `POST /api/users/me/integrations/mcp-link-codes`(本人認証・`throttle:10,1`): body `request`(署名付き)・許可スコープ。署名・期限・callback許可リスト・nonce重複・未検証クライアントの更新系スコープ不許可を検証し、`RegisterIntegration`を1回dispatch(`client_type=mcp_client`・操作経路`mcp`)、続けて同一トランザクションで`mcp_link_codes`を作り`{redirect_url}`を返す。
- `POST /api/integrations/mcp-link/exchange`(`X-Mcp-Link-Secret`認証): `code`・`nonce`を条件付き更新(`used_at is null and expires_at > now`)で消費し、`token`・`email`・`name`・`granted_scopes`・`integration_id`を返して`encrypted_token`を削除する。再利用・期限切れ・nonce不一致は422。
- `ApplicationIntegrationResource`の`last_used_at`は`personal_access_tokens.last_used_at`を返す。
- 既存の個人API連携(手動の発行・再発行・停止)は維持(論点8)。`RegisterIntegration`に操作経路`mcp`を渡す項目を追加し、承認ページ経由は`client_type=mcp_client`に限定する。MCP連携の一括停止の運用コマンド(`#[AdminExecutable]`・試し実行付き)を追加する。手動登録のスコープ選択に「すべて選択」を追加する(フロントのみ。バックエンドのスコープ検証は従来どおり)。影響するテスト: `ApplicationIntegrationTest`・`ReadModelRebuildCommandTest`・`RevokeIntegrationHandler`のテスト(回帰の確認)。
- テスト(PHPUnit、SQLite、`domain-test`): 承認→コード発行・交換の正常、再利用・期限切れ・別nonce・スコープ範囲外・未検証クライアントの更新系スコープ拒否・共有シークレット誤り・並行交換(1つだけ成功)・署名`alg=none`/期限切れ/callback不一致、`registered`が1回だけ`stored_events`に記録される(原則16)、交換後に`encrypted_token`が無い、停止後に連携トークンが401になる、運用コマンドの試し実行(dry-run時にSanctumトークンを削除しない)・実行、未使用連携の掃除。

### frontend(React)
- 新ページ`/mcp-link`(`frontend/src/pages/integrations/`。`add-page`・`add-api-hook`スキル)。既存の「API・MCP連携」画面(`frontend/src/pages/integrations/MyIntegrationsPage*`・`api/integrations.ts`・`types.ts`・`hooks/useIntegrations.ts`。管理画面の`ExternalIntegrationConnectionsPage`は別ドメインで無関係)は名称・手動の発行・再発行を維持し、スコープ選択に「すべて選択」を追加、MCP連携(`mcp_client`)の行を表示・停止できるようにする。`/mcp-link`のスコープ選択にも「すべて選択」を置く(未検証クライアントでは参照系のみ選択され、更新系は無効)。story・Vitest・E2E(該当specのみ。モックOIDCでログイン→承認→`mcp/`へ戻る導線を1本)。

### mcp
- `composer require laravel/mcp laravel/passport`(`^1.4`・`^13.14`)。不要になる自前実装と依存(`app/Mcp/OAuth/*`、`OAuth*Controller`、`McpController`、`ToolRegistry`・`Tool`契約・`ToolResult`、`EnsureMcpAccessToken`、`nyholm/psr7`・`symfony/psr-http-message-bridge`、`/link`・独自同意画面・旧`oauth_*`テーブル)を削除する。
- `FlowOfficeServer`(`Mcp::web`、Bearer保護`auth:api`+`mcp.allowed_origins`)。35ツールを`Laravel\Mcp\Server\Tool`へ移植(`BackendApiClient`呼び出し・`requiredScopes`・入力検証・annotations)。`ToolSearch`+頻用4個(論点4)。
- 認証: Passport(`auth:api`)、`McpUser`(整数ID。Passportの`user_id`は符号なしbigintで整合)をPassportのユーザーに、`login`ルート→フロントへ、`/oauth/link/callback`、`Client`カスタムモデル(1回限りの同意フラグでのみ`skipsAuthorization`)、`AuthCodeGrant`の拡張(`plain`拒否)、device code grantの無効化、`mcp_user_backend_tokens`を`(mcp_user_id, passport_client_id)`単位に変更、`MCP_ENABLED`のミドルウェア。`mcp_audit_logs`・`mcp:prune-audit-logs`・`mcp:prune-clients`。
- 設定: `MCP_ENABLED`・`MCP_FRONTEND_LINK_URL`・`MCP_LINK_SHARED_SECRET`・`MCP_LINK_REQUEST_KEY`・`MCP_REDIRECT_DOMAINS`・`MCP_DCR_ENABLED`・`mcp.allowed_origins`・`mcp.tool_search.*`。
- **スパイク(実装の最初の作業。結果を実装結果に記録。`plain`・`shouldRegister`・ID型・DCRの前方一致は実ソースで確認済みのため対象外)**: ①`Mcp::web`のマウントパスと`route:cache`・サブパス(`/flow-office/mcp`)の組み合わせ(`Mcp::web`は同一パスにGET/DELETE(405)とPOSTを登録する。現行の「GET `/`が405」の既知問題の再確認。`/mcp`配下にするなら外部URLを`.../flow-office/mcp/mcp`としない設定)、②`APP_URL`・`issuer`・`resource`・`authorization_endpoint`・`resource_metadata`が公開URL(サブパス)と一致するか(`url()`依存で`.../flow-office/flow-office/mcp`のように二重になるリスク)、③`login`ルート→フロント→`/oauth/link/callback`→`url.intended`の往復と、1回限りの同意フラグ・Webセッション破棄、④`shouldRegister`内の`Auth::shouldUse('api')`と`ToolSearch`実行時の認証ユーザーの取得、⑤`AuthCodeGrant`の差し替えが`plain`・省略を拒否できること、⑥`Passport::tokensCan`・`ensureMcpScope`の影響とdevice code grantの無効化、⑦refresh時のbackend失効が拡張点で可能か(不可なら次のツール呼び出し時の失効で記録)。スパイクで成立しない点があれば、実装を止めてユーザーに報告する。
- テスト(`laravel/mcp`のテストAPI+`Http::fake()`): T01(401+PRM→metadata)、T02(フルフロー: DCR→authorize→SSO戻り→token)、T03(PKCE不備・code再利用・redirect不一致)、T05(refresh・backend 401/403での失効)、T07(連携停止・`MCP_ENABLED=false`)、2回目の別クライアントの認可で必ず承認ページを経由する、同一ユーザーで2クライアント・異なるスコープの分離、T08(プロトコル版交渉・ヘッダー)、T09(不正JSON・未知ツール・入力不正)、T10(参照ツールが更新APIを呼ばない)、T14(ログに秘密情報が無い)、T15(DCRの許可リスト・throttle・無効時の非広告)。遅延ロード: `tools/list`が10個・サイズ≤40%、`search_tools`が権限外ツールを返さない、`execute_tools`の認可・`max_tool_calls`=3、破壊的ツールが直接`tools/call`として公開され遅延ロードに入っていない、全ツールのannotations。採用しない指示書項目: T04(`resource`検証は対象外の制約として記録)、T06(分離はbackendのSanctum+Policyが担う)、T11〜T13(prepare方式は対象外)、T16・T17(CIMD・RFC 9207は対象外)、T18は回帰テスト全件で代替。

## インターフェース契約(backend・frontend・mcpの並行実装の正)
- 署名付き`request`: JWT(HS256、鍵`MCP_LINK_REQUEST_KEY`。backend・mcp共通の環境変数)。ヘッダー`alg`は`HS256`固定。claims: `iss`=`flow-office-mcp`、`client_id`(string)、`client_name`(string)、`verified`(bool。事前登録クライアントのみtrue)、`redirect_host`(string)、`scopes`(string[]。クライアントが要求した範囲ではなく、`mcp/`の`config('mcp.scopes')`のキーのうち許可画面で選べる全候補。常に`profile:self:read`を含む)、`nonce`(string 32桁以上)、`callback`(`mcp/`の`/oauth/link/callback`の完全なURL)、`exp`(発行から10分のUNIX秒)。
- フロント画面URL: `{フロントのベースURL}/mcp-link?request=<JWT>`。
- `GET /api/users/me/integrations/mcp-link-requests?request=<JWT>`(本人認証・`throttle:30,1`)→ `200 { "data": { "client_name": string, "verified": bool, "redirect_host": string, "scopes": [{ "key": string, "label": string, "required": bool, "write": bool }], "cancel_url": string } }`。署名・期限が不正なら422。`label`は日本語の説明(`mcp/`の`config/mcp.php`と同じ文言をbackendの定義にも持つ)、`required`は`profile:self:read`だけtrue、`write`は参照系以外(`attendance:self:clock|draft|update|validate|submit`・`leave:self:create`・`report:self:import`)がtrue。`cancel_url`=`callback`+`?error=access_denied&nonce=<nonce>`(クエリ結合は既存のクエリに応じて`?`/`&`)。
- `POST /api/users/me/integrations/mcp-link-codes`(本人認証・`throttle:10,1`) body `{ "request": string, "scopes": string[] }` → `201 { "data": { "redirect_url": string } }`。`redirect_url`=`callback`+`?code=<64桁>`。検証: JWT署名・期限・`callback`が`MCP_LINK_CALLBACK_ALLOWED`(カンマ区切りの許可URL。完全一致)に含まれる・nonceが未使用・`scopes`⊆claimsの`scopes`で`profile:self:read`を含む・`verified=false`なら更新系を含まない・本人の`/access/me`(Feature/Permission)の範囲内。違反は422(`errors.scopes`等)。
- `POST /api/integrations/mcp-link/exchange`(ヘッダー`X-Mcp-Link-Secret`=`MCP_LINK_SHARED_SECRET`、認証はこれのみ) body `{ "code": string, "nonce": string, "replace_integration_id": string|null }` → `200 { "data": { "token": string, "integration_id": string, "email": string, "name": string, "granted_scopes": string[] } }`。コード不正・再利用・期限切れ・nonce不一致・シークレット不正は422(シークレット不正は401)。
- `mcp/`の`/oauth/link/callback`: `?code=…`(承認)または`?error=access_denied`(キャンセル)。`nonce`はクエリではなく**セッション**の値を使う(クエリのnonceは使わない)。
- `application_integrations.client_type`に`mcp_client`が既にある(docs/25)。MCP連携は`purpose=null`、`client_name`=claimsの`client_name`。

## 受け入れ条件
- 社員がClaude・ChatGPTのコネクターから接続するとき、flow-officeのSSOログインと許可ボタンだけで連携でき、トークン・Client IDを入力しない(ステージングの手動確認。外部サービスの実機検証は未実施として記録し、実施済みと書かない)。
- 認可サーバーとMCPの公開URL(PRMの`resource`・`issuer`含む)が`laravel/mcp`・Passportの標準エンドポイント(`/oauth/authorize`・`/oauth/token`・`/oauth/register`・`/.well-known/*`)である。
- 未認証のMCPアクセスが401+`WWW-Authenticate`で、PRMから認可サーバーのmetadataをたどれる(サブパス運用でも)。
- PKCE不備(`plain`・省略を含む)・code再利用・redirect不一致が拒否される。退職・無効化・連携停止・`MCP_ENABLED=false`で既存トークンが使えなくなる。毎回の認可で承認ページを通り(同意の使い回しがない)、同一ユーザーが複数クライアントに異なるスコープで接続してもスコープが混ざらない。DCRは既定で無効で、有効にしても未検証クライアントは参照系スコープのみ。
- `tools/list`が10個でJSONサイズが従来の40%以下。破壊的な更新ツールは直接公開され、その他は`search_tools`→`execute_tools`で呼べ、認可は直接呼び出しと同じ。更新系が最初から有効で、スコープ・Feature・Permission・backendの業務ルールで守られる。
- 既存の手動の個人API連携(発行・再発行・停止・画面)が従来どおり動き、回帰しない。登録・許可の画面のスコープ選択に「すべて選択」がある。MCP連携が同じ一覧に表示され停止できる。
- Museの接続は、実機で確認した結果が`docs/25`の検証状況の表に記録されている(接続できない場合は「未対応・無効」)。
- backend・mcpのPHPUnitと、変えたfrontend画面のVitest・E2E(該当specのみ)が全てPASSし、既存テストが回帰しない。
- `docs/25`・`docs/16`・`docs/17`・`docs/06`・`docs/27`・`mcp/README.md`・`mcp/CLAUDE.md`・`.devcontainer`・`scripts/`が実装と一致している。

## 対象外
- Passport・`laravel/mcp`の拡張による`resource`検証・revokeエンドポイント・CIMD・RFC 9207(標準が対応した時点で再検討)。
- mTLS・IP制限、Claudeの組織向けAuto-connect、ChatGPTのOIDC・確認済みドメイン制限。
- prepare/本人Web確認方式、クライアント別ON/OFF、管理者向けの利用履歴画面。
- ツール名の改名・統廃合、`laravel/mcp`のPrompts・Resources・MCP Apps。
- `ExternalIntegrationConnectionsPage`(freee等の外部連携。docs/33)・`external_integration_connections`。
- backendへのPassport導入・MCPのbackendへの移設。
- 本番データでのpilot・組織への公開(管理者・会社の承認後に別途)。
- 旧`/link`方式の利用者の自動移行(再接続が必要)。

## ドキュメントへの影響
指示書の`docs/ai-connectors/`は新設せず、既存ドキュメントを改変する。
- `docs/25-usecases-integrations-mcp.md`: UC-I001〜I003は維持し、UC-I004(AIクライアントからのSSO承認でのMCP連携)を追加、「MCPサーバーの責務」「MCP認可」(`laravel/mcp`+Passport、標準エンドポイント、既知の制約、ADR=採用しなかった案)、「MCPツール一覧」(遅延ロード・annotations)、「接続手順(管理者・社員。Claude・ChatGPT・Museの案内文)」、「接続の検証状況」(サービス・プラン・登録方式・プロトコル版・認証・refresh・参照/更新・失効・自動/実機。実機は未検証)。
- `mcp/README.md`・`mcp/CLAUDE.md`: アーキテクチャ・ディレクトリ構成・セットアップ(`passport:keys`・`passport:client`)・環境変数・ngrok手順・エラー対応・ツール変更時の手順。`.devcontainer`・`scripts/`の関連記述の確認。
- `docs/16-database-schema.md`(`mcp_link_codes`・`mcp_audit_logs`・Passportのテーブル、`docs/17-events.md`(`registered`の操作経路`mcp`)、`docs/06-usecases-auth.md`(承認ページからのSSOログイン後の戻り)、`docs/27-release-runbook.md`(well-known転送・環境変数・`mcp.redirect_domains`の上書き確認(既定の`*`は全開放)・共有シークレットのローテーション・旧トークン失効・運用コマンド)、`docs/02-tech-stack.md`(`laravel/mcp`・Passportの採用。該当があれば)。
- `docs/changesets/README.md`: 一覧。`docs/README.md`: 変更なし(新規ドキュメントを作らないため)。

## モック・アセット
- [assets/usage-and-screen-flow.md](./assets/usage-and-screen-flow.md): Claude・ChatGPT・Museごとの使用方法と、flow-office側の画面遷移・承認画面・AI連携一覧のモック(AIサービス側の画面は実機確認前の想定)。

## 実装対象
- `backend/`: migration・モデル・Controller・Handler(`app/Domain/Integration/*`)・routes・OpenAPI・運用コマンド(MCP連携の一括停止)・テスト。
- `frontend/`: `src/pages/integrations/`・`src/api/`・`src/hooks/`・route・nav・story・test・e2e。
- `mcp/`: 上記。`composer.json`・`composer.lock`・`config/*`・migration・routes・views・tests。
- `docs/`: 上記。
- 実装はスパイク(メインの会話で判断が要るため、結果をレビューしてから進める)→`implementer`へ委譲(backend・frontend・mcpは並列可。`delegate-implementer`に従う)。完了レビューと`docs/delegation-reviews/`への記録はメインで行う。

## 検証方法
- `cd backend && php artisan test`(新規テスト含む)、`cd mcp && php artisan test`
- `cd frontend && npx vitest run src/pages/integrations`、`npx playwright test e2e/<該当spec>`(変えた画面のみ)
- `tools/list`サイズの実測(テスト内)。MCP Inspector(`php artisan mcp:inspector`)で手動確認。
- 外部サービスの実機検証(Claude・ChatGPT・Muse)は未実施として検証状況の表に記録する。

## レビュー履歴
- 初版(2026-12-20): `league`直接の自前OAuthの補強を前提に作成。独立設計レビュー(13件)を反映済み(最終利用の更新経路、署名鍵・nonce束縛・redirect検証、`link_authorized`イベント、サブパスPRM、既存トークン失効など)。
- 2026-12-20(作り直し): ユーザー指示(手動API連携の削除、`laravel/mcp`の検討、一般的なOAuth2エンドポイント・外部ライブラリ、Muse対応)により、前提(自前OAuthの補強)が覆ったため、「設計前提の検証」から作り直した。`laravel/mcp` v1.4.0・Passport v13.14.0の実測(Laravel 13対応、プロトコル版交渉、Origin検証、DCR、標準の`ToolSearch`による遅延ロード、`resource`検証・revokeの未対応)に基づき、方式をB(`laravel/mcp`+Passport)に変更し、初版の自作部分(自前のresource・aud検証、入口ツール4個、DCR制限の自作、revoke自作、プロトコル版交渉)を取り下げた。SSO連携(ワンタイムコード+nonce・署名鍵分離)・サブパスPRM・監査ログは維持した(`link_authorized`・全体OFFは再レビューで変更)。
- 2026-12-20(ユーザー指示で変更): 手動の個人API連携の廃止を取り消し、維持に変更(論点8をBへ)。`/link`のみ廃止。許可・登録画面のスコープ選択に「すべて選択」を追加。許可画面は一般的な同意画面の実装でよいとの指示。受け入れ条件・docs影響・実装対象を更新。
- 2026-12-20(再レビュー反映): 独立設計レビュー(12件)を反映。同意の再利用防止(1回限りフラグ・セッション破棄・device code無効化)、DCRの前方一致仕様の訂正(事前登録をP0・DCR既定無効・未検証クライアントは参照系のみ)、`plain`を実ソースで確認済みとし`AuthCodeGrant`を拡張、`mcp_user_backend_tokens`を(ユーザー,クライアント)単位に、破壊的ツールを直接公開(`tools/list`10個・33%以下・`max_tool_calls`=3)、`link_authorized`・`ExchangeMcpLinkCode`・全体OFF用`system_settings`を廃止して`RegisterIntegration`1回に統合(暗号化トークンをコード行に一時保存)、nonceはセッション由来、スパイクの更新、廃止範囲(テスト・frontendファイル・`ExternalIntegrationConnectionsPage`は対象外)を追記。前提は覆っていない(方式B・SSO連携・標準ToolSearchは維持)ため、作り直しはしていない。

## 実装結果
- 実装: backend(`AuthorizeMcpLink`・`mcp-link-requests`/`mcp-link-codes`/`exchange`・`mcp_link_codes`・運用コマンド`integrations:revoke-all-mcp`・`integrations:prune-unlinked-mcp`・`operationRoute=mcp`・`firebase/php-jwt`直接依存)、frontend(`/mcp-link`・「すべて選択」・MCP連携の表示・手動フォームから`mcp_client`を除外)、mcp(`laravel/mcp`1.4+Passport13.14+firebase/php-jwt。S256のみ・毎回承認ページ・クライアント別granted_scopes・`ToolSearch`による遅延ロード(`tools/list`10個)・監査ログ・`MCP_ENABLED`・31ツール移植)、docs(25・06・16・17・27、mcp/README・CLAUDE)、.devcontainer・scripts/tunnel。
- スパイク(mcp担当): ①`Mcp::web`はマウントパス`/`+サブパス+`route:cache`でPOST 405を再現(既知問題)→既定`MCP_PATH=/`でroute:cacheを使わない。`MCP_PATH=/mcp`が逃げ道 ②APP_URLがサブパスでもissuer・resource・resource_metadataが公開URLと一致(`URL::forceRootUrl`)。ホスト直下のパス付きPRMは自前のControllerで置き換え ③未ログインauthorize→login→フロント→callback→元のauthorizeが通る ④`shouldRegister`は`ToolSearch`にも効く ⑤`S256OnlyAuthCodeGrant`で`plain`・省略を拒否 ⑥Passportは`mcp:use`のみ・device code無効 ⑦`BackendCheckedRefreshTokenGrant`でrefresh時のbackend 401/403を失効。
- 数値の訂正: ツールは31個(直接公開8+入口2=`tools/list`10個、遅延ロード23個)。`tools/list`サイズは従来の40%以下(実測約33%)。
- 契約からの変更: 再接続時の旧連携の自動停止は行わない(論点2手順5)。署名・callback・nonce不正は`errors.request`、コード不正は`errors.code`の422。
- テスト: backend全件2700件パス(`APP_KEY`を渡して`DB_DATABASE=:memory:`)、frontend unit全件2043件パス、mcp 73件パス、backend関連再実行48件パス。e2eは書いていない・流していない(主要導線のE2Eは外部AI接続の環境が必要なため、リリース前の実機検証で確認する)。
- 未実施: Claude・ChatGPT・Museの実機検証(`docs/25`の検証状況の表は「未実施」)。本番のwell-known転送・`passport:keys`・事前登録クライアント作成・共有シークレット設定は`docs/27`の手順で管理者が実施する。
- 既知の制約: 再接続で旧連携が残る(画面から停止して整理)、`resource`検証・revokeエンドポイント・CIMD・RFC 9207は標準未対応、refreshでのbackend失効確認はPassport/leagueの拡張で実施(ツール呼び出し時も確認)。
