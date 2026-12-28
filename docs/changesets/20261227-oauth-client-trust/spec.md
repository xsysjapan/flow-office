# 認定をOAuth2クライアントの「信頼」に一本化し、自動信頼ルール・ブロックを別に持つ

ステータス: 検討中
受け入れ条件: [acceptance.md](./acceptance.md)

## 変更要望(原文)
- 「個別に認定したアプリ(従来)について、今回追加した自動認定の仕組みの場合に認定済みで作成されていません。Oauth2クライアントでは未認定となっていますし、認定という仕組みを改めて一貫したものに見直したいです。実装案を出してください」(2026-12-27)
- 「MCPではなく、OAuth2の信頼性として管理するのと、DCRで自動的に信頼する基準を分けてください。また管理画面も含めてわかりやすい実装案を再度提案してください」(2026-12-27)
- 「信頼に改めてください。自動信頼は初回登録時のルールとして扱い、後からは信頼性の変更はできません。一般ユーザーでも信頼性は変更できて構いません。クライアントはOAuth2クライアントとして、他の意味で使わないようにしてください。信頼はリダイレクトURLで管理します。リフレッシュトークンのローテーションは信頼でもクライアント別でも設定できるようにしてください」(2026-12-27)
- 「後から信頼性を変えられないのは自動信頼の設定を変えた時にクライアントに影響しないという意味です」(2026-12-27)
- 確認への回答(2026-12-27): ルールは初回登録時だけ / ルールの条件は完全一致のみ / 「入れ替えなし」は一般ユーザーも変更できる / 移行では、いまの認定と事前登録クライアントのURLを信頼済みに移す
- 「念の為一般ユーザーのトークン管理と管理者のアプリケーション管理を既存のメジャーなアプリを参考にして今回の実装をレビューしてください。」→ レビューの結果、管理者のみにする案を提示したが、「当初の仕様でお願いします」(2026-12-28)
- 「OAuth2クライアントと自動信頼ルールで十分にわかりやすかったですね。すみません。戻してください。ただしそのほかは今決定した通りで良いです。」(2026-12-28。直前の用語「アプリケーションクライアント」「信頼ルール」を、「OAuth2クライアント」「自動信頼ルール」に戻す。他の決定は維持)
- (直前の指示・用語は旧称のまま引用)「用語を統一させてください。信頼ルールと、アプリケーションクライアントといいますね。信頼ルールは管理者のみ変更可能で、一般ユーザーはアプリケーションクライアントの信頼のみ設定できます。アプリケーションクライアントのブロックは管理者のみ設定できて無効化・削除とは別の状態としてください。」(2026-12-28)

