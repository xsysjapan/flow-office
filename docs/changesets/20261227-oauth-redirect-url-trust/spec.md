# 認定をOAuth2の「リダイレクトURLの信頼」に一本化し、自動信頼ルールを別に持つ

ステータス: 検討中
受け入れ条件: [acceptance.md](./acceptance.md)

## 変更要望(原文)
- 「個別に認定したアプリ(従来)について、今回追加した自動認定の仕組みの場合に認定済みで作成されていません。Oauth2クライアントでは未認定となっていますし、認定という仕組みを改めて一貫したものに見直したいです。実装案を出してください」(2026-12-27)
- 「MCPではなく、OAuth2の信頼性として管理するのと、DCRで自動的に信頼する基準を分けてください。また管理画面も含めてわかりやすい実装案を再度提案してください」(2026-12-27)
- 「信頼に改めてください。自動信頼は初回登録時のルールとして扱い、後からは信頼性の変更はできません。一般ユーザーでも信頼性は変更できて構いません。クライアントはOAuth2クライアントとして、他の意味で使わないようにしてください。信頼はリダイレクトURLで管理します。リフレッシュトークンのローテーションは信頼でもクライアント別でも設定できるようにしてください」(2026-12-27)
- 「後から信頼性を変えられないのは自動信頼の設定を変えた時にクライアントに影響しないという意味です」(2026-12-27)
- 確認への回答(2026-12-27): ルールは初回登録時だけ / ルールの条件は完全一致のみ / 「入れ替えなし」は一般ユーザーも変更できる / 移行では、いまの認定と事前登録クライアントのURLを信頼済みに移す

