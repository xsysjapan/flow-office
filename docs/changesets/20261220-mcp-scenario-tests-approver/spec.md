# MCPの業務シナリオテストと、承認者が分かるMCPツールの設計(TDD)

ステータス: 完了

## 変更要望(原文)
- 「管理系機能はまだ実装しなくて良いです。運用・品質まわりも対応不要です。」(2026-12-20。直前の機能提案のうち、管理者向けの連携管理・通知・接続診断・本番の自動確認・実クライアント検証・操作ログ閲覧などは本件の対象外。候補として`candidates-20261220-ai-connect.md`に残す)
- 「MCPサーバーを使用したユースケースのテストについて、できる限り業務に即したシナリオテストを実施するようにしてください。出来れば高速に回せるレイヤーである程度信頼性のあるテストをお願いします。」
- 「また、設計の話ですが、例えば、TDDなどで承認のワークフローで誰を承認者にするかがわかるようなMCPの設計も検討してください。」

- 「必ずしもTDDである必要はありませんが、TDDと同じようにユースケースからテストできるようなコード分割やロジックを心がけてください。必要に応じてスキルの修正もお願いします。」
- 「MCPの確認フローとして下書きが欲しいならばMCPレイヤーで処理をしても良いように構成してください。」(2026-12-20)

## 現状(As-Is。調査結果。独立レビューで追加・訂正)
- **コード分割の現状**: ツール(`app/Mcp/Tools/*`)の`run()`に、入力検証・業務の流れの制御(下書きの状態遷移、AI推定値の未確認チェック、提出の可否)・backend呼び出し(`BackendApiClient`を直接使用)・結果の整形が同居している(例: `SubmitMonthlyAttendanceTool`)。ユースケースの単位で「フェイクのbackendだけを差して」直接呼べず、テストはMCPプロトコル(`tools/call`)経由の結合テストになる。確認フロー(下書き・未確認項目)は既にmcp/側(mcp/のDB)にあり、backendには無い。
- mcp/のテスト(73件)は`Http::fake`でbackendを偽装(`FakesBackend`trait。ただし既存テストは直書きの`Http::fake`)。偽のbackend応答・リクエストは**手書き**で、backendのAPIが変わっても通り続ける。
- **実在の不具合(契約のずれ。本件で最初に直す)**: (1)backendの承認者IDは**UUID文字列**(`AttendanceController::submitMonth`: `approver_user_id`=`nullable|string|exists:users,id`)だが、MCPの`submit_monthly_attendance`は`approver_user_id`を**整数・必須**で受け、既存テストも`42`・`7`で偽装している。**実backendでは提出が成立しない**。(2)承認不要設定の月はbackendでは承認者nullableだが、MCPは必須のまま。
- **承認者を調べるMCPツールが無い**。backendの候補検索`GET /api/users/search`(`approval.execute`の保持者。docs/10)はあるが、`ability:`が付いておらず、`EnsureFullAccessOrExplicitAbility`により、スコープ限定のMCPトークンからは**403**になる(新スコープと同意画面・docs/25・docs/16の反映が必要)。応答`UserSearchResource`は`id,name,email,department,job_title`を返す。
- 承認要否の判定は提出Handler内のみで、判定用の読み取りAPIは無い。
- 休暇・経費などの申請系ツール、承認者視点のツールはMCPに無い。backendには承認者・提出のテストが既に多数あり、層Aで業務ルールを重複して網羅する必要はない。

