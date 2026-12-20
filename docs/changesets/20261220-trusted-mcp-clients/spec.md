# 管理者がMCPクライアントを「信頼」できるようにする

ステータス: 完了

## 変更要望(原文)
「管理者が登録済みのアプリケーションを信頼できるようにしてください」(2026-12-20。直前の経緯: DCRで登録したMuseが許可画面で「未検証」と表示され、参照系の操作しか許可できない。`MCP_REDIRECT_DOMAINS`は登録の許可範囲であって信頼ではない)。

## 現状(As-Is)
- 「検証済み」は`mcp_clients`(Passport `oauth_clients`)の`dynamically_registered=false`(事前登録)のとき(`McpClient::verified()`)。DCR登録は常に未検証で、許可画面(`/mcp-link`)は参照系のスコープしか選べない(`McpLinkScopePolicy::violations`が`verified=false`で更新系を拒否)。
- 「検証済みか」は署名付きリクエスト(JWT。`LinkRequestSigner`)の`verified`クレームでmcpからbackendへ渡り、`McpLinkRequestVerifier`が検証して`McpLinkController::show`・`AuthorizeMcpLinkHandler`が使う。**backendはクライアントのID(`client_id`)・名前・redirect_hostをクレームとして受け取っている**が、信頼の有無はmcpの印だけで決まる。
- backendからmcpを呼ぶ経路は無い(mcp→backendのみ。mcpのDBにbackendは触れない)。

## 画面の文言(ユーザー指摘 2026-12-20「信頼の申請は意味が分かりづらい」への対応)
内部名(`mcp_client.trusted`等)は変えず、**画面に出す言葉**を次に統一する。「信頼」は使わない。
| 概念 | 画面の言葉 |
|---|---|
| 管理者が組織として利用を認めたアプリ(旧:信頼済み・検証済みの代替) | **認定アプリ**(未検証のアプリは「未認定」ではなく従来どおり「未検証」バッジ。認定されたら「認定済み」バッジ) |
| 管理者の操作 | 「組織でこのアプリの利用を認める」/「認定を解除」 |
| 一般社員の操作(旧:信頼の申請) | 「**このアプリの利用を管理者に依頼する**」(ダイアログ見出し「アプリの利用を管理者に依頼」、項目:承認者・利用目的) |
| 状態 | 「認定済み」「依頼中」 |
| 申請種別名(ワークフロー) | 「アプリ利用の依頼」 |
| 説明文 | 「未検証のアプリは参照のみ使えます。管理者が認定すると、打刻・下書き作成などの更新操作も使えます。」 |
「承認」はワークフローの承認と紛らわしいので、アプリの扱いには使わない。

## 決定(提案。ユーザー確認が必要)
### 決定1: 信頼の正はbackendに置く(イベント管理。原則1・18)
- 「どのMCPクライアントを組織として信頼するか」は権限・認可に関わる情報のため、backendの`stored_events`で管理する(新ドメイン`App\\Domain\\Integration`内に`McpClientTrust`集約: Command`TrustMcpClient`・`UntrustMcpClient`、イベント`mcp_client.trusted`・`mcp_client.untrusted`、Projection`mcp_trusted_clients`)。mcp側の`dynamically_registered`は変更しない(mcpは信頼を知らなくてよい=backendからmcpを呼ぶ経路も不要)。
- **有効な検証済み = (mcpが`verified=true`と署名したクレーム) OR (backendの`mcp_trusted_clients`に`client_id`が有効な信頼として載っている)**。判定は`McpLinkRequestVerifier`(または直後の1か所)に置き、`McpLinkController::show`の`verified`・`AuthorizeMcpLinkHandler`・`McpLinkScopePolicy`の全てが同じ判定結果を使う(単体でテストできる値クラス/メソッド)。
- 信頼の単位は**mcpの`client_id`(UUID)**。redirect URI・名前が変わっても別クライアントとして扱う(同じ名前でも信頼を引き継がない)。