この変更セットは `20261227-trusted-destination`(PR #148 でマージ済み。接続先の認定)を置き換える。

## 背景・目的
認定の状態が3か所に別々にあり、画面ごとに見ているものが違う(調査: 2026-12-27)。
- A. mcpの `verified`(DCRでないこと) / B. `client_id` 単位の認定(`mcp_trusted_clients`) / C. 接続先の認定(`mcp_trusted_destinations`)。
- DCRで作られ、Cの接続先で許可されたクライアントは、許可画面では「認定済み」、OAuthアプリ画面では「未認定」、従来の一覧には出ない。
- 解除の意味も不揃い(Bを解除しても、自動で作られたCが残り、検証済みのまま)。
目的: 信頼を **OAuth2のリダイレクトURL1つの状態**にし、自動信頼を **初回登録時だけに使う別のルール**として分け、画面・判定・用語を一貫させる。

## 用語(この変更セットで確定する)
- **クライアント**: OAuth2クライアント(`client_id` を持つ登録情報)の意味だけに使う。AIアプリ(Claude・ChatGPT・Muse)は「アプリ」、利用者との結び付きは「連携」と書く。
- **信頼**: リダイレクトURL(完全一致のURL)の状態。「信頼済み」/「未信頼」。旧「認定」「検証済み」「接続先の認定」「組織でこのアプリの利用を認める」は、すべて「信頼」に統一する(`docs/35` の用語表を更新)。
- **自動信頼ルール**: DCRなどで、そのリダイレクトURLが**初めて**登録されたときの初期状態を決めるルール。
- **更新用の鍵の扱い**: リフレッシュトークンを「入れ替える」/「入れ替えない」。
- クライアントの信頼状態は保存せず、クライアントの全リダイレクトURLが信頼済みなら「信頼済み」と**導出**する(一部だけなら「一部のみ」、未信頼扱い)。

## 現状(As-Is)
- 判定: `backend/app/Domain/Integration/Services/McpClientTrustPolicy.php`(`isVerified` = mcp verified OR client_id認定 OR 全URIが認定済み接続先)。
- 保存: `mcp_trusted_clients`(Projector: `McpClientTrustProjector`)、`mcp_trusted_destinations`(`McpDestinationTrustProjector`)、連携の `is_client_verified`(`AuthorizeMcpLinkHandler`。mcpの署名値のみ)。
- 書き込み: 許可画面の認定(`McpLinkController::certify`)、認定依頼の承認(`TrustMcpClientOnWorkflowRequestApprovedReactor`)、OAuthアプリ登録時の certify(`TrustMcpClientOnMcpClientRegisteredReactor`)、接続先の管理(`McpDestinationController`)。
- 読み取り: `OAuthClientDirectory`(OAuthアプリ画面の `is_certified` は client_id認定のみ)、`McpLinkController::show`、`IntegrationScopeChangePolicy`、`RefreshTokenPolicyResolver`、`/access/me`(`refresh_token_policy`)。
- **DCRはmcpのDBにだけ記録され、backendはDCRの登録を知らない**(`mcp_client.registered` は管理者がOAuthアプリ画面から登録したときだけ。mcpとbackendはDBを共有しない)。backendがURLを初めて知るのは、署名付きの許可リクエスト(`redirect_uris` クレーム)を受け取るとき。

## 設計前提の検証
- 正データ: 信頼・自動信頼ルール・更新用の鍵の扱いは、すべてbackendのイベント(原則18。セキュリティに関わる設定のため除外しない)。mcpには保存しない。クライアントの信頼状態は派生(導出)で、二重に持たない。
- 定義と実態: 「信頼/認定」の語が、`mcp_client.trust`(権限)・`McpClientTrust*`・`mcp_trusted_*`・画面の「認定」に混在。`is_client_verified` は名前に反して、mcpのDCR由来の値だけを持つ。
- イベントの意味: `mcp_client.trusted` は「client_idの認定」と「接続先の自動認定のきっかけ」の2つの事実を兼ねている(Reactorで接続先へ展開)。URL単位の事実へ寄せるため、過去のイベントを作り直す(下の移行)。
- 原因の分類: 設計の誤り(信頼の単位が3通り・書き込み経路ごとに別の保存先)。対症療法(OAuthアプリ画面の表示だけ直す)ではなく、単位を1つに統一する。
- 過去データの影響(旧コードの書き手を確認): `mcp_client.trusted`・`mcp_client.untrusted`・`mcp_client.trust_requested`・`mcp_destination.*`・`application_integration.registered`(`isClientVerified`・`redirectUris` なし)が本番に存在しうる。→ 「移行」を参照(過去のイベント履歴を作り直す。読み取り時の読み替えは作らない)。

## 仕様検討

### 論点1: 信頼の単位
- 選択肢: A. client_id(従来) / B. リダイレクトURL完全一致(接続先と同じ) / C. 両方。
- 決定: B。ユーザーの指示「信頼はリダイレクトURLで管理します」。
- 理由: MuseのようなDCRは接続のたびにclient_idが変わるがURLは同じ。client_id単位だと毎回未信頼になる。Cは今回の食い違いの原因。
- 未確定・要確認事項: なし

### 論点2: 自動信頼の扱い
- 選択肢: A. 判定のたびにルールを評価する(ルールを変えると既存の信頼が変わる) / B. 初回登録時だけ評価し、結果を信頼の状態として記録する。
- 決定: B。ルールを後から変えても、すでに記録されたURLの信頼は変わらない(ユーザーの確認: 「自動信頼の設定を変えた時にクライアントに影響しない」)。
- 理由: 「後から信頼性を変えられない」指示に合致し、信頼の履歴(誰が・いつ・何の根拠で)がイベントに残る。
- 未確定・要確認事項: なし

### 論点3: 「初回登録」はいつか(backendの制約)
- 選択肢: A. mcpがDCR登録時にbackendへ通知する(mcpがbackendに依存し、登録の可用性が下がる。原則上も別DB) / B. backendがそのURLを**初めて受け取った時**(最初のMCP連携の許可。同じ許可の同期Reactorで記録)を初回とする / C. 管理画面で一覧を開いたときにmcpから取得して記録する(GETで書き込む。原則17に反する)。
- 決定: B。許可画面の表示は、記録の有無にかかわらず同じ判定(`RedirectUrlTrustPolicy`。未記録のURLは「ルールに合えば信頼済み」と扱う)を使い、連携を許可した同じトランザクションで、Reactor `RecordRedirectUrlsOnIntegrationRegistered` が、未記録のURLを、ルール評価の結果で記録する(記録済みのURLは触らない。冪等)。管理者がOAuthアプリ画面から登録したクライアントは、登録のCommandでURLを記録する(DCRより前に確定)。
- 理由: DCRの直後に許可(連携)が行われるのが通常の流れのため、実質的に登録直後と同じ。mcpをbackendに依存させない。表示・許可・記録の3つが同じ判定関数を使うため、画面と結果が食い違わない。
- 未確定・要確認事項: なし(DCRしたがまだ一度も許可されていないクライアントは、OAuthクライアント管理の一覧で「まだ接続されていません。ルールに一致します/しません」と表示する=記録はまだ無い、をユーザーに隠さない)。

### 論点4: 信頼を変更できる人と、記録
- 選択肢: A. 管理権限のみ / B. ログイン済みの全ユーザー。
- 決定: B(ユーザーの指示)。信頼・解除・更新用の鍵の扱いの変更は、権限を要求しない。変更した人・日時・理由の根拠をイベントに残し、画面・監査ログに出す。
- 理由: ユーザーの指示。一般ユーザーの入口は、許可画面(信頼する/解除)。管理画面(OAuthクライアント管理)は、既存のアクセス権で開ける人が使う。
- 未確定・要確認事項: なし(リスク: 誰でも信頼すると、全員の許可画面で信頼済みと表示され、更新系スコープが選べる。「入れ替えなし」も誰でも設定できる。→ 画面に変更者・日時を出し、監査ログで追えるようにする。ユーザーは承知のうえで指示)

### 論点5: 自動信頼ルールの形と管理権限
- 選択肢: A. 完全一致のURL / B. ホスト一致 / C. 両方。
- 決定: A(ユーザーの確認)。ルールは「リダイレクトURL(完全一致)・名前(メモ)・初期の更新用の鍵の扱い」。管理は管理権限(既存の `mcp_client.trust`。キーは変えず、表示名を「自動信頼ルールの管理」に改める)。作成・削除のみ(変更は削除→作成。ルールは初回登録の初期値を決めるだけで、既存のURLに影響しないため、編集の必要が小さい)。
- 理由: 範囲が狭く安全。権限をルールだけ管理権限にしたのは、「まだ見ていない将来のURLを事前に信頼する」操作で、一般ユーザーが他人の接続を代理で決める範囲を超えるため(未指示の私の判断。ユーザーの確認対象)。
- 未確定・要確認事項: なし(ルールの権限は上の判断。レビューで修正可)

### 論点6: 更新用の鍵の扱い(信頼でもクライアント別でも)
- 選択肢: A. URLだけ / B. クライアントだけ / C. 両方(クライアントが優先)。
- 決定: C。有効な扱い = クライアント別の設定(「入れ替える」「入れ替えない」。未設定なら次へ)→ そのクライアントの全URLが信頼済みで全URLが「入れ替えない」なら「入れ替えない」→ それ以外は「入れ替える」。機密クライアントは従来どおり常に入れ替えない(変えない)。毎回導出し、変更・解除は次の更新から効く。
- 理由: ユーザーの指示。URL単位はMuseのように毎回クライアントが変わる場合に、クライアント別は特定のクライアントだけを変えたい場合に使う。
- 未確定・要確認事項: なし

### 論点7: 認定依頼(ワークフロー)の扱い
- 選択肢: A. 残す / B. 廃止する。
- 決定: B。誰でも信頼できるため、依頼→承認の流れは意味がない。`mcp_client.trust_requested`・`RequestMcpClientTrust`・関連Reactor・ワークフロー種別を廃止する。許可画面の依頼ボタンは、「このリダイレクトURLを信頼する」(誰でも)に置き換える。
- 理由: 論点4の結果。
- 未確定・要確認事項: なし(進行中の依頼の扱いは移行で決める)

### 論点8: 操作フローとUI
利用者の種類ごと:
- 一般ユーザー: AIアプリから許可画面(`/mcp-link`)に来る。リダイレクトURLを主表示、「名乗っている名前」を副表示。信頼済みなら「信頼済みのリダイレクトURLです(信頼した人・日時・根拠)」。未信頼なら「このリダイレクトURLを信頼する」ボタン(押すと即時に信頼済み。確認ダイアログ付き)と、「信頼しないで許可する」(参照のみ)。
- 管理者: 管理メニューの「OAuthクライアント」画面(現 OAuthアプリ管理)に3タブ。AI連携の設定画面からは、認定のセクションをすべて外し、接続用URLと手順だけにする(リンクで「信頼の管理はOAuthクライアント画面」を案内)。

モック(ASCII。`assets/mock.md` にも置く):

```
OAuthクライアント                                 [ クライアントを登録 ]
[ クライアント ] [ 信頼するリダイレクトURL ] [ 自動信頼ルール ]

(タブ1)名前   登録        種別   リダイレクトURL(信頼)               更新用の鍵          操作
Muse   自動(DCR)  公開   agent.meta.ai/…/callback 信頼済み         入れ替えない(URL)   ⋯
Foo    自動(DCR)  公開   foo.example/cb  未信頼                    入れ替える          ⋯
Bar    自動(DCR)  公開   (まだ接続されていません) ルールに一致        —                  ⋯
Claude 管理者     機密   claude.ai/…/callback 信頼済み             入れ替えない(機密)   ⋯
  ⋯: 「更新用の鍵の扱いを変える」(入れ替える/入れ替えない/URLに従う)・既存の編集・削除

(タブ2)リダイレクトURL                        信頼     根拠            更新用の鍵   クライアント数  操作
https://agent.meta.ai/api/hatch/oauth/callback 信頼済み  自動ルール「Muse」 入れ替えない  12              ⋯ 信頼を解除 / 更新用の鍵を変える
https://foo.example/cb                          未信頼   手動(山田 太郎)   入れ替える    1               ⋯ 信頼する / …

(タブ3)リダイレクトURL(完全一致)  名前   初期の更新用の鍵  作成者・日時       操作      [ ルールを追加 ]
https://agent.meta.ai/api/hatch/oauth/callback Muse 入れ替えない   Test Admin 12/27   ⋯ 削除
 注: 「ルールは、そのURLが初めて登録されたときだけ使われます。ルールを変えても、すでに登録されたURLの信頼は変わりません。」
```

- 文言・部品・状態: `ui-writing`・`ui-interaction-patterns`(§2.27 狭い幅: 表のカード表示は作らず横スクロール。列幅は、実画面で測る。`delegate-implementer` 6.5)・`ui-design-system` に従う。0件・読み込み・エラー・権限なしを実装。「入れ替えない」には、従来の警告文を出す(「この設定は、同じリダイレクトURLの全てのアプリに適用されます。…」)。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)

