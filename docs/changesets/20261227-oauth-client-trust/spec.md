# 認定をOAuth2クライアントの「信頼」に一本化し、自動信頼ルール・ブロックを別に持つ

ステータス: 完了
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
- **自動信頼ルール**: リダイレクトURL(完全一致)ごとに1つ持つ初期設定。「このリダイレクトURLで新しく登録されたOAuth2クライアントを、最初から信頼済みにするか(初期の信頼)」と「初期のリフレッシュトークンの更新方式」を決める。**管理者が登録できる。また、新しいリダイレクトURLを初めて認識すると、未信頼(初期の信頼=未信頼・リフレッシュトークン=毎回更新)で自動作成される**(ユーザーの指示 2026-12-28)。管理者が後から初期の信頼を「信頼済み」に変えると、以後そのURLで新しく登録されるOAuth2クライアントが信頼済みで作られる。
- **ブロック**: OAuth2クライアントの状態(「通常」/「ブロック中」)。信頼とは別の軸。管理者だけが設定する。
- **リフレッシュトークンの更新方式**: リフレッシュトークンを「毎回更新」/「固定」。
- **無効化**(連携の一時停止。既存)・**削除**(OAuth2クライアントの登録を消し、連携を失効させる。既存)は、ブロックとは別の操作。

## 現状(As-Is)
- 判定: `backend/app/Domain/Integration/Services/McpClientTrustPolicy.php`(`isVerified` = mcp verified OR client_id認定 OR 全URIが認定済み接続先)。
- 保存: `mcp_trusted_clients`(`McpClientTrustProjector`)、`mcp_trusted_destinations`(`McpDestinationTrustProjector`)、連携の `is_client_verified`(`AuthorizeMcpLinkHandler`。mcpの署名値のみ)・`redirect_uris`(`20261227-trusted-destination` で追加)。
- 書き込み: 許可画面の認定(`McpLinkController::certify`)、認定依頼の承認(`TrustMcpClientOnWorkflowRequestApprovedReactor`)、OAuthアプリ登録時の certify(`TrustMcpClientOnMcpClientRegisteredReactor`)、接続先の管理(`McpDestinationController`)。
- 読み取り: `OAuthClientDirectory`(OAuthアプリ画面の `is_certified` は client_id認定のみ)、`McpLinkController::show`、`IntegrationScopeChangePolicy`、`RefreshTokenPolicyResolver`、`/access/me` の `refresh_token_policy`。
- **DCRはmcpのDBにだけ記録され、backendはDCRの登録を知らない**(`mcp_client.registered` は管理者がOAuthアプリ画面から登録したときだけ。mcpとbackendはDBを共有しない)。backendがクライアントを初めて知るのは、署名付きの許可リクエスト(`client_id`・`redirect_uris` クレーム)を受け取るとき。
- 既存の無効化: 連携の無効化は、トークンを残し、API・MCPの呼び出しを403(`integration_disabled`)で止め、有効化で即時に戻る(`20261224-integration-disable-enable-delete`)。ブロックはこれと同じ作りにする。

## 設計前提の検証
- 正データ: 信頼・ブロック・自動信頼ルール・リフレッシュトークンの更新方式は、すべてbackendのイベント(原則18。セキュリティに関わる設定のため除外しない)。mcpには保存しない。信頼の「根拠」(ルール/管理者登録/手動)は、イベントの値として持つ。
- 定義と実態: 「信頼/認定」の語が、`mcp_client.trust`(権限)・`McpClientTrust*`・`mcp_trusted_*`・画面の「認定」に混在。`is_client_verified` は名前に反して、mcpのDCR由来の値だけを持つ。
- イベントの意味: `mcp_client.trusted` は「client_idの認定」と「接続先の自動認定のきっかけ」の2つを兼ねている。
- 原因の分類: 設計の誤り(信頼の保存先が3通り・書き込み経路ごとに別の判定)。対症療法(OAuthアプリ画面の表示だけ直す)ではなく、状態をOAuth2クライアント1つに統一し、初期状態の決め方を自動信頼ルールとして分離する。
- 過去データの影響(旧コードの書き手を確認): `mcp_client.trusted`/`untrusted`/`trust_requested`・`mcp_destination.*`・`application_integration.registered`(`isClientVerified`・`redirectUris`)が本番に存在しうる。→ 「移行」(過去のイベント履歴を作り直す。読み取り時の読み替えは作らない)。
- 外部の標準・実装との比較(2026-12-28調査): 主要サービス(Entra・Google・GitHub・Slack)は組織への信頼を管理者のみにする。当変更セットは、ユーザーの指示(2026-12-28「当初の仕様」)で、**OAuth2クライアントの信頼とリフレッシュトークンの更新方式を一般ユーザーも変更可**とする。リスク(誰でも信頼すると、全員の許可画面で更新系スコープが選べる。「固定」はRFC 9700・MCP仕様の例外)は承知のうえの判断で、緩和として、変更者・日時・根拠を画面と監査ログに残す。ブロックと自動信頼ルールは管理者のみ(ユーザーの指示)。

## 仕様検討

### 論点1: 信頼の単位
- 選択肢: A. OAuth2クライアント(client_id) / B. リダイレクトURL(状態を持つ) / C. 両方。
- 決定: A。信頼の状態はOAuth2クライアントが持つ。リダイレクトURLは**自動信頼ルールの条件**としてだけ使う(ユーザーの指示「自動信頼ルール」「一般ユーザーはOAuth2クライアントの信頼のみ設定できます」)。Museのように接続のたびに新しいクライアントができても、自動信頼ルールがそのURLに一致すれば、**登録時に信頼済みで作られる**。
- 理由: 今回の食い違い(DCRで作られたクライアントが未認定になる)の原因は、判定が毎回導出される別の仕組みだったため。クライアントが状態を持てば、画面は1つの元データを見るだけになる。
- 未確定・要確認事項: なし

### 論点2: 自動信頼ルールは「初回登録時だけ」、ルールは認識したURLで自動作成される
- 決定: ルールは、OAuth2クライアントが**初めて記録されたとき**に1回だけ評価し、結果(信頼済み/未信頼・根拠・初期のリフレッシュトークンの更新方式)をクライアントの状態として記録する。ルールの登録・変更・削除は、すでに記録されたクライアントに影響しない(ユーザーの確認: 「自動信頼の設定を変えた時にクライアントに影響しない」)。後からの信頼の変更は、人が行う。**評価のとき、そのクライアントのリダイレクトURLにルールが無ければ、未信頼のルールを自動作成する**(同じトランザクション内の同期Reactor)。したがって、管理者は、自動作成されたルールを見て、「信頼済み」に変えるだけでよい(例: 初めてのMuseの接続でURLのルールが未信頼で作られる→管理者が信頼済みに変える→次のMuseの接続から信頼済みで作られる。最初に作られたクライアントは未信頼のままで、一般ユーザーが個別に信頼する)。
- 理由: 信頼の履歴(誰が・いつ・何の根拠で)がクライアントのイベントに残り、ルール変更で状態が勝手に変わらない。
- 未確定・要確認事項: なし

