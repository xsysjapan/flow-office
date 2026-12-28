# 25. API・MCP連携ユースケース

ユーザー本人または組織が、自分のアカウントに紐づくAPI・MCPクライアントを登録できるようにする
(`application_integrations`、docs/16-database-schema.md)。ClaudeなどのAIアプリはMCPサーバーを
経由してこの連携を利用する。

`application_integrations`はAIアプリ・MCPクライアント等がflow-officeを「呼び出す側」の連携
台帳(Sanctumトークンの発行元管理)であり、flow-office自身がfreee/moneyforward等の外部クラウド
APIを「呼び出す側」として使う認可情報(`external_integration_connections`、
docs/33-usecases-attendance-external-api.md)とは別概念・別テーブルである。混同しないこと。

## UC-I001: 個人API・MCP連携を登録する

1. ユーザーが「API・MCP連携」画面を開く
2. 「新しい連携」を選択する
3. 連携種別(`client_type`: `mcp_client` / `api_client` / `ai_application`)を選ぶ
4. 連携名(`client_name`)・利用目的(`purpose`)を入力する
5. 要求する権限スコープ(`integration_scopes`)を選ぶ(下記「個人連携の権限」参照)
6. ユーザー本人が権限を人間が理解できる説明で確認する
   (例: 「この連携は、あなた自身の勤怠の閲覧・下書き作成・申請ができます。他の社員の勤怠には
   アクセスできません。」)
7. サーバーが`$user->createToken($clientName, $scopes)`でSanctumトークンを発行し、
   `application_integrations`に`owner_type=personal`の行を作成する(`personal_access_token_id`
   を記録)
8. 平文トークンを一度だけ返す(OAuth的なクライアントID/シークレットの発行、または単純な
   アクセストークンの発行のいずれでもよいが、本システムでは既存のSanctum基盤を再利用し、
   新しい認可サーバーを追加実装しない)
9. 疎通確認を行い、`application_integration.registered`イベントを記録して有効化する

関連イベント: `application_integration.registered`, `application_integration.scope_granted`
関連テーブル: `application_integrations`, `integration_scopes`

## UC-I002: 個人連携の権限

個人連携(`owner_type=personal`)で許可できるスコープ例:

- `attendance:self:read` / `attendance:self:clock` / `attendance:self:draft` /
  `attendance:self:update` / `attendance:self:validate` / `attendance:self:submit`
- `leave:self:read` / `leave:self:create`(表示名「自分の休暇(有給・特別休暇・代休・振替休日)を申請・取消する」。
  有給・特別休暇・代休・振替休日の申請と取消(有給の取消を含む)に使う。申請後の確認には`leave:self:read`が要る。
  変更セット `20261224-mcp-leave-requests` 決定5)
- `attendance:self:punch_correct`(自分の打刻を訂正・削除する。表示名「自分の打刻を訂正・削除する」。更新系。
  要権限`attendance.update`・要Feature`attendance.entry`(時刻指定の打刻の訂正を含むため)。
  `PUT`・`DELETE /attendance-punches/{id}`に使う。変更セット `20261224-punch-time-specified` 決定9)
- `approvals:self:read`(自分が承認者の申請を閲覧する。参照系。要権限`approval.execute`・要Feature`workflow.requests`。
  承認待ち一覧`GET /workflow-requests/to-approve`と申請詳細`GET /workflow-requests/{id}`に使う)
- `approvals:self:decide`(自分が承認者の申請を承認・差戻し・却下する。**更新系**。承認は取り消せない(原則13)。
  要権限`approval.execute`・要Feature`workflow.requests`。承認・差戻し・却下`POST /workflow-requests/{id}/approve|return|reject`に使う。
  未信頼のOAuth2クライアントには許可できない(更新系の既存規則)。許可画面で「承認は取り消せません」と案内する。
  変更セット `20261224-mcp-approvals` 決定2・4)
- `schedule:self:read`
- `report:self:import`
- `notifications:self:read`(自分の通知を閲覧する。表示名「自分の通知を閲覧する」。参照系で、更新系ではない。
  Feature・Permissionは要求せず全員が許可できる。既存の連携は持たず、許可範囲の変更(本人のみ拡大)で付与する。
  申請・タスクの読み取りは`tasks:self:read`。段階3の`GET /me/overview`の`notifications`ブロックの条件)
- `tasks:self:read`(自分の申請・タスクを閲覧する。表示名「自分の申請・タスクを閲覧する」。自分の申請の状況・承認待ちの件数・
  担当バックオフィスタスクの件数が対象。参照系で、更新系ではない。スコープ自体のFeature・Permissionは要求せず、
  項目ごとの判定はブロック側で行う(段階3)。既存の連携は持たず、許可範囲の変更(本人のみ拡大)で付与する)
- `approver:search`(承認者候補(氏名・所属)を検索する。表示名「承認者候補(氏名・所属)を検索する」。参照系で、更新系ではない。
  `GET /users/search`だけに使える。必須のFeature・Permissionは設けない。個人の勤怠・休暇の閲覧権限は含まない。
  この限定トークン(`*`能力を持たないトークン)では、backendが次を強制する(20261220-approver-search-hardening)。
  `permission=approval.execute`かつ`matches_any_scope=1`に固定し、`permission`・`matches_any_scope`・`ids`の指定は無視する。
  `q`は氏名・部署・役職にだけ一致する(メールアドレスには一致させない)。応答の`UserSearchResource`は`email`のキー自体を含めない。
  フルアクセス(`*`)のトークン(Webのログイン)は従来どおり`q`がメールにも一致し、応答にもemailを含む。
  MCP側(`list_approver_candidates`)もemailを外して返す))

個人連携では、原則として次を禁止する(既存のトークン基盤にability検証を追加することで
実現する。docs/23-usecases-devices.md UC-D002の「重要な考慮事項」と同じ対応が必要)。

- 他人の勤怠閲覧・登録・代理打刻
- 月次締め(月次勤怠の申請の承認は、承認者本人の個人連携から`approve_request`で承認できる。月次の確定の判定はbackend。下記「承認者本人の個人連携による承認」を参照)
- 組織設定変更、端末管理、認証キーの管理者操作

個人トークンの発行(UC-I001)と、許可する操作の拡大(UC-I002の変更)では、発行者本人の権限・Featureを満たさないスコープを含む要求を422にする(項目`scopes`。許可画面`mcp-link-codes`と同じ判定`McpLinkScopePolicy::accessViolations`を使う)。縮小は常に許可する。

管理職であっても、個人トークンへ自動的に部下の閲覧権限を付与しない。管理者権限は別の組織連携
(`owner_type=organization`)または明示的な委任として扱い、個人連携の権限を拡張しない。

### 承認者本人の個人連携による承認(変更セット `20261224-mcp-approvals`)

「承認者権限は個人連携に拡張しない」としていた方針を改定した。**承認者本人**が、連携ごとに
`approvals:self:read`・`approvals:self:decide`を明示的に許可した場合に限り、その連携から承認待ちの確認・
承認・差戻し・却下を行える(許可の範囲=明示的な委任)。

- 承認者でない申請の閲覧・決裁、状態に反する操作(提出済み以外の承認など)、自己承認、対象別の規則は、
  すべてbackendが判定する(連携の権限を理由に緩めない。原則11)。
- 申請詳細(`GET /workflow-requests/{id}`)は、フルアクセス(Web)以外のトークンでは申請者・承認者・共有先のときだけ返す(他は403)。
- 承認は取り消せない(原則13)。連携は`approve`を`ability:approvals:self:decide`で許可するが、AIが勝手に承認しないための
  注意書きと注釈(MCP側の`IsDestructive`)はMCPが行う。
- (以前は、MCPクライアントの信頼の依頼(`subject_type=mcp_client`)だけを連携から承認・差戻し・却下できなかったが、信頼の依頼を廃止したため、この例外は無い。docs/10)
- 一括承認(`bulk-approve`)・承認の履歴(`history`)・代理承認・承認ルートの設定はMCPに出さない。

### 休暇の直接申請が承認必須の会社で拒否されたとき(`approval_required`)

有給・特別休暇・代休・振替休日の直接申請(`POST /{kind}/requests`)が、承認が必要な設定で拒否されるとき、
422の応答に`error_code: "approval_required"`を付ける(`message`は従来どおり)。MCPは文言ではこのコードで判断し、
承認者を指定して`/workflow`の入口で申請し直す(変更セット `20261224-mcp-leave-requests` 決定3)。

### 許可する操作の変更(UC-I002の変更。changesets/20261220-integration-scope-edit)

連携の許可する操作(スコープ)は、登録後にも`PATCH /users/me/integrations/{id}/scopes`で変更できる(本人・管理者)。

- 再発行はしない(トークン文字列は変えない。mcpの保存トークンが無効にならない)。`ChangeIntegrationScopes`→
  `application_integration.scopes_changed`を記録し、同じトランザクションでトークンの`abilities`を更新する。次のリクエストから反映される。
- `profile:self:read`は常に含める(欠落しても422にしない)。既知のスコープ以外・削除済み・無効化中は422(項目`scopes`。無効化中は`integration_disabled`とは別の判定)。差分が無ければ200で何も記録しない。
- **縮小は常に可**(本人・管理者)。**拡大は本人のみ**。管理者が拡大を含む変更(混在含む)を行うと全体を403にする(他人の連携の権限を広げられない)。
- 個人トークンの拡大は列挙値のみ(登録時と同じ)。`mcp_client`の拡大は、追加するスコープだけを検査する(既存の保有分は再検査しない):
  (a) クライアントが要求した範囲(`claim_scopes`)の内であること。旧連携(`claim_scopes`がnull)は拡大できず、再接続を案内する。
  (b) 更新系(`McpLinkScopePolicy::WRITE_SCOPES`)は、編集時点でそのOAuth2クライアントが信頼済みで、ブロック中でないこと(`ApplicationClientTrustPolicy::stateOf`。UC-I005)。信頼を解除した後・ブロック中は更新系の拡大はできないが、縮小はできる。
  (c) Feature・Permissionは所有者について検査する(操作者ではない。`McpLinkScopePolicy::accessViolations`)。
- 判定順は 404(連携なし)→403(他人・管理者の拡大)→422(削除済み・無効化中・未知のスコープ・検査違反)。
- 限定トークン(連携自身)からは呼べない。このルートには`ability:`を付けず、`EnsureFullAccessOrExplicitAbility`で403になる(連携自身が自分の権限を広げられない)。
- 一覧(`GET /users/me/integrations`)の各連携に`scopes`と`allows_write_scopes`(その連携で更新系を拡大できるか。個人トークンは常にtrue)を返す。

### 付与できるスコープだけを表示する(changesets/20261224-hide-ungrantable-scopes)

個人トークンの画面(「連携を始める」の許可する操作、「許可する操作の変更」ダイアログ)は、発行者本人が付与できるスコープだけを表示する。権限・Featureを満たさないスコープは無効化せず表示しない(選べないものを並べない)。

- API: `GET /users/me/integrations/grantable-scopes`(認証必須。通常ログインのトークンから呼ぶ。限定トークンからは403)。応答は `{"data": ["attendance:self:read", ...]}`(スコープキーの配列)。
- 判定はbackendが行う。カタログの全スコープを`McpLinkScopePolicy::accessViolations`で1件ずつ判定し、違反が無いものだけを返す。発行(`POST /users/me/integrations`)と拡大の422と同じ判定なので、一覧に含まれるスコープは発行して422にならない。画面は権限・Featureの規則を持たない。
- 付与済みのスコープは、一覧に無くても変更ダイアログで表示し、外せる(縮小は常に許可)。
- 一覧の取得中・失敗時は、スコープを選べない状態にしてエラーを表示する(全スコープを表示しない)。
- 既存の許可画面(`/mcp-link`)の表示は変えない。過去のデータへの影響は無い(表示だけの変更)。

## UC-I003: 連携を無効化・有効化・削除する

(changeset `20261224-integration-disable-enable-delete`。画面の文言は「無効化」「有効化」「削除」。
内部名(イベント`application_integration.revoked`・状態`revoked`・API `POST …/revoke`)は変えない。下の対応表を参照)

1. 利用者が連携一覧(`GET /users/me/integrations`)から対象を選ぶ(管理者が全社員の連携を一覧して削除する経路は UC-I008。
   管理者による他人の連携の無効化・有効化は対象外)
2. 操作を選ぶ(有効な行は「無効化」「削除」、無効な行は「有効化」「削除」。再発行・許可する操作の変更は有効な行だけ)
3. 再発行の場合は既存トークンを失効させ、新しいトークンを発行し直す(無効化中の連携は拒否する=422)
4. **無効化**(`POST /users/me/integrations/{id}/disable`): 状態を`disabled`にする(`application_integration.disabled`)。
   **トークンは削除しない**。無効な間、その連携のトークンで行う呼び出しは HTTP 403 `{message:'この連携は無効化されています。', error_code:'integration_disabled'}` で拒否する。
   確認ダイアログは出さない(元に戻せる)。成功表示は「〇〇を無効化しました」