### A. 信頼(リダイレクトURL)
1. 集約 `OAuthRedirectUrl`(`App\Domain\Integration`)。キーは正規化したURLのUUIDv5(既存の `McpDestinationUri` の正規化・検証を流用して改名: 空白除去・スキームとホストの小文字化のみ。https のみ・localhost/127.0.0.1 の http 可・クエリ/フラグメント/ワイルドカードなし・2048字以内)。
2. イベント: `oauth_redirect_url.registered`(redirectUrl・trusted・basis=`auto_rule`|`manual`|`admin_registered`|`migrated`|`none`・ruleId?・refreshTokenPolicy・actorUserId?・actorUserName?・firstClientId)→ そのURLを初めて記録した事実と初期状態。`oauth_redirect_url.trusted`・`.untrusted`(changedByUserId・changedByUserName)。`.refresh_policy_changed`(previous・current・changedBy)。
3. Command: `RegisterOAuthRedirectUrls`(urls・firstClientId・basis。未記録のURLだけ、`OAuthAutoTrustRule` の評価で初期状態を決めて記録。冪等)、`TrustOAuthRedirectUrl`(url・actor。未記録なら basis=`manual` で記録+信頼。未信頼→信頼済み。信頼済みなら何もしない)、`UntrustOAuthRedirectUrl`(未記録・未信頼なら何もしない)、`ChangeOAuthRedirectUrlRefreshPolicy`(rotate|reuse。同じ値は何もしない)。権限は要求しない(ログイン済みなら可)。
4. ReadModel `oauth_redirect_urls`(redirect_url_id 主キー・redirect_url・trusted・basis・rule_id・refresh_token_policy・registered_at・first_client_id・trusted_changed_by_user_id/name・trusted_changed_at)。Projectorで再生成できる。

