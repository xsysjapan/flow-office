# 管理画面でOAuth2アプリ(クライアント)を登録・保守できるようにする

- 日付: 2026-12-24
- ステータス: 完了(独立レビュー反映済み=§2.1。ユーザー指示 2026-12-24「管理画面で任意のOAuth2アプリの設定もできるようにしてください」。補足の回答: 「MCPに限らないCLIで行なっている登録処理とメンテナンスです」「にん」→追加の指示「認定設定の他、任意のアプリのメンテ。目的が違うなら画面を分ける」。決定7・11)
- 解釈と前提: 現在CLI(`php artisan mcp:register-client`・`mcp:prune-clients`)で行っているOAuth2クライアントの登録・保守を管理画面からできるようにする。登録するアプリはAIアプリに限らず任意(Claude・ChatGPT・Muse・自作アプリ等)。「にん」は、登録時に「認定アプリ」にできること、と解釈した(違っていれば決定7を直す)。

## 1. 事実
- OAuth2クライアントは**mcpアプリ**(独立したLaravel+Passport・独立DB)が持つ。`backend/`はmcpのDBにアクセスしない(ルートCLAUDE.md)。現状の登録は`mcp:register-client {name} {redirect_uri}`(公開クライアント・PKCE・検証済み。client_idを表示)。DCRは既定で無効。未使用のDCRクライアントは`mcp:prune-clients`で削除。
- 認定アプリ(`mcp_client.trusted`・`mcp_trusted_clients`・`GET /admin/mcp-clients/certified`)と権限`mcp_client.trust`は既にbackendにある(UC-I005)。
- backendは外部サービスにHTTPで呼び出す先例がある(`Http::`)。mcp→backendの共有シークレット`MCP_LINK_SHARED_SECRET`が両アプリにある。backend→mcpの経路(URL)は無い。