## 方針(提案)
### 論点0: 先に直す契約のずれ(TDD。層Bの赤から始める)
`submit_monthly_attendance`の`approver_user_id`を文字列(UUID)・任意(承認不要の月は不要)に直し、既存テストの偽装も実形式(UUID)に直す。
### 論点0.5: ユースケース層に分ける(ユースケースからテストできる構成。TDDは必須ではない)
- 各ツールを**薄いアダプタ**にする(スキーマ定義・認可スコープ・入出力の変換・`ToolFailure`への変換だけ)。業務の流れは`app/UseCases/<領域>/`の**ユースケースクラス**(Laravel/MCPに依存しないPHP。例: `SubmitMonthlyAttendance`・`ListApproverCandidates`・`ClockIn`)に置く。
- ユースケースは**ポート(インターフェース)**だけに依存する: `BackendPort`(backend APIの呼び出しを`BackendApiClient`から抜き出した窓口)・`DraftRepository`(mcp/DBの下書き・出所)・`Clock`(今日の日付)。テストでは`FakeBackend`(層Aの契約フィクスチャを返す)・インメモリのRepositoryを差し、**MCPプロトコルもHTTPもDBも通さず**ユースケースを直接呼んで検証できるようにする(最速の層)。
- テストの層を3つにする: ①ユースケースのテスト(`mcp/tests/UseCases/`。業務の流れ・確認フローの分岐・エラー時のやり直しを網羅)、②ツールのテスト(スキーマ・スコープ・エラー変換。薄いので少数)、③MCPシナリオ(`tools/list`→`search_tools`→`execute_tools`の通し。台本ごとに1〜数本)。論点1の層A(backend契約)がこの3つ全ての「実物由来のbackend応答」を供給する。
- 既存ツールの移行は、論点0と論点3で触るもの(`submit_monthly_attendance`と周辺の下書き系・打刻)から行い、全ツールの一括移行はしない。触らないツールは現状のままでよい。
### 論点0.6: 確認フロー(下書き・確認)はMCPレイヤーの方針として差し替え可能にする
- 確認フロー(下書きにして利用者の確認を挟む/AIが直接確定する)は**backendの仕様ではなくmcp/の方針**とする。ユースケースは`ConfirmationPolicy`(操作ごとに「直接確定」「下書き→確認→確定」を返す)を受け取り、既定は**現行どおり(下書き・重要項目の未確認チェックあり)**とする。方針を変えるときはmcp/の設定(`config/mcp.php`)とポリシーの実装だけで済み、backend・ツールのスキーマ・層A(契約)には影響しない。
- 下書き・出所(`field_provenances`)・確認状態は引き続きmcp/のDBに置く(backendの正データには、確定した内容だけが入る)。AI判断の即時反映(原則11の改定。`20261220-input-source-display`)が決まったときも、ポリシーの切替だけで対応できる。両ポリシーをユースケースのテストで網羅する(直接確定・下書き確認・未確認の拒否)。
#### 論点0.6の根拠: 下書きをmcp/側に持つか、AIエージェントのメモリに任せるか(2026-12-20 調査)
- 最近のMCPの設計指針(プロトコル全体のステートレス化・SEP-2567)は、暗黙のセッション状態ではなく「**サーバーが払い出したハンドル(ID)を引数でモデルが持ち回る**」方式を勧める。状態は揮発するサーバー内ではなく永続ストアに置き、期限もストア側で管理する。現行の`draft_id`方式はこれに合う。
- AIの文脈(メモリ)に月次の下書き全体を持たせる案は、件数が多い一括入力でトークンを圧迫し、会話の途中の要約・取り違えで内容が欠落・変質する危険がある。業務ルールの判定をモデルに任せない(Microsoft等の指針)方針とも合わない。
- 方針: **複数ステップ・多件数の操作(月次の一括入力・取込)はmcp/のDBに下書きを持ち、`draft_id`で扱う**(現行維持)。**1件で完結する操作(打刻・1日の修正)は下書きなしで直接実行**する。書き込みは、確定前に差分・結果を返せる(preview/dry-run)形にし、確定は`ConfirmationPolicy`で切り替える。下書きには有効期限と冪等性(同じ操作の再実行で重複しない)を持たせる(実装時に確認)。
- 注意: 調査はブログ・実務者のガイドが中心で、2025-11-25版の仕様本文そのものは確認できていない(確認が必要な場合は公式仕様を直接参照する)。
### 論点1: テストの層(速さと信頼性の両立。どちらもSQLite in-memory・実HTTPなし)
- **層A: backendの「MCP経路の契約」テスト**(`backend/tests/Feature/McpContract/`): MCPが呼ぶbackend APIの**リクエスト例と実応答**を記録して契約フィクスチャと照合する。業務ルールの網羅は既存のbackendテスト(`domain-test`)に委ね、層Aは「MCPが依存するAPIの形のスナップショット」と、MCP台本に必要な前提データ(承認者・権限・締め)の準備に限る。
  - フィクスチャは**backend側**(`backend/tests/Contracts/mcp/*.json`)に置き、mcpがそれを読む(backendテストはmcp/へ書かない。デプロイ分離を保つ)。ID・日時は正規化(プレースホルダ化)して安定化する。
  - テスト実行時は**照合のみ**(書き込まない)。更新は`UPDATE_CONTRACTS=1`の明示実行でローカル再生成→差分をレビューしてコミット。
  - リクエスト側も契約に含め、層Bで`Http::assertSent`と照合する(mcpが送る形のずれ=論点0のUUID問題を検出するため)。