この変更セットは `20261227-trusted-destination`(PR #148 でマージ済み。接続先の認定)を置き換える。

## 背景・目的
認定の状態が3か所に別々にあり、画面ごとに見ているものが違う(調査: 2026-12-27)。
- A. mcpの `verified`(DCRでないこと) / B. `client_id` 単位の認定(`mcp_trusted_clients`) / C. 接続先の認定(`mcp_trusted_destinations`)。
- DCRで作られ、Cの接続先で許可されたクライアントは、許可画面では「認定済み」、OAuthアプリ画面では「未認定」、従来の一覧には出ない。解除の意味も不揃い。
目的: 信頼を **OAuth2クライアントの状態1つ**にし、DCRで新しく登録されたクライアントの初期状態は **自動信頼ルール**(別の部品・初回登録時だけ評価)で決め、使わせたくないクライアントは **ブロック**(無効化・削除とは別の状態)で止める。画面・判定・用語を一貫させる。

## 用語(この変更セットで確定する。`docs/35` の用語表へ反映)
- **OAuth2クライアント**: `client_id` を持つ登録情報。「クライアント」は、この意味だけに使う。AIアプリ(Claude・ChatGPT・Muse)は「AIアプリ」、利用者との結び付きは「連携」と書く。
- **信頼**: OAuth2クライアントの状態(「信頼済み」/「未信頼」)。信頼済みなら、許可のとき更新系スコープを選べる。旧「認定」「検証済み」「接続先の認定」「組織でこのアプリの利用を認める」は、すべて「信頼」に統一する。
- **自動信頼ルール**: 「このリダイレクトURL(完全一致)で新しく登録されたOAuth2クライアントは、信頼済みにする」という初期設定のルール。初期の更新用の鍵の扱いも持つ。
- **ブロック**: OAuth2クライアントの状態(「通常」/「ブロック中」)。信頼とは別の軸。管理者だけが設定する。
- **更新用の鍵の扱い**: リフレッシュトークンを「入れ替える」/「入れ替えない」。
- **無効化**(連携の一時停止。既存)・**削除**(OAuth2クライアントの登録を消し、連携を失効させる。既存)は、ブロックとは別の操作。

## 現状(As-Is)
- 判定: `backend/app/Domain/Integration/Services/McpClientTrustPolicy.php`(`isVerified` = mcp verified OR client_id認定 OR 全URIが認定済み接続先)。
- 保存: `mcp_trusted_clients`(`McpClientTrustProjector`)、`mcp_trusted_destinations`(`McpDestinationTrustProjector`)、連携の `is_client_verified`(`AuthorizeMcpLinkHandler`。mcpの署名値のみ)・`redirect_uris`(`20261227-trusted-destination` で追加)。
- 書き込み: 許可画面の認定(`McpLinkController::certify`)、認定依頼の承認(`TrustMcpClientOnWorkflowRequestApprovedReactor`)、OAuthアプリ登録時の certify(`TrustMcpClientOnMcpClientRegisteredReactor`)、接続先の管理(`McpDestinationController`)。
- 読み取り: `OAuthClientDirectory`(OAuthアプリ画面の `is_certified` は client_id認定のみ)、`McpLinkController::show`、`IntegrationScopeChangePolicy`、`RefreshTokenPolicyResolver`、`/access/me` の `refresh_token_policy`。
- **DCRはmcpのDBにだけ記録され、backendはDCRの登録を知らない**(`mcp_client.registered` は管理者がOAuthアプリ画面から登録したときだけ。mcpとbackendはDBを共有しない)。backendがクライアントを初めて知るのは、署名付きの許可リクエスト(`client_id`・`redirect_uris` クレーム)を受け取るとき。
- 既存の無効化: 連携の無効化は、トークンを残し、API・MCPの呼び出しを403(`integration_disabled`)で止め、有効化で即時に戻る(`20261224-integration-disable-enable-delete`)。ブロックはこれと同じ作りにする。

## 設計前提の検証
- 正データ: 信頼・ブロック・自動信頼ルール・更新用の鍵の扱いは、すべてbackendのイベント(原則18。セキュリティに関わる設定のため除外しない)。mcpには保存しない。信頼の「根拠」(ルール/管理者登録/手動)は、イベントの値として持つ。
- 定義と実態: 「信頼/認定」の語が、`mcp_client.trust`(権限)・`McpClientTrust*`・`mcp_trusted_*`・画面の「認定」に混在。`is_client_verified` は名前に反して、mcpのDCR由来の値だけを持つ。
- イベントの意味: `mcp_client.trusted` は「client_idの認定」と「接続先の自動認定のきっかけ」の2つを兼ねている。
- 原因の分類: 設計の誤り(信頼の保存先が3通り・書き込み経路ごとに別の判定)。対症療法(OAuthアプリ画面の表示だけ直す)ではなく、状態をOAuth2クライアント1つに統一し、初期状態の決め方を自動信頼ルールとして分離する。
- 過去データの影響(旧コードの書き手を確認): `mcp_client.trusted`/`untrusted`/`trust_requested`・`mcp_destination.*`・`application_integration.registered`(`isClientVerified`・`redirectUris`)が本番に存在しうる。→ 「移行」(過去のイベント履歴を作り直す。読み取り時の読み替えは作らない)。
- 外部の標準・実装との比較(2026-12-28調査): 主要サービス(Entra・Google・GitHub・Slack)は組織への信頼を管理者のみにする。当変更セットは、ユーザーの指示(2026-12-28「当初の仕様」)で、**OAuth2クライアントの信頼と更新用の鍵の扱いを一般ユーザーも変更可**とする。リスク(誰でも信頼すると、全員の許可画面で更新系スコープが選べる。「入れ替えない」はRFC 9700・MCP仕様の例外)は承知のうえの判断で、緩和として、変更者・日時・根拠を画面と監査ログに残す。ブロックと自動信頼ルールは管理者のみ(ユーザーの指示)。

## 仕様検討

### 論点1: 信頼の単位
- 選択肢: A. OAuth2クライアント(client_id) / B. リダイレクトURL(状態を持つ) / C. 両方。
- 決定: A。信頼の状態はOAuth2クライアントが持つ。リダイレクトURLは**自動信頼ルールの条件**としてだけ使う(ユーザーの指示「自動信頼ルール」「一般ユーザーはOAuth2クライアントの信頼のみ設定できます」)。Museのように接続のたびに新しいクライアントができても、自動信頼ルールがそのURLに一致すれば、**登録時に信頼済みで作られる**。
- 理由: 今回の食い違い(DCRで作られたクライアントが未認定になる)の原因は、判定が毎回導出される別の仕組みだったため。クライアントが状態を持てば、画面は1つの元データを見るだけになる。
- 未確定・要確認事項: なし

### 論点2: 自動信頼ルールは「初回登録時だけ」
- 決定: ルールは、OAuth2クライアントが**初めて記録されたとき**に1回だけ評価し、結果(信頼済み/未信頼・根拠・初期の更新用の鍵の扱い)をクライアントの状態として記録する。ルールの作成・削除は、すでに記録されたクライアントに影響しない(ユーザーの確認: 「自動信頼の設定を変えた時にクライアントに影響しない」)。後からの信頼の変更は、人が行う。
- 理由: 信頼の履歴(誰が・いつ・何の根拠で)がクライアントのイベントに残り、ルール変更で状態が勝手に変わらない。
- 未確定・要確認事項: なし

### 論点3: 「初回登録」はいつか(backendの制約)
- 選択肢: A. mcpがDCR登録時にbackendへ通知する(mcpがbackendに依存し、登録の可用性が下がる。DBも別) / B. backendがそのclient_idを**初めて受け取った時**(最初のMCP連携の許可)を初回とする / C. 管理画面を開いたときに取得して記録する(GETで書き込む。原則17に反する)。
- 決定: B。許可画面の表示は、記録の有無にかかわらず同じ判定(`AutoTrustRulePolicy`。未記録のクライアントは「ルールに合えば信頼済み」と扱う)を使い、連携を許可した同じトランザクションで、同期Reactor `RecordApplicationClientOnIntegrationRegistered` が、未記録のクライアントを評価結果で記録する(記録済みは触らない。冪等)。管理者が管理画面から登録したクライアントは、登録のCommandで記録する。
- 理由: DCRの直後に許可が行われるのが通常の流れのため、実質的に登録直後と同じ。mcpをbackendに依存させない。表示・許可・記録が同じ判定関数を使うため、結果が食い違わない。
- 未確定・要確認事項: なし(DCRしたがまだ許可されていないクライアントは、管理画面に「未接続。自動信頼ルールに一致します/しません」と表示する。記録がまだ無いことを隠さない)

### 論点4: 誰が何を変更できるか(ユーザーの指示どおり)
| 操作 | 誰が |
|---|---|
| OAuth2クライアントの信頼・信頼解除 | ログイン済みの全ユーザー |
| OAuth2クライアントの更新用の鍵の扱いの変更 | ログイン済みの全ユーザー |
| OAuth2クライアントのブロック・ブロック解除 | 管理者のみ |
| 自動信頼ルールの作成・削除 | 管理者のみ |
- 決定: 上表。管理者の権限は既存の `mcp_client.trust`(キーは変えず、表示名を「自動信頼ルールとブロックの管理」に改める)。全ユーザーが行う操作は権限を要求せず、ログインのみ。すべて、変更者・日時を記録し、画面と監査ログに出す。
- 理由: ユーザーの指示。
- 未確定・要確認事項: なし(リスクは「設計前提の検証」に記載。ユーザーは承知)

### 論点5: ブロック(信頼とは別の軸)
- 選択肢: A. 信頼を3状態(未信頼/信頼済み/ブロック)にする / B. 信頼とは別の軸(通常/ブロック中)にする。
- 決定: B。理由: 信頼は全ユーザーが変更でき、ブロックは管理者のみのため、同じ項目にすると、一般ユーザーが信頼を操作することでブロックを外せてしまう。ブロックは信頼の状態と独立に保持し、ブロック中は信頼の状態にかかわらず止める。
- 効果(連携の無効化と同じ作り。トークンは失効させず、解除で即時に戻る): (1) 許可画面: 新しい許可を拒否し「このOAuth2クライアントはブロックされています」と表示。 (2) すでにある連携: トークンは残り、更新はできるが、API・MCPの呼び出しは403(理由コード `client_blocked`)で止め、専用の文言を返す(連携の無効化 `integration_disabled` と同じ扱い。mcpは理由コードを増やすだけ)。 (3) ブロック解除で、再接続なしで元に戻る。
- 無効化・削除との違い: 無効化=1つの連携(本人または管理者)、ブロック=OAuth2クライアント単位(そのクライアントの全連携)、削除=登録そのものを消し連携を失効(戻せない)。画面で3つを区別して説明する。
- 理由: ユーザーの指示(無効化・削除とは別の状態)。
- 未確定・要確認事項: なし

### 論点6: 更新用の鍵の扱い
- 決定: OAuth2クライアントごとの値(`rotate`/`reuse`)を持つ。初期値は、登録時に評価した自動信頼ルールの初期値(複数のURLがあれば、全てのURLが一致するルールのうち全てが `reuse` のときだけ `reuse`。それ以外は `rotate`)。ルールのあとからの変更は、すでにあるクライアントに影響しない(論点2)。ログイン済みなら誰でも変更できる(当初の仕様)。機密クライアントは従来どおり常に入れ替えない。毎回、クライアントの値から導出し、次の更新から効く。`/access/me` の `refresh_token_policy` は、連携のクライアントの値(クライアント不明は `null`)。
- 理由: ユーザーの指示「信頼でもクライアント別でも設定できる」。自動信頼ルール側で初期値、クライアント側で個別変更という形で、両方を満たす。
- 未確定・要確認事項: なし

### 論点7: 認定依頼(ワークフロー)の扱い
- 決定: 廃止する。信頼は誰でも変更できるため、依頼→承認の流れは意味がない。`mcp_client.trust_requested`・`RequestMcpClientTrust`・関連Reactor・ワークフロー種別を廃止し、許可画面の依頼ボタンは「このOAuth2クライアントを信頼する」に置き換える。
- 理由: 論点4の結果。
- 未確定・要確認事項: なし

### 論点8: 操作フローとUI
- **一般ユーザー**:
  - 許可画面(`/mcp-link`): リダイレクトURL・名乗っている名前・信頼の状態(根拠・信頼した人・日時)。未信頼なら「このOAuth2クライアントを信頼する」(確認ダイアログ。「この設定は、このOAuth2クライアントを使う全員に適用されます」)。ブロック中は許可できない。
  - 「API・MCP連携」(`MyIntegrationsPage`): MCP連携の行に、OAuth2クライアントの信頼・ブロックの状態と更新用の鍵の扱い(「入れ替えない」は注意書き付き)を表示。⋯「信頼を変える」「更新用の鍵の扱いを変える」。
- **管理者**: 管理メニューの「OAuthクライアント」画面を「OAuth2クライアント」に改め、2タブ: [OAuth2クライアント] [自動信頼ルール]。AI連携の設定画面からは、認定のセクションをすべて外し、接続用URLと手順だけにする(「信頼の管理はOAuth2クライアント画面」と案内)。

モック(ASCII。`assets/mock.md` にも置く):

```
OAuth2クライアント                          [ 登録 ]
[ OAuth2クライアント ] [ 自動信頼ルール ]

名前    登録       種別  リダイレクトURL            信頼     状態      更新用の鍵   操作
Muse    自動(DCR)  公開  agent.meta.ai/…/callback  信頼済み 通常      入れ替えない  ⋯
 └ 信頼の根拠: 自動信頼ルール「Muse」(12/27 8:10)
Foo     自動(DCR)  公開  foo.example/cb            未信頼   通常      入れ替える    ⋯
Bar     自動(DCR)  公開  (未接続)                  (ルールに一致)  通常  —          ⋯
Claude  管理者     機密  claude.ai/…/callback      信頼済み ブロック中 入れ替えない  ⋯
  ⋯(管理者): 信頼する/信頼を解除・ブロック/ブロックを解除・更新用の鍵の扱い・編集・削除
  ⋯(一般ユーザーが開ける範囲=許可画面・API・MCP連携から): 信頼する/信頼を解除・更新用の鍵の扱い

自動信頼ルール                                                     [ ルールを追加 ]
リダイレクトURL(完全一致)               名前  初期の更新用の鍵  作成者・日時      操作
https://agent.meta.ai/api/hatch/oauth/callback Muse 入れ替えない  Test Admin 12/27  ⋯ 削除
 注: 「ルールは、OAuth2クライアントが初めて登録されたときだけ使われます。ルールを変えても、すでに登録されたクライアントの信頼は変わりません。」
```
- 部品・文言・状態: `ui-writing`・`ui-interaction-patterns`(§2.27 狭い幅: 表のカード表示は作らない。列幅は実画面で測る。`delegate-implementer` 6.5)・`ui-design-system`。0件・読み込み・エラー・権限なしを実装。「入れ替えない」には、従来の警告文を出す。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)