### 決定2: 管理者が信頼するUI
- **許可画面(`/mcp-link`)**: 利用者が管理権限(`mcp_client.trust`。新設Permission。管理者ロールに付与)を持つ場合だけ、未検証クライアントに「組織でこのアプリの利用を認める」ボタンを出す。押すと`TrustMcpClient`(1回の呼び出し=1Command。原則17)→ 画面を再読込し、更新系も選べる状態にする。信頼するときは接続先のホスト名・名前を確認ダイアログに表示する(名前は自己申告である旨を明記)。
- **管理画面「AI連携の設定」(`/admin/ai-connect`)に「認定アプリ」セクション**を追加: 信頼済みクライアントの一覧(名前・接続先ホスト・信頼した人・日時)と「認定を解除」(確認ダイアログ)。権限`mcp_client.trust`が必要。
- 「接続したことのあるアプリ」の一覧からの事前信頼(接続前に信頼)は、対象外(下記)。

### 決定3: 解除の効果
- 信頼を解除しても、すでに許可済みの連携(更新系スコープ付き)は自動では止めない。解除後の新しい許可は未検証扱い(参照系のみ)。既存連携の整理は従来どおり「API・MCP連携」画面の停止で行う(既知の制約。画面に注記)。必要なら、解除時に該当クライアントの既存連携の一覧を管理画面に出す(後続)。

### 決定4: 監査・表示
- `mcp_client.trusted`・`untrusted`は操作主体(`trustedByUserId`)・`clientId`・`clientName`・`redirectHost`を持つ。操作経路は通常どおりメタに記録される(`20261220-input-source-display`)。監査ログ(UC-M003)で確認できる。

### 決定5: 一般社員が管理者に「利用の依頼」をできる(ユーザー追加要望 2026-12-20「管理者に権限設定の申請ができるようにしてください」)
- 解釈: 許可画面で未検証クライアントに当たった一般社員(`mcp_client.trust`を持たない)が、**管理者に「このアプリの利用を認めてほしい」と依頼**できる。申請は統合ワークフロー(`workflow_requests`。原則14)のsubject型の申請(`subject_type=mcp_client`・`subject_id=<mcpのclient_id>`。申請種別マスタは使わない。段階Bの設計確定を参照)として扱う。業務ロジック(信頼の付与)は`McpClientTrust`集約側に留め、ワークフロー側に混入させない。
- 申請フォーム(依頼のフォームの値): クライアント名(自動入力・変更不可)・接続先ホスト(自動入力)・利用目的(必須・自由記述)。承認者は**申請時に都度指定**(原則5)。承認者の候補・検証は既存の「承認者が`approval.execute`を持つこと」に加え、**`mcp_client.trust`を持つこと**を提出時にbackendで拒否検査する(`20261220-approver-permission-check`と同じ流儀。422、項目名`approver_user_id`)。
- 承認されると、`workflow_request.approved`を購読する**同期Reactor**が`TrustMcpClient`を発行して信頼を付与する(原則15。Commandは冪等:すでに信頼済みなら何もしない)。却下・差戻し・取下げでは信頼は付与されない。承認は取り消せない(原則13)ため、信頼を戻すには別の`UntrustMcpClient`(決定2の管理画面)で行う。
- 許可画面(一般社員): 未検証クライアントの案内に「このアプリの利用を管理者に依頼する」ボタンを出す(申請ダイアログ=承認者選択+利用目的)。申請済み(承認待ち)の同一クライアント・同一申請者の重複申請は拒否し、画面に「申請中」と申請詳細へのリンクを出す。承認後は「このアプリが認定されました。更新操作も選べます(画面を再読込してください)」と表示する(同じ許可画面のリクエストが有効な間は、再読込で更新系が選べるようになる)。
- 申請・承認の記録は`stored_events`に残る(ワークフローのイベント+`mcp_client.trusted`の操作主体は承認の結果として起動した旨を`trustedByUserId`=承認者で記録)。