- **層B: mcpの業務シナリオテスト**(`mcp/tests/Scenario/`): `FakesBackend`にフィクスチャ読み込みを足し、`tools/list`→`search_tools`→`execute_tools`で、AIが辿る流れ(選択順・引数・エラー時のやり直し)を検証。既存の直書き`Http::fake`のテストも移行する。
- 実backendをmcpのテストに載せる案・E2E追加は採らない。
- CI: backendジョブは照合(最新でなければ失敗)、mcpジョブはフィクスチャを読む。両ジョブとも書き込みモードを使わない。
### 論点2: 業務シナリオ(台本)
1.日常の打刻(出勤→休憩→退勤、二重打刻、日またぎ) 2.月末の提出(確認→補正→検証→承認者を探して選ぶ→提出。承認操作と締め後の編集拒否はbackend側で確認) 3.作業報告書から月次下書き(既存`MonthlyAttendanceDraftFlowTest`を台本化) 4.承認者選びの難所(同姓の候補→利用者に確認、権限のない社員の指定→422でやり直し、承認不要の月は承認者なしで提出、差戻し後の再提出) 5.権限の違い(読み取りのみ連携の更新系拒否、停止後は呼べない) 6.提出の取消と再提出(既存`cancel_monthly_attendance_submission`)。
各ケースの応答は、フィクスチャ名で列挙する(実装時にspecへ表で追記)。
### 論点3: 承認者が分かるMCPツール(TDD)
- 新ツール`list_approver_candidates`(読み取り専用。既存の`get_my_*`・`list_my_*`に合わせた名前。遅延ロード側に登録し、`tools-list-full.json`・`LazyLoadingTest`を更新): 引数`query`(氏名・所属の一部。必須。全件返却を避ける)。戻り値は`candidates`(`id`(UUID)・`name`・`department`・`job_title`のみ。**emailは返さない**)と、本人IDと一致する候補への`is_self`フラグ。自己承認の可否・承認要否はbackendの判定なので、ツールは断定せず、提出の結果に従う。
- 検索は`name`・`email`に部分一致するため、emailでヒットした候補は氏名だけが表示されて混乱し得る。mcp側で氏名・所属に一致する候補だけに絞るか、backend側`q`の挙動を確認して決める(実装時に調査)。
- `submit_monthly_attendance`: スキーマを文字列(UUID)・任意にし、説明文に「承認者のIDを推測しない。`list_approver_candidates`で調べ、候補が複数なら利用者に確認する」と明記。backendの422メッセージはそのまま`ToolFailure`で返し、「候補から選び直す」案内を添える(既存の仕組みに沿う)。
- 新スコープ(例`approver:search`)を追加し、backendの`/users/search`へ`ability:`を付ける。同意画面(項目名・グループ)・docs/25・docs/16・`McpLinkScopePolicy`に反映する。読み取り専用の項目として「すべて選択」に含める。
- **承認要否の判定APIは新設しない**(提出の422に任せる)。
- 承認者視点のツール、「いつもの承認者」の並べ替えは作らない。
- **TDDの進め方**(必須ではないが、ユースケースから書く): (1)ユースケースのテストと層Bの台本(論点0・論点2の2・4)を先に書いて赤 → (2)層Aでbackendの契約(承認者候補・422の形・リクエストの形)をフィクスチャ化 → (3)ツールとスキーマ修正を実装して緑 → (4)台本を足してリファクタ。
### 論点4: 原則との整合
承認要否・承認権限の判定はbackendのみ(原則9・11)。ツールは候補を提示するだけで承認者を決めない(原則5。申請者が都度指定)。新たなCommandは作らず(候補検索は読み取り。原則17)、スコープはbackendのAPI権限の仕組みに沿う。
### 論点5: 対象外
管理者向けの連携管理・通知・接続診断・本番の動作確認の自動化・実クライアント検証・操作ログ閲覧、承認者視点のMCPツール、休暇・経費など他の申請系ツール、E2E追加、承認要否判定APIの新設。