### 論点3: 「初回登録」はいつか(backendの制約)
- 選択肢: A. mcpがDCR登録時にbackendへ通知する(mcpがbackendに依存し、登録の可用性が下がる。DBも別) / B. backendがそのclient_idを**初めて受け取った時**(最初のMCP連携の許可)を初回とする / C. 管理画面を開いたときに取得して記録する(GETで書き込む。原則17に反する)。
- 決定: B。許可画面の表示は、記録の有無にかかわらず同じ判定(`AutoTrustRulePolicy`。未記録のクライアントは「ルールに合えば信頼済み」と扱う)を使い、連携を許可した同じトランザクションで、同期Reactor `RecordApplicationClientOnIntegrationRegistered` が、未記録のクライアントを評価結果で記録する(記録済みは触らない。冪等)。管理者が管理画面から登録したクライアントは、登録のCommandで記録する。**事前登録のクライアント**(mcpの署名クレーム `verified`=DCRでない。管理画面の登録のほか、CLI `mcp:register-client` で作るClaude・ChatGPTなどを含む)は、初回の記録のとき、ルールに関係なく信頼済み(basis=`pre_registered`)で作る(従来の「検証済み」の挙動を保つ。レビュー指摘H2)。
- 理由: DCRの直後に許可が行われるのが通常の流れのため、実質的に登録直後と同じ。mcpをbackendに依存させない。表示・許可・記録が同じ判定関数を使うため、結果が食い違わない。
- 未確定・要確認事項: なし(DCRしたがまだ許可されていないクライアントは、管理画面に「未接続。自動信頼ルールに一致します/しません」と表示する。記録がまだ無いことを隠さない)

### 論点4: 誰が何を変更できるか(ユーザーの指示どおり)
| 操作 | 誰が |
|---|---|
| OAuth2クライアントの信頼・信頼解除 | ログイン済みの全ユーザー |
| OAuth2クライアントのリフレッシュトークンの更新方式の変更 | ログイン済みの全ユーザー |
| OAuth2クライアントのブロック・ブロック解除 | 管理者のみ |
| 自動信頼ルールの登録・初期設定の変更・削除 | 管理者のみ(自動作成はシステムが行い、権限は要らない) |
- 決定: 上表。管理者の権限は既存の `mcp_client.trust`(キーは変えず、表示名を「自動信頼ルールとブロックの管理」に改める)。全ユーザーが行う操作は権限を要求せず、ログインのみ。すべて、変更者・日時を記録し、画面と監査ログに出す。
- 理由: ユーザーの指示。
- 未確定・要確認事項: なし(リスクは「設計前提の検証」に記載。ユーザーは承知)

### 論点4-2: 一般ユーザーが操作できる client_id の範囲(レビュー指摘H3)
- 決定: 「誰でも」は、**自分が関わるクライアントに限る**。(i) 許可画面の署名付き `request`(許可リクエストの client_id・名前・URLを含む。ボディで client_id を受けない)、または (ii) **自分の失効していない連携**の client_id(API・MCP連携画面)。無関係な client_id・存在しない client_id は 404。信頼・信頼解除・リフレッシュトークンの変更のAPIにスロットル(`throttle:10,1`)を付ける。未記録のクライアントを信頼する場合の記録内容(名前・URL)は、署名クレームか連携から取る。管理者は、管理画面(mcpの一覧経由)から、全てのクライアントを操作できる。
- 理由: 「ログイン済みなら誰でも」の指示は保ちつつ、任意の client_id でイベントを作る・他人が使うクライアントの信頼やリフレッシュトークンを、無関係な人が変える穴(IDOR)をふさぐ。
- 未確定・要確認事項: なし(私の判断。レビューで修正可)

### 論点5: ブロック(信頼とは別の軸)
- 選択肢: A. 信頼を3状態(未信頼/信頼済み/ブロック)にする / B. 信頼とは別の軸(通常/ブロック中)にする。
- 決定: B。理由: 信頼は全ユーザーが変更でき、ブロックは管理者のみのため、同じ項目にすると、一般ユーザーが信頼を操作することでブロックを外せてしまう。ブロックは信頼の状態と独立に保持し、ブロック中は信頼の状態にかかわらず止める。
- 効果(連携の無効化と同じ作り。トークンは失効させず、解除で即時に戻る): (1) 許可画面: 新しい許可を拒否し「このOAuth2クライアントはブロックされています」と表示。 (2) すでにある連携: トークンは残り、更新はできるが、API・MCPの呼び出しは403(理由コード `client_blocked`)で止め、専用の文言を返す(連携の無効化 `integration_disabled` と同じ扱い。mcpは理由コードを増やすだけ)。 (3) ブロック解除で、再接続なしで元に戻る。
- **ブロックの限界(画面・docs/25に明記)**: ブロックは client_id 単位。Museのように接続のたびに新しい client_id ができるAIアプリは、同じURLの自動信頼ルールがあれば、新しい client_id が信頼済み・ブロックなしで作られる。悪いURLを止める手段は、**自動信頼ルールを削除する**ことと、新しい client_id を個別にブロックすることで、既存のブロックは自動では継承されない。client_id が不明(旧い連携)の連携は、ブロックできない。
- 無効化・削除との違い: 無効化=1つの連携(本人または管理者)、ブロック=OAuth2クライアント単位(そのクライアントの全連携)、削除=登録そのものを消し連携を失効(戻せない)。画面で3つを区別して説明する。
- 理由: ユーザーの指示(無効化・削除とは別の状態)。
- 未確定・要確認事項: なし

### 論点6: リフレッシュトークンの更新方式
- 決定: OAuth2クライアントごとの値(`rotate`/`reuse`)を持つ。初期値は、登録時に評価した自動信頼ルールの初期のリフレッシュトークンの更新方式(複数のURLがあれば、全てのURLのルールが `reuse` のときだけ `reuse`。それ以外は `rotate`)。ルールのあとからの変更は、すでにあるクライアントに影響しない(論点2)。ログイン済みなら誰でも変更できる(当初の仕様)。機密クライアントは従来どおり常に固定。毎回、クライアントの値から導出し、次の更新から効く。`/access/me` の `refresh_token_policy` は、連携のクライアントの値(クライアント不明は `null`)。
- 理由: ユーザーの指示「信頼でもクライアント別でも設定できる」。自動信頼ルール側で初期値、クライアント側で個別変更という形で、両方を満たす。
- 未確定・要確認事項: なし