### B. 自動信頼ルール
5. 集約 `OAuthAutoTrustRule`(ruleId UUID)。イベント `oauth_auto_trust_rule.created`(redirectUrl・label・initialRefreshTokenPolicy・createdByUserId/name)・`.deleted`。同じURLの重複ルールは422。ReadModel `oauth_auto_trust_rules`。権限 `mcp_client.trust`(表示名を改める)。
6. 評価 `RedirectUrlTrustPolicy::initialStateFor(url)`: 完全一致のルールがあれば `trusted=true`・basis=`auto_rule`・初期の更新用の鍵はルールの値、なければ `trusted=false`・basis=`none`・`rotate`。純粋関数(DBを読むのはルール一覧のみ)で、単独でテストできる。
7. ルールの作成・削除は、既に記録されたURLに影響しない(論点2)。

### C. 判定と連鎖
8. `RedirectUrlTrustPolicy::isClientTrusted(urls)`: 空でなく、全URLが記録済みで信頼済み、または未記録でルールに一致する場合だけ真。許可画面の表示・許可(`McpLinkScopePolicy`)・許可する操作の拡大(`IntegrationScopeChangePolicy`)・OAuthクライアント管理の「信頼」列は、すべてこの関数だけを使う。mcpの `verified`(署名)・client_id認定は**使わない**。
9. `AuthorizeMcpLinkHandler`: 判定に `isClientTrusted(redirect_uris)`。`application_integration.registered` の `isClientVerified` は廃止し、`redirectUris` を必須で持つ(論点移行を参照)。同期Reactor `RecordRedirectUrlsOnIntegrationRegistered` が `RegisterOAuthRedirectUrls`(basis は評価結果)を発行(原則15。1回の許可=1Command+連鎖で1トランザクション)。
10. 管理者のクライアント登録(`RegisterMcpClient` → `oauth_client.registered` に改名): `trust`(既定は真)が真なら、各URLを basis=`admin_registered` で信頼済みとして記録(同期Reactor。既に記録済みのURLは変えない)。偽ならルール評価で記録。
11. 許可画面のAPI: `redirect_uris`・`url_states`(各URLの trusted・basis・信頼した人・日時)・`is_client_trusted`(bool。`is_*` 命名)。`POST /oauth-redirect-urls/trust`(url。誰でも)・`DELETE /oauth-redirect-urls/{id}/trust`。
12. 管理API: `GET /admin/oauth-redirect-urls`、`PATCH /admin/oauth-redirect-urls/{id}`(refresh_token_policy)、`GET/POST/DELETE /admin/oauth-auto-trust-rules`、`PATCH /admin/oauth-clients/{clientId}`(`refresh_token_policy`: rotate|reuse|null)。OAuthクライアントの一覧(`OAuthClientDirectory`)に `trust`(`trusted`|`untrusted`|`partial`|`pending_rule_match`|`pending_no_match`)と各URLの状態・更新用の鍵の有効な扱いと出所を足す(`is_certified` は廃止)。