## 受け入れ条件(案)
- 層Bの台本(論点0・2)が全て緑。`submit_monthly_attendance`が実形式(UUID・任意)で`Http::assertSent`と契約フィクスチャに一致する。
- 手順の確認: `UserSearchResource`に項目を1つ足すと層Aが赤になり、`UPDATE_CONTRACTS=1`で再生成→差分レビュー→緑に戻せる。CIは照合のみで、未更新だと失敗する。
- 承認者の台本で、`submit`の`approver_user_id`が直前の`list_approver_candidates`の戻りのIDと一致する(推測していない)ことをアサーションする。権限のない社員の指定は422からのやり直しになる。
- 実行時間(ローカル、`php artisan test --parallel`の層A・層B対象のみ)を実装結果に記録し、層Aは既存backend全件に+1分以内、層Bは30秒以内を目安にする(超過時は理由を記録)。
- `tools/list`の直接公開ツール数・サイズが既存の上限を超えない。新ツールは遅延ロード側。

## ドキュメントへの影響
- `.claude/skills/domain-test`に「MCP(mcp/)のユースケース層とテスト」の章、`mcp/CLAUDE.md`にユースケース層・ポート・ポリシーの規約を追記(本件で実施)。

docs/25(ツール一覧・承認者の決め方・新スコープ)、docs/16(integration_scopes)、docs/10、mcp/README.md・mcp/CLAUDE.md(テストの層・フィクスチャの更新手順)、`.claude/skills/domain-test`(MCP経路の契約テストの新章)。

## ユーザー確認事項
0. ユースケース層(論点0.5)への移行は、触るツールから段階的に行う(全ツール一括はしない)。確認フローの既定は現行どおり(下書き・未確認チェックあり)でよいか。
1. 論点0は実在の不具合(承認者IDの型の不一致)なので、本件で最初に直す。この扱いでよいか。
2. 新スコープ`approver:search`を追加し、`/users/search`にability付与+同意画面に項目追加してよいか(承認者候補検索はAI連携の「閲覧」系の許可として扱う案)。
3. 候補に返す情報を氏名・所属・役職(emailなし)とする案でよいか。
4. 契約フィクスチャをbackend側に置き、mcpがそれを読む向き(照合のみ・更新は明示実行)でよいか。