### 論点7: 認定依頼(ワークフロー)の扱い
- 決定: 廃止する。信頼は誰でも変更できるため、依頼→承認の流れは意味がない。`mcp_client.trust_requested`・`RequestMcpClientTrust`・関連Reactor・ワークフロー種別を廃止し、許可画面の依頼ボタンは「このOAuth2クライアントを信頼する」に置き換える。
- 理由: 論点4の結果。
- 未確定・要確認事項: なし

### 論点8: 操作フローとUI
- **一般ユーザー**:
  - 許可画面(`/mcp-link`): リダイレクトURL・名乗っている名前・信頼の状態(根拠・信頼した人・日時)。未信頼なら「このOAuth2クライアントを信頼する」(確認ダイアログ。「この設定は、このOAuth2クライアントを使う全員に適用されます」)。ブロック中は許可できない。
  - 「API・MCP連携」(`MyIntegrationsPage`): MCP連携の行に、OAuth2クライアントの信頼・ブロックの状態とリフレッシュトークンの更新方式(「固定」は注意書き付き)を表示。⋯「信頼を変える」「リフレッシュトークンの更新方式を変える」。
- **管理者**: 管理メニューの「OAuthクライアント」画面を「OAuth2クライアント」に改め、2タブ: [OAuth2クライアント] [自動信頼ルール]。AI連携の設定画面からは、認定のセクションをすべて外し、接続用URLと手順だけにする(「信頼の管理はOAuth2クライアント画面」と案内)。

モック(ASCII。`assets/mock.md` にも置く):

```
OAuth2クライアント                          [ 登録 ]
[ OAuth2クライアント ] [ 自動信頼ルール ]

名前    登録       種別  リダイレクトURL            信頼     状態      リフレッシュトークン   操作
Muse    自動(DCR)  公開  agent.meta.ai/…/callback  信頼済み 通常      固定  ⋯
 └ 信頼の根拠: 自動信頼ルール「Muse」(12/27 8:10)
Foo     自動(DCR)  公開  foo.example/cb            未信頼   通常      毎回更新    ⋯
Bar     自動(DCR)  公開  (未接続)                  (ルールに一致)  通常  —          ⋯
Claude  管理者     機密  claude.ai/…/callback      信頼済み ブロック中 固定  ⋯
  ⋯(管理者): 信頼する/信頼を解除・ブロック/ブロックを解除・リフレッシュトークンの更新方式・編集・削除
  ⋯(一般ユーザーが開ける範囲=許可画面・API・MCP連携から): 信頼する/信頼を解除・リフレッシュトークンの更新方式

自動信頼ルール                                                     [ ルールを追加 ]
リダイレクトURL(完全一致)               初期の信頼  初期のリフレッシュトークンの更新方式  登録         クライアント数  操作
https://agent.meta.ai/api/hatch/oauth/callback 信頼済み   固定    管理者 12/27   12            ⋯ 初期設定を変える・削除
https://foo.example/cb                          未信頼     毎回更新      自動 12/27     1             ⋯ 初期設定を変える・削除
 注: 「ルールは、OAuth2クライアントが初めて登録されたときだけ使われます。ルールを変えても、すでに登録されたOAuth2クライアントの信頼は変わりません。新しいリダイレクトURLは、未信頼のルールが自動で作られます。」
```
- 部品・文言・状態: `ui-writing`・`ui-interaction-patterns`(§2.27 狭い幅: 表のカード表示は作らない。列幅は実画面で測る。`delegate-implementer` 6.5)・`ui-design-system`。0件・読み込み・エラー・権限なしを実装。「固定」には、従来の警告文を出す。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)

### A. OAuth2クライアントの状態(新ドメイン要素)
1. 集約 `OAuthClient`(`App\Domain\Integration`)。キーはmcpが発番した `client_id`。状態: `trusted`(bool)・`trustBasis`(`rule`|`admin_registered`|`manual`|`migrated`|`none`)・`blocked`(bool)・`refreshTokenPolicy`(`rotate`|`reuse`)。
2. イベント(`trustBasis` は `rule`|`pre_registered`|`admin_registered`|`manual`|`migrated`|`none`。`trusted`/`untrusted` イベントは変更後の basis(`manual`|`migrated`)を持つ。`recorded` は、評価に使ったルールのURL・名前の写し `ruleSnapshots` を持つ=ルール削除後も、画面に「信頼の根拠: 自動信頼ルール「Muse」」を出せる):
   - `oauth_client.recorded`(clientId・clientName・redirectUris・trusted・trustBasis・ruleIds・refreshTokenPolicy)— DCRのクライアントをbackendが初めて知った事実と初期状態。
   - `oauth_client.registered`(既存の `mcp_client.registered` を改名。`certify` を `trusted` に改める。管理者の登録の事実と初期状態。コンストラクタに `refreshTokenPolicy` を足す)。
   - `oauth_client.trusted`・`oauth_client.untrusted`(changedByUserId・changedByUserName)。
   - `oauth_client.blocked`・`oauth_client.unblocked`(changedByUserId・changedByUserName・note?)。
   - `oauth_client.refresh_policy_changed`(previous・current・changedBy)。
   - `oauth_client.updated`(既存の `mcp_client.updated` を改名。管理者の名前・URLの変更。ReadModelの client_name・redirect_uris に反映。DCR由来は従来どおり422)。
   - `oauth_client.deleted`(既存の `mcp_client.deleted` を改名)。
3. Command(原則17: 1操作=1Command。**同じ client_id の同時要求**に備え、`Record…`・`Trust…`・`Untrust…`・`ChangeRefreshPolicy` は、集約の一意制約違反(`stored_events` の `aggregate_uuid, aggregate_version`)を捕捉し、集約を再取得して「記録済み・同じ状態なら何もしない」へ進む。許可全体が500で巻き戻らない。レビュー指摘M1): `RecordOAuthClient`(未記録のときだけ。ルール評価の結果で初期状態を決める。冪等)、`TrustOAuthClient`・`UntrustOAuthClient`(未記録なら `recorded` を先に作る=記録と信頼を1回で。同じ状態なら何もしない)、`BlockOAuthClient`・`UnblockOAuthClient`(管理者の権限を検査。同じ状態なら何もしない)、`ChangeOAuthClientRefreshPolicy`。
4. ReadModel `oauth_client_states`(client_id 主キー・client_name・redirect_uris json・trusted・trust_basis・blocked・refresh_token_policy・recorded_at・trusted_changed_by_user_id/name・trusted_changed_at・blocked_changed_by_user_id/name・blocked_changed_at)。Projectorで再生成できる。