5. **有効化**(`POST /users/me/integrations/{id}/enable`): 状態を`active`に戻す(`application_integration.enabled`)。
   同じトークンでそのまま使える(再発行・再接続は不要)。成功表示は「〇〇を有効化しました」
6. **削除**(`POST /users/me/integrations/{id}/revoke`): `active`・`disabled`のどちらからでもできる。
   `$integration->personalAccessToken->delete()`し、`application_integration.revoked`イベントを記録する(`reason`: 本人の削除は`user`、管理者は`admin`)。
   削除は元に戻せない。確認ダイアログを出し、「削除すると元に戻せません。必要なら新しく連携し直してください。」の趣旨を示す
7. **削除した連携は連携一覧から消える**(20261223-hide-revoked-integrations 決定2)。行(`application_integrations`)・
   `status='revoked'`・`revoked_reason`・イベントは残す(Projectorは行を削除しない)。削除した連携は再開できず、再接続は新しい連携として作る。
   一覧は`status='revoked'`の行を返さない。**無効化中(`disabled`)の連携は一覧に返す**(有効化で戻せるため)。
8. **既に削除済みの連携への無効化・有効化は422**。同じ状態への無効化・有効化は冪等(何も記録せず200)。
   無効化・有効化は本人のみ(他人の連携は403)。削除は本人、または権限`integration.manage`を持つ管理者(UC-I008)。
   `administration` Featureだけでは他人の連携を削除できない。

**状態**: `active`(有効)・`disabled`(無効化中)・`revoked`(削除済み)。
遷移: `active`⇄`disabled`(無効化・有効化)、`active`または`disabled`→`revoked`(削除)。`revoked`からは戻らない。

**画面の「削除」=内部の失効**(対応表。決定1)

| 画面・文書の語 | 操作(API) | 内部の状態・イベント | 元に戻せるか |
|---|---|---|---|
| 無効化 | `POST …/disable` | `disabled`・`application_integration.disabled` | 有効化で戻せる |
| 有効化 | `POST …/enable` | `active`・`application_integration.enabled` | (無効化の取り消し) |
| 削除 | `POST …/revoke` | `revoked`・`application_integration.revoked`(`reason`) | 戻せない |

**無効化中の拒否**(決定5): ミドルウェア`EnsureIntegrationEnabled`(`auth:sanctum`・`account.active`の後ろ。認証済みグループ全体)が、
連携トークンで認証されたリクエストの連携が`disabled`のとき403を返す。判定は現在のトークンの`personal_access_tokens.id`が
`status='disabled'`の連携に紐づくかの1クエリで行う。通常のログイン(連携でないトークン)には影響しない。
公開エンドポイント(`POST /integrations/mcp-link/exchange`・`POST /integrations/mcp-link/revoke`)は対象外。
mcpは、この403(`integration_disabled`)では連携を失効させない(`docs/changesets/20261224-integration-disable-enable-delete` 決定6)。

関連イベント: `application_integration.disabled`・`application_integration.enabled`・`application_integration.revoked`(`reason`: 本人の削除は`user`、管理者は`admin`。理由の一覧は docs/17)
関連テーブル: `application_integrations`

### 退職・無効化・mcpの失効との同期(changesets/20261223-integration-revocation-sync)

- **利用者の退職・無効化**: `account_status`が`active`・`leave`以外へ変わったら(`user.profile_updated`・`external_hr.import_applied`)、
  その利用者の`status != 'revoked'`(有効・無効化中)の連携を全て削除(失効)する(同期Reactor `RevokeIntegrationsOnAccountDeactivatedReactor`。
  `reason=account_inactive`。同じトランザクション)。復帰(`active`・`leave`へ戻す)では連携を復活させず、再接続が必要。
- **既存データ**: 導入前に退職・無効化された利用者の残っている連携は、管理画面の運用コマンド
  `integrations:revoke-for-inactive-accounts`(試し実行が既定。`--execute`で実行。冪等。無効化中の連携も対象)で停止する。
- **mcpの失効の通知**: mcpが`TokenRevoker`で連携を失効させたら、backendへ`POST /integrations/mcp-link/revoke`で通知する
  (`X-Mcp-Link-Secret`の共有シークレット。本文 `integration_id`・`reason`(`token_revoked`|`replaced`)・`owner_email`・
  `replaced_by`(`replaced`のとき必須)。`reason`は`mcp_token_revoked`・`replaced`へ写像して保存する)。
  backendは、該当する連携(`mcp_client`・`active`・持ち主のメールが大文字小文字を無視して一致。`replaced`は新しい連携も同じ持ち主の`mcp_client`)
  だけを停止し、該当しない通知(存在しない・失効済み・別の持ち主・メール不一致など)は204で何も変えない。
  1回の呼び出しで`RevokeIntegrationOnMcpNotice`を1つdispatchする。レートリミッタは`mcp-link-revoke`(1分600回。exchangeとは別のバケット)。
  メールはログ・イベントに出さない。
- **mcp側の送信と再送**(mcp/): 通知は利用者の応答を遅らせないよう、レスポンス送出後に送る。接続3秒・全体5秒。2xxで完了、422は再送しない(破棄してreport)。
  それ以外(401・404・429・5xx・タイムアウト・共有シークレット未設定)は`pending_integration_revocations`に残し、`mcp:retry-revocation-notices`(5分ごと)が再送する。
  バックオフは5分から最大60分、初回を含めて12回で破棄する。失効そのものは通知の成否に関係なく成立する(mcpの連携の削除と再接続の要求は変わらない)。
  既知の限界: 通知の欠落、リフレッシュトークンの自然失効、`PruneClients`・`cascadeOnDelete`で行が消えた場合は、backendの連携が`active`のまま残りうる(連携一覧から停止・再接続)。
- **再接続**: mcpが再接続で新しい連携を受け取ったとき、同じ(利用者, クライアント)の旧連携の`integration_id`が新しいIDと異なれば、旧連携を`replaced`の通知で停止する(同一の持ち主の`mcp_client`だけ)。mcpは`replace_integration_id`を`exchange`に送らない(通知で置き換える)。
- **利用者への表示**: 廃止(20261223-hide-revoked-integrations)。停止した連携は一覧から消えるため、行にしか出ない失効理由の案内は作らない。`revoked_reason`は画面では使わず、監査・運用に使う(`mcp_token_revoked`の利用者への案内は、AIアプリ側の接続エラーと再接続の導線で行う)。

## UC-I004: AIクライアント(Claude・ChatGPT・Muse等)からSSO承認でMCP連携する

社員が個人連携トークンを自分で発行・貼り付けせず、AIサービスの「接続」操作とflow-officeのSSOログイン・
許可画面だけでMCP連携(`client_type=mcp_client`)を成立させる。手動のUC-I001〜I003(自作アプリ用の
個人トークン発行)は維持し、同じ`application_integrations`台帳に並べて管理する。

1. 社員がAIサービスでflow-officeコネクターの「接続」を選ぶ(管理者が事前に組織へ登録済み。下記「接続手順」)
2. AIサービスが`mcp/`の標準`/oauth/authorize`(認可コード+PKCE S256)へ誘導する
3. 未ログインの`mcp/`は、署名付きリクエストを付けてフロントエンドの許可画面`/mcp-link`へリダイレクトする
4. 未ログインならEntra IDのSSOログイン(UC-001)を行い、許可画面に戻る
5. 許可画面にクライアント名・信頼済み/未信頼(根拠・信頼した人・日時)・リダイレクトURL・許可する操作(スコープ。「すべて選択」可)を表示し、
   社員が選択して「許可する」(または「キャンセル」)。未信頼のOAuth2クライアントは参照系のみ選べる。ブロック中は許可できない
6. backendが連携を登録する(`RegisterIntegration`。イベント`application_integration.registered`、操作経路`mcp`)。
   Sanctum個人トークンを発行し、ワンタイムコード(有効2分・1回限り)とともに`mcp/`へ返す。平文トークンは
   ブラウザを経由せず、`mcp/`がサーバー間でコードを交換して受け取る
7. `mcp/`がPassportの認可コードを発行してAIサービスへ戻す。以後、AIサービスはMCPを呼ぶたびに
   `mcp/`発行のOAuthアクセストークンで認可され、`mcp/`が紐付けたbackend個人トークンでAPIを呼ぶ

同意は毎回この画面で取得する(同意の使い回しはしない)。停止はUC-I003(「API・MCP連携」画面)で行う。
同じクライアントへ再接続しても旧連携は自動では停止されない(「API・MCP連携」画面の停止で整理する。既知の制約)。コード交換されなかった連携は
`integrations:prune-unlinked-mcp`(1分ごと)が停止する。

関連イベント: `application_integration.registered`(操作経路`mcp`)、`application_integration.revoked`
関連テーブル: `application_integrations`、`mcp_link_codes`(認証手続きの保持領域。許可の判断は上記イベントが正)

## UC-I005: OAuth2クライアントの信頼・自動信頼ルール・ブロック

(変更セット `20261227-oauth-client-trust`。旧「MCPクライアントの認定」(`20261220-trusted-mcp-clients`)と「接続先の認定」(`20261227-trusted-destination`)を置き換えた。
旧語「認定」「検証済み」「接続先」は使わない。用語は docs/35 の用語表。)

### 用語

- **OAuth2クライアント**: `client_id`を持つ登録情報。「クライアント」はこの意味だけに使う。AIアプリ(Claude・ChatGPT・Muse)は「AIアプリ」、利用者との結び付きは「連携」と書く。
- **信頼**: OAuth2クライアントの状態(信頼済み/未信頼)。信頼済みなら、許可のとき更新系のスコープを選べる。信頼の単位は`client_id`で、状態は`oauth_client_states`が持つ(docs/16)。
- **自動信頼ルール**: リダイレクトURL(完全一致)ごとに1つ持つ初期設定。「そのURLで新しく登録されたOAuth2クライアントを、最初から信頼済みにするか(初期の信頼)」と「初期のリフレッシュトークンの更新方式」を決める。
- **ブロック**: OAuth2クライアントの状態(通常/ブロック中)。信頼とは別の軸で、管理者だけが設定する。
- **リフレッシュトークンの更新方式**: リフレッシュトークンを「毎回更新」(`rotate`)/「固定」(`reuse`)。
- **無効化**(1つの連携の一時停止。UC-I003)・**削除**(OAuth2クライアントの登録を消し、連携を失効させる。UC-I009)は、ブロックとは別の操作。

### 誰が何を変更できるか

| 操作 | 誰が |
|---|---|
| OAuth2クライアントの信頼・信頼解除 | ログイン済みの全ユーザー(権限は要らない。自分が関わるOAuth2クライアントに限る) |
| OAuth2クライアントのリフレッシュトークンの更新方式の変更 | ログイン済みの全ユーザー(同上) |
| OAuth2クライアントのブロック・ブロック解除 | 管理者のみ(権限`oauth_client.trust`。表示名「自動信頼ルールとブロックの管理」) |
| 自動信頼ルールの登録・初期設定の変更・削除 | 管理者のみ(`oauth_client.trust`。自動作成はシステムが行い、権限は要らない) |

- 「自分が関わる」とは、(i)許可画面の署名付き`request`(許可リクエストの`client_id`・名前・URLを含む。ボディで`client_id`を受けない)、または(ii)自分の失効していない連携の`client_id`。
  無関係な・存在しない`client_id`は404。信頼・信頼解除・リフレッシュトークンの変更のAPIには`throttle:10,1`を付ける。管理者(`oauth_client.manage`)は、管理画面から全てのOAuth2クライアントを操作できる。
- 一般ユーザーが信頼を変えられるのは、ユーザーの指示による(外部の主要サービスは管理者のみにすることが多い)。誰でも信頼すると、全員の許可画面で更新系のスコープが選べる。
  「固定」はRFC 9700・MCP仕様の例外である。緩和として、変更した人・日時・根拠を画面と監査ログに残す。

### 自動信頼ルール(初回の登録のときだけ評価する)

- ルールは、OAuth2クライアントが**初めて記録されたとき**に1回だけ評価し、結果(信頼済み/未信頼・根拠・初期のリフレッシュトークンの更新方式)をOAuth2クライアントの状態(`oauth_client.recorded`)として記録する。
  ルールの登録・変更・削除は、すでに記録されたOAuth2クライアントに影響しない。後からの信頼の変更は、人が行う。
- ルールの条件は**リダイレクトURLの完全一致だけ**(スキーム・ホストは小文字化、パス・ポート・末尾のスラッシュはそのまま。クエリ・フラグメント・ワイルドカードは不可。https のみ。localhost・127.0.0.1 の http は可。2048字以内。規則は`OAuthRedirectUrl`)。
  1URL=1ルール。OAuth2クライアントのリダイレクトURLが複数あるときは、**全てのURL**に、初期の信頼が「信頼済み」のルールがあるときだけ信頼済み(根拠`rule`)になる。ルールが無い・一部のURLが未信頼のルールなら未信頼(根拠`none`)。
  初期のリフレッシュトークンの更新方式も、全てのURLのルールが「固定」のときだけ「固定」で、それ以外は「毎回更新」。