### A. OAuth2クライアントの状態(新ドメイン要素)
1. 集約 `OAuthClient`(`App\Domain\Integration`)。キーはmcpが発番した `client_id`。状態: `trusted`(bool)・`trustBasis`(`rule`|`admin_registered`|`manual`|`migrated`|`none`)・`blocked`(bool)・`refreshTokenPolicy`(`rotate`|`reuse`)。
2. イベント:
   - `oauth_client.recorded`(clientId・clientName・redirectUris・trusted・trustBasis・ruleIds・refreshTokenPolicy)— DCRのクライアントをbackendが初めて知った事実と初期状態。
   - `oauth_client.registered`(既存の `mcp_client.registered` を改名。`certify` を `trusted` に改める。管理者の登録の事実と初期状態。コンストラクタに `refreshTokenPolicy` を足す)。
   - `oauth_client.trusted`・`oauth_client.untrusted`(changedByUserId・changedByUserName)。
   - `oauth_client.blocked`・`oauth_client.unblocked`(changedByUserId・changedByUserName・note?)。
   - `oauth_client.refresh_policy_changed`(previous・current・changedBy)。
   - `oauth_client.deleted`(既存の `mcp_client.deleted` を改名)。
3. Command(原則17: 1操作=1Command): `RecordOAuthClient`(未記録のときだけ。ルール評価の結果で初期状態を決める。冪等)、`TrustOAuthClient`・`UntrustOAuthClient`(未記録なら `recorded` を先に作る=記録と信頼を1回で。同じ状態なら何もしない)、`BlockOAuthClient`・`UnblockOAuthClient`(管理者の権限を検査。同じ状態なら何もしない)、`ChangeOAuthClientRefreshPolicy`。
4. ReadModel `oauth_client_states`(client_id 主キー・client_name・redirect_uris json・trusted・trust_basis・blocked・refresh_token_policy・recorded_at・trusted_changed_by_user_id/name・trusted_changed_at・blocked_changed_by_user_id/name・blocked_changed_at)。Projectorで再生成できる。