### B. 自動信頼ルール
5. 集約 `OAuthAutoTrustRule`(キーは正規化したURLのUUIDv5。1URL=1ルール)。イベント: `oauth_auto_trust_rule.registered`(redirectUrl・initialTrusted・initialRefreshTokenPolicy・label・source=`admin`|`auto`|`migrated`・createdByUserId/name?・firstClientId?)、`oauth_auto_trust_rule.initial_state_changed`(previous・current。管理者)、`oauth_auto_trust_rule.deleted`(管理者)。管理者の登録で、すでにあるURL(自動作成を含む)を指定したら422(「一覧で初期設定を変えてください」)。自動作成: `initialTrusted=false`・`rotate`・label=そのクライアントが名乗った名前(自己申告)・source=`auto`・createdBy なし。ReadModel `oauth_auto_trust_rules`(rule_id 主キー・redirect_url 一意でなくUUIDで一意・initial_trusted・initial_refresh_token_policy・label・source・created_by・created_at・initial_state_changed_by/at)。URLの正規化・検証は `20261227-trusted-destination` の `McpDestinationUri` を流用して改名(https のみ・localhost/127.0.0.1 の http 可・クエリ/フラグメント/ワイルドカードなし・2048字以内。検証に合わないURL(mcpがすでに受理した値)は、ルールを作らず、評価は未信頼として扱う)。登録・初期設定の変更・削除は管理者のみ(`mcp_client.trust`)。自動作成はシステム(同期Reactor `EnsureAutoTrustRulesOnOAuthClientRecorded`。`oauth_client.recorded` を購読。冪等・一意制約違反は無視)で、権限を要求しない。
6. 評価 `AutoTrustRulePolicy::initialStateFor(redirectUris, preRegistered)`: `preRegistered` が真なら `trusted=true`・basis=`pre_registered`・`rotate`。そうでなく、リダイレクトURLが空でなく、**全てのURL**に、`initialTrusted=true` のルールがあれば `trusted=true`・basis=`rule`・リフレッシュトークンは論点6の規則。それ以外(ルールなし・一部のURLが未信頼のルール)は `trusted=false`・basis=`none`・`rotate`。純粋関数(ルール一覧だけを読む。ルールの自動作成は別のReactorで行い、この関数は書き込まない)で、単独でテストできる。許可画面の表示(`stateOf`。未記録の予測)も、この関数を使う(GETでは書き込まない)。

### C. 判定と連鎖
7. `ApplicationClientTrustPolicy::stateOf(clientId, redirectUris)`: 記録済みならその状態、未記録なら `AutoTrustRulePolicy` の評価結果(表示用の予測。`recorded=false`)。許可画面の表示・許可(`McpLinkScopePolicy`)・許可する操作の拡大(`IntegrationScopeChangePolicy`)・管理画面の「信頼」列は、すべてこの関数だけを使う。mcpの `verified`(署名)・旧client_id認定・旧接続先の認定は使わない。
8. `AuthorizeMcpLinkHandler`: 判定は `stateOf`。ブロック中なら422(`client_blocked`)。同期Reactor `RecordOAuthClientOnIntegrationRegistered`(`application_integration.registered` を購読)が `RecordOAuthClient` を発行し、続けて同期Reactor `EnsureAutoTrustRulesOnOAuthClientRecorded`(`oauth_client.recorded`/`oauth_client.registered` を購読)がURLごとの未信頼ルールを自動作成する(原則15。1回の許可=1Command+連鎖で1トランザクション。循環なし)。`application_integration.registered` は `redirectUris` を残し(Reactorが初期評価に使う唯一の取得元)、`isClientVerified` を `preRegistered`(mcpの署名クレーム `verified`)に改める。ReadModel `application_integrations` の `redirect_uris`・`is_client_verified` 列は廃止する(信頼の判定には使わない)。
9. 管理者のクライアント登録(`RegisterMcpClient`→`oauth_client.registered`): 信頼のチェック(既定は真)を `trusted` として記録(basis=`admin_registered`)。
10. ブロックの効果: ① `/access/me` とAPI・MCPの呼び出しの認可層(連携の無効化 `integration_disabled` を判定している箇所)に、OAuth2クライアントのブロック判定を足し、403(`client_blocked`)で止める。mcpは `client_blocked` を `integration_disabled` と同じ扱い(トークンを失効させず、専用文言)にする。 ② 許可画面・許可(論点5)。③ 更新(リフレッシュ)は、連携の無効化と同じく通す(トークンは残る)。
11. 許可画面のAPI: `redirect_uris`・`client_state`(trusted・trust_basis・blocked・recorded・信頼した人・日時)・`is_client_trusted`・`is_client_blocked`(bool。`is_*` 命名)。ログイン済みユーザー向け: `POST /oauth-clients/{clientId}/trust`・`DELETE …/trust`・`PATCH …/refresh-policy`。管理者向け: `POST/DELETE /admin/oauth-clients/{clientId}/block`、`GET/POST/DELETE /admin/oauth-auto-trust-rules`、OAuth2クライアントの一覧(`OAuthClientDirectory`)に `trust`・`blocked`・`trust_basis`・リフレッシュトークンの更新方式・信頼の変更者/日時・未接続のときの `rule_match` を足す(`is_certified` は廃止)。
12. 「API・MCP連携」の連携一覧API(本人)に、MCP連携の `client_state` と `is_confidential` を足す(機密クライアントはリフレッシュトークンの列に「固定(機密)」と表示)。管理画面のブロック・ルールの操作は、`mcp_client.trust` を持つ人にだけ出す(既存の管理画面のルートは `mcp_client.manage`。manage だけの人には閲覧のみ)。管理者のクライアント登録の `refreshTokenPolicy` は、フォーム入力(既定: 自動信頼ルールの評価)。信頼した人の氏名は、同じ組織の利用者に表示する(組織内の運用情報として。個人情報の観点で問題があれば、レビューで「管理者」「利用者」程度に落とす)。削除済みのクライアントへの記録・信頼は、許可を422にする。mcpから消えた孤児のOAuth2クライアントは、従来どおり `is_orphan` で表示し、自動では消さない。ブロックの判定は、`EnsureIntegrationEnabled`(連携の無効化の判定)と同じ位置で、`oauth_client_states` を client_id(主キー)で引く1クエリを足す。

### D. リフレッシュトークンの更新方式
13. `RefreshTokenPolicyResolver`: 連携の `client_id` の `oauth_client_states.refresh_token_policy`(記録なしは `rotate`)。`/access/me` の `refresh_token_policy`(`rotate`/`reuse`/`null`)は従来の形のまま。mcpのリフレッシュ処理は変更なし(`reuse` なら固定で更新する既存の処理)。