### D. 更新用の鍵の扱い
13. クライアント別: 集約 `OAuthClientSettings`(clientId)・イベント `oauth_client.refresh_policy_changed`(previous・current。`null`=URLに従う)。ReadModel `oauth_client_settings`。
14. `RefreshTokenPolicyResolver`: クライアント別の値(`rotate`|`reuse`)があればそれ。なければ全URLが信頼済みかつ全URLが `reuse` なら `reuse`。それ以外は `rotate`。連携のクライアントIDとURLは連携の記録(`application_integrations`)から導出。`/access/me` の `refresh_token_policy` は従来どおり(値のみ変わる)。mcpの変更はなし(`reuse` なら入れ替えなしで更新する既存の処理)。

### E. 廃止するもの
15. `mcp_trusted_clients`・`McpClientTrust*`(`mcp_client.trusted`/`untrusted`/`trust_requested`)・`McpDestinationTrust*`(`mcp_destination.*`・`mcp_trusted_destinations`・`/admin/mcp-destinations`・`/admin/mcp-clients/certified`・`/uncertify`・`certify`・`certification-requests`)・認定依頼のワークフロー種別と関連Reactor・`is_client_verified`・`McpClientTrustPolicy` の旧判定・画面の「認定したアプリ」「認定した接続先」「個別に認定したアプリ(従来)」。mcpの署名クレーム `verified` は、OAuthクライアント管理の「登録」列(自動/管理者)の表示用に残すだけ(判定に使わない)。

