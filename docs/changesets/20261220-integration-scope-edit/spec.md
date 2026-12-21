# 連携済みの許可範囲(スコープ)を後から変更できるようにする

- 日付: 2026-12-20
- ステータス: 完了
- 要望(ユーザー 2026-12-20): 「連携済みの許可範囲を後から編集できるようにしてください。」

## 現状(調査済みの事実)
- スコープは登録時(`RegisterIntegration`)にSanctumトークンの`abilities`と`integration_scopes`へ入るだけ。変更するCommand/イベントは無い。変更手段は「停止して再接続」のみ(再接続では`replace_integration_id`を送らず旧連携が残る)。
- Sanctumは毎リクエストDBから`abilities`を読むため、更新は次のリクエストから即時反映される。端末の`GrantDeviceScope`に「その場でabilitiesを更新する」前例がある。
- mcpは`mcp_user_backend_tokens.granted_scopes`(承認画面の選択結果)を持ち、ツール公開(`shouldRegister`)と実行時にそれで照合する。更新は承認コールバックでのみ。backendのabilitiesだけ減らすと、mcpがbackendの403を受けて**連携ごと失効**させる(`TokenRevoker`)。
- `McpLinkScopePolicy::violations`は「要求集合」を1回検査する(Feature・Permission・未検証は更新系不可)。`verified`・`client_id`は`ApplicationIntegrationRegistered`に無い。

## 決定
### 決定1: 対象
- 本人の、停止していない連携すべて(個人トークン`api_client`/`external_application`/`ai_application`と`mcp_client`)。停止済みは変更不可(422)。
- 操作できる人: **拡大(増やす)は本人のみ**。管理者(`administration`Feature保持)は**縮小(減らす)のみ**可能(他人の連携の権限を管理者が広げられない)。

### 決定2: backendのabilitiesをその場で更新する(再発行しない)
- 再発行はトークンを作り直すためmcpの保存トークンが無効になる。端末の前例どおり`forceFill`で`abilities`を更新する(トークン文字列は変わらない)。
- Command `ChangeIntegrationScopes`(1回のAPI呼び出し=1 Command)→イベント`application_integration.scopes_changed`(previousScopes, scopes, changedByUserId, operationRoute)。集約に`apply`を追加し(以降の再発行が新スコープで発行される)、Projectorが`integration_scopes`を置き換える。監査ログは`stored_events`で自動的に見える。

### 決定3: 検証
- `profile:self:read`は外せない。既知のスコープのみ。空の変更(差分なし)は422でなく200(冪等)。
- **縮小は常に許可**。**拡大**は次を検査: 個人トークン=登録時と同じ検査(列挙値のみ。登録時にPolicyを通していない現状との非対称は本変更では変えない=対象外に記載)。`mcp_client`=`McpLinkScopePolicy::violations`相当(Feature・Permission・未検証クライアントは更新系不可。`verified`は認定の判定も含む=`McpClientTrustPolicy`)。
- そのため`ApplicationIntegrationRegistered`に末尾nullableで`clientId`・`verified`を追加する(`AuthorizeMcpLinkHandler`が記録)。過去のイベント(null)の`mcp_client`は更新系の拡大を不可とし、再接続を案内する(縮小・参照系の拡大は可)。認定済みかは編集時点の`McpClientTrustPolicy`で再判定(clientIdがあれば)。

### 決定4: mcpは「backendのabilities」を正にする(granted_scopesとの二重管理を解消)
- `GET /access/me`の応答に`token_scopes`(現在のトークンのabilities。`*`なら省略可/`["*"]`)を追加する(この経路は`profile:self:read`で許可済み)。
- mcpは`granted_scopes`の代わりに、`/access/me`の`token_scopes`をツール公開(`shouldRegister`)・実行時の照合に使う(既に1リクエスト1回`/access/me`を呼んでいる)。取得できない場合の挙動は現状(granted_scopesを使う)にフォールバックしない=安全側(ツールを出さない)ではなく、既存の`access===null`時の扱いに揃える(要確認)。縮小したスコープのツールは、backend403→失効ではなく「許可されていない」としてmcp側で出さない・エラーにする。
- 反映: ツール一覧は毎リクエスト評価され、mcpアプリにキャッシュは無い。ただしlaravel/mcpは`tools/list_changed`通知を出さないため、**AIクライアント側のツール一覧の再取得はクライアント次第**(画面に「AIアプリ側の反映には再接続や再読込が必要な場合があります」と注記)。