### B. 自動信頼ルール
5. 集約 `OAuthAutoTrustRule`(ruleId UUID)。イベント `oauth_auto_trust_rule.created`(redirectUrl(完全一致)・label・initialRefreshTokenPolicy・createdByUserId/name)・`oauth_auto_trust_rule.deleted`。同じURLの重複は422。ルールの編集はなし(削除→作成)。ReadModel `oauth_auto_trust_rules`。URLの正規化・検証は `20261227-trusted-destination` の `McpDestinationUri` を流用して改名(https のみ・localhost/127.0.0.1 の http 可・クエリ/フラグメント/ワイルドカードなし・2048字以内)。管理者のみ(`mcp_client.trust`)。
6. 評価 `AutoTrustRulePolicy::initialStateFor(redirectUris)`: 空でなく、**全てのURL**が、完全一致するルールを持つなら `trusted=true`・basis=`rule`・初期の更新用の鍵は論点6の規則。それ以外は `trusted=false`・basis=`none`・`rotate`。純粋関数(ルール一覧だけを読む)で、単独でテストできる。

### C. 判定と連鎖
7. `ApplicationClientTrustPolicy::stateOf(clientId, redirectUris)`: 記録済みならその状態、未記録なら `AutoTrustRulePolicy` の評価結果(表示用の予測。`recorded=false`)。許可画面の表示・許可(`McpLinkScopePolicy`)・許可する操作の拡大(`IntegrationScopeChangePolicy`)・管理画面の「信頼」列は、すべてこの関数だけを使う。mcpの `verified`(署名)・旧client_id認定・旧接続先の認定は使わない。
8. `AuthorizeMcpLinkHandler`: 判定は `stateOf`。ブロック中なら422(`client_blocked`)。同期Reactor `RecordOAuthClientOnIntegrationRegistered`(`application_integration.registered` を購読)が `RecordOAuthClient` を発行(原則15。1回の許可=1Command+連鎖で1トランザクション)。`application_integration.registered` の `isClientVerified`・`redirectUris`(`20261227-trusted-destination` で追加)は廃止し、`clientId` だけを持つ。
9. 管理者のクライアント登録(`RegisterMcpClient`→`oauth_client.registered`): 信頼のチェック(既定は真)を `trusted` として記録(basis=`admin_registered`)。
10. ブロックの効果: ① `/access/me` とAPI・MCPの呼び出しの認可層(連携の無効化 `integration_disabled` を判定している箇所)に、OAuth2クライアントのブロック判定を足し、403(`client_blocked`)で止める。mcpは `client_blocked` を `integration_disabled` と同じ扱い(トークンを失効させず、専用文言)にする。 ② 許可画面・許可(論点5)。③ 更新(リフレッシュ)は、連携の無効化と同じく通す(トークンは残る)。
11. 許可画面のAPI: `redirect_uris`・`client_state`(trusted・trust_basis・blocked・recorded・信頼した人・日時)・`is_client_trusted`・`is_client_blocked`(bool。`is_*` 命名)。ログイン済みユーザー向け: `POST /oauth-clients/{clientId}/trust`・`DELETE …/trust`・`PATCH …/refresh-policy`。管理者向け: `POST/DELETE /admin/oauth-clients/{clientId}/block`、`GET/POST/DELETE /admin/oauth-auto-trust-rules`、OAuth2クライアントの一覧(`OAuthClientDirectory`)に `trust`・`blocked`・`trust_basis`・更新用の鍵の扱い・信頼の変更者/日時・未接続のときの `rule_match` を足す(`is_certified` は廃止)。
12. 「API・MCP連携」の連携一覧API(本人)に、MCP連携の `client_state` を足す。