- **事前登録のOAuth2クライアント**(mcpの署名クレーム`verified`=DCRでない。管理画面の登録のほか、CLI `mcp:register-client`で作るClaude・ChatGPTなどを含む)は、初回の記録のとき、ルールに関係なく信頼済み(根拠`pre_registered`)で作る(従来の「検証済み」の挙動)。
  管理者が管理画面から登録したOAuth2クライアントは、登録のイベントで記録する(根拠`admin_registered`。登録フォームの「信頼済みにする」は既定オン)。
- **新しいリダイレクトURLを初めて認識すると、未信頼(初期の信頼=未信頼・リフレッシュトークンの更新方式=毎回更新)のルールが自動で作られる**(source=`auto`。名前はそのOAuth2クライアントが名乗った名前(自己申告))。
  管理者は、自動で作られたルールを見て、初期の信頼を「信頼済み」に変えるだけでよい。変えた後、そのURLで新しく登録されるOAuth2クライアントは、信頼済みで作られる(最初に作られたOAuth2クライアントは未信頼のままで、一般ユーザーが個別に信頼する)。
  管理者はルールを直接登録することもできる(source=`admin`)。すでにあるURL(自動作成を含む)を指定すると422(「一覧で初期設定を変えてください」)。
- **「初回の登録」はいつか**: DCRはmcpのDBにだけ記録され、backendはDCRの登録を知らない。backendがOAuth2クライアントを初めて知るのは、署名付きの許可リクエスト(`client_id`・`redirect_uris`クレーム)を受け取るとき(最初のMCP連携の許可)。
  許可画面の表示は、記録の有無にかかわらず同じ判定(`AutoTrustRulePolicy::initialStateFor`。未記録のクライアントは「ルールに合えば信頼済み」という予測)を使い(GETでは書き込まない)、
  連携を許可した同じトランザクションで、同期Reactor `RecordOAuthClientOnIntegrationRegistered`(`application_integration.registered`を購読)が`RecordOAuthClient`を発行して記録する。
  続けて、同期Reactor `EnsureAutoTrustRulesOnOAuthClientRecorded`(`oauth_client.recorded`・`oauth_client.registered`を購読)が、URLごとの未信頼のルールを自動作成する(1回の許可=1Command+連鎖で1トランザクション。冪等)。
  DCRしたがまだ許可されていないOAuth2クライアントは、管理画面に「未接続。自動信頼ルールに一致します/しません」と表示する(記録がまだ無いことを隠さない)。
- 判定は`ApplicationClientTrustPolicy::stateOf(clientId, redirectUris)`の1か所: 記録済みならその状態、未記録なら自動信頼ルールの評価結果(予測。`recorded=false`)。
  許可画面の表示・許可(`McpLinkScopePolicy`)・許可する操作の拡大(`IntegrationScopeChangePolicy`)・管理画面の「信頼」列は、すべてこの関数だけを使う。mcpの署名`verified`・旧client_id認定・旧接続先の認定は判定に使わない。

### 信頼・信頼解除

- 許可画面(`/mcp-link`)に、リダイレクトURL・名乗っている名前・信頼の状態(根拠・信頼した人・日時)を出す。未信頼なら「このOAuth2クライアントを信頼する」(確認ダイアログ:「この設定は、このOAuth2クライアントを使う全員に適用されます」)。
  信頼しても、許可画面は毎回出る(同意の使い回しはしない)。本人の権限の範囲で選ぶ検証(`McpLinkScopePolicy`)は緩めない。
- 「API・MCP連携」画面(UC-I007)のMCP連携の行にも、OAuth2クライアントの信頼・ブロックの状態とリフレッシュトークンの更新方式を出し、「信頼を変える」「リフレッシュトークンの更新方式を変える」を選べる。
- 信頼解除(`DELETE`)後の新しい許可は未信頼(参照系のみ)になる。解除しても既存の連携は自動では止まらない(「API・MCP連携」画面で停止する。既知の制約)。
- 未記録のOAuth2クライアントを信頼するときは、`oauth_client.recorded`を先に作る(記録と信頼を1回のCommandで行う。名前・URLは署名クレームか連携から取る)。
  同じ`client_id`への同時の要求で一意制約違反が起きたら、集約を再取得して「記録済み・同じ状態なら何もしない」へ進む(許可全体を500で巻き戻さない)。
- 削除済みのOAuth2クライアントへの記録・信頼は、許可を422にする。

### ブロック(信頼とは別の状態)

管理者だけが、OAuth2クライアントを「ブロック中」にできる。信頼の状態にかかわらず止める。無効化・削除とは別の状態で、連携の無効化と同じ作り(トークンは失効させず、解除で即時に戻る)。

- 新しい許可: 許可画面は「このOAuth2クライアントはブロックされています」と表示し、許可を422(`error_code=client_blocked`)で拒否する。
- すでにある連携: トークンは残り、更新(リフレッシュ)はできるが、API・MCPの呼び出しは403(`error_code=client_blocked`。「このOAuth2クライアントはブロックされています。管理者に確認してください。」)で止める
  (`EnsureIntegrationEnabled`が、連携の無効化の判定と同じ位置で、`oauth_client_states`を`client_id`(主キー)で引く1クエリで判定する。`client_blocked`と`integration_disabled`が両方あるときは`client_blocked`を優先)。
  mcpは`client_blocked`を`integration_disabled`と同じ扱い(トークンを失効させず、専用の文言)にする。
- ブロック中のリフレッシュでも、リフレッシュトークンの更新方式は変わらない。403(`client_blocked`・`integration_disabled`)の本文にも、`/access/me`の200と同じ`refresh_token_policy`(`rotate`|`reuse`|null)を載せ、mcpはこれで更新方式(毎回更新か固定か)を決める(読めなければ毎回更新してしまい、解除後に古いリフレッシュトークンが失効するため)。
- ブロックを解除すると、再接続なしで元に戻る。

| 操作 | 対象 | 誰が | 戻せるか |
|---|---|---|---|
| 無効化(UC-I003) | 1つの連携 | 本人 | 有効化で戻る |
| ブロック | OAuth2クライアント(そのクライアントの全連携) | 管理者のみ | 解除で戻る |
| 削除(UC-I009) | OAuth2クライアントの登録そのもの(連携を失効) | 管理者(`oauth_client.manage`) | 戻せない |

**ブロックの限界(画面にも明記する)**: ブロックは`client_id`単位である。Museのように接続のたびに新しい`client_id`ができる(DCR)AIアプリは、同じリダイレクトURLの自動信頼ルールが「信頼済み」だと、
新しい`client_id`が信頼済み・ブロックなしで作られる。既存のブロックは新しい`client_id`へ自動では引き継がれない。そのURLを止める手段は次のとおり。
1. **自動信頼ルールの削除**(または初期の信頼を「未信頼」に変える): 以後、そのURLで新しく登録されるOAuth2クライアントは未信頼になる(削除すると、次に認識したとき未信頼のルールが自動作成される)。
2. 初期の信頼で信頼済みになっていたOAuth2クライアントを、**信頼解除で未信頼に戻す**。
3. 新しい`client_id`を個別にブロックする。
`client_id`が不明の連携(旧い連携)は、ブロックできない。

### リフレッシュトークンの更新方式(リフレッシュトークン。例外)

公開クライアント(DCR・`none`)は、リフレッシュトークンを毎回更新するのが規格(RFC 9700 §4.14.2・OAuth 2.1 §4.3.1)。OAuth2クライアントごとに「**リフレッシュトークンを固定**」(`reuse`)にすると、そのクライアントの連携は、固定の更新になる。
規格から外れる例外であり、ユーザーが承知した上で設定する。

- 値はOAuth2クライアントごとに持つ(`oauth_client_states.refresh_token_policy`)。初期値は、記録のときに評価した自動信頼ルールの初期のリフレッシュトークンの更新方式。ルールのあとからの変更は、すでにあるOAuth2クライアントに影響しない。
  ログイン済みなら誰でも変更できる(`PATCH /oauth-clients/{clientId}/refresh-policy`)。管理者の登録フォームの値の既定は、自動信頼ルールの評価。
- 機密クライアントは、この値にかかわらず従来どおり常に固定(「API・MCP連携」画面は「固定(機密)」と表示)。
- 導出は毎回。`RefreshTokenPolicyResolver`が、連携の`client_id`のOAuth2クライアントの値(記録なしは`rotate`)を返し、`/access/me`の`refresh_token_policy`(`rotate`・`reuse`・MCP連携でなければ・`client_id`が不明なら`null`)を、mcpが更新のたびに確認する。
  設定の変更は、次の更新から効く(連携の行には保存しない)。
- `reuse`の更新でも、バックエンドの確認(連携の有効・権限・ブロック)・スコープの上限・期限切れ・失効の拒否は変わらない。
  固定の更新は、新しいアクセストークンを発行し、同じリフレッシュトークンを返す。旧アクセストークンは期限まで有効、有効期限は延ばさない、再利用の検知は行わない。
- リスク: リフレッシュトークンが漏れると、30日間(発行時から)、検知されずに使われうる。アプリが新しいリフレッシュトークンを保存しない場合にだけ使う。
- 戻し方: 「リフレッシュトークンの更新方式を変える」で「毎回更新」に戻す(次の更新から毎回更新になる)。既存の連携は止まらない。

### 画面

- **一般ユーザー**: 許可画面(`/mcp-link`)と「API・MCP連携」(`MyIntegrationsPage`)。上記のとおり。
- **管理者**: 管理メニューの「OAuth2クライアント」画面(UC-I009)に2つのタブ。「OAuth2クライアント」(名前・登録(自動(DCR)/管理者)・種別・リダイレクトURL・信頼・状態(通常/ブロック中)・リフレッシュトークン・操作)と、
  「自動信頼ルール」(リダイレクトURL・初期の信頼・初期のリフレッシュトークンの更新方式・登録・クライアント数・操作)。ブロック・ルールの操作は`oauth_client.trust`を持つ人にだけ出す(`oauth_client.manage`だけの人は閲覧のみ)。
  (管理者向けの「AI連携の設定」画面は廃止した(2026-12-28)。接続用URLは社員向けの「API・MCP連携」に残る。)
  ルールのタブには注記を出す:「ルールは、OAuth2クライアントが初めて登録されたときだけ使われます。ルールを変えても、すでに登録されたOAuth2クライアントの信頼は変わりません。新しいリダイレクトURLは、未信頼のルールが自動で作られます。」

### Museの設定例(本番。デプロイ後の手順は docs/27 の節)

1. Museを接続する(初めての接続で、リダイレクトURL `https://agent.meta.ai/api/hatch/oauth/callback` の未信頼のルールが自動で作られる。最初に作られたOAuth2クライアントは未信頼)。
2. 管理画面「OAuth2クライアント」→「自動信頼ルール」で、そのルールの初期の信頼を「信頼済み」、初期のリフレッシュトークンの更新方式を「固定」に変える。
3. Museを再接続する。新しく登録されたOAuth2クライアントが、信頼済み・固定で作られる。最初のOAuth2クライアントは、一般ユーザーまたは管理者が個別に信頼する。
4. `oauth_refresh_attempts`で、同じ`token_ref`の更新が`presented_state=active`・`new_token_ref=null`で続くことを確認する。

### API

(`McpLinkController`・`OAuthClientTrustController`・`OAuthClientBlockController`・`OAuthAutoTrustRuleController`・`OAuthClientController`)

ログイン済みの全ユーザー(自分が関わるOAuth2クライアントに限る。404・`throttle:10,1`):
- `POST /oauth-clients/{clientId}/trust`・`DELETE /oauth-clients/{clientId}/trust`(信頼・信頼解除。本文は`{request: <JWT>}`を任意で受ける。同じ状態なら何もせず200。応答は`data`=OAuth2クライアントの状態)
- `PATCH /oauth-clients/{clientId}/refresh-policy`(本文`{refresh_token_policy: rotate|reuse, request?}`。同じ値なら何もせず200)
- `GET /users/me/integrations/mcp-link-requests`(許可画面の表示)の応答に`redirect_uris`・`client_state`(`recorded`・`trusted`・`trust_basis`・`rule_snapshots`・`blocked`・`refresh_token_policy`・`is_confidential`・信頼した人・日時など)・`is_client_trusted`・`is_client_blocked`を含む。
- `GET /users/me/integrations`(自分の連携一覧)の各連携に、MCP連携のOAuth2クライアントの状態`oauth_client`(個人トークン・`client_id`が無い連携はnull)と`allows_write_scopes`を含む。