### 決定5: API・画面
- `PATCH /users/me/integrations/{id}/scopes` 本文`{scopes: string[]}` → 200 `{data: <連携>}`(403: 管理者の拡大・他人、404、422: 停止済み・必須欠落・未知・検査違反は項目`scopes`)。一覧APIの各連携に`scopes`と`allows_write_scopes`(その連携で更新系を拡大できるか。mcp_clientは検証・認定の判定、個人トークンはtrue)を追加。
- 画面(「API・MCP連携」行メニュー「許可する操作を変更」。管理画面の連携一覧には縮小のみのメニューは今回出さない): ダイアログに、許可画面と同じチェックボックス群(必須の`profile`は固定、`allows_write_scopes=false`の更新系は「未検証のため選べません」)。保存で一覧を再取得。注記: 「変更はすぐ反映されます。AIアプリ側の表示には再接続が必要な場合があります。」。文言は「許可する操作」で統一(「権限」「スコープ」を使わない)。選択肢の表示名は既存の`SCOPE_LABELS`に揃える(許可画面との文言の不一致は別件として記録)。

## 独立レビューの反映(決定6〜14。上の決定3・4と食い違う場合はこちらが優先)
- **決定6 mcpの照合(決定4の確定)**: `/access/me`の`token_scopes`は、連携トークン(限定)ではabilities配列、通常ログイン(`*`)では`["*"]`を返す(OpenAPI・契約テストに反映)。mcpは`token_scopes`キーが**ある**ときはそれだけをスコープの正とし(`["*"]`は想定外としてツールなし)、**キーが無い**(旧backend。デプロイ順の互換)ときだけ従来の`granted_scopes`を使う。取得失敗(5xx・タイムアウト)は**安全側**: ツールを出さず、実行は「一時的に確認できません」を返す。照合は`token_scopes`(ability)とFeature/Permission(`hasEffectiveAccess`)の**両方**を満たすこと。`granted_scopes`列は残し(書き込みも継続)、`token_scopes`が無いときの読み取りにだけ使う。`handle()`は`access()`取得を先にする順序へ変える(`grantsScopes`の呼び出し元を全部洗う)。
- **決定7 縮小で連携が失効しない確認**: 各mcpツールの`requiredScopes()`が、そのツールが実際に叩く全backendエンドポイントの`ability:`を包含することを監査するテストを足す(縮小後に追加エンドポイントでbackend403→失効する事故を防ぐ)。失効条件(401/403での`TokenRevoker`)自体は本変更では変えない。
- **決定8 イベントへの項目追加**: `ApplicationIntegrationRegistered`に末尾nullableで`clientId`(string|null)・`isClientVerified`(bool|null。登録時のmcp署名のverified)・`claimScopes`(array|null。クライアントが要求した範囲=許可画面の上限)を追加(`AuthorizeMcpLinkHandler`→`RegisterIntegration`→集約`register()`へ渡す。個人トークンはnull)。`application_integrations`へ列`client_id`・`is_client_verified`・`claim_scopes`(json)を追加しProjectorで書く(リビルド対象。docs/16)。旧イベント(null)のデシリアライズを実ストアのシリアライザでテストする。
- **決定9 拡大の検査(mcp_client)**: 検査対象は**新たに追加するスコープの差分のみ**(既存の保有スコープは再検査しない。混在変更でも縮小は常に通る)。(a) 追加スコープは`claimScopes`の範囲内(null=旧連携は拡大不可→再接続を案内)、(b) 更新系の追加は`isClientVerified===true`または編集時点でそのclient_idが組織認定済み(`McpClientTrustPolicy`。認定解除後は更新系の拡大不可、縮小は可)、(c) Feature・Permissionは**所有者**について`McpLinkScopePolicy`相当で検査(操作者ではない)。個人トークンの拡大は列挙値のみ(登録時と同じ)。
- **決定10 認可**: 既存の`abortUnlessOwnerOrAdmin`(他人は403)を流用。所有者本人は拡大・縮小とも可。管理者(所有者でない)は**縮小のみ**で、拡大を含む変更(混在含む)は全体を403。新ルートに`ability:`を付けない(限定トークンからは`EnsureFullAccessOrExplicitAbility`で403のまま=連携自身が自分を広げられない。回帰テスト)。abilitiesの書き込みは、Handlerが所有者・状態(active)・トークンの存在を再取得して検証した上で、列挙値で検証済みのスコープだけを書く(クライアント入力をそのまま反映しない)。
- **決定11 整合・並行**: 集約でactive確認→`persist`→トークン`abilities`更新を同一トランザクション内で行う。連携のトークンが無い(失効・再発行の直後)場合は422で何も記録しない。Reissueとの競合でもスコープが失われない(集約`apply`)ことをテストする。abilityだけでは権限を超えられない(`feature.route`・`permission`が毎リクエスト再判定する二重防御)旨をdocs/25に記す。
- **決定12 原則1の扱い**: Sanctumトークンは認証情報(外部作用)で、イベント再生で再現する派生物ではない(Registered/Reissuedと同じ扱い)。`integration_scopes`(Projection)とトークンの`abilities`は、補正・リビルドで乖離しうるため、運用で`integration_scopes`を正としてabilitiesを合わせる運用コマンドは本変更では作らない(対象外。docs/25に注記)。
- **決定13 入力の正規化**: `scopes`は重複除去し`profile:self:read`は自動で含める(欠落しても422にしない)。現在と差分が無いときは200でイベントを出さない(監査にも残さない)。判定順: 404(連携なし)→403(他人・管理者の拡大)→422(停止済み・未知のスコープ・検査違反=項目`scopes`)。
- **決定14 画面の選択肢**: 選択肢の表示名は既存の`SCOPE_LABELS`(frontend)に揃える。許可画面(backendの`McpLinkScopePolicy::describe()`)との文言の不一致は別件として記録し、本変更では統一しない。一覧APIの`allows_write_scopes`は、`application_integrations`の列と、組織認定のclient_id一覧を**1回のクエリ**で引いて計算する(N+1にしない)。