## 独立レビューの反映(決定6〜12。2026-12-20)
- **決定6 信頼(認定)APIの入力は署名付き`request`(JWT)**: `client_id`をボディで受けない。`McpLinkRequestVerifier::verify`で検証した`claims['client_id']`だけを対象にする(画面に出ている名前・ホストとJWTのクレームを一致させ、別クライアントを認定できない構造にする)。callback許可リスト・有効期限も検証。nonceは認定では消費しない(消費は「許可」のみ。認定後の再読込・許可で同じJWTを使う)。権限判定は`TrustMcpClient`のHandlerで(`hasGlobalPermission('mcp_client.trust')`)。
- **決定7 判定は`McpClientTrustPolicy::isVerified(array $claims): bool`の1か所**: Verifier(DBを持たない純粋検証)は変えず、`McpLinkController::show`・`AuthorizeMcpLinkHandler`(→`McpLinkScopePolicy::violations`)の**両方がこの1メソッドだけ**を呼ぶ(`claims['verified']`を直接使う箇所をゼロにする)。showの応答に`verified`(最終判定)と`certified_by_org`(組織が認定。バッジ「認定済み」表示用)と`can_certify`(認定ボタン表示用)を足す。画面表示後に認定が解除された場合、許可でスコープ違反として拒否される(TOCTOUのテストを受け入れ条件に)。
- **決定8 集約・イベント**: `McpClientTrust`集約はclient_id単位(`aggregateRootUuid()`=client_id)。`TrustMcpClient`は冪等(すでに認定済みなら何もしない)、`UntrustMcpClient`は未認定なら何もしない(422にしない)、再認定は可能。イベントは`clientId`・`clientName`・`redirectHost`・`trustedByUserId`・`trustedByUserName`(Projectorで他文脈のテーブルをjoinしない。原則15)。登録先: `config/event-sourcing.php`のイベント対応表、Projectorのリビルド対象、docs/16・17・04・25(新UC-I005)、監査ログの表示名の登録箇所。
- **決定9 新Permission`mcp_client.trust`の既存環境への付与**: `AccessControlSeeder`は既存ロールに行があれば何もしないため、カタログへの追加だけでは本番の管理者に付かない。追加手順を実装に含める: カタログ(`AccessControlCatalog`)・docs/31・`EffectiveAccessResolver`が返す権限一覧へ追加し、**既存の管理者ロールへの付与はデータ移行(`ChangeRolePermissions`相当のイベントを`stored_events`へ。data-correctionスキル。管理画面の運用コマンドからも実行可能)として用意**する。過去の追加Permissionの前例を調べて同じ方法に揃える。
- **決定10 管理者の誤認定対策**: 確認ダイアログに接続先ホスト(`redirect_host`)・名前(自己申告)と「**この操作で、全社員がこのアプリの更新操作を許可できるようになります**」を明記。認定は「許可」とは別の組織の決定で、**認定しても許可画面は毎回出る**(同意の使い回しはしない)。認定しても`McpLinkScopePolicy`のFeature・Permission検証は緩めない(本人の権限範囲で選ぶ)。ブラウザ向けAPIは既存の`/users/me/integrations/mcp-link-codes`と同じ認証・throttle方針。
- **決定11 信頼単位の根拠**: 署名鍵(`MCP_LINK_REQUEST_KEY`)を持つのはmcpとbackendだけで、`client_id`は推測不能なUUID。第三者は自分のclient_idしか名乗れず偽装できないためclient_id単位とする(名前+ホスト単位は偽装可能で不採用)。DCRは再登録で新しいclient_idになり、認定のし直しが必要(画面の説明に記載)。`PruneClients`(90日未使用のDCRクライアント削除)でmcp側から消えても認定の行は残りうる(解除で消せる)。認定は環境(backend)ごとに必要。1つのclient_idの複数redirect URIの全てに効く(DCRのredirect_uriは`redirect_domains`で限定されている)。
- **決定12 管理画面の「認定アプリ」**: `GET /admin/mcp-clients/certified`(一覧)・`POST /admin/mcp-clients/{clientId}/uncertify`(解除)を新設(OpenAPI・frontendのapi/hook/型・story・test)。権限は一覧・解除とも`mcp_client.trust`(ナビは既存の`administration.settings`Featureの下で`mcp_client.trust`を必須に)。解除時の既存連携の扱い: 現状`ApplicationIntegrationRegistered`に`client_id`が無く、解除時に該当クライアントの既存連携一覧を出せない。解除ダイアログと一覧に「既存の連携は残ります。『API・MCP連携』で停止してください」と明記する(一括停止・既存連携の一覧化は、`registered`イベントへのclient_id追加が前提の後続)。