管理者(権限`oauth_client.trust`(global)。ルートは`/admin`配下):
- `POST /admin/oauth-clients/{clientId}/block`・`DELETE /admin/oauth-clients/{clientId}/block`(ブロック・ブロック解除。本文`{note?}`)
- `GET /admin/oauth-auto-trust-rules`(一覧。権限`oauth_client.manage`。`rule_id`・`redirect_url`・`label`・`initial_trusted`・`initial_refresh_token_policy`・`source`・`created_by_user_name`・`created_at`・`client_count`・`first_client`(自動作成のきっかけのクライアント`{client_id, name, registered_via(admin/pre_registered/dcr)}`。管理者の登録・移行のルール、記録が見つからないクライアントはnull。POST/PATCHの応答も同じ形))
- `POST /admin/oauth-auto-trust-rules`(登録。`redirect_url`・`label`・`initial_trusted`(既定true)・`initial_refresh_token_policy`(既定`rotate`)。すでにあるURLは422)・`PATCH /admin/oauth-auto-trust-rules/{ruleId}`(初期設定の変更)・`DELETE /admin/oauth-auto-trust-rules/{ruleId}`
- `GET /admin/oauth-clients`(UC-I009)の各行に`client_state`(信頼・ブロック・根拠・リフレッシュトークン・信頼の変更者・日時・未接続のときの`rule_match`)を含む。

廃止したAPI: `POST /users/me/integrations/mcp-link-requests/certify`・`…/certification-requests`・`GET /admin/mcp-clients/certified`・`POST /admin/mcp-clients/{clientId}/uncertify`・`/admin/mcp-destinations`(信頼の依頼・接続先の認定を廃止)。

関連イベント: `oauth_client.recorded`・`registered`・`updated`・`deleted`・`trusted`・`untrusted`・`blocked`・`unblocked`・`refresh_policy_changed`、`oauth_auto_trust_rule.registered`・`initial_state_changed`・`deleted`(docs/17。旧→新の対応表も同所)
関連テーブル: `oauth_client_states`(OAuth2クライアントの状態)、`oauth_auto_trust_rules`(自動信頼ルール)。いずれも正は上記イベント(docs/16)
関連権限: `oauth_client.trust`(全社。表示名「自動信頼ルールとブロックの管理」。管理者ロールに付与。既存環境は`access-control:grant-oauth-client-trust-permission`(Command `GrantOAuthClientTrustPermissionCommand`)で付与する。権限キーの改名は、IDを保つmigrationで行う(イベントには権限の整数IDが記録され、キーは参照マスタ`permissions`だけが持つ))。信頼・信頼解除・リフレッシュトークンの更新方式の変更に権限は要らない

## UC-I007: 連携の許可する操作を変更する(画面「API・MCP連携」)

1. 「API・MCP連携」の行メニューから「許可する操作を変更」を選ぶ(管理者が全社員の連携を一覧する画面は UC-I008。許可する操作の変更は本人のみ)
2. 許可画面と同じチェックボックス群を表示する。必須の`profile:self:read`は固定。`allows_write_scopes=false`の更新系は「このOAuth2クライアントは信頼されていないため選べません」。MCP連携の行には、OAuth2クライアントの信頼・ブロックの状態とリフレッシュトークンの更新方式を出し、行メニューの「信頼を変える」「リフレッシュトークンの更新方式を変える」で変更できる(UC-I005)
3. 保存で`PATCH /users/me/integrations/{id}/scopes`を呼び、一覧を再取得する
4. 注記: 「変更はすぐ反映されます。AIアプリ側の表示には再接続が必要な場合があります。」

**権限の二重防御**: トークンの`abilities`は入口の粗い制限であり、権限そのものではない。`feature.route`・`permission`は毎リクエストで所有者の実効Feature・Permissionを再判定するため、abilityを広げても権限を超えられない(両方を満たす必要がある)。逆に、abilityを縮小すれば即座にその操作は拒否される。

**原則1の扱い**: Sanctumトークンは認証情報(外部作用)で、イベント再生で再現する派生物ではない(Registered・Reissuedと同じ扱い)。`integration_scopes`(Projection)とトークンの`abilities`は、補正・作り直しで乖離しうる。本変更では両者を揃える運用コマンドは作らない(対象外)。

## UC-I008: 管理者が全社員の連携を一覧して削除する

(changeset `20261224-admin-integration-delete`。管理者ができるのは削除だけ。無効化・有効化・再発行・許可する操作の変更は管理者の画面に出さない)

1. 管理者は `GET /integrations`(権限`integration.manage`(global)・`administration` Feature。通常ログインのトークンだけ。ability限定トークンは403)で、全社員の`active`・`disabled`の連携を一覧する。`revoked`は返さない。
2. 各行は本人用の連携の項目(`ApplicationIntegrationResource`)に、所有者`owner`(`id`・`name`・`employee_number`。所有者が社員でなければ`null`)を加える。
   管理者一覧では`allows_write_scopes`を付けない。
3. 絞り込み: `q`(所有者の氏名・社員番号・連携名の部分一致)・`client_type`・`status`(`active`/`disabled`)。ページングは`GET /devices`と同じ(20件ごと。応答は`data`・`links`・`meta`)。
4. 並び: 最終利用の新しい順(未利用は最後)、同順は接続日の新しい順。最終利用は連携トークンの`last_used_at`が正。
5. 削除(`DELETE /integrations/{integration}`): 1回の呼び出し=1つの`RevokeIntegration`。理由は常に`admin`。有効・無効化中のどちらからでも可。
   連携トークンを削除し、`application_integration.revoked`(`reason`=`admin`・`revokedByUserId`=管理者)を記録する。応答は204。
   削除済みへの再実行は冪等(イベントを増やさず204)。
6. 削除した連携は所有者の「API・MCP連携」一覧から消える(UC-I003 の決定7)。所有者への通知は作らない。
   AIアプリ側はトークンが削除済みのため401になる。
7. 本人用の削除(`POST /users/me/integrations/{id}/revoke`)で他人の連携を削除できるのは、`integration.manage`を持つ通常ログインのトークンの管理者だけ。
   `administration` Featureだけでは削除できない(旧来の管理者許可は置き換えた)。本人の削除は従来どおり(理由`user`)。
   再発行(`reissue`)と許可する操作の変更(`scopes`)の管理者許可は変更せず、従来どおり`administration`で判定する。
8. 権限: `integration.manage`(連携管理。global)は管理者ロールに付与する。新規環境は`AccessControlSeeder`がカタログの全権限を管理者ロールへ付与する。
   既存環境の管理者ロールへの付与は運用上の作業が必要(未作成。`device.manage`と同じ扱い)。

関連イベント: `application_integration.revoked`(新しいイベントは追加しない。理由の一覧は docs/17)
関連テーブル: `application_integrations`(所有者は`owner_user_id`で`users`を参照)、`personal_access_tokens`(最終利用の並べ替え)
関連権限: `integration.manage`(全社。管理者ロールに付与)

## UC-I009: 管理者がOAuth2クライアントを登録・変更・削除する(画面「OAuth2クライアント」)

(変更セット `20261224-admin-oauth-client-management`。画面の名前は、`20261227-oauth-client-trust`で「OAuthアプリ」から「OAuth2クライアント」に改めた。
信頼・ブロック・自動信頼ルールの操作は、この画面の「OAuth2クライアント」タブと「自動信頼ルール」タブで行う(UC-I005))

1. 管理者は `GET /admin/oauth-clients`(権限`oauth_client.manage`(global)・`administration` Feature)で、OAuth2クライアント(MCPクライアント)の一覧を見る。
   項目: client_id・name・redirect_uris・is_confidential・registration_type(`pre_registered`=管理画面・CLIで登録 / `dynamic`=DCR)・
   client_state(信頼・ブロック・根拠・リフレッシュトークンの更新方式・信頼の変更者/日時・未接続のときの`rule_match`。UC-I005)・integration_count(有効・無効化中の連携の件数)・created_at・is_orphan。名前昇順。ページングなし。
   クライアントの正はmcp側(Passport)で、backendはmcpの内部管理API(`GET /internal/clients`)の結果に信頼などの状態(`oauth_client_states`)と連携数を付けて返す。
2. 登録(`POST /admin/oauth-clients`): 名前(1〜255文字)・redirect URI(1〜10件)・種別(`is_confidential`。既定は公開=PKCE・シークレット無し。機密は
   シークレットを発行する)・「信頼済みにする」(`is_trusted`。既定オン)・リフレッシュトークンの更新方式(`refresh_token_policy`。省略時は自動信頼ルールの評価)。
   backendは検証のあと、mcpの内部APIで登録し(client_idが発番される)、成功後に`oauth_client.registered`を記録する。
   `is_trusted`は`oauth_client.registered`の`trusted`として記録する(根拠`admin_registered`)。信頼のために追加の権限は要らない。
   応答は201で、`client_id`と(機密のとき)`client_secret`を返す。**`client_secret`は登録の応答にこの1回だけ**(再表示不可。再発行は対象外)。
3. 変更(`PATCH /admin/oauth-clients/{clientId}`): 名前とredirect URIだけ変えられる(種別・シークレットは変えられない)。
   DCR由来(`dynamic`)のアプリは編集できない(422)。存在しなければ404。mcpのPATCHの成功後に`oauth_client.updated`を記録する。
4. 削除(`DELETE /admin/oauth-clients/{clientId}`): mcpの内部APIで削除し(トークン・クライアントを削除)、成功後に`oauth_client.deleted`を記録する。
   同じ連鎖で、そのclient_idの有効・無効化中の連携を理由`client_deleted`で削除し(トークンも削除)、OAuth2クライアントの状態の行も消える。
   削除は`oauth_client.manage`だけで行える(`oauth_client.trust`は要らない)。冪等(存在しなくても204)。
   mcpに無くても、backendに連携・OAuth2クライアントの状態が残っていれば掃除する(一覧では`is_orphan`=true で出る)。