### D. 更新用の鍵の扱い
13. `RefreshTokenPolicyResolver`: 連携の `client_id` の `oauth_client_states.refresh_token_policy`(記録なしは `rotate`)。`/access/me` の `refresh_token_policy`(`rotate`/`reuse`/`null`)は従来の形のまま。mcpのリフレッシュ処理は変更なし(`reuse` なら入れ替えなしで更新する既存の処理)。

### E. 廃止するもの
14. `mcp_trusted_clients`・`McpClientTrust*`(`mcp_client.trusted`/`untrusted`/`trust_requested`)・`McpDestinationTrust*`(`mcp_destination.*`・`mcp_trusted_destinations`・`/admin/mcp-destinations`・`/admin/mcp-clients/certified`・`/uncertify`・`certify`・`certification-requests`)・認定依頼のワークフロー種別と関連Reactor・`is_client_verified`・`application_integrations.redirect_uris`・`McpClientTrustPolicy` の旧判定・画面の「認定したアプリ」「認定した接続先」「個別に認定したアプリ(従来)」。mcpの署名クレーム `verified` は、管理画面の「登録」列(自動/管理者)の表示用に残すだけ。

### F. 移行(過去のイベント履歴を作り直す。`data-correction`。移行イベントは作らない)
15. 既存のOAuth2クライアントを全て(mcpの内部API `GET /internal/clients` で取得)、`oauth_client.recorded`(または管理者登録の `oauth_client.registered`)として作る。`trusted` = (client_idの認定が `mcp_client.trusted` にあり `untrusted` されていない)OR(事前登録=`dynamically_registered=false`)OR(移行後のルール(下)に全URLが一致)。basis=`migrated`。元の認定者・日時を引き継ぐ。`refreshTokenPolicy`: 移行後のルールの規則。
16. `mcp_destination.trusted`/`untrusted`/`refresh_policy_changed` → `oauth_auto_trust_rule.created`/`deleted` へ作り直す(認定→created、解除→deleted。更新用の鍵の扱いの変更は、作成イベントの初期値に畳み込む)。
17. `application_integration.registered` から `isClientVerified`・`redirectUris` を除く(ペイロードを作り直す)。`clientId` が無いものは、mcpの内部APIで補えれば補い、補えなければそのまま(信頼は `none`)。診断として件数を出す(値は出さない)。
18. `mcp_client.trust_requested` と関連ワークフロー: 未完了の依頼は、移行コマンドが取り下げ(システム操作)にし、件数を診断に出す。廃止したイベントの再生での扱い(読み飛ばし)が原則2(再生成できる)と矛盾しないことを実装担当が確認し、矛盾する場合は止めて報告する。
19. `mcp_client.registered`・`mcp_client.deleted` は `oauth_client.registered`・`oauth_client.deleted` へ改名(過去のイベントも作り直す)。権限キー `mcp_client.trust` は変えない。
20. 管理画面の運用コマンドから、試し実行→本実行の順で行う(CLIだけにしない)。試し実行は本実行の停止条件を先に検出する。**本番の本実行は、ユーザーの許可を得てから行う**。デプロイ前に本番へ確かめるSELECTを `docs/27` に書く。