## ユーザー確認済み(2026-12-20)
信頼の単位=client_id、導線=許可画面でその場で認定、権限`mcp_client.trust`は管理者ロールのみ、一般社員の依頼は「アプリの認定」に限る、の方針で実装に進む(「その方針で認定アプリを進めてください」)。

## API契約(実装の分担のため先に固定)
- `GET /users/me/integrations/mcp-link-requests?request=<JWT>`(既存show)の応答`data`に追加: `verified`(最終判定=mcpの検証済み OR 組織の認定)、`certified_by_org`(bool)、`can_certify`(bool。`mcp_client.trust`保持かつ未認定)、`pending_trust_request`(`{workflow_request_id: string}`|null。段階B)。
- `POST /users/me/integrations/mcp-link-requests/certify` 本文`{request: <JWT>}` → 200 `{data:{client_id, certified:true}}`。権限なし403、JWT不正・期限切れ・callback不許可422。
- `GET /admin/mcp-clients/certified` → `{data:[{client_id, client_name, redirect_host, trusted_by_user_id, trusted_by_user_name, trusted_at}]}`(権限`mcp_client.trust`)。
- `POST /admin/mcp-clients/{clientId}/uncertify` → 204(未認定でも204=冪等)。
- 段階B: `POST /users/me/integrations/mcp-link-requests/certification-requests` 本文`{request: <JWT>, approver_user_id, purpose}` → 201 `{data:{workflow_request_id}}`(重複申請は422、承認者が`mcp_client.trust`を持たなければ422`approver_user_id`)。

## 実装の段階
- 段階A(backend): Permission・既存管理者ロールへの付与の移行・`McpClientTrust`集約/イベント/Projector・`McpClientTrustPolicy`・認定API・管理画面API・docs。
- 段階C(frontend): 許可画面の認定ボタン・バッジ・説明、管理画面「認定アプリ」、api/hook/型。段階Aと並行(上のAPI契約をモックして進める)。
- 段階B(backend+frontend): subject型の依頼(申請)・Reactor・依頼API・依頼ダイアログ。A完了後。

## 受け入れ条件(案)
- 管理者が許可画面で未検証のMuseを信頼すると、同じ画面で更新系スコープを選べる。一般社員の画面には信頼ボタンが出ない(権限なしのAPIは403)。
- 信頼済みクライアントでの新規連携は、以後、全社員が更新系を選べる。信頼を解除すると、新しい許可は参照系のみに戻る。
- 信頼・解除はイベントとして残り、`mcp_trusted_clients`はリビルドで再生成できる。
- 一般社員が申請→管理者(承認者)が承認すると信頼が付与され、却下では付与されない。承認者が`mcp_client.trust`を持たなければ提出が422。同一クライアントの重複申請は拒否。Reactorの連鎖はシナリオテストで確認。
- 判定(mcpのverified OR backendの信頼)を網羅するPHPUnitテスト。画面はブラウザで確認し、モックとの差を実装結果に書く。

## 対象外
- 接続前の事前信頼(クライアントIDを管理者が先に入力して信頼する)。`redirect_domains`による自動信頼(別案Bとして保留)。信頼のスコープ(更新系のうち一部だけ許可する等)。権限の後からの変更機能。mcp側での信頼の保持。
- 解除時の既存連携の一括停止。