5. 検証(登録・変更で同じ規則。mcpも同じ規則で検査する): `https`のURLのみ。`http`はホストが完全一致で`localhost`・`127.0.0.1`・`[::1]`のときだけ許可。
   userinfo(`user@`)・フラグメント・ワイルドカード(`*`)・`\`・パスの`..`・カスタムスキーム(ネイティブアプリ)は不可。
   1件2048文字以内、1〜10件、正規化後(スキーム・ホストを小文字にした値)の重複は不可。許可オリジンによる制限はない(DCRも同じ。2026-12-28に廃止)。
   同じ名前の登録は許可し、登録ダイアログで警告する。管理画面で登録したOAuth2クライアントは、既定で信頼済みで作られる(登録フォームの「信頼済みにする」をオフにすると未信頼)。
6. 権限: 一覧・登録・変更・削除は`oauth_client.manage`(global)が必要(`administration`だけでは403)。能力限定トークンは403。
   登録で「信頼済みにする」を選ぶのに、追加の権限は要らない。
7. mcpの未設定・無効・到達不能・タイムアウト・非2xxは、422 `OAuthアプリの管理サーバー(MCP)に接続できませんでした。`(操作は未完了。何も記録しない)。
   未設定は422「MCPが設定されていません」(docs/27)。

既知の限界(docs/03-architecture.md 3.10「外部副作用を持つCommand」):
- mcpの成功後に`oauth_client.registered`の記録が失敗したら、mcpの登録を取り消す補償をbest effortで試みる。補償も失敗したら、
  mcpの一覧に残るので、管理画面の一覧で確認して削除する(このとき一覧には連携・OAuth2クライアントの状態が無いので孤児にはならない)。
- mcpの削除の成功後に記録が失敗したら、mcpには無いがbackendに連携・OAuth2クライアントの状態が残る(孤児)。一覧に`is_orphan`で出るので、削除で掃除する。
- 既存の連携の`client_name`は、登録時点の値で、名前の変更に追随しない(OAuth2クライアントの状態の名前は`oauth_client.updated`で変わる)。
  redirect URIを変えても発行済みのトークンは有効で、新しい認可から新しいURIを使う。
- 同じ名前のアプリは登録できる(client_idで区別する)。

関連イベント: `oauth_client.registered`・`oauth_client.updated`・`oauth_client.deleted`(docs/17。旧`mcp_client.*`の改名)、`application_integration.revoked`(理由`client_deleted`)
関連権限: `oauth_client.manage`(OAuth2クライアントの管理。全社)、`oauth_client.trust`(自動信頼ルールとブロックの管理。UC-I005。この画面の登録・削除には要らない)

## アプリ・MCP連携管理画面(UI)

- 社員向け「API・MCP連携」(`/integrations`。AIだけでなくAPI利用もセルフサービスで許すため名称・個人トークン発行機能を維持): 「連携を始める」で入口(Claude / ChatGPT / Muse / 自分で作ったアプリ・個人トークン)を選ぶと、対応する手順ウィザードを表示する。下段の「連携中のアプリ」に連携一覧(接続日・最終利用・状態・行内で停止・再発行)
- 管理者向けの「AI連携の設定」(`/admin/ai-connect`)は**廃止した**(2026-12-28。DCRを常に有効にしたため、管理者の組織への事前登録の案内が不要になった。接続用URLは上の社員向け「API・MCP連携」に残る)
- 権限確認(人間が理解できる説明で表示)、監査履歴
- 経緯: `docs/changesets/20261220-ai-connect-ui/spec.md`(画面は廃止済み)

## MCPサーバーの責務

MCPサーバー(本リポジトリの `mcp/`)は、ClaudeなどのAIアプリへ勤怠操作用ツールを提供する
**backend/とは別のLaravelアプリ(別のcomposer.json・別のDB)**であり、本リポジトリ
(backend/)の勤怠管理APIを、UC-I001で発行した個人連携のアクセストークンを使って呼び出す
だけの立場とする。backend/のDBには一切アクセスしない。**MCPサーバー内に勤怠計算ロジック
を重複実装しない**(docs/03-architecture.md 3.5/3.7)。

エンドポイントは `/mcp`(MCPのJSON-RPC 2.0、Streamable HTTP。実装は`laravel/mcp`)。ClaudeなどのMCPクライアント
との認可は、mcp/に置いたLaravel Passport(`league/oauth2-server`)の標準OAuth2エンドポイント
(`/oauth/authorize`・`/oauth/token`・`/.well-known/*`。DCR(RFC 7591)を常に有効にし、事前登録クライアントも併用できる)で行い、
backend/に新しい認可サーバーを追加することはしない(backendはSanctumのbearerトークン方式のAPI専用で、
ブラウザセッションを持たないため)。ユーザーの識別はUC-I004のSSO承認で行う(backend/は引き続き
Sanctumの個人アクセストークンのみを持つ)。人間の識別・backendトークンとの紐付けは、
mcp/が独自に持つ`mcp_users`/`mcp_user_backend_tokens`(mcp/のDB。backendのDBとは別)で
管理する。詳細は `mcp/README.md` を参照。

### MCPサーバーが担当する処理

- MCPクライアント(Claude等)との接続、Dynamic Client Registration、OAuth2認可(認可コード
  +PKCE)・アクセストークン発行/検証、スコープ確認
- MCPツール定義、入力値の基本バリデーション
- 勤怠管理API(本リポジトリのbackend API)の呼び出し(backendの個人連携Sanctumトークンを
  Bearerとして使う)
- APIレスポンスのAI向け整形、監査用クライアント情報の付加、エラーの説明可能な形式への変換

### MCPサーバーが担当しない処理(すべて勤怠管理API側で行う)

- 労働時間計算、深夜時間計算、休日判定、休暇残高計算
- 勤怠締め判定、承認ルール、勤怠整合性の最終決定

### MCP認可

MCPサーバー(mcp/)はClaudeそのものを信用せず、mcp/自身が発行したOAuth2アクセストークン
(Passport。JWT)を毎回検証し(有効性・有効期限・発行先クライアント・失効状態)、そのうえで
紐付けられたbackendの個人連携Sanctumトークン(UC-I004で発行、`application_integrations.status`)
を使ってbackend APIを呼び出す。

- OAuthスコープは`laravel/mcp`標準の`mcp:use`のみ。細かな権限は、承認時に社員が選んだスコープ
  (`mcp_user_backend_tokens.granted_scopes`。ユーザー×クライアントごと)と、backendのFeature・Permission
  (`/access/me`)で制御する。各ツールは一覧(`shouldRegister`)と実行時の両方で確認する
- 認可コード+PKCEは`S256`のみ(`plain`・省略は拒否)。アクセストークン15分、リフレッシュトークン30日(設定可)
- クライアントの種別と認証方式(`oauth_clients.token_endpoint_auth_method`。変更セット `20261227-oauth-client-auth-method`):

  | 種別 | 作り方 | token_endpoint_auth_method | トークンエンドポイントでの認証 |
  |---|---|---|---|
  | 公開(事前登録) | 管理画面・CLI(`is_confidential=false`) | `none` | PKCEのみ。`client_secret`・`Authorization: Basic` を付けると `invalid_client` |
  | 機密(事前登録) | 管理画面(`is_confidential=true`。シークレットは作成時の1回だけ表示) | `client_secret_basic` | `Authorization: Basic` と本文の `client_secret` のどちらでも認証できる。誤り・無しは拒否 |
  | 公開(DCR) | `POST /oauth/register` | `none` | 公開と同じ。DCRは機密のクライアントを作らない |

  認証方式は種別から決まる派生情報で、登録の項目には出さない(作成時に `McpClient` の creating フックが決める)。
  既存のクライアントは、マイグレーション(`2026_12_27_000002`)で `secret` の有無から設定する(公開=`none`、機密=`client_secret_basic`)。
- リフレッシュトークンの毎回更新(変更セット `20261227-confidential-client-refresh`): 公開クライアント(`secret` を持たない)は、更新のたびにリフレッシュトークンを毎回更新し、使用済みの再送を再利用として系列を失効する(`oauth_refresh_tokens` の節)。
  機密クライアント(`secret` を持つ)は固定(リフレッシュトークンを更新しない)。更新で新しいアクセストークンを発行し、同じリフレッシュトークンを引き続き使う(応答の `refresh_token` は受け取った値と同じ)。
  有効期限は延ばさず(発行時から30日)。以前のアクセストークンは失効させず、有効期限(通常60分)まで有効のまま(並行・連続の更新で先の応答のトークンを失効させると、利用者側が401になり再更新の連鎖になるため)。
  連携の失効(`TokenRevoker`)・クライアントの削除は、user+client の全アクセストークンを失効するので、取りこぼさない。同時の更新は行を排他ロックして直列にし、どちらも成功する。
  毎回更新だった時期に作られた行(使用済み)を機密クライアントが再送したときは、系列を失効せず拒否のみ(`refresh_token_revoked`)にする。
  理由: RFC 9700 §4.14.2 は、公開クライアントの要件として、リフレッシュトークンの毎回更新か送信者の制約を求める。機密クライアントは、クライアント認証がその保護にあたる。
  リスク: 機密クライアントのリフレッシュトークンが漏れた場合、30日間は検知できずに使われうる(ただし更新には `client_secret` が必要)。シークレットの再発行は管理画面で行う。
- 信頼のOAuth2クライアントのリフレッシュトークンの更新方式による例外(変更セット `20261227-oauth-client-trust`): 上の毎回更新は、OAuth2クライアントの「リフレッシュトークンを固定」(`reuse`)で外れる。
  判定と戻し方は docs/25 の UC-I005「リフレッシュトークンの更新方式」。`reuse`は規格から外れる例外であり、既定は毎回更新。
- DCR(RFC 7591)の置き換え(§3.2.1: サーバーは要求されたメタデータを別の値に置き換えて返してよい。クライアントは応答の値に従う):
  要求の `token_endpoint_auth_method` が `none` 以外(`client_secret_basic`・`client_secret_post`・`private_key_jwt` 等)でも拒否せず、公開クライアントとして登録する。
  応答の `token_endpoint_auth_method` は `none`。`grant_types` に未対応の値があっても登録し、応答は `authorization_code`・`refresh_token`。
  redirect URIの形式違反(下記の検証)などの拒否は変えない。機密を要求されても公開で接続させるのは、要求が分からない段階で接続できなくなるのを避けるため。
  DCRの成功・拒否は `mcp_audit_logs`(`tool_name='dcr_register'`)に、要求と付与の認証方式・グラントを残す(確認の手順は docs/27)。
- メタデータ(`/.well-known/oauth-authorization-server`): `token_endpoint_auth_methods_supported` = `none`・`client_secret_basic`・`client_secret_post`。
  `grant_types_supported` = `authorization_code`・`refresh_token`。`code_challenge_methods_supported` = `S256`。`registration_endpoint` は常に広告する。
- DCRは**常に有効**で、**許可オリジンを設けない**(変更セット `20261227-oauth-client-trust` の追補。2026-12-28)。環境変数`MCP_DCR_ENABLED`・`MCP_REDIRECT_DOMAINS`・`mcp.redirect_domains`・setup-mcp-envの`dcr_enabled`・`redirect_domains`は廃止した(スイッチを持たない)。
  DCRで受け付けるのは、公開クライアント(`none`)だけ。リダイレクトURLは**形式の検証だけ**(https。`localhost`・`127.0.0.1`・`[::1]`は http も可。フラグメント・ワイルドカード不可。長さ・件数・正規化後の重複。`ClientRegistrar`)。
  `POST /oauth/register`は`throttle:10,1`。成功・拒否は`mcp_audit_logs`(`dcr_register`)に記録する。未使用のDCRクライアントは`PruneClients`が自動削除する。
  Claude・ChatGPT・Museは、DCRで自動登録されて接続できる(管理者の事前登録・Client IDの入力は不要)。
  DCR登録は、自動信頼ルールに合わなければ「未信頼」で、許可画面で参照系スコープしか選べない(UC-I005)。未信頼のOAuth2クライアントの同意画面は毎回表示される。
- クライアント登録は、DCRのほか、管理画面「OAuth2クライアント」(UC-I009)の「登録」・CLI(`php artisan mcp:register-client`。補助。同じredirect URIの検証を使う)でもできる。
  事前登録は、DCRを使えないアプリ向けの補助として残す。
- **リスクと防御**(ユーザーが承知の上で選んだ。2026-12-28): 任意のhttps URLのリダイレクトでクライアントを登録できるため、悪意あるアプリが、flow-officeの許可画面を利用者に出せる(利用者がだまされて許可すると、その利用者の権限の範囲で、許可したスコープの操作ができる)。防御は次のとおり。
  1. 許可画面は、リダイレクトURLを主表示し、「心当たりがなければキャンセル」と案内する
  2. 未信頼のOAuth2クライアントは参照のみ(更新系スコープを選べない)
  3. 許可は利用者ごと(クライアント単位の同意)。未信頼は同意画面を毎回表示する
  4. 管理者のブロックと、自動信頼ルールの削除(UC-I005)
  5. `throttle:10,1`と、`mcp_audit_logs`への記録
- 既存の本番の`.env`に`MCP_DCR_ENABLED`・`MCP_REDIRECT_DOMAINS`が残っていても無害(読まれない。docs/27)。
- 失効するのは次のいずれかのとき(`BackendSession::needsRevocation`。リフレッシュ時の確認も同じ判定): backendが**401**を返したとき
  (連携の削除・停止、トークンの期限切れ・削除)、**403かつ本文の`error_code=account_inactive`**(退職・停止・無効化。`EnsureActiveAccount`)、
  **`/access/me`が403**(連携トークンのability欠落・アカウント状態。時間では回復しないため再接続させる)。
  これらで連携を失効させ、再接続(承認し直し)が必要になる。`MCP_ENABLED=false`・連携停止でも即時に拒否する。refreshはPassport内で完結するため、
  失効は次のツール呼び出し時になる場合がある(短いアクセストークンで影響を限定する)
- **403で失効しない**: 機能の一時停止・権限不足・ルート固有のability不足など、上記以外の403は、そのツールのエラー(`isError`。
  `flow-office APIエラー(HTTP 403): …`)として返し、連携・トークンは保持する(権限が戻れば次の呼び出しから使える)。
  無効化中の403(`error_code=integration_disabled`)は、`/access/me`の403でも失効しない(利用者が有効化すれば同じトークンで再開できる)。このとき業務ツールは一覧・検索に全て出し、呼び出しは専用の文言(「この連携は無効化されています。…」)のツールエラーで止める(backendへ送らない)。一括反映の書き込み中に無効化されたときは、その日を`REJECTED`(`INTEGRATION_DISABLED`)にして以降を止める。
  5xx・タイムアウトでも失効しない。機能・権限の宣言(`requiredFeatures`・`requiredPermissions`)どおり、持たない機能のツールは一覧・実行から外す
  (`tests/Feature/Mcp/ToolRouteRequirementsTest`が宣言と契約フィクスチャのルート要件の一致を確かめる)
- **タイムアウト**(`BackendUnreachableException`。失効しない。ツールエラーで返し、結果は`backend_error`): 確認(`/access/me`・リフレッシュ時)が到達不能なら
  「flow-officeの応答がありません。操作は実行していません。時間をおいて再試行してください。」(この間はツールを一覧から外す)。
  本体のGETは「操作は変更していません。再試行できます。」、本体のPOST/PUT/DELETEは「操作は実行済みの可能性があります。再実行する前に現在の状態を確認してください。」。
  月次下書きへの一括反映(`bulk_update_attendance_days`等)で書き込みがタイムアウトした日は`UNKNOWN_RESULT`(`REJECTED`にはしない)とし、
  以降の日は処理せず`NOT_ATTEMPTED`で返す。その下書きは要確認(`NEEDS_REVIEW`)。`UNKNOWN_RESULT`・`NOT_ATTEMPTED`を含む結果は冪等キーにキャッシュしない
- 監査: 失効は`mcp_audit_logs`に`result='revoked'`の行(1リクエストにつき1行。`backend_status`・`backend_path`付き)を残し、365日保持する(他の行は90日)。
  調査手順は`docs/27-release-runbook.md`の「MCP連携が401になったとき」
- `/access/me`が`profile:self:read`の無い限定トークンを403で拒否していた期間(`ability:`が無かった期間)に失効した連携は、
  自動では戻らない。該当する連携は再接続が必要(「API・MCP連携」画面で再度連携する)
- 同意は毎回UC-I004の許可画面で取得し、使い回さない

#### resourceの扱い(RFC 8707。変更セット `20261223-mcp-resource-indicator`)

- **段階導入**: 設定`MCP_RESOURCE_ENFORCEMENT`(`mcp.resource_enforcement`)で`off`・`log`・`enforce`を切り替える。**既定は`log`**
  (不正値も`log`として扱い、警告しない)。
  - `off`: 何もしない。
  - `log`: 拒否せず、`resource`が送られた認可・トークン(authorization_code・refresh_token)の要求を`mcp_audit_logs`に記録する
    (`tool_name='oauth/resource'`、`result='match'|'mismatch'`、`client_id`、`request_id`、受信した値を`detail`へ。制御文字を除き255文字まで)。
  - `enforce`: 認可と`authorization_code`の発行で不一致を拒否する(`invalid_target`)。**`refresh_token`は`enforce`でも拒否せず記録のみ**
    (既発行のトークンの更新で、開通済みの接続を壊さないため)。
  - 実機(Claude・ChatGPT・Muse)が実際に送る値を`log`で確認してから`enforce`にする(手順は`docs/27-release-runbook.md`のMCP節)。
- **正規リソースURI**: `ResourceIndicator::resourceUri()`(`url('/'.trim(mcp.path,'/'))`)。PRMの`resource`と同じ値を使う。
- **未送信は通す**: `resource`が送られない要求は検査せず、記録もしない(実クライアントが送るかは接続検証表で確認する)。
- **拒否の位置**: 認可は`client_id`・`redirect_uri`の検証の後、承認ページ(backend)へ進む前。`redirect_uri`が検証済みなら`state`付きで
  `error=invalid_target`をリダイレクトし、無ければJSON 400。トークンは`/oauth/token`の前段(`ValidateTokenResource`)で検査し、
  認可コードの消費・backendへの確認・失効より前に拒否する(HTTP 400 `{"error":"invalid_target","error_description":"..."}`)。
- **正規化**: scheme・hostは小文字、既定ポート(https:443・http:80)の明示は除く、パーセントエンコードの16進は大文字、
  パスの末尾スラッシュは除く(`/flow-office/mcp`と`/flow-office/mcp/`は同一)。クエリ・フラグメント・ユーザー情報があれば不一致。
  同名の`resource`が複数あれば全てが一致する必要がある(`resource[]`形式・空文字・非文字列は不一致)。同名キーは生のクエリ文字列・
  フォーム本文から全て列挙して検査する(後勝ちに頼らない)。

#### 既知の制約(標準のPassport・`laravel/mcp`が未対応のもの)

RFC 8707の`resource`の保存・照合(トークンへの埋め込みは行わず、発行の時点で検査する方式。上記「resourceの扱い」)、RFC 7009のrevoke
エンドポイント(失効は連携の停止・backendの401判定)、CIMD、RFC 9207、MCP用の細かいOAuthスコープ。
いずれも標準が対応した時点で再検討する。

### MCPツール一覧(最低限)

(下記は全43ツール。`tools/list`に出るのはうち12個(入口2+直接公開10)で、残りは遅延ロード。「ツールの遅延ロード」参照)

**読み取り系**

`get_my_profile` / `get_my_attendance_month` / `get_my_attendance_day` /
`get_my_attendance_events` / `get_my_work_schedule` / `get_my_calendar` /
`get_my_leave_requests` / `get_my_leave_balance` / `get_my_overview` / `get_my_monthly_summary` / `get_my_monthly_attendance_status`

- `get_my_monthly_attendance_status`(`attendance:self:read`): 月次勤怠の状態(`status`)と`is_rejection`を返す。`is_rejection=true`は承認者が却下した場合(差戻しと同じく、直して新しい申請として出し直せる)。対象月が無ければ`not_submitted`。
- `get_my_leave_balance`(`leave:self:read`): 自分の休暇の残数(有給・特別休暇(種別ごと)・代休)を、backendの`GET /leave/balance/mine`で取得する。有給は残日数の合計と付与ごとの残日数・有効期限、特別休暇は有効な種別ごとの合計と付与、代休は残日数・残分数の合計と付与を返す(代休の仮付与は`is_provisional=true`で示し、`provisional_remaining_days/minutes`が合計のうちの仮付与分。仮付与は月次勤怠を提出するまで使えない分)。合計はbackendで計算し、mcpでは計算しない。残数に算入するのは期限内(期限日当日は有効)の付与だけで、`GET /paid-leave/grants/mine`・`GET /special-leave/grants/mine`・`GET /compensatory-leave/grants/mine`と同じ条件。代休の残数は、未充当の消化(申請中の全量・承認済みで充当できなかった分)を差し引いた値(backendで計算。仮付与分は`provisional_remaining_*`で、仮付与の残数から未充当を差し引く)。backendの`compensatory`ブロックは未充当の合計を`compensatory.unallocated_days`・`compensatory.unallocated_minutes`(取消以外の消化の合計。申請中は全量)で返す(mcpは計算せず、そのまま示す)。残日数は`get_my_leave_requests`(申請一覧)では分からない。
  - 時間単位年休の扱い(`RequestPaidLeaveHandler`の調査結果、変更セット `20261221-my-overview-and-leave-coverage` §3.1(3)): 時間休は取得時間×60÷所定労働時間(日)を小数1桁に丸めて日数として付与から消化されるため、有給の残日数(日数)に含まれる。残数に時間(分)としては表示しない。
  - 休暇の機能(`paid_leave.requests`)を持たない会社では`GET /leave/balance/mine`を呼ばず、「この会社では休暇の残数を利用できません。」の案内を返す(呼ぶ前に案内を返すため。`/access/me`のfeaturesで判定)。
- `get_my_leave_requests`(`leave:self:read`): 休暇申請の一覧を`kind`で選ぶ(省略は`paid`)。`paid`は`GET /paid-leave/requests/mine`、`special`は`GET /special-leave/requests/mine`、`compensatory`は`GET /compensatory-leave/requests/mine`、`shift_swap`は`GET /shift-swap/requests/mine`を呼ぶ。`paid`・`special`・`compensatory`は新しい順(対象日の降順)に20件ずつ返し、応答のmetaにページ情報が入る。各申請は`dates`・`requested_days`・`target_date`・`cancellation`を持つ。`status`が`returned`の申請は`is_rejection`(`true`は承認者の却下。差戻しと同じく出し直せる)を持ち、`cancellation`も同じ`is_rejection`を持つ。`shift_swap`は全件を新しい順で返し、各申請は`status`・`target_date`・`substitute_date`・`return_comment`などを持つ(`dates`・`requested_days`は無い)。不正な`kind`は検証エラーでbackendを呼ばない。
  - 機能の判定(`/access/me`のfeatures): `paid`・`special`・`compensatory`は`paid_leave.requests`、`shift_swap`は`workflow.requests`が要る。持たない会社では一覧を呼ばず、「この会社では○○を利用できません。」の案内を返す(エラーにせず、連携も失効させない)。
- 自分の情報の総合API(`GET /me/overview`、段階3): 今日の勤務・今月の残業・休暇残数・通知・タスクを1回で返す(`ability:profile:self:read`。副作用なし)。`?include=profile,today,month,leave,notifications,tasks`で絞り込み(省略=許可のある全ブロック、未知の値は422)。許可の無いブロックはキーを省略し、`blocks_unavailable`にブロック名を入れる(理由は区別しない)。ブロックの許可は、トークンのscope(`attendance:self:read`・`leave:self:read`・`notifications:self:read`・`tasks:self:read`)と本人のFeature・Permissionで決まる(`McpLinkScopePolicy`と同じ判定)。`tasks.approvals_pending_count`は承認権限(`approval.execute`)を持つときだけ、`tasks.backoffice_tasks_count`はバックオフィスのFeatureと権限を持つときだけ出す。承認待ちは申請と勤怠の月次承認の合計で、同じ月は1回だけ数える。期限超過は数えない。日付は利用者のタイムゾーン基準。mcpのツール`get_my_overview`(遅延ロード)は、必要スコープを`profile:self:read`のみとし、`include`(配列またはカンマ区切り。許可値以外は検証エラー)をbackendへカンマ区切りで送る。応答は加工せずそのまま返す。許可の無いブロックはbackendが省くため連携は失効しない。ブロックごとの追加の許可は次の別表のとおり(backendが判定)。

  | ブロック | 追加の必要スコープ | Feature・Permission |
  |---|---|---|
  | profile | (なし) | (なし) |
  | today | `attendance:self:read` | 勤怠の本人閲覧(`attendance.read,self`) |
  | month | `attendance:self:read` | 勤怠の本人閲覧(`attendance.read,self`)・`attendance.timesheet`のFeature |
  | leave | `leave:self:read` | `paid_leave.requests`のFeature |
  | notifications | `notifications:self:read` | (なし) |
  | tasks | `tasks:self:read` | 承認待ち件数は承認権限(`approval.execute`)。バックオフィス件数は`backoffice.tasks`のFeatureと`backoffice_task.execute` |
  - 申請の一覧は残日数を返さない。残日数は`get_my_leave_balance`。
- `get_my_work_schedule`(`schedule:self:read`): 指定期間(`from`・`to`)の自分の勤務予定を、backendの`GET /employee-calendar-entries`(`user_id`=自分・`from`・`to`)で取得する。日別の勤務区分・休日区分を返す。
- `get_my_calendar`(`schedule:self:read`): 対象年(`year`・任意の4桁。省略は今年)の自分の勤務カレンダー(所定休日・法定休日等)を、同じ`GET /employee-calendar-entries`で年の1/1〜12/31を指定して取得する。会社カレンダー全体は返さない(限定トークンでは読めないため)。
- 日次勤怠の削除(`delete_attendance_day_draft`)は、backendの`DELETE /attendance/days/{id}`を`attendance:self:update`で呼ぶ(本人の日次のみ。他人の日次は403)。

**承認者の検索**(`approver:search`スコープが必要。読み取り専用・遅延ロード)

`list_approver_candidates`: 提出前に承認者を氏名・所属で検索する。AIは承認者のIDを推測せず、このツールで調べた候補のIDだけを`submit_monthly_attendance`の`approver_user_id`に使い、候補が複数なら利用者に確認する。
backendの`GET /users/search`を`permission=approval.execute&matches_any_scope=1&per_page=20`(固定)で呼ぶ。氏名・部署・役職による絞り込みはbackendが行い(限定トークンではメールアドレスには一致しない)、mcp側では再フィルタしない。返すのはbackendが一致させた候補のid・name・department・job_titleだけで(emailは返さない。backendが返しても除く)、`total_matched`はbackendの`meta.total`、`truncated`は`total`が1ページ(20件)を超えるときとする。
承認権限のない人を指定した提出はbackendが422(`approver_user_id`)で拒否し(`20261220-approver-permission-check`)、ツールは候補から選び直す案内を付けて返す。承認要否・自己承認の可否はbackendが判定する。

**打刻系**(`attendance:self:clock`スコープが必要。既存のUC-A001〜A004・UC-A012の打刻経路の
1つとして扱い、専用の計算ロジックは持たない)

`clock_in` / `start_break` / `end_break` / `clock_out`

- 時刻を省略すると従来どおり今の時刻で記録する(`/attendance/*`。`is_time_specified=false`)。
- `punched_at`(ISO8601・**オフセット必須**。利用者のオフセットは`get_my_profile`のタイムゾーンから求める)を指定すると、
  時刻指定の打刻として`POST /attendance-punches`で記録する(`is_time_specified=true`。`work_date`は省略時`punched_at`の日付)。
  時刻指定には`attendance.entry`の機能が要る(無い会社は記録せず案内を返す)。未来時刻は拒否しない(backendへそのまま送る)。backendの422はメッセージをそのまま返す。
  応答に「記録した。日次勤怠への反映は`get_my_attendance_day`で確認する(提出済みの月は反映されない)」を添える
  (変更セット `20261224-punch-time-specified` 決定7)。

**打刻の訂正・削除**(`attendance:self:punch_correct`スコープが必要。要権限`attendance.update`・要Feature`attendance.entry`)

- `correct_attendance_punch`(遅延ロード・注釈なし): `PUT /attendance-punches/{id}`で訂正する(`punch_type`・`punched_at`(オフセット必須)・`reason`任意)。訂正後の行は時刻指定の打刻になる。
- `delete_attendance_punch`(直接公開・`IsDestructive`): `DELETE /attendance-punches/{id}`で削除する(`reason`任意)。
- `reason`は任意。指定したときだけbackendへ送り、無ければ本文に含めない。利用者が言った場合だけ利用者の言葉で入れ、AIが推測・作文して入れない(ツール説明に明記)。
- `punch_id`は`get_my_attendance_events`の`id`で、`status=active`のものだけが対象(訂正済み・削除済みは422)。
  提出済みの月・他人の打刻はbackendが拒否する。

**休暇の申請・取消**(`leave:self:create`スコープが必要。変更セット `20261224-mcp-leave-requests`)

- `request_leave`(遅延ロード・注釈なし): `kind`で種別を選ぶ(`paid`・`special`・`compensatory`・`shift_swap`)。項目は種別ごとに
  決まり、表に反する入力はbackendを呼ばずに検証エラーにする(`dates`(paid・special)・`target_date`(compensatory・shift_swap)・
  `leave_type`・`hours`(hourlyのみ)・`special_leave_type_id`(special)・`substitute_date`(shift_swap)・`approver_user_id`・`reason`)。
  経路は、まず直接申請`POST /{kind}/requests`を呼び、承認が必要な会社で`error_code=approval_required`の422が返ったときだけ、
  `approver_user_id`が指定されていれば`POST /{kind}/requests/workflow`で申請し直す。指定が無ければ、候補を
  `list_approver_candidates`で探して再実行するよう案内を返す(文言には依存しない)。代休の`warnings`は結果に含める。
  休暇の機能(`paid_leave.requests`。振替休日は`workflow.requests`)を持たない会社は呼ばず、案内を返す。
- `cancel_leave_request`(遅延ロード・注釈なし): `POST /{kind}/requests/{id}/cancel`で取り消す。承認必須の会社で承認済みの休暇は
  backendが直接取消を拒否し、そのメッセージを返す(取消申請のMCP化は対象外)。入力は`kind`・`request_id`のみ(取消ルートに理由の入力項目が無いため`reason`は受けない)。

**承認系**(承認者本人の連携。変更セット `20261224-mcp-approvals`。要権限`approval.execute`・要Feature`workflow.requests`)

- `list_pending_approvals`(遅延ロード・読み取り専用。`approvals:self:read`): `GET /workflow-requests/to-approve`。既定は承認待ち(`submitted`)、
  `status`・`year_month`・`per_page`(既定20・最大100)・`page`で絞る。応答のページ情報・件数をそのまま返す。
- `get_approval_request`(遅延ロード・読み取り専用。`approvals:self:read`): `GET /workflow-requests/{id}`。承認・差戻し・却下の前に状態を確認する。
- `approve_request`(**直接公開・`IsDestructive`**。`approvals:self:decide`): `POST /workflow-requests/{id}/approve`。
  「承認は取り消せません。内容を利用者に確認してから実行する」の注意書きを付ける。一括承認は出さない。
- `return_request`(遅延ロード・注釈なし。`approvals:self:decide`): `POST /workflow-requests/{id}/return`(`comment`必須)。
- `reject_request`(遅延ロード・注釈なし。`approvals:self:decide`): `POST /workflow-requests/{id}/reject`(`reason`必須)。
  今回は認められない場合に使う。直して出し直してほしい場合は差戻し(`return_request`)。どちらも最終の結果で、再申請は新しい申請になる。
- 承認者でない申請・2回目の承認・自己承認などはbackendが判定する。403は「承認者本人だけが承認・差戻し・却下できます」の案内に変換し、
  422はbackendのメッセージをそのまま返す。

**日次勤怠編集系**(`attendance:self:draft`/`attendance:self:update`スコープが必要)

`create_attendance_day_draft` / `update_attendance_day_draft` /
`bulk_update_attendance_days` / `delete_attendance_day_draft`

**月次勤怠系**(`attendance:self:validate`/`attendance:self:submit`スコープが必要)

`create_monthly_attendance_draft` / `get_monthly_attendance_draft` /
`validate_monthly_attendance` / `submit_monthly_attendance` /
`cancel_monthly_attendance_submission`

下書き(`monthly_attendance_drafts`)は`mcp/`自身のDBに保持し、backend/には書き込まない。
`submit_monthly_attendance`が呼ばれ、下書き段階の検証(状態が`ready_to_submit`であること等)を
`mcp/`側で満たした場合のみ、backend/の既存API(日次編集の一括版・UC-A008月次提出)を呼び出し、
未確認のAI推定値は既定(`MCP_CONFIRM_SUBMIT=direct`)では提出を止めない。`draft_confirm`にすると、
未確認の重要項目が残る間は`mcp/`側で拒否する(docs/26参照。入力元は監査ログで確認できる。`20261220-input-source-display`で実装中)。
backend/の正データ(`attendance_days`/`attendance_months`)を作成する(docs/26参照)。

**インポート・照合系**(`report:self:import`スコープが必要。docs/26参照)

`create_attendance_import_session` / `upload_attendance_import_data` /
`preview_attendance_import` / `compare_import_with_existing_attendance` /
`apply_import_to_monthly_draft` / `get_attendance_import_status`

これらのツールが扱うインポートセッション・下書きデータ(`attendance_import_sessions` /
`attendance_import_items` / `field_provenances`)はすべて`mcp/`自身のDBにのみ存在し、
backend/には対応するテーブルを持たない。`preview_attendance_import`が行う労働時間・
深夜時間・休日判定等の検証は、backend/が提供するステートレスな検証エンドポイント
(`AttendanceCalculator`等の既存ロジックを再利用し、何も保存せず計算結果のみ返す)を
呼び出して行う。

MCP経由でファイルそのものを送れない構成の場合、Claudeが解析済みの構造化データを
`upload_attendance_import_data`へ渡す方式にする(汎用的なPDF・Excel解析ロジックは
勤怠管理API・MCPサーバーのいずれにも必須実装しない)。

### ツールの遅延ロード

`tools/list`に全ツールを載せるとAIのプロンプトを圧迫するため、`laravel/mcp`標準の`ToolSearch`
(`search_tools`・`execute_tools`)で遅延ロードする。

- `tools/list`に載るのは12個: `search_tools`・`execute_tools`、頻用の`get_my_attendance_day`・
  `get_my_attendance_month`・`clock_in`・`clock_out`、破壊的な更新ツールの`submit_monthly_attendance`・
  `cancel_monthly_attendance_submission`・`delete_attendance_day_draft`・`apply_import_to_monthly_draft`・
  `delete_attendance_punch`・`approve_request`(承認は取り消せないため直接公開)
- 残り(33個)は`search_tools`で検索し(完全な入力スキーマが返る)、`execute_tools`で実行する(1回の呼び出し最大3件)。
  遅延ロードのツールは`tools/call`で直接は呼べない
- 破壊的な操作は、クライアントの確認ダイアログが効くよう直接公開する(`execute_tools`の注釈では個別ツールの
  注釈がクライアントから見えないため)
- 認可は直接も`execute_tools`経由も同じ(`shouldRegister`でスコープ・Featureを満たさないツールは検索にも出ない。
  実行時にもbackendの`/access/me`で再確認)。全ツールにannotations(`IsReadOnly`・`IsDestructive`等)を付ける
- `tools/list`のサイズは従来(全ツール)の40%以下を保つ(テストで確認)。クライアント内部のプロンプトトークン削減率は観測できない

### 接続手順(管理者・社員)

画面名・ボタン名は各サービスの公開資料に基づく想定で、実機確認までは変わりうる。接続URLは
`https://<ホスト>/flow-office/mcp`(本番)。認証はOAuth 2.1の認可コード+PKCEのみ。DCR(動的クライアント登録)が常に有効なため、
Claude・ChatGPT・Museは自動で登録される。管理者は**接続用URLをコネクターのMCP URLに入力するだけ**(事前登録・Client IDの入力は不要)で、
社員にClient ID・Secret・APIキーは配らない。接続用URLは、社員向け「API・MCP連携」にも表示される(管理者向けの「AI連携の設定」画面は廃止した)。

- Claude: 管理者は Organization settings → Connectors → Add → Custom → Web でURLと名称を設定する(Sign-in methodはOAuth。Client IDの入力は不要。DCRで自動登録される)。
  社員はConnectors → flow-office → Connect → SSOログイン → 許可画面で「許可する」→会話でコネクターを有効にする
- ChatGPT(Business / Enterprise / Edu): 管理者はPlugins → Add custom MCP server で名称・MCP URL・認証=OAuthを設定し、
  テスト接続でツールを確認してワークスペース内に公開する(コールバックURIは、DCRで自動登録されるため、事前登録は不要で、実機未確認という扱いもなくなった)。
  ツール変更時は再スキャン・承認・再公開する。社員は接続して`@flow-office`で利用する
- Muse(実験的): 任意のリモートMCP対応・組織配布が公式に未確認のため、社員が各自「flow-officeのCustom Connectorを作成してください。
  Remote MCP endpoint: <URL>、Transport: Streamable HTTP、Authentication: OAuth 2.1 Authorization Code + PKCE。会社アカウントの認証画面を
  開いてください。認証情報をチャットに入力・保持しないでください」と依頼して登録する。管理者の組織登録は不要。
  DCRを常に有効にした現在は、クライアントIDの入力も不要。
  過去の実機確認の記録(2026-12-20。当時はDCRが既定で無効): Museは接続時にクライアントIDを求めた(DCR無効のため)。そのときは運用担当者が
  `php artisan mcp:register-client "Muse" "https://agent.meta.ai/api/hatch/oauth/callback"`で発行したクライアントIDを社員に伝え、Museへ入力させた
  (redirect URIはMuseの案内で確認した`https://agent.meta.ai/api/hatch/oauth/callback`)。
  DCRで接続できないアプリなど、redirect URIが拒否された場合は`mcp_audit_logs`の拒否記録から実際のURIを確認し、確認できた正確なURIだけを事前登録クライアントとして登録する(推測で登録しない。管理画面の「登録」・CLI`mcp:register-client`は、DCRを使えないアプリ向けの補助)。
  本番データ・更新操作は会社のデータ取扱の確認後に許可する

エラー対応: 「許可する」が出ずログインに戻る→セッション切れ(「接続」からやり直す)。許可したのに拒否される→外したスコープまたは本人の
権限・Featureの範囲外。切断は「API・MCP連携」画面の「停止」(即時)またはAI側のDisconnect。全体を止めるには`MCP_ENABLED=false`、または
運用コマンド`integrations:revoke-all-mcp`で未削除の全MCP連携(有効・無効化中)を削除(失効)する。ツール定義を変えたときは、ChatGPTは管理者の再スキャン・承認・再公開、
Claudeは再接続で反映する。

### 接続の検証状況

自動テスト(`mcp/tests`)でプロトコル・OAuthの動作を確認している。外部サービスでの実機検証は**未実施**(完了したと記載しない)。

| サービス | 対象プラン | 登録方式 | プロトコル版 | 認証 | refresh | 参照 | 更新 | 失効 | 実機検証 | 送ったresourceの実値 |
|---|---|---|---|---|---|---|---|---|---|---|
| Claude | Team/Enterprise(個人検証はFree/Pro/Max) | DCR(常に有効。管理者の事前登録は不要) | 未検証 | OAuth(S256) | 未検証 | 未検証 | 未検証 | 未検証 | 未実施 | 未検証(`oauth/resource`の記録で確認) |
| ChatGPT | Business/Enterprise/Edu | DCR(常に有効。管理者の事前登録は不要) | 未検証 | OAuth(S256) | 未検証 | 未検証 | 未検証 | 未検証 | 未実施 | 未検証(`oauth/resource`の記録で確認) |
| Muse | 不明(日本での提供含め未確認) | DCR(常に有効。過去の実機確認はDCR無効時) | 未検証 | OAuth(S256) | 未検証 | 未検証 | 未検証 | 未検証 | 未実施 | 未検証(Museの報告の`resource https://xsys.co.jp/flow-office/mcp`は実送信か未確認) |

「送ったresourceの実値」は、`mcp_audit_logs`の`tool_name='oauth/resource'`の`detail`(受信値)で確認する(`log`モードで記録される)。
送らないサービスは`resource`未送信として記録されない(その旨を表に書く)。

DCRで任意のhttps URLのリダイレクトを受け付けるため、Claude・ChatGPTのコールバックURIを事前に確認・登録する必要はない(許可画面がリダイレクトURLを主表示する)。Museの`https://agent.meta.ai/api/hatch/oauth/callback`はユーザー提示の値(2026-12-20)。

## mcp/のDBテーブル

`mcp/`が自身のDB(backend/のDBとは別)に持つテーブルの用途とカラム。定義の正は`mcp/database/migrations/`であり、
ここはその要約。Laravel標準のテーブル(`users`・`sessions`・`cache`・`jobs`等)は省略する。
作業報告書インポート・月次勤怠下書きのテーブル(`attendance_import_sessions`・`attendance_import_items`・
`monthly_attendance_drafts`・`field_provenances`)の用途はdocs/26を参照する。

### mcp_users(MCP上の人間ユーザー。モデル`McpUser`)

backend/の`users`とは独立した別データ。認証手段(パスワード等)は持たず、識別子はbackendの`GET /auth/me`が返すメールアドレス。

| カラム | 型 | 制約 | 用途 |
|---|---|---|---|
| id | bigint unsigned | PK | 利用者ID |
| email | varchar | unique | 識別子(backendの`/auth/me`のメールアドレス) |
| display_name | varchar | nullable | 表示名 |
| created_at・updated_at | timestamp | nullable | 作成・更新日時 |

### mcp_user_backend_tokens(ユーザー×クライアントごとのbackend連携トークン。モデル`McpUserBackendToken`)

UC-I004のSSO承認で発行されたbackendの個人連携Sanctumトークンを暗号化して保持する。mcp/はこのトークンでbackend APIをHTTP経由で呼ぶ。

| カラム | 型 | 制約 | 用途 |
|---|---|---|---|
| id | bigint unsigned | PK | |
| mcp_user_id | bigint unsigned | FK → `mcp_users.id`、削除時カスケード | 利用者 |
| passport_client_id | uuid | FK → `oauth_clients.id`、削除時カスケード | 連携先のMCPクライアント |
| encrypted_token | text | | 暗号化されたbackendの個人連携トークン |
| granted_scopes | json | | 承認時に社員が選んだ許可範囲 |
| integration_id | varchar(64) | nullable | backendの連携台帳(`application_integrations`)のID |
| last_used_at | timestamp | nullable | 最終利用日時 |
| created_at・updated_at | timestamp | nullable | |

- 一意制約: `(mcp_user_id, passport_client_id)`(索引名`mcp_ubt_user_client_unique`)

### pending_integration_revocations(backendへ送れなかった連携の失効通知の再送待ち。モデル`PendingIntegrationRevocation`)

backendの`POST /integrations/mcp-link/revoke`へ送れなかった通知(`token_revoked`・`replaced`)を保持する。送れた行・12回で破棄した行は削除する。
用途と再送の規則は上の「mcp側の送信と再送」・`mcp:retry-revocation-notices`(5分ごと)。

| カラム | 型 | 制約 | 用途 |
|---|---|---|---|
| id | bigint unsigned | PK | |
| integration_id | varchar(64) | | 失効させるbackendの連携ID |
| owner_email | varchar(320) | | 持ち主のメール(backendの照合に使う。ログには出さない) |
| reason | varchar(32) | | `token_revoked`または`replaced` |
| replaced_by | varchar(64) | nullable | `replaced`のとき、新しい連携のID |
| attempts | smallint unsigned | 既定0 | 送信の失敗回数(初回を含む。12で破棄) |
| next_attempt_at | timestamp | 索引(`pending_integration_revocations_next_attempt_idx`) | 次に再送する時刻 |
| last_status | smallint | nullable | 最後の失敗のHTTPステータス(タイムアウト・接続失敗はnull) |
| created_at・updated_at | timestamp | | |

### oauth_clients(MCPクライアント。モデル`McpClient`)

Laravel Passport v13の標準定義に、DCR(動的クライアント登録)由来かを示す`dynamically_registered`を加えたもの
(`2026_12_21_000002`)。事前登録クライアント(`mcp:register-client`・`passport:client`)は「事前登録」、
DCR登録は自動信頼ルールの評価の結果(「信頼済み」または「未信頼」)として許可画面に表示する(信頼の状態はbackendが持つ。UC-I005)。

| カラム | 型 | 制約 | 用途 |
|---|---|---|---|
| id | uuid | PK | クライアントID |
| owner_type・owner_id | varchar・bigint unsigned | nullable(ポリモーフィック) | Passport標準の所有者参照 |
| name | varchar | | クライアント名(承認画面に表示) |
| secret | varchar | nullable | 公開クライアントは未設定 |
| provider | varchar | nullable | Passport標準のユーザープロバイダ名 |
| redirect_uris | text | | 許可するリダイレクトURI |
| grant_types | text | | 許可するグラント種別 |
| revoked | boolean | | 失効フラグ |
| dynamically_registered | boolean | default false | DCRで登録されたか(true=DCR。mcpの署名クレーム`verified`は、このカラムが偽=事前登録のとき真。表示用と初回の記録の入力にだけ使い、信頼の判定には使わない) |
| token_endpoint_auth_method | varchar(32) | default none | トークンエンドポイントの認証方式(`none`・`client_secret_basic`・`client_secret_post`。上の「クライアントの種別と認証方式」)。`2026_12_27_000002` |
| created_at・updated_at | timestamp | nullable | |

### oauth_auth_codes(認可コード。Passport標準)

Passport v13の標準定義(`2026_12_21_000003`)。`user_id`・`client_id`はFK制約を付けていない(索引のみ)。

| カラム | 型 | 制約 | 用途 |
|---|---|---|---|
| id | char(80) | PK | 認可コードの識別子 |
| user_id | bigint unsigned | index | 認可した利用者(`mcp_users.id`) |
| client_id | uuid | | 認可先のクライアント(`oauth_clients.id`) |
| scopes | text | nullable | 要求されたスコープ |
| revoked | boolean | | 使用・失効済みか |
| expires_at | datetime | nullable | 有効期限 |

### oauth_access_tokens(アクセストークン。Passport標準)

Passport v13の標準定義(`2026_12_21_000004`)。`client_id`はFK制約を付けていない。

| カラム | 型 | 制約 | 用途 |
|---|---|---|---|
| id | char(80) | PK | トークンの識別子 |
| user_id | bigint unsigned | nullable、index | 利用者(`mcp_users.id`) |
| client_id | uuid | | 発行先のクライアント(`oauth_clients.id`) |
| name | varchar | nullable | トークン名 |
| scopes | text | nullable | 付与されたスコープ(既定は`mcp:use`) |
| revoked | boolean | | 失効フラグ |
| expires_at | datetime | nullable | 有効期限(既定15分) |
| created_at・updated_at | timestamp | | |

### oauth_refresh_tokens(リフレッシュトークン。Passport標準+系列の列)

Passport v13の標準定義(`2026_12_21_000005`)に、リフレッシュトークンの系列・再利用検知の列を`2026_12_26_000001`で足した
(変更セット `20261226-refresh-token-reuse-detection`。既存の行はバックフィルしない)。

| カラム | 型 | 制約 | 用途 |
|---|---|---|---|
| id | char(80) | PK | リフレッシュトークンの識別子 |
| access_token_id | char(80) | index | 対応するアクセストークン(`oauth_access_tokens.id`) |
| revoked | boolean | | 失効フラグ |
| expires_at | datetime | nullable | 有効期限(既定30日) |
| family_id | char(80) | nullable、index | 系列のID。認可コード交換で発行した最初のトークンのIDを持ち、更新の後継は親の系列を引き継ぐ。再利用の検知は同じ系列を全て失効する |
| parent_id | char(80) | nullable | 更新で毎回更新される前の親のID |
| used_at | timestamp | nullable | 更新で新しいリフレッシュトークンに更新された(使用済みの)日時。使用済みのトークンの再送=再利用 |
| revoked_reason | varchar(40) | nullable | 失効の理由。`rotated`(毎回更新で新しいものに替わった)・`reuse_detected`(再利用の検知で系列を失効)・`revoked_other`(backendの失効・クライアントの削除など) |

- 失効済みの行は削除しない(再利用の検知のため)。`passport:purge`はスケジュールしない。
- 系列のない既存の行(列が空)は、最初の更新で自分のIDを系列にする。失効済みで系列のない既存の行は、毎回更新によるものかどうか判別できないため、再利用の検知の対象外(拒否するだけ)。

### mcp_audit_logs(MCPツール呼び出しの技術的な監査ログ。モデル`McpAuditLog`)

業務の正データではない(業務の変更はbackendのイベントが正)。トークン・入力値の本文・休暇理由等は保存しない。
90日で削除する(`result='revoked'`の行は365日。`mcp:prune-audit-logs`。設定`mcp.audit_revoked_retention_days`)。

| カラム | 型 | 制約 | 用途 |
|---|---|---|---|
| id | bigint unsigned | PK | |
| request_id | varchar(64) | nullable | リクエストID |
| mcp_user_id | bigint unsigned | nullable、index(`mcp_user_id`・`created_at`の複合) | 利用者(`mcp_users.id`。FK制約なし) |
| client_id | varchar(64) | nullable | 実行クライアントの識別子 |
| tool_name | varchar(100) | | 実行したツール名(`execute_tools`経由でも実ツール名)。DCRの登録(成功・拒否)は`dcr_register`(`detail`に要求と付与の認証方式・グラント。docs/27)。失効の記録は契機に応じ`tools/list`・`search_tools`(一覧・検索の判定)・`oauth/refresh`(リフレッシュ時)・実ツール名。resource検査は`oauth/resource` |
| result | varchar(20) | | 結果区分(`success`・`forbidden`・`invalid_input`・`backend_error`・`revoked`・`failed`(リフレッシュの失敗)。resource検査は`match`・`mismatch`) |
| protocol_version | varchar(20) | nullable | MCPプロトコル版 |
| client_name | varchar | nullable | クライアント名 |
| redirect_host | varchar | nullable | リダイレクト先のホスト |
| backend_status | smallint unsigned | nullable | 最初にbackendが返した失敗のHTTPステータス(失効の記録では拒否したステータス) |
| backend_path | varchar(255) | nullable | backendの呼び先パス。クエリ文字列を除き、数字・UUIDのセグメントは`{id}`に置換する(年月はそのまま) |
| detail | varchar(255) | nullable | resource検査(`oauth/resource`)で受信した`resource`の値(制御文字除去・255文字まで)。`oauth/refresh`では理由コード・HTTPステータス・`error`(例: `reason=backend_check_failed; http=400; error=invalid_grant`)。他の行では使わない |
| created_at | timestamp | 既定で現在時刻 | 記録日時(`updated_at`は無い) |

- 索引: `created_at`(`mcp_audit_logs_created_at_index`)、`(mcp_user_id, created_at)`(`mcp_audit_logs_user_created_index`)
- リフレッシュの記録(`tool_name='oauth/refresh'`。変更セット `20261225-mcp-refresh-diagnostics`): `/oauth/token`の`grant_type=refresh_token`の結果を、成功・失敗とも1回につき1行残す(`App\Http\Middleware\AuditRefreshGrant`)。
  成功は`result='success'`・`detail='http=200'`。失敗は`result='failed'`で、`detail`に理由コード(`invalid_client_not_found`・`invalid_client_auth_failed`・`client_id_missing`・`invalid_request`・`invalid_target`・`invalid_scope`・`backend_link_missing`・`backend_check_failed`・`refresh_token_reuse_detected`・`refresh_token_expired`・`refresh_token_revoked`・`refresh_token_client_mismatch`・`refresh_token_malformed`・`refresh_token_invalid`)。
  `refresh_token_invalid`は、上のどれにも当たらない判別できない不正(行が無い等)。`client_id`は分かる場合に残し、`mcp_user_id`は利用者が分かる場合(リフレッシュトークンから引けた場合)に残す。
  再利用の検知(`refresh_token_reuse_detected`)は、系列の失効を伴うので`result='revoked'`で残す。`detail`は`reason=refresh_token_reuse_detected; http=400; error=invalid_grant; revoked_rows=N`(`N`は失効したリフレッシュトークンの行とアクセストークンの行の合計)。猶予は設けない。
  `backend_status`・`backend_path`は、連携の確認(`backend_check_failed`)で失敗したときだけ入る。トークン・リフレッシュトークン・`client_secret`・リクエスト本文は残さない。記録の失敗はリフレッシュの応答を変えず、`report()`する。
  理由コードの意味と次にすることは docs/27 の「MCP連携が401になったとき」②を参照。
  `backend_check_failed`では、従来どおり同じ時刻に`result='revoked'`の行(`tool_name='oauth/refresh'`)も残る。
  リフレッシュ1回につき1行の詳細な記録は`oauth_refresh_attempts`(調査用・一時的。`request_id`で`mcp_audit_logs`と突き合わせる。自動削除なし・画面なし)。列と判別のSQLは docs/27 の「MCP連携が401になったとき」⑪。

## 操作主体・操作経路の監査

MCP経由の操作では、監査ログ(`stored_events`)に次を区別して記録する(docs/03-architecture.md
3.5、docs/17-events.md)。

- 対象ユーザー: 勤怠の当事者
- 操作主体: ユーザー本人(Claude自体は操作主体にならない)
- 実行クライアント: `application_integrations.client_name`(例: 「Claude」)
- 操作経路: `mcp`

例(仕様書16.1節の記載をそのまま踏襲): 対象ユーザー=永野ゆうと、操作主体=永野ゆうと、
認証ユーザー=永野ゆうと、実行クライアント=Claude、操作経路=MCP。