## ユーザー指示による簡素化(2026-12-20「旧仕様を残す必要はありません」。決定6の互換部分を上書き)
- **mcpの旧方式への互換を持たない**: 照合は`/access/me`の`token_scopes`のみ。キー欠落時の`granted_scopes`フォールバックは作らない(キーが無い・`["*"]`・取得失敗はすべてツールなし/一時エラー)。mcpとbackendは同時にデプロイする前提。`mcp_user_backend_tokens.granted_scopes`列と、その読み書き(`BackendSession::grantedScopes`/`grantsScopes`・`LinkCallbackController`の書き込み)は**削除**する(mcpのマイグレーションで列を削除)。
- 旧イベントの互換: `ApplicationIntegrationRegistered`の追加項目はnullable(過去のイベントを読めるため)のままとするが、null(旧連携)の`mcp_client`は更新系・範囲外の拡大を不可とするだけで、旧方式の経路は設けない(再接続で解消)。

## テスト
- backend: 縮小(個人/mcp)で`abilities`が更新され次のリクエストから反映、拡大の検査(Feature・Permission・未検証・認定)、過去イベント(clientIdなし)の`mcp_client`は更新系の拡大不可、`profile`必須、停止済み不可、他人・管理者の拡大は403/管理者の縮小は可、冪等、再発行が新スコープ、Projectorリビルド、`/access/me`の`token_scopes`、契約テスト。
- mcp: `token_scopes`でツール公開が変わる(縮小でツールが消え、403失効にならない/拡大で出る)、`/access/me`取得失敗時の挙動。
- frontend: ダイアログ(正常・更新系の無効・422・必須固定)。画面はモック突合。

## 対象外
- 連携のabilitiesと`integration_scopes`を揃える運用コマンド(決定12)。
- 管理画面の連携一覧からの縮小操作、個人トークン登録時のPolicy検査の統一、許可画面とMy連携画面のスコープ文言の統一、AIクライアント側の一覧再取得の制御。

## ドキュメントへの影響
- docs/04・16(`integration_scopes`)・17(`application_integration.scopes_changed`・Registeredの項目)・25(UC-I002/新UC)・mcp/README.md。

## 実装結果(2026-12-20)
- backend 2895 / mcp 157 / frontend 2158 passed。API名は api-design の命名規則に合わせ `allows_write_scopes`(旧案 can_grant_write)、登録時の記録は `is_client_verified`/`isClientVerified`(旧案 clientVerified)。
- mcp: 取得失敗・キー欠落・`["*"]`ではツールが一覧に出ない(laravel/mcpが一覧と呼び出しで同じ`shouldRegister`を使うため、呼び出しは「見つからない」になる。「一時的に確認できません」の文言は`handle()`の直接呼び出し経路のみ)。ツールの必要スコープに、実際に叩くAPIのabilityが不足していた4ツールを是正(参照が必須に)。
- 別件(未対応): mcpの `GetMyCalendarTool`(/work-calendars)・`GetMyWorkScheduleTool`(/employee-shift-assignments)の呼び先がbackendに無い、`DELETE /attendance/days/{id}` にability指定が無い疑い。
- デプロイ: mcpとbackendは同時にデプロイ(mcpの`granted_scopes`列削除マイグレーションを含む)。