### E. 廃止するもの
14. `mcp_trusted_clients`・`McpClientTrust*`(`mcp_client.trusted`/`untrusted`/`trust_requested`)・`McpDestinationTrust*`(`mcp_destination.*`・`mcp_trusted_destinations`・`/admin/mcp-destinations`・`/admin/mcp-clients/certified`・`/uncertify`・`certify`・`certification-requests`)・認定依頼のワークフロー種別と関連Reactor・`is_client_verified`・`application_integrations.redirect_uris`・`McpClientTrustPolicy` の旧判定・画面の「認定したアプリ」「認定した接続先」「個別に認定したアプリ(従来)」。`IntegrationController::annotateCanGrantWrite`・`allows_write_scopes` は `stateOf` ベースに置き換える。`ApplicationIntegrationAggregate` の旧イベント欠損を許す互換部分と、それを検証するテスト(`ApplicationIntegrationLegacyEventTest` ほか `isClientVerified` を使うテスト)は、原則2により互換コードごと削除する。frontend の `mcpLinkCertification.ts`・`useMcpDestinations.ts`・`api/mcpDestinations.ts`・`CertifiedMcpDestinationsSection.tsx`・`mcpDestinationForm.ts`・`adminNavGroups.ts` の認定の記述。mcpの `RegisterClient`(CLI)の説明文・`mcp/README.md` の「検証済みクライアント」を「事前登録のクライアント(自動で信頼済み)」に改める。mcpの署名クレーム `verified` は、事前登録の判定(初回の記録の入力)と、管理画面の「登録」列(自動/管理者)の表示に使う。

### F. 移行(過去のイベント履歴を作り直す。`data-correction`。移行イベントは作らない)
15. **対象クライアント** = mcpの内部API(`GET /internal/clients`。項目は `registration_type`(`dynamic`|`pre_registered`)・`is_confidential`・`token_endpoint_auth_method`・`created_at`・`redirect_uris`・`name`・`client_id`)の一覧 ∪ backendのイベントにだけ現れる `client_id`(`mcp_client.*`・`application_integration.registered`。mcp側で削除・期限切れ削除された孤児)。孤児は、イベントから名前・URL(無ければ空)を取り、`recorded`(trusted=false)として作り、診断に件数を出す。
16. **履歴の再構成**(`client_id` ごと。`stored_events` の版を時系列で振り直す。旧 `mcp_client.*` と新 `oauth_client.*` は同じ `aggregate_uuid=client_id` のため、1集約として作り直す): 管理者登録のあるクライアントは `oauth_client.registered`(旧 `mcp_client.registered`。`certify`→`trusted`。basis=`admin_registered`)、そうでないクライアントは `oauth_client.recorded`(basis: 事前登録なら `pre_registered`、そうでなければ移行後のルールの規則で `rule`/`none`。`recordedAt` は最初に現れた旧イベントの時刻)。続けて、旧 `mcp_client.updated` → `oauth_client.updated`(改名。管理者のURL・名前の変更の経路を残す)、旧 `mcp_client.trusted`/`untrusted` → `oauth_client.trusted`/`untrusted`(元の認定者・日時・basis=`migrated`)を時系列で、最後に `mcp_client.deleted` → `oauth_client.deleted`。
17. **ルールの移行**: `mcp_destination.trusted`/`untrusted`/`refresh_policy_changed` → `oauth_auto_trust_rule.registered`(initialTrusted=true・source=`migrated`・リフレッシュトークンは最後の値に畳み込む)/`deleted`。さらに、対象クライアントのURLでルールが無いものは、`registered`(initialTrusted=false・source=`auto`・createdBy なし。時刻はそのクライアントの最初のイベント)で作る(新しいURLの自動作成と同じ結果にそろえる)。
18. `application_integration.registered`: `isClientVerified` → `preRegistered` に改名(ペイロードの作り直し)。`redirectUris` は残す。`clientId` が無いものは、mcpの内部APIで補えれば補い、補えなければそのまま(診断に件数)。個人トークンの連携は `clientId` なしで、Reactorは null をスキップする。
19. **認定依頼のワークフロー**: 未完了の依頼は、移行コマンドが取り下げ(システム操作。業務の事実として取り下げイベントを足す)にし、件数を診断に出す。**完了済みの過去の申請(`subject_type=mcp_client`)の表示は残す**(読み取りの経路 `WorkflowRequestController::buildMcpClientTrustSubject`・`WorkflowRequestSubjectDetail`・`workflowRequests.ts` は消さない)。書き込み側(認定依頼のReactor・承認/却下/差戻しのHandlerの `MCP_CLIENT_SUBJECT_TYPE` ガード)だけを外す。
20. 旧イベント(`mcp_client.*`・`mcp_destination.*`)は、移行後に `stored_events` に1件も残らない(再生での読み飛ばしの互換は作らない)。`config/event-sourcing.php`・`config/domain.php` の旧イベント別名・Handler対応表も削除する。権限キー `mcp_client.trust` は変えない。
21. **実行**: 管理画面の運用コマンドから、試し実行→本実行の順(CLIだけにしない)。試し実行は、取得したmcpの一覧を**スナップショットとして保存**し、本実行は同じスナップショットを使う。停止条件(試し実行で検出): mcpに接続できない・イベントにある `client_id` がmcpの一覧に無い件数(孤児。診断に出すだけで止めない)・スナップショットの取得後にイベントが増えた(本実行の前に再取得を促す)。途中で失敗したら全て戻す(1トランザクション)。再実行は冪等。**本番の本実行は、ユーザーの許可を得てから行う**。デプロイ前に本番へ確かめるSELECTと、戻し方(旧イベントを書き換えるため、バックアップの復元)を `docs/27` に書く。

### 追補(2026-12-28 ユーザーの指示): 自動信頼ルールに「どこから登録されたか」を表示する
- 背景: 管理者登録・事前登録の信頼済みクライアントのURLにも、未信頼の自動作成ルールが並び、由来が分からず紛らわしい(ユーザーの指摘)。
- 決定: 自動信頼ルールの一覧の「登録」に、ルールを作ったきっかけを出す。`source=auto` のルールは、きっかけのクライアント(`firstClientId`)の名前と登録経路(`registered_via`: 管理者登録/事前登録/自動(DCR))を出す(例: 「自動 · Claude Enterprise(社内)(管理者登録)のクライアントから」)。`source=admin` は管理者名、`migrated` は「移行」。きっかけのクライアントが見つからない(孤児で削除済み等)ときは「自動 · 不明のクライアントから」。
- API: `GET /admin/oauth-auto-trust-rules` の各行に `first_client: {client_id, name, registered_via: 'admin'|'pre_registered'|'dcr'} | null` を足す(`oauth_auto_trust_rule.registered` の `firstClientId` を、ReadModel `oauth_auto_trust_rules` に新しい列 `first_client_id`(nullable)として足し(別マイグレーション。Projectorで書く。再生成で戻る)、`oauth_client_states` と `registered_via` の既存の算出で引く)。ルールの発生元が事前登録・管理者登録のクライアントでも、ルール自体の初期の信頼は未信頼のまま(仕様を変えない)。
- 画面: タブ2の「登録」列を、1行目に「管理者」「自動」「移行」、2行目に日付、3行目(自動のみ)に小さく「きっかけ: <名前>(<登録経路>)」。列幅は実測して収める。