## 受け入れ条件
[acceptance.md](./acceptance.md)

## 対象外
- ホスト一致・パス前方一致のルール(完全一致のみ)。ルールの編集(削除→作成)。
- 権限キー `mcp_client.trust` の改名。DCRそのもの・リダイレクトドメインの許可リスト(`MCP_REDIRECT_DOMAINS`)・機密クライアントの更新・公開クライアントの再利用検知の変更。
- DCR登録時にbackendへ通知する仕組み(論点3)。信頼の変更を管理者のみにする案(2026-12-28にユーザーが見送り)。
- 信頼済みへの変更に、承認や通知を足すこと(緩和は、変更者・日時の表示と監査ログのみ)。

## ドキュメントへの影響
`docs/04`(権限の表示名)・`docs/16`(新テーブル・廃止テーブル・`application_integrations`)・`docs/17`(イベントの追加・廃止・改名)・`docs/25`(UC-I005の全面更新: 信頼・自動信頼ルール・ブロック・更新用の鍵・解除の意味・Museの設定例)・`docs/27`(デプロイ前のSELECT・移行・確認SQL・戻し方)・`docs/35`(用語表: OAuth2クライアント・信頼・自動信頼ルール・ブロック・更新用の鍵。旧語の廃止)。

## モック・アセット
`assets/mock.md`(論点8のASCIIモック)。