## 仕様確定事項(実装用。2026-12-20 ユーザー承認済み。曖昧さなし)
ユーザー指示: 「あまりファジーな実装にしない」「テストで問題が出たら過去の要件に遡って仕様を確定。できなければ質問」。以降の実装はこの節に従う。
1. **論点0**: `submit_monthly_attendance`の`approver_user_id`は`string`(UUID。mcp側の検証は`nullable|string`のみで、形式の検証はbackend)・任意。スキーマ説明に「承認者のID(UUID)。`list_approver_candidates`で調べた候補のIDだけを使い、推測しない。承認不要の月は省略」と書く。
2. **スコープ**: `approver:search`(表示名「承認者候補の検索」。**読み取り**扱い。必須Feature・Permissionなし)を追加。backend`IntegrationScopeType`・`integration_scopes`の許可値・`McpLinkScopePolicy`(LABELS。`WRITE_SCOPES`には入れない)・mcp`config/mcp.php`の`scopes`・frontend(`api/types.ts`のスコープ型、`MyIntegrationsPage`の手動登録のスコープ一覧)・docs/16・docs/25を揃える。backendの`GET /users/search`に`->middleware('ability:approver:search')`を付ける(フルアクセス`*`のトークンは従来どおり通る。SPAのトークンへの影響なし)。
3. **ツール`list_approver_candidates`**(遅延ロード側。`IsReadOnly`。必要スコープ`approver:search`): 入力`query`(必須・1〜100文字)。ユースケースは`GET /users/search`を`q=<query>&permission=approval.execute&matches_any_scope=1&per_page=20`で呼ぶ(フィルタ条件は固定でモデルが変えられない)。backend応答の各ユーザーのうち、`name`・`department`・`job_title`のいずれかが`query`を(大文字小文字を区別せず)部分一致で含むものだけを候補にする(メールアドレスだけの一致は除外)。戻り値は`{"candidates":[{"id","name","department","job_title"}],"total_matched":<backendのmeta.total>,"truncated":<meta.totalがper_pageを超えるか>}`。`email`は返さない。`truncated`がtrueのときは`message`に「候補が多すぎます。氏名や所属をより具体的に指定してください」を入れる。`is_self`は作らない(自己承認の可否はbackendの判定=提出時の422に従う)。
4. **提出のエラー**: backendの422(`errors.approver_user_id`を含む)のとき、`ToolFailure`のメッセージはbackendのメッセージの後ろに「承認者は`list_approver_candidates`で調べた候補のIDから選び直してください。」を付ける。それ以外のエラーは従来どおり。
5. **ユースケース層**(`mcp/app/UseCases/`): `Ports/BackendPort`(`get(string $path, array $query=[]): mixed`・`post(string $path, array $body=[]): mixed`。失敗は`BackendApiException`)を`BackendApiClient`が実装。`Ports/DraftRepository`(`findForUser(int $userId, int $draftId): ?DraftSnapshot`・`unconfirmedImportantFields(int $draftId): array`・`markSubmitted(int $draftId): void`)を`EloquentDraftRepository`が実装(`DraftSnapshot`は`id,targetMonth,status`の値オブジェクト)。ユースケース: `Attendance\ClockIn`、`Approval\ListApproverCandidates`、`MonthlyDraft\SubmitMonthlyAttendance`(現行`SubmitMonthlyAttendanceTool::run`のロジックを移す)。`Policy/ConfirmationPolicy`(`requiresConfirmedAiFields(string $operation): bool`。`config('mcp.confirmation.submit_monthly_attendance')`が`draft_confirm`(既定)ならtrue、`direct`ならfalse)。`direct`でも「ready_to_submit」でない下書き・申請済みの下書きの拒否は維持する(backend検証に基づく状態のため)。ツールは入出力変換とスコープ・`ToolFailure`変換だけにする。移行対象は上記3ユースケースと対応ツール(`clock_in`・`list_approver_candidates`・`submit_monthly_attendance`)のみ。
6. **契約フィクスチャ**: `backend/tests/Contracts/mcp/<name>.json`。形式:
   `{"name":"<name>","request":{"method":"POST","path":"/attendance/months/2026-11/submit","query":{},"body":{...}},"response":{"status":200,"body":{...}}}`。UUID文字列は出現順に`{uuid:1}`,`{uuid:2}`…、ISO8601日時文字列は`{datetime}`へ正規化する(キーはアルファベット順、整形JSON、末尾改行)。パスのUUIDも正規化。backendテストは、実際のリクエスト(メソッド・パス・クエリ・ボディ)と応答(ステータス・ボディ)を正規化し、ファイルと**完全一致**を照合する(不一致は失敗。環境変数`UPDATE_CONTRACTS=1`のときだけファイルを書き換える)。mcp側は、フィクスチャ`response`を`BackendPort`/`Http::fake`の応答として返し、mcpが実際に送ったリクエストを同じ規則で正規化して`request`と完全一致で照合する(`Tests\Support\ContractFixtures`)。