### 追補(2026-12-28 ユーザーの指示): 更新用の鍵の用語をリフレッシュトークンに統一する
- 背景: 「更新用の鍵」「入れ替える/入れ替えない」が分かりにくい(ユーザーの指摘)。
- 決定: 利用者・管理者に見える語(画面・API のエラー文・docs・コメント・MCP の文言)を次に改める。
  - 「更新用の鍵」→「リフレッシュトークン」
  - 「入れ替える」(rotate)→「毎回更新」、「入れ替えない」(reuse)→「固定」
  - 「入れ替えない(機密)」→「固定(機密)」
  - 項目名「更新用の鍵の扱い」→「リフレッシュトークンの更新方式」(値は「毎回更新」「固定」)。「初期の更新用の鍵」→「初期のリフレッシュトークンの更新方式」(表の見出しは短く「初期の更新方式」)。
  - 警告文の「鍵が漏れると」→「リフレッシュトークンが漏れると」。
- 変えないもの: API の項目名・値(`refresh_token_policy`・`rotate`/`reuse`・`initial_refresh_token_policy`)・イベント名・クラス名・DB 列。権限キー。シフト交換などの無関係な「入れ替え」(勤怠・シフトの文言)は変えない。
- 用語表(`docs/35`)の「更新用の鍵」の行を、「リフレッシュトークン」「毎回更新」「固定」に置き換える。

### 追補(2026-12-28 ユーザーの指示): 「AI連携の設定」画面の削除と権限キーの改名
- 「AI連携の設定」(管理画面。`/admin/ai-connect`。接続用URLと Claude・ChatGPT の組織への登録手順だけを持つ案内画面)は、**案内ごと完全に削除**する(ユーザーの選択。「OAuth2クライアントの管理画面から信頼の管理を分けた結果、何もしない画面になるため」)。社員向けの「API・MCP連携」の手順(Claude・ChatGPT・Museの接続の案内)は残す。管理者がコネクターを組織に登録する手順の案内は、管理画面から無くなる(docs/25 の管理者向けの節は、手順の正を `docs` に残すか削除するかを実装担当が確認し、削除と決めた内容を報告に書く)。
  - 削除するもの: ルート `/admin/ai-connect`・`AiConnectSetupPage`(+test・stories)・`adminNavGroups` の項目・`MyIntegrationsPage` の『AI連携の設定』へのリンク・管理者向けの手順データ(`aiConnectGuides.ts` の `getAdminGuide` ほか、社員向けの手順で使っていない部分)・E2E に出てくる箇所・docs/25 の記述・用語。`OAuth2クライアント` 画面の説明にも『AI連携の設定』への言及があれば直す。
- 権限キーを改名する(ユーザーの選択: 2つとも): `mcp_client.manage` → `oauth_client.manage`(表示名『OAuthアプリ管理』は『OAuth2クライアントの管理』に改める)、`mcp_client.trust` → `oauth_client.trust`(表示名『自動信頼ルールとブロックの管理』のまま)。
  - **実装時の発見(2026-12-28。仕様を訂正)**: 権限キーの文字列はイベントに入っていない。ロールへの付与(`role.permissions_changed`)は権限の整数ID(`permissionIds`)で記録され、`permission_role` もIDで持つ。キー文字列を持つのはカタログの参照マスタ `permissions`(`code`・`resource`・`action`)だけで、これはデプロイの `access-control:sync-catalog` が直接同期する(ReadModelではなくリビルド対象外)。したがって、過去のイベントの作り直しは**不要**で、信頼の移行コマンドにも含めない。
  - 改名は、IDを保ったまま `permissions` の行の `code`・`resource`・`action` を新キーに更新する通常のマイグレーション(`2026_12_28_000060_rename_mcp_client_permissions_to_oauth_client`)で行う。IDが同じため、ロールへの付与(`permission_role`・過去のイベント)はそのまま有効で、実効権限は変わらない。新キーの行が先にできていた場合(`sync-catalog` が先に走った場合)は、付与を新しい行へ移して旧行を消す。デプロイは migrate のあとに sync-catalog なので順序は問題ない。旧キーの読み替え・フォールバックは作らない。
  - `GrantMcpClientTrustPermissionCommand` は `GrantOAuthClientTrustPermissionCommand`(シグネチャ `access-control:grant-oauth-client-trust-permission`)に改め、`McpClientManagePolicy` は `OAuthClientManagePolicy` に改めた。
  - 変えないもの: 旧イベント名・旧テーブル(`mcp_trusted_clients` など。廃止済み)の名前や、変更セットの履歴。
  - 本番では、デプロイの migrate が自動で行う(データの作り直しの本実行は伴わない)。

### 追補(2026-12-28 ユーザーの指示): DCRを常に有効にし、許可オリジンを設けない
- 背景: DCR(動的クライアント登録)は、環境変数 `MCP_DCR_ENABLED`(既定は無効)がオンのときだけ受け付け、リダイレクトURLは `MCP_REDIRECT_DOMAINS` の許可オリジン(未設定なら主要AIサービスのみ。`*` は禁止)に限っていた。ユーザーの指示: 「DCRは全てできるものとしてください」。ユーザーの選択: **常に有効にし、許可オリジンも設けない(任意のhttps URLを許可)**。
- 決定:
  - DCR(`POST /oauth/register`)を常に有効にする。`MCP_DCR_ENABLED` と `MCP_REDIRECT_DOMAINS` の設定・`config('mcp.dcr_enabled')`・`redirect_domains`・setup-mcp-env ワークフローの入力 `dcr_enabled`・`redirect_domains`・`.env.example`・docs/27 の運用手順を廃止する(スイッチを残さない)。`registration_endpoint` は常に広告する。
  - リダイレクトURLの形式の検証は残す: https のみ(localhost・127.0.0.1・[::1] は http も可)・フラグメント不可・長さ・件数・正規化後の重複不可(`ClientRegistrar` の既存の検証)。許可オリジンの前方一致の判定だけを外す。管理画面の登録(`POST /admin/oauth-clients`)も同じ検証で、許可オリジンの判定を外す。
  - 既存の安全策は変えない: DCR は公開クライアント(`none`)のみ・`throttle:10,1`・拒否と成功の `mcp_audit_logs` 記録・未使用のDCRクライアントの自動削除(`PruneClients`)・許可画面でのリダイレクトURLの主表示と信頼の状態(未信頼は参照のみ)・自動信頼ルール(初期は未信頼)。
  - **リスクの明記**(docs/25・docs/27 に書く): 任意のhttps URLのリダイレクトでクライアントを登録できるため、悪意あるアプリが許可画面を出せる。防御は、(1) 許可画面がリダイレクトURLを主表示し「心当たりがなければキャンセル」と案内する、(2) 未信頼は参照のみ(更新系スコープを選べない)、(3) 利用者ごとの許可(クライアント単位の同意)、(4) ブロックと自動信頼ルールの削除、(5) throttle・監査ログ。ユーザーがこのリスクを承知の上で選んだ(2026-12-28)。
  - 管理者の組織への事前登録(Claude・ChatGPT)は不要になる(DCRで接続できる)。管理画面の「登録」ダイアログ(事前登録)は、DCRを使えないアプリ向けとして残す。