## 実装対象
- backend: `App\Domain\Integration`(集約2・Command・Event・Handler・Projector・Reactor・Policy・Resolver)、migration、`OAuthClientDirectory`、API・OpenAPI、ブロックの認可層、移行の運用コマンド、テスト。
- mcp: `client_blocked` の扱い(`integration_disabled` と同じ)・`verified` クレームの扱い(表示用のみ)。
- frontend: OAuth2クライアント管理(2タブ)・許可画面・API・MCP連携・AI連携の設定(認定セクション削除)・api/hooks/types/stories/tests。

## 検証方法
`php artisan test --parallel`(backend)・`php artisan test`(mcp)・`npx vitest run --project=unit`・`npx tsc -b`・`npx oxlint`。実機(backend+mcp+frontend): DCR→初回許可でルールにより信頼済みになり依頼なし・一般ユーザーによる信頼/解除・更新用の鍵の変更・管理者のブロック(許可の拒否・既存連携の呼び出しが403・解除で復帰)・1280px/375pxの画面。移行は、本番に近い形のデータで試し実行→本実行(本番の本実行はユーザーの許可後)。

## レビュー履歴
- 2026-12-27 初版(信頼の単位をリダイレクトURLとした案)。
- 2026-12-28 全面改訂: ユーザーの指示(用語の統一(のち撤回し元の用語へ)・信頼の単位をOAuth2クライアントに変更・自動信頼ルールは管理者のみ・一般ユーザーはクライアントの信頼を変更可・ブロックは管理者のみで無効化/削除とは別)。主要サービス・標準との比較レビューを反映(変更を管理者のみにする案は、ユーザーが見送り)。フォルダ名を `20261227-oauth-client-trust` に改めた。2026-12-28 用語を「OAuth2クライアント」「自動信頼ルール」に戻した(他の決定は維持)。独立した設計レビューは実施中。

## 実装結果
未着手