7. **契約フィクスチャの一覧(最初の範囲)**: `users_search__approver_found`・`users_search__no_match`・`users_search__scope_denied`(`approver:search`の無い限定トークン→403)・`months_submit__with_approver`・`months_submit__approval_not_required`(承認不要設定の月。承認者なしで200)・`months_submit__approver_lacks_permission`(422)・`months_submit__self_approval_without_permission`(422)・`months_submit__already_submitted`(エラー応答。実際の応答コードを記録)・`clock_in__ok`・`clock_in__already_clocked_in`。作成は`backend/tests/Feature/McpContract/`のテストで、限定トークン(`ability:`付きの連携トークン相当)で呼ぶ。
8. **台本テスト**(層B。`mcp/tests/Scenario/`): S1 日常の打刻(出勤→重複出勤の失敗)、S2 月末の提出(`list_approver_candidates`→候補のIDで`submit_monthly_attendance`。提出のbodyの`approver_user_id`が直前の候補のIDと一致)、S3 承認者の難所(同姓の候補が複数返る/承認権限なしの指定→422→選び直して成功/承認不要の月は承認者なしで提出/限定スコープ`approver:search`なしで候補検索が拒否される)、S4 提出の取消と再提出(`cancel_monthly_attendance_submission`。このフィクスチャは対象外のため、既存テストのHttp::fakeのまま、承認者IDのみUUIDに修正)。各台本は`tools/list`→`search_tools`(遅延側のツール)→`execute_tools`/直接ツール呼び出しの経路を含める。
9. **テストの置き場所と実行**: ユースケース`mcp/tests/UseCases/`(フェイク`BackendPort`・インメモリ`DraftRepository`。DB・HTTP・MCPなし)、ツール`mcp/tests/Feature/Mcp/`、台本`mcp/tests/Scenario/`、契約`backend/tests/Feature/McpContract/`。CIは既存の`tests`/`test-mcp`ジョブでそのまま実行され、`UPDATE_CONTRACTS`は設定しない。
10. 既存`MonthlyAttendanceDraftFlowTest`: 提出の承認者を整数から実形式(UUID文字列)へ直す。`tools-list-full.json`・`LazyLoadingTest`を新ツール分(遅延側が24個、tools/list直接は10個のまま)に更新。

## 実装中に判明し、過去の要件から確定した事項(2026-12-20)
1. **承認権限のない他者を承認者に指定する提出**: 過去の変更セット`20261205-self-approval-requires-permission`で「対象外」だったため、現行backendは拒否しなかった。ユーザーの回答(2026-12-20)でbackendに拒否ルールを追加した(`20261220-approver-permission-check`)。台本S3(b)・契約`months_submit__approver_lacks_permission`はこの前提。
2. **backendの403の扱い(項8 S3(d')の訂正)**: 仕様の「backend403→ツールのエラー」は誤り。docs/25「退職・無効化(backendが401/403)…で即時に拒否する」(144行)が正で、mcpはbackendの401/403で該当ユーザー×クライアントの連携を失効し、呼び出しは401になる(`BackendSession::revokeIfBackendRejected`)。台本は「backend403→連携が失効し401」を検証する形に直す。
3. **提出の取消**: `cancel_monthly_attendance_submission`は「backendに取消APIが無い」ことを説明する`ToolFailure`を返す既存の仕様(ツール説明・docs/25)。台本S4の取消→再提出は対象外とし、S4は「申請済みの再提出の拒否」のみ。
4. **契約の正規化規則の厳密化**: キーを全階層でソート→ドキュメント全体(name, request, response)の走査順でUUIDに連番(requestが先なので、mcpが送信requestだけを正規化しても番号が一致)。backendの`ContractRecorder`が挿入順で番号付けしていたのを仕様に合わせて修正。
5. **同姓の候補が複数返る台本**: フィクスチャ`users_search__multiple_same_name`を追加し台本S3(f)として実装(AIは候補が複数なら利用者に確認する。ツールの戻りが曖昧さを保持していること=候補全件・所属・役職を返し、自動で1件に絞らないこと)を検証する。

## 実装結果
- 論点0: `submit_monthly_attendance`の承認者を文字列(UUID)・任意に修正(実backendで提出が成立しなかった契約のずれを解消)。
- ユースケース層(`mcp/app/UseCases/`: ClockIn・ListApproverCandidates・SubmitMonthlyAttendance、ポート・ConfirmationPolicy)。提出結果の`draft`は従来の全列を維持。新ツール`list_approver_candidates`(遅延側。tools/list直接は10個のまま)、新スコープ`approver:search`(backend・mcp・frontend・docs)。
- 契約フィクスチャ11個(`backend/tests/Contracts/mcp/`)。backendテストが照合(更新は`UPDATE_CONTRACTS=1`)、mcpの台本が読む。正規化はmcp/backendで一致を確認するテストあり。承認者の権限検査は別変更セット`20261220-approver-permission-check`で追加。
- テスト: mcp 127件(ユースケース・ツール・台本11)全件約4.9秒(台本のみ約1.2秒)、backend 2740件(並列)約187秒。受け入れ条件の確認: 契約フィクスチャのrequest.bodyを書き換えると台本が赤になることを確認し、復元済み。
- 未実施: ブラウザでの画面確認(画面変更はスコープ一覧の1項目のみ)、実クライアントでの検証。