## 2. 決定
| # | 論点 | 決定 | 理由 |
|---|---|---|---|
| 1 | 真実の所在 | OAuth2クライアントの正は**mcp側のDB**(Passport)のまま。管理画面→**backendの管理API**→**mcpの内部管理API**(新)の順に呼ぶ。backendはmcpのDBを読まない。backendには、操作の履歴(イベント)と一覧に載せる認定状態・連携数(自文脈の情報)だけを持つ | 原則: mcpは独立。クライアント自体は技術的な認可の実体(Passport) |
| 2 | mcpの内部管理API | `GET /internal/clients`・`POST /internal/clients`・`PATCH /internal/clients/{id}`・`DELETE /internal/clients/{id}`(mcp。`EnsureMcpEnabled`配下。`X-Mcp-Admin-Secret`ヘッダの共有シークレットで認証(定数時間比較)。不正は401。throttle。シークレット・本文を監査ログ・ログに出さない)。共有シークレットは`MCP_LINK_SHARED_SECRET`とは**別の値**`MCP_ADMIN_SHARED_SECRET`(両アプリの環境変数。未設定ならAPIは404/503相当で無効。`setup-mcp-env`ワークフロー・docs/27に追加) | 既存シークレットの用途を増やさない |
| 3 | backend→mcpの経路 | backend側の設定`config/mcp_admin.php`(`MCP_ADMIN_BASE_URL`=mcpのベースURL、`MCP_ADMIN_SHARED_SECRET`)。HTTPのタイムアウトは接続3秒・全体10秒。未設定なら管理画面に「MCPが設定されていません」を出す。mcp無効(503)・到達不能・非2xxは`DomainRuleException`(422)で「OAuthアプリの管理サーバー(MCP)に接続できませんでした。」(操作は未完了と明示)。 | 失敗時に何が起きたか分かる |
| 4 | 登録できる種別 | **公開クライアント(PKCE・シークレットなし。既定)**と**機密クライアント(シークレットあり)**の両方。種別は登録時に決め、後から変えない。機密のシークレットは**登録直後の1回だけ表示**(再表示不可。再発行は対象外)。名前(1〜255文字)・redirect URI(1〜10件。`https`のURL、ただしローカル開発用の`http://localhost`・`http://127.0.0.1`は許可。ワイルドカード・フラグメント・`javascript:`等は不可。重複不可)。CLI`mcp:register-client`は残し、検証を同じサービス(`ClientRegistrar`)で共有する(CLIにも`https`ルール)。登録したクライアントは**検証済み**扱い(DCRではない) | 任意のアプリを登録できる。検証の抜けを防ぐ |
| 5 | 変更 | 名前とredirect URIの変更ができる(`PATCH`)。種別・シークレットは変更不可 | |
| 6 | 削除 | クライアントを削除できる(DCR由来も含む)。mcp側でそのクライアントのトークン(Passport)を全て失効・削除し、クライアントを削除する。backend側は`mcp_client.deleted`を受けるReactorが、そのクライアントの`active`・`disabled`の連携を全て削除(理由`client_deleted`を`IntegrationRevocationReason`に追加)し、認定(`mcp_trusted_clients`)を解除する(`UntrustMcpClient`の冪等なCommand)。同期Reactorの連鎖で1トランザクション | 原則15・17 |
| 7 | 認定 | (画面の役割分担は決定11。認定の操作は既存の「認定アプリ」画面) 登録時に「認定アプリにする」を選べる(既定オフ)。ONのとき、`mcp_client.registered`を受けるReactorが既存の`TrustMcpClient`を発行する(1回のAPI呼び出し=1つのCommand。連鎖はReactor)。認定の解除は既存の「認定アプリ」画面のまま。認定の選択には`mcp_client.trust`も必要 | 既存の認定と二重に作らない |
| 8 | 権限 | 新しいPermission`mcp_client.manage`(名称「OAuthアプリ管理」、global)を`AccessControlCatalog`に追加し、管理者ロールに付与(`integration.manage`・`device.manage`と同じ扱い。参照箇所を洗う)。`administration` Feature配下。既存環境では、デプロイ後に管理画面のロール権限設定で管理者ロール(admin)へ`integration.manage`(連携管理)と`mcp_client.manage`(OAuthアプリ管理)を付与する(新規環境はシーダーが付与) | |
| 9 | backendのCommand/イベント | `RegisterMcpClient`(`mcp_client.registered`: clientId・clientName・redirectUris・isConfidential・certify(bool)・registeredByUserId・registeredAt)、`UpdateMcpClient`(`mcp_client.updated`: clientId・clientName・redirectUris・updatedByUserId)、`DeleteMcpClient`(`mcp_client.deleted`: clientId・clientName・deletedByUserId)。ハンドラは先にmcpのAPIを呼び、成功したらイベントを記録する(呼び出し後の記録失敗は、mcpの一覧に残るためそこから再確認できる=既知の限界としてdocsに記録)。シークレットはイベントに**含めない**。同じclientIdへの`registered`はmcpが発番するclient_idで冪等 | 原則1・17・18 |
| 10 | backendの管理API | `GET /admin/oauth-clients`・`POST /admin/oauth-clients`・`PATCH /admin/oauth-clients/{id}`・`DELETE /admin/oauth-clients/{id}`(`permission:mcp_client.manage,any`)。一覧はmcpの`GET /internal/clients`の結果に、backendの認定状態(`is_certified`)と連携数(`integration_count`=`active`・`disabled`の連携で`client_id`が一致する件数)を付けて返す(mcpの結果は1回の呼び出し。N+1なし)。項目: client_id・name・redirect_uris・is_confidential・registration_type(`pre_registered`/`dynamic`)・is_certified・integration_count・created_at。登録のレスポンスは`client_id`と(機密のとき)`client_secret`を返す(この1回だけ) | |
| 11 | 画面 | **画面は認定とアプリの保守で分ける**(ユーザー指示 2026-12-24「認定設定の他、任意のアプリのメンテ。目的が違うなら分けてください」。認定=組織として更新系スコープを許可するかの判断・承認の流れ(既存の「認定アプリ」画面)、保守=クライアントの登録・変更・削除(新設)で目的が違う)。既存の「認定アプリ」画面は変更しない(認定・解除はそこだけ)。新設の画面は認定状態のバッジ(と「認定アプリ」画面へのリンク)を出すだけで、認定・解除の操作は置かない(登録時の「認定アプリにする」は決定7のとおり残す)。管理メニュー「OAuthアプリ」(`/admin/oauth-clients`、`mcp_client.manage`で表示)。一覧(名前・client_id(コピー)・種別・登録方法・認定バッジ・連携数・redirect URI)・「登録する」ダイアログ(名前・redirect URI(複数行。1行1件)・種別・「認定アプリにする」)・登録直後にclient_id(と機密のシークレット。1回だけ。コピー操作つき)を表示・行の「編集」(名前・redirect URI)・「削除」(確認ダイアログに連携数と「利用中の連携も全て削除され、元に戻せません」を表示)。0件の空表示。MCP未設定のときの案内 | 端末管理・連携管理の流儀 |
| 12 | mcpの監査 | mcpの`mcp_audit_logs`に管理APIの操作(`oauth/client_registered`・`oauth/client_updated`・`oauth/client_deleted`、client_id。シークレットは記録しない)を追記 | 運用で追えるように |
| 13 | 対象外 | シークレットの再発行、クライアントごとのスコープ制限、DCRの有効化の画面設定、`MCP_REDIRECT_DOMAINS`の画面設定、トークン失効の個別操作、機密クライアントの`client_credentials`等の他のグラント | 範囲 |