### F. 移行(過去のイベント履歴を作り直す。`data-correction`。移行イベントは作らない)
16. `mcp_client.trusted`(client_id認定。URLなし)→ mcpの内部API(`GET /internal/clients`)からそのclient_idの登録URLを取り、`oauth_redirect_url.registered`(trusted・basis=`migrated`・元の認定者・日時を引き継ぐ)に作り直す。URLを取れない(mcp側で削除済み等)ものは作らず、診断として件数・client_id を出す(値は出さない)。`mcp_client.untrusted` で解除済みのclient_idはURLを作らない。
17. `mcp_destination.trusted`/`untrusted`/`refresh_policy_changed` → `oauth_redirect_url.*` へ作り直す(basis=`manual`)。
18. 管理者が登録した事前登録クライアント(mcpの `dynamically_registered=false`)の各URL → 未記録なら `registered`(trusted・basis=`migrated`)。
19. `application_integration.registered` の `isClientVerified` を除き、`redirectUris` が無いものは、mcpの内部APIから補う(取れないものは `[]`。更新系の拡大の判定は未信頼扱い。診断に件数を出す)。
20. `mcp_client.trust_requested` と関連ワークフロー: 未完了(承認待ち)の依頼は、移行コマンドが取り下げ(システム操作)にし、件数を診断に出す。完了済みの履歴は作り直さない(新仕様に存在する事実ではなくなる=過去の事実としてイベントに残るが、投影は読み飛ばす旧イベントとして `config/event-sourcing.php` に残し、読み替えコードは作らない)。→ 実装前に、廃止するイベントを再生で読み飛ばす扱いが、原則2(再生成できる)と矛盾しないことを実装担当が確認し、矛盾する場合は止めて報告する。
21. `mcp_client.registered`・`mcp_client.deleted` は、用語整理のため `oauth_client.registered`・`oauth_client.deleted` へ改名(過去のイベントも作り直す)。権限キー `mcp_client.trust` は変えない(対象外)。
22. 管理画面の運用コマンドから、試し実行→本実行の順で行う(CLIだけにしない)。試し実行は本実行の停止条件を先に検出する。**本番の本実行は、ユーザーの許可を得てから行う**。デプロイ前に本番へ確かめるSELECTを `docs/27` に書く。

## 受け入れ条件
[acceptance.md](./acceptance.md)

## 対象外
- ホスト一致・パス前方一致のルール(完全一致のみ)。ルールの編集(削除→作成)。
- 権限キー `mcp_client.trust` の改名。DCRそのもの・リダイレクトドメインの許可リスト(`MCP_REDIRECT_DOMAINS`)・機密クライアントの更新・公開クライアントの再利用検知の変更。
- mcp側の変更(`/access/me` の値だけが変わる。mcpのコードは、`verified` クレームの扱いを除き、変更なし)。
- DCR登録時にbackendへ通知する仕組み(論点3)。

## ドキュメントへの影響
`docs/04`(権限の表示名)・`docs/16`(新テーブル・廃止テーブル・`application_integrations`)・`docs/17`(イベントの追加・廃止・改名)・`docs/25`(UC-I005の全面更新: 信頼・自動信頼ルール・更新用の鍵・解除の意味・Museの設定例)・`docs/27`(デプロイ前のSELECT・移行・確認SQL・戻し方)・`docs/35`(用語表: クライアント・信頼・自動信頼ルール・リダイレクトURL・更新用の鍵。旧語の廃止)・`docs/03`(3.12の秘密判定: 影響なし)。

## モック・アセット
`assets/mock.md`(論点8のASCIIモック)。

## 実装対象
- backend: `App\Domain\Integration`(集約3・Command・Event・Handler・Projector・Reactor・Policy・Resolver)、migration、`OAuthClientDirectory`、API・OpenAPI、移行の運用コマンド、テスト。
- mcp: `verified` クレームの扱い(表示用のみ)・DCR関連の変更なし。
- frontend: OAuthクライアント管理(3タブ)・許可画面・AI連携の設定(認定セクション削除)・api/hooks/types/stories/tests。

## 検証方法
`php artisan test --parallel`(backend)・`php artisan test`(mcp)・`npx vitest run --project=unit`・`npx tsc -b`・`npx oxlint`。実機(backend+mcp+frontend): DCR→初回許可でルールにより信頼済みになり依頼なし・URL信頼の解除・クライアント別の更新用の鍵・1280px/375pxの画面。移行は、本番に近い形のデータで試し実行→本実行(本番の本実行はユーザーの許可後)。

## レビュー履歴
- 2026-12-27 初版(ユーザーの指示と確認への回答を反映)。

## 実装結果
未着手