- 「AI連携の設定」画面は、**削除する**(ユーザーの選択)。接続用URLは、社員向けの「API・MCP連携」に残す(既存)。管理者向けの手順データ(`getAdminGuide`)・ルート・メニュー・リンクを削除し、docs/25 の管理者向けの節(Claude・ChatGPT の事前登録の手順)を、DCRで接続する手順に改める(管理者は接続用URLをChatGPT/Claudeのコネクター作成に入力するだけ)。

### 追補(2026-12-28 本番の試し実行後の不具合): スナップショットの保存失敗を黙って成功にしない
- 事象: 本番で試し実行は成功と表示(スナップショット2件)されたが、続く `--execute` が「mcpの一覧のスナップショットがありません」で停止した(何も変更していない)。
- 原因(推定。本番の確認待ち): 試し実行は `Storage::disk('local')->put(SNAPSHOT_PATH, …)` の戻り値を確かめず、書き込めなくても(ディレクトリが無い・書き込み権限が無い等で `put` が `false` を返しても)成功と表示する。要約のスナップショット件数は保存を介さず変数から出すため、保存に失敗していても件数が出る。
- 修正方針: 保存に失敗したら(`put` が `false`・例外)試し実行を**失敗として停止**し、保存先のパスと原因(書き込み権限等)を診断に出す。保存後に読み直して(`exists`)確かめ、保存できたことを確認してから成功と表示する。本実行は従来どおり保存済みのスナップショットを読む。保存先は変えない。
- テスト: 保存に失敗するディスク(書き込めない)で試し実行が停止し、診断に保存先が出て、何も変更されない。正常時は従来どおり。

### 追補(2026-12-28 ユーザーの指示): 試し実行なしでも本実行できる
- 事象: 本番で、試し実行より先に `--execute` を実行して、「スナップショットがありません」で停止した(何も変更していない)。ユーザーの指示: 「出来れば次からは試し実行なしでもデータを書き換えられるようにしてください」。
- 決定:
  - `--execute` は、保存済みのスナップショットが**無いとき**、その場でmcpの一覧(`GET /internal/clients`)を取得して(試し実行と同じ。保存も同じ場所へ)、そのまま続けて実行する。出力に『試し実行がなかったため、実行時のmcpの一覧(N件)を使いました』と出す。
  - 保存済みのスナップショットが**有るが、フィンガープリントが合わない**(試し実行のあとに関係イベントが増えた)ときも、止めずに、その場でmcpの一覧を取り直して実行する(試し実行で見た内容とずれうるため、出力に『試し実行のあとに関係するイベントが増えたため、実行時のmcpの一覧を取り直しました』と出す)。
  - 保存済みのスナップショットが有り、フィンガープリントが合うときは、従来どおりそれを使う(mcpには接続しない)。
  - 変えないもの: バックアップ表・1トランザクション・冪等・全ての停止条件(mcpに接続できない・未知の旧イベント・新旧の判定の不一致・リビルド等価の検証など)。mcpに接続できなければ、従来どおり何も変更せず停止する。試し実行は、引き続き本実行の前の確認として推奨する(docs/27)。
  - スナップショットの保存に失敗する(追補『スナップショットの保存失敗』)場合: 本実行では、保存できなくても**取得した一覧をそのまま使って実行を続ける**(保存は証跡のためで、本実行の前提にしない)。ただし診断に『スナップショットを保存できませんでした(保存先…)』と警告として出す。試し実行は従来どおり保存失敗で停止する。
- テスト: スナップショットが無い状態の `--execute` が成功しmcpの一覧を取得して使うこと・フィンガープリント不一致のとき取り直して成功すること・mcpに接続できなければ停止して何も変更しないこと・一致するときは従来どおりmcpに接続しないこと。

### 追補(2026-12-28 ユーザーの指示): 不要になったコマンドの削除
- ユーザーの指示: 「ついでにもう不要のコマンドを削除してください」。範囲の選択: 付与コマンドと、1回きりの補正コマンド。本番で実行済みであることは、ユーザーが確認して選んだ。
- 削除するコマンド(コード・テスト・docs・AdminCommandTest の該当を含む):
  - `GrantOAuthClientTrustPermissionCommand`(`access-control:grant-oauth-client-trust-permission`): 権限キーの改名でロールへの付与がIDのまま引き継がれ、新規に付与する必要がなくなったため。
  - `MigrateRequestTypesCommand`(`events:migrate-request-types`)
  - `BackfillAttendancePunchTimeSpecifiedCommand`(`attendance:backfill-punch-time-specified`)
  - `RevokeForInactiveAccountsCommand`(`integrations:revoke-for-inactive-accounts`)
  - `AllocateUnallocatedCompensatoryLeaveUsagesCommand`(`compensatory-leave:allocate-unallocated-usages`)
- 削除しないもの: 今回の移行コマンド `integrations:migrate-oauth-client-trust`(本番の本実行が済んだあとに削除する。別の作業)・定期実行・運用で使い続けるコマンド・実行状況が不明なもの。
- 過去の変更セット(`docs/changesets/` の過去分)・`docs/delegation-reviews/` は履歴なので書き換えない。docs/27 の該当手順は削除し、docs/17・docs/03・docs/07・docs/09・docs/16・docs/25・docs/31 の言及は、コマンドを使う記述を外す(履歴としての説明は『廃止済み』と注記)。前例: `20261124-remove-finished-migration-commands`。

### 追補(2026-12-29 ユーザーの指示): 移行コマンドの削除
- 本番の本実行が正常に終了したため(ユーザーの報告)、ユーザーの指示「削除してください」で `integrations:migrate-oauth-client-trust` を削除する。
- 削除するもの: `MigrateOAuthClientTrustCommand`、`app/Domain/Integration/Migration/`(`OAuthClientTrustHistoryBuilder`・`OAuthClientTrustMigrator`・`PlannedEvent`・`OAuthClientTrustMigrationPlan` ほか、移行だけが使うもの)、専用テスト、`ReadModelRebuildRunService::MAINTENANCE_COMMANDS` の項目、管理画面の運用コマンド一覧の期待、移行専用のフィクスチャ・設定。
- 削除しないもの: 新イベント・Aggregate・Projector・Reactor・Handler・ReadModel・マイグレーション(スキーマの履歴)。mcpの `/internal/clients`(管理画面の一覧でも使う)と `McpAdminClient`。移行専用でない他のクラスは、`grep` で他に参照が無いことを確かめてから削除する。
- docs/27 の10章は、手順を削除し『実施済み(本番で実行済み)。移行コマンドは削除した』と結果の要点(件数・判断)だけを残す。他のdocsの言及は『実行済みのため廃止』と注記する。バックアップ表 `stored_events_backup_oauth_trust_*` は本番のDBに残るため、手動で削除する旨を10章に残す。