## 確認したい論点
1. 信頼の単位を`client_id`(UUID)にする点(同じアプリでも再登録で新しいIDになるDCRの性質上、再登録のたびに信頼し直しが必要になる)。代案: 名前+redirect_hostの組を信頼単位にする(なりすまし耐性は下がる)。
2. 信頼を許可画面でその場で行う導線(管理者が自分で接続して初めて信頼できる)でよいか。
3. 新設Permission名・付与先ロール(`mcp_client.trust`を管理者ロールだけ)でよいか。
4. 申請は「その場で信頼を求める」用途(決定5)に絞ってよいか。それとも、より広い「権限設定の申請」(例: 自分の連携に更新系スコープの許可を求める、一般の権限付与申請)まで含めるか。

## 段階Bの設計確定(2026-12-20)
- 申請種別マスタ(`request_types`)は作らず、経費精算・月次勤怠の前例どおり**subject型**(`subject_type=mcp_client`・`subject_id=client_id`)の統合ワークフロー申請とする(上の「申請種別`mcp_client_trust`」はこの意味に読み替える)。
- 入口は`RequestMcpClientTrust`(1 Command)→`mcp_client.trust_requested`→同期Reactorがworkflowの下書き+提出。承認待ちの判定・重複検査はIntegration側の対応表`mcp_trust_request_links`(Projector)で行い、`workflow_requests`を直接読まない。承認者の`mcp_client.trust`検査はIntegration側のHandler(`RequestMcpClientTrustHandler`)。承認時にその権限が無ければReactorが承認を失敗させる(`TrustMcpClientOnWorkflowRequestApprovedReactor`)。
- **却下は不可(実装の結果。決定の訂正)**: 業務と連携した申請(`subject_type`付き)は既存の業務ルールで却下できない(`RejectWorkflowRequestHandler`。docs/10「業務と連携した申請は却下できません。差戻しを使ってください。」)。依頼の承認者も却下できず、差戻しを使う。却下を許すには既存の業務ルールの変更が要るため、**未決(依頼元の判断待ち)**。差戻し・取下げでは認定されない。
- 申請フォームは`request_types`を使わず、依頼のイベントの値(クライアント名・接続先ホスト・利用目的)を申請の`form_data`に入れる。申請の詳細の`subject`は`form_data`から作る(`WorkflowRequestController::buildMcpClientTrustSubject`。他文脈は読まない)。画面の表示(フロント)は未対応。

## 実装結果(段階A・C 完了、段階B 完了)
- 段階A(backend): 全件2835 passed。解除イベントの項目は untrustedByUserId/untrustedByUserName(操作主体を誤読させないため仕様から変更)。既存管理者ロールへの付与は運用コマンド `access-control:grant-mcp-client-trust-permission`(管理画面の運用コマンドから `--execute`。デプロイ後に環境ごとに1回実行が必要)。
- 段階C(frontend): 全件2123 passed。権限は、ページ・ナビは `system_settings.read` のみ、「認定アプリ」セクションだけ `mcp_client.trust`。
- 段階B(backend): 依頼API・subject型の申請・対応表・承認時の認定Reactor・許可画面の`pending_trust_request`を実装(テストは`tests/Feature/Integration/McpClientTrustRequestTest.php`・`McpTrustRequestLinkRebuildTest.php`)。申請の詳細の表示(frontend)と、却下の扱い(上の未決)が残り。

## 段階B 実装結果(2026-12-20)
- backend全件2858 passed、frontend 2147 passed。申請詳細・承認画面に依頼内容(名前・接続先・利用目的)を表示。subject付き申請は却下不可の既存ルートに従い、承認者は差戻しで拒否する。差戻し後の再依頼は許可画面から接続をやり直す(詳細画面に案内。「申請し直す」は出さない)。
- 承認者候補は `mcp_client.trust` 保持者で絞る(`ApproverPicker` に `permission` prop を追加)。