### 2.1 独立レビューの反映(2026-12-24。重大4・中6・軽微を決定として確定)
| # | 指摘 | 決定(上の決定を上書き・補足する) |
|---|---|---|
| R1 | 削除の実体(Passport v13の`delete()`は行を残し、トークンに外部キーが無い) | mcp側の削除は専用サービス`ClientDeleter`で**1トランザクション**: `oauth_access_tokens`・`oauth_refresh_tokens`をrevoked、`oauth_auth_codes`をrevokedまたは削除、`mcp_user_backend_tokens`(`passport_client_id`一致)を削除、クライアント行を**ハード削除**(`revoked=true`方式は採らない)。`TokenRevoker`(連携ごとのbackend通知)は**再利用しない**(通知を飛ばさない。backendはReactorで連携を削除する)。一覧は`revoked=false`かつ認可コードグラントのクライアントだけ(personal access等は除外) |
| R2 | 認定の権限エラーでmcpに孤児が残る | `RegisterMcpClientHandler`は**mcpを呼ぶ前に**、操作者の`mcp_client.manage`と(`certify=true`なら)`mcp_client.trust`(`McpClientTrustPolicy::PERMISSION`)を`EffectiveAccessResolver`で検査し、足りなければ422/403で何も作らない。mcp成功後のイベント記録が失敗したら、**mcpの削除を補償として試みる**(best effort。失敗してもmcpの一覧に残るので再確認できる)。両方を既知の限界としてdocsに書く |
| R3 | `TrustMcpClient`の引数・認定名の食い違い・削除時のUntrust権限 | 認定のReactorは`redirectHost=parse_url(redirectUris[0],PHP_URL_HOST)`、`trustedByUserId`・`initiatedByUserId`=`registeredByUserId`、`viaReactor:true`で`TrustMcpClient`を発行する。`mcp_client.deleted`のReactorによる認定解除は`viaReactor`で`mcp_client.trust`を**要求しない**(`mcp_client.manage`だけで削除できる)。**編集では認定側のスナップショット(`mcp_trusted_clients.client_name`・`redirect_host`)を追随させない**(認定名は認定時点の名前。docsに明記) |
| R4 | 連携削除の発行形 | Reactorは`mcp_client.deleted`を受け、`client_id`が一致する`active`・`disabled`の連携ごとに`RevokeIntegration`(`revokedByUserId`=削除操作者、`reason=client_deleted`)を発行する(Integration文脈内。原則15に反しない)。`IntegrationRevocationReason`に`CLIENT_DELETED`を追加し、docs/16・docs/17・OpenAPI・frontendの理由の型を洗う |
| R5 | 外部副作用を持つCommand | 「外部(mcp)を先に呼び、成功後にイベントを記録する」を、docs/03-architecture.md 3.10の例外節に明記する(先例は`RevokeIntegrationHandler`のSanctumトークン削除=同一DBであり外部HTTPではない。この変更が初のHandler内HTTP)。トランザクション中のHTTP待ち(最大10秒)を許容と記録 |
| R6 | redirect URIの検証 | `https`のみ。`http`は**ホストが完全一致で`localhost`・`127.0.0.1`・`[::1]`**のときだけ許可。userinfo(`user@`)・フラグメント・ワイルドカード・`\`・パスの`..`・カスタムスキーム(RFC 8252のネイティブアプリ)は**対象外(不可)**。1〜10件、各2048文字以内、重複不可(正規化後)。検証は**backend(FormRequest)とmcp(`ClientRegistrar`)の両方**で同じ規則(規則表をmcp/README.mdとdocs/25に1か所で記載)。編集(`PATCH`)も同じ検証。管理者登録は`MCP_REDIRECT_DOMAINS`(DCRの許可オリジン)を**受けない**。「検証済み」=承認ページで未検証の警告が出ない、の意味 |
| R7 | 機密クライアント | 機密+PKCEのトークン交換(`/oauth/token`にclient_secretとcode_verifier)を受け入れテストに入れる(公開と機密の両方で`AuthorizationFlowTest`相当)。内部APIのルート名は`mcp.oauth.register`にしない(`McpClient::creating`がDCR判定に使うため)。シークレットはPassportのハッシュ保存、平文は作成直後のレスポンスのみ |
| R8 | 認証・露出 | 内部APIは`MCP_ENABLED=false`のとき503(管理操作もできない)。`hash_equals`で比較、不一致は`throttle:30,1`(IP単位)。シークレット・リクエスト本文・client_secretをログ・監査・例外メッセージに出さない(backendの`Http::`の例外はcatchして固定メッセージにする)。`SecretsNotLoggedTest`に追加。mcp監査に操作者は残せず、backendの`stored_events`が正である旨を書く |
| R9 | デプロイ | `setup-mcp-env`の`set_shared_secret`に`MCP_ADMIN_SHARED_SECRET`を追加し、両ファイル一致の検証対象に入れる。`MCP_ADMIN_BASE_URL`は、アプリ(config)側では導出せず、`setup-mcp-env`が backend の .env に `${APP_URL}/mcp` を設定する。アプリ側で未設定のときは「MCPが設定されていません」。**デプロイ前に`setup-mcp-env`を1回実行**。未設定時: mcpの内部APIは404、backendは「MCPが設定されていません」。docs/27に手順 |
| R10 | 削除途中の失敗(孤児) | 削除は冪等: mcpの`DELETE`は存在しないidでも204。backendの`DELETE /admin/oauth-clients/{id}`は204を返し、**mcpに無くてもbackendに連携・認定が残っていれば掃除する**(`DeleteMcpClient`は両方を処理)。一覧には、mcpに無くbackendにだけ連携・認定が残るclient_idを「MCPに存在しません(孤児)」として出し、削除できる(`is_orphan`) |
| R11 | エラーと方針 | 内部API・backend APIとも、エラーは`{message, error_code}`(401・404・422・503)。`PATCH`の存在しないidは404、`DELETE`は204。backendはmcpの422を想定外として一律422に変換(自分のFormRequestで先に弾く)。契約フィクスチャは内部APIの成功(一覧・登録の公開/機密・更新)と401・503を入れる |
| R12 | 一覧と編集の細部 | ページングなし、名前昇順(client_idが同順の決め手)。client_idは完全表示・コピー。DCR由来(`registration_type=dynamic`)は**削除のみ**(編集不可)。同名の登録は許可し、登録ダイアログに警告を出す。編集の影響(redirect URIを変えても発行済みトークンは有効、新しい認可から新URI。名前を変えても既存連携の`client_name`スナップショットは追随しない)をdocsに明記 |
| R13 | 集約 | イベント`mcp_client.registered`・`updated`・`deleted`は、既存の`McpClientTrustAggregate`がclientIdをUUIDとしているなら**同じ集約に足す**(同じUUIDの別集約は`stored_events`のバージョンが衝突するため作らない)。`deleted`後の`trust`・`update`はDomainRuleException。実装前に集約のUUIDの付け方を確認して報告 |
| R14 | OpenAPI・命名 | `api-design`スキルに従う(真偽値は`is_*`、OpenAPI注釈) |

R15 実装での確定: mcp内部APIのエラーは`{message,error_code}`、backendの管理APIは既存の`{message}`+Laravel標準の422(`error_code`なし)。認定の権限不足は422、`mcp_client.manage`不足は403。同じclient_idの再登録は DomainRuleException。契約フィクスチャ(backend↔mcp)は作らず、双方のテストが同じJSONの形を独立に検証する(ドリフトは既知の限界)。UCは docs/25 の UC-I009。

## 3. ドキュメントへの影響
docs/25(UC-I006「管理者がOAuthアプリを登録・保守する」を追加。事前登録の記述を管理画面の手順に直し、CLIは補助とする)、docs/17(`mcp_client.registered`・`updated`・`deleted`)、docs/27(`MCP_ADMIN_SHARED_SECRET`・`MCP_ADMIN_BASE_URL`の設定、運用手順)、`.github/workflows/setup-mcp-env.yml`(シークレット生成・環境変数)、mcp/README.md・CLAUDE.md、権限カタログの参照ドキュメント。

## 4. 受け入れ条件・テスト
- [ ] 管理者(`mcp_client.manage`)が公開クライアントを登録でき、mcpにクライアントが作られ、`mcp_client.registered`が記録される。機密クライアントはシークレットがレスポンスに1回だけ出て、イベント・ログ・一覧に出ない。
- [ ] redirect URIの検証(http非ローカル・ワイルドカード・重複・件数上限は422)。CLIも同じ検証。
- [ ] 「認定アプリにする」でReactor経由で認定される(`mcp_client.trust`が無いと422)。
- [ ] 編集で名前・redirect URIが更新される。種別・シークレットは変更できない。
- [ ] 削除でmcpのトークンとクライアントが消え、backendの連携が`client_deleted`で削除され、認定が解除される。冪等(存在しないIDは404/204の方針を決めて統一)。
- [ ] mcp到達不能・無効・未設定のとき、422で何も記録されない(イベント無し)。タイムアウト。
- [ ] mcp内部APIの認証(シークレット無し・誤りは401。定数時間比較。シークレットを出力しない=`SecretsNotLoggedTest`に追加)。
- [ ] 権限(無い利用者は403)。一覧の認定状態・連携数。
- [ ] 契約フィクスチャ(backend↔mcp: 内部APIのレスポンス)。
- [ ] frontend: 一覧・登録(機密のシークレット1回表示)・編集・削除確認・空・未設定・権限。実画面で確認(管理者・一般社員)。

(2026-12-24 ユーザー指示で運用コマンドは廃止。画面で設定する)