## 受け入れ条件
[acceptance.md](./acceptance.md)

## 対象外
- ホスト一致・パス前方一致のルール(完全一致のみ)。
- 権限キー `mcp_client.trust` の改名。DCRそのもの・リダイレクトドメインの許可リスト(`MCP_REDIRECT_DOMAINS`)・機密クライアントの更新・公開クライアントの再利用検知の変更。
- DCR登録時にbackendへ通知する仕組み(論点3)。信頼の変更を管理者のみにする案(2026-12-28にユーザーが見送り)。
- 信頼済みへの変更に、承認や通知を足すこと(緩和は、変更者・日時の表示と監査ログのみ)。

## ドキュメントへの影響
`docs/04`(権限の表示名)・`docs/10`(UC-W003-2と「アプリ利用の依頼」節。認定依頼の廃止。過去の申請の表示は残す)・`docs/16`(新テーブル・廃止テーブル・`application_integrations`)・`docs/17`(イベントの追加・廃止・改名)・`docs/25`(UC-I005の全面更新: 信頼・自動信頼ルール・ブロック・リフレッシュトークン・解除の意味・Museの設定例)・`docs/27`(デプロイ前のSELECT・移行・確認SQL・戻し方)・`docs/35`(用語表: OAuth2クライアント・信頼・自動信頼ルール・ブロック・リフレッシュトークン。旧語の廃止)。

## モック・アセット
`assets/mock.md`(論点8のASCIIモック)。

## 実装対象
- backend: `App\Domain\Integration`(集約2・Command・Event・Handler・Projector・Reactor・Policy・Resolver)、migration、`OAuthClientDirectory`、API・OpenAPI、ブロックの認可層、移行の運用コマンド、テスト。
- mcp: `client_blocked` の扱い(`integration_disabled` と同じ)・`verified` クレームの扱い(表示用のみ)。
- frontend: OAuth2クライアント管理(2タブ)・許可画面・API・MCP連携・AI連携の設定(認定セクション削除)・api/hooks/types/stories/tests。

## 検証方法
`php artisan test --parallel`(backend)・`php artisan test`(mcp)・`npx vitest run --project=unit`・`npx tsc -b`・`npx oxlint`。実機(backend+mcp+frontend): DCR→初回許可でルールにより信頼済みになり依頼なし・一般ユーザーによる信頼/解除・リフレッシュトークンの変更・管理者のブロック(許可の拒否・既存連携の呼び出しが403・解除で復帰)・1280px/375pxの画面。移行は、本番に近い形のデータで試し実行→本実行(本番の本実行はユーザーの許可後)。

## レビュー履歴
- 2026-12-27 初版(信頼の単位をリダイレクトURLとした案)。
- 2026-12-28 全面改訂: ユーザーの指示(用語の統一(のち撤回し元の用語へ)・信頼の単位をOAuth2クライアントに変更・自動信頼ルールは管理者のみ・一般ユーザーはクライアントの信頼を変更可・ブロックは管理者のみで無効化/削除とは別)。主要サービス・標準との比較レビューを反映(変更を管理者のみにする案は、ユーザーが見送り)。フォルダ名を `20261227-oauth-client-trust` に改めた。2026-12-28 用語を「OAuth2クライアント」「自動信頼ルール」に戻した(他の決定は維持)。独立した設計レビュー(同じモデルの別エージェント)を実施し、指摘を反映した(下記)。

- 2026-12-28 ユーザーの指示: 自動信頼ルールは、管理者のみ登録ではなく、管理者が登録でき、新しいリダイレクトURLを認識したら未信頼で自動作成される。→ ルールを1URL=1ルール、`registered`(source=admin/auto/migrated)・`initial_state_changed`・`deleted` に改め、Reactor `EnsureAutoTrustRulesOnOAuthClientRecorded` を追加。ルールのタブに「初期の信頼」「クライアント数」を出す。
- 2026-12-28 独立設計レビューの反映: H1(`application_integration.registered` に `redirectUris` を残し、評価の入力にする)・H2(事前登録クライアント=CLIを含む、は初回の記録で信頼済み)・H3(一般ユーザーが操作できる client_id を、署名付き request か自分の連携に限る。404・スロットル)・M1(同時要求の一意制約違反を捕捉し再取得)・M2(移行: `mcp_client.updated` の改名、孤児、履歴の再構成規則、スナップショット、`registration_type`、ワークフローの過去表示を残す、旧イベントを残さない、戻し方)・M3(ブロックの限界を明記)・M4(信頼した人の氏名の表示)・L1〜L7・廃止リストと docs/10 の補足。

## 実装結果
- 完了(2026-12-28)。backend 3481・mcp 611・frontend 2369・`tsc -b` 0を再実行して合格。実機で、新URLの接続→未信頼ルールの自動作成→管理者が信頼済みに変更→次のDCRで信頼済み・同じ鍵で3回更新→一般ユーザーの信頼解除→ブロック(許可422・既存連携の呼び出し停止・リフレッシュは通る)→解除で復帰、事前登録の初回信頼、`registered_via` を確認。画面(管理画面2タブ・許可画面・API・MCP連携・AI連携の設定)を1280px/375pxで撮り、実測した。
- 実装中に仕様へ加えた判断: ①`registered_via`(admin/pre_registered/dcr)を一覧APIに追加 ②ブロック中・無効化中の403の本文に `refresh_token_policy` を載せ、mcp が読む(ブロック中に更新用の鍵が入れ替わるのを防ぐ。実機で発覚) ③移行は「現在の状態をそのまま引き継ぐ」(ユーザーの指示)。判定が変わるケースは停止せず、旧の実効状態に合わせて `trusted`/`untrusted` を補う。
- **未実施(ユーザーの許可と本番が要る)**: 本番の移行の試し実行・本実行。デプロイ手順と戻し方は `docs/27` 10章。
- 未確認: MySQL での同時要求の実際の競合(SQLite では注入のテストのみ)・機密クライアントのブロック中の挙動・過去の認定依頼申請の実画面。
- 画面の残課題(軽微。要望があれば別途): 自動作成ルールの初期の信頼が、管理者登録・事前登録の信頼済みクライアントのURLでも未信頼で並ぶ(仕様どおりだが紛らわしい)。375pxでは表が横スクロール(規約§2.27)。
