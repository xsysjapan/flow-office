# 自分の情報の総合API(`GET /me/overview`)と、全休暇種別のMCP対応

- 日付: 2026-12-21
- ステータス: ユーザー確認待ち
- 要望(ユーザー 2026-12-21): (1) 直近の通知・勤務状況・今月の残業時間・有給残数・自分のタスクなどを**1つのエンドポイント**で提供できるか。(2) 「有給だけでなく特別休暇など、深く確認してください」。(3) 「事前にReadModel化できるかも検討」→ 検討の結果、**「各文脈の読み取りサービスを呼んで合成する方式」**で進める(ユーザー確認 2026-12-21「そうすると前者になりますね」)。
- 前提: `20261221-mcp-leave-balance-tool`(有給の残日数のみ。`GET /paid-leave/balance/mine`)は実装済みで先にコミットする。本変更はその拡張。

## 調査結果(事実。根拠はinvestigator報告)
- 限定トークン(`leave:self:read`等)は、`ability:`の付いたルート以外は**全て403**(`EnsureFullAccessOrExplicitAbility`)。
- 有給の残数・付与・申請・履歴は`ability:leave:self:read`付きで限定トークンから読める。
- **特別休暇**(`/special-leave/types`・`grants/mine`・`requests/mine`・`history/mine`)・**代休**(`/compensatory-leave/grants/mine`・`requests/mine`・`history/mine`)・**振替休日**(`/shift-swap/requests/mine`)の本人向けGETは`ability:`が**無く**、限定トークン(MCP連携)からは403(=MCPが使うと連携が失効する)。残数の合計を返すAPIも無い。
- `leave:self:read`の対象は、スコープ名・ラベル(「自分の休暇・有給の参照」)上は休暇全般だが、実際に通るのは有給だけ。`get_my_leave_requests`も有給のみ。
- 時間単位年休の専用APIは見当たらない(残数は日数のみ。要確認)。

## 決定
### 決定1: 方式はブロックごと(ReadModel化の検討結果。investigator調査 2026-12-21)
- 前提(事実): 他の文脈から呼べる公開の読み取りサービス(Query)は現状無く、各Controllerが自文脈のModelを直接クエリしている。`WorkflowTablesNotReadByOtherContextsTest`が`Http/Controllers/Api`での`workflow_requests`直接参照を禁止している。1ユーザー1行の「overview専用ReadModel」は、today・monthが日付境界で値が変わる(イベント無しに行を書き換える=原則2に反する)ため成立しない。
- 方針: **overview全体を1つのReadModelにはしない**。各文脈が**読み取り用のQueryサービス**(自文脈の既存ReadModel・既存の集計ロジックだけを読む公開の口)を新設し、`GET /me/overview`はそれらを合成する(原則15。overviewが他文脈のテーブルを直接読まない=アーキテクチャテストで保証)。業務計算は既存のCalculator/Policyを呼ぶだけで、overview側で再計算しない(原則9・11)。
| ブロック | 方式 | 理由・既存の元 |
|---|---|---|
| today | Query合成(Attendance) | 既存`attendance_days`の状態(`AttendanceDayProjector`)で足りる。日付境界(ユーザーのtimezone)があるため1行化しない。`AttendanceController::today`の組み立てをQueryへ切り出す |
| month | Query合成(Attendance)。確定月は`attendance_months.snapshot_json`、未提出月は既存`MonthlyOvertimeCalculator`を呼ぶ | 残業はルール(`SystemSetting::current()`等)依存の読み取り時計算で、Projectorに複製すると計算が二重化し規約7にも抵触するため、ReadModel化しない |
| leave | Query合成(PaidLeave/SpecialLeave/CompensatoryLeave各文脈の`*BalanceQuery`+合成) | 既存`paid_leave_grants`・`special_leave_grants`・`compensatory_leave_grants`で足りる。有効期限の経過はイベントが無い時間依存のため、読み取り時に判定(決定3) |
| notifications | Query合成(Notification) | 既存`notifications`(`NotificationProjector`)で足りる。時間依存なし |
| tasks | Query合成(Workflow/BackOffice)。件数は集計クエリ(各1クエリ) | 件数だけのReadModel化(Workflow6種+BackOffice4種のイベント購読)も可能だが、既存のインデックス付き集計で足りる想定のため今回は作らない。**実測で遅ければtasksのみReadModel化を検討**(対象外) |
- 実装前の確認: tasksの承認待ち件数で、勤怠の月次承認(`attendance_months`・`monthsToApprove`)とWorkflowの二重計上が起きないかを、実装時に実コードで確かめ、シナリオテストで固定する(二重計上する場合は承認待ちの定義を1つに決めてユーザーへ確認)。期限超過件数はtasksに含めない(時間依存になるため対象外)。

### 決定2: ブロックと必要なスコープ(限定トークンは許可のあるブロックだけ返す。他は省く)
| ブロック | 内容 | 限定トークンのスコープ |
|---|---|---|
| `profile` | 氏名・所属 | `profile:self:read`(必須) |
| `today` | 今日の勤務状況(出勤中/休憩中/退勤済/未出勤)・今日の予定 | `attendance:self:read` |
| `month` | 今月の残業時間・勤務日数・確定状況 | `attendance:self:read` |
| `leave` | 休暇種別ごとの残数(決定3) | `leave:self:read` |
| `notifications` | 直近の通知(件数上限10・未確認数) | 新設`notifications:self:read` |
| `tasks` | 承認待ち件数・自分の申請の状況・自分に割り当てられたバックオフィスのタスク件数 | 新設`tasks:self:read` |
- 通常ログイン(`*`)は全ブロック。`?include=today,month,...`で絞れる(省略は許可のある全ブロック)。許可の無いブロックは**403にせず省く**(`blocks_unavailable`に理由付きで列挙。限定トークンで連携が失効しないため)。
- 新スコープ`notifications:self:read`・`tasks:self:read`をカタログ・`McpLinkScopePolicy`(読み取り=更新系でない)・frontendの選択肢・docsに追加する(許可画面・許可範囲の変更画面にも自動で出る)。**ユーザー確認事項(下記)**。

### 決定3の補足(有効期限): `/leave/balance/mine`と`/me/overview`の`leave`は、**有効期限が今日(ユーザーのtimezone)より前の付与を残数に含めない**(読み取り時に判定。特別休暇の充当判定`SpecialLeaveAllocationPlanner`と同じ扱い)。現行の`/paid-leave/grants/mine`等は期限で絞っておらず充当判定と不一致だが、画面の既存APIは今回変えない(別件として記録。**ユーザー確認事項3**)。

### 決定3: 休暇は全種別を返す(有給・特別休暇・代休・振替休日)
- backendに`GET /leave/balance/mine`(`ability:leave:self:read`)を新設し、`{data:{paid:{total_remaining_days, grants[]}, special:[{type_name, total_remaining_days, grants[]}…], compensatory:{total_remaining_days, total_remaining_minutes, grants[]}}}`を返す(種別ごとに各文脈の読み取りサービスから合成。合計はbackendで計算)。振替休日は残数の概念が無いので残数には含めず、申請(決定4)のみ。`GET /paid-leave/balance/mine`は今回のこのAPIに**置き換えて削除**(未リリースのため互換は残さない)。`/me/overview`の`leave`ブロックはこのサービスを呼ぶ。
- 時間単位年休: 現状の残数モデルに載っていないことを実装前に確認し、無い場合は`leave`ブロックに含めず注記(対象外)。

### 決定4: 休暇系の本人向けGETに`ability:leave:self:read`を付ける
- 特別休暇(`types`・`grants/mine`・`requests/mine`・`history/mine`)・代休(`grants/mine`・`requests/mine`・`history/mine`)・振替休日(`requests/mine`・`requests/{id}`)の**本人向けGET**に`ability:leave:self:read`を付ける(permission等の既存の制限は維持。本人限定のままなので越権は起きない)。取消(`/cancel`)等の書き込み系は今回は変えない。
- MCPの`get_my_leave_requests`に`kind`(`paid`既定/`special`/`compensatory`/`shift_swap`)を追加し、種別ごとの本人向け一覧を返す。`get_my_leave_balance`は決定3の新APIを呼ぶ(全種別)。

### 決定5: MCPツール
- `get_my_overview`(新・遅延ロード側。説明に「今の自分の状況・今月の残業・休暇残数・通知・タスクをまとめて取得」)。`include`引数。必要スコープは`profile:self:read`のみ(許可のあるブロックだけ返る)。ツール単体では403にならない設計のため`ToolScopeCoverageTest`には「ability不問の合成API」として表に追加する。
- 失効防止: ブロックごとの許可判定はbackendの`/me/overview`内で行い、許可の無いブロックは省略する(403を返さない)。

## 独立レビューの反映と段階分割(2026-12-21。上の記述と食い違う場合はこちらが優先)
**3段階に分ける**(各段階を単独でコミット・リリース可能にする)。
- **段階1: 休暇の全種別**
  - 本人向けGETへ`ability:leave:self:read`を付与: 特別休暇(`grants/mine`・`requests/mine`・`history/mine`。`requests/{id}`は付与済み)、代休(`grants/mine`・`requests/mine`・`history/mine`。`requests/{id}`は付与済み)、振替休日(`shift-swap/requests/mine`・`requests/{id}`)。`/special-leave/types`は種別名の参照のみで付与可、`grant-rules`・`target-users`等の管理系・取消などの書き込み系には付けない(abilityは個別ルートに付ける)。(決定4の「ability無し」の調査は一部誤り=`requests/{id}`は付与済みだった。)
  - **Feature**: `EnsureRouteFeatureAccess::featureFor`は接頭辞で決まり、`/leave/...`はFeature未設定=素通りになるため、`/leave/balance/mine`には`feature:paid_leave.requests`を明示する。振替休日(`workflow.requests`)は別Featureのため、`get_my_leave_requests`の`kind=shift_swap`は`workflow.requests`も要る(スコープ`leave:self:read`の`REQUIRED_FEATURES`は`paid_leave.requests`のままとし、振替休日はルートのFeatureで制限=持たない人は403でなく空/拒否のメッセージにする。mcp側は`/access/me`のfeaturesで事前に`kind`の可否を判定し、失効させない)。
  - `GET /leave/balance/mine`: 種別ごとの残数。`special`の要素は`{type_id, type_name, unit, total_remaining_days, grants[]}`、有効な付与が無い種別は**0で返す**(種別一覧は付与のある種別に限らず、本人に適用される有効な種別)。代休は`remaining_days`と`remaining_minutes`(換算はbackend/マスタ側。mcp・AIで換算しない=原則8・11)。時間単位年休は実装前に`RequestPaidLeaveHandler`の時間単位処理を調べ、残数モデルに載るなら含める・載らないなら注記して確定する。
  - **期限の扱い**: 新API・overviewは`expires_on >= 今日(ユーザーのtimezone。`Carbon::today($user->timezone)`の流儀)`の付与だけを残数に含める(当日は有効)。**既存の`/paid-leave/grants/mine`・`/special-leave/grants/mine`・`/compensatory-leave/grants/mine`も同じ条件にそろえる**(画面とMCPで合計がずれる不整合を作らない。充当判定とも一致させる)。ユーザー確認事項3。
  - `/paid-leave/balance/mine`は`/leave/balance/mine`に**置き換えて同じコミットで削除**(旧互換は残さない)。付け替え対象: `PaidLeaveController::myBalance`、`routes/api.php`、`PaidLeaveBalanceTest`、契約フィクスチャ`paid_leave_balance__limited_token.json`、`McpContractTest`、`GetMyLeaveBalanceTool`(出力形状が`{paid,special,compensatory}`に変わる)、`LeaveBalanceToolTest`、`ToolScopeCoverageTest`、docs/09・25・mcp/README.md・`20261221-mcp-leave-balance-tool/spec.md`、OpenAPI生成物。
  - `get_my_leave_requests`に`kind`(`paid`既定/`special`/`compensatory`/`shift_swap`)。
- **段階2: 新スコープ**
  - `notifications:self:read`(Feature無し=全員)、`tasks:self:read`(意味: 自分の申請の状況・担当バックオフィスタスク件数・承認待ち件数。ブロック内で承認待ちは`approval.execute`、バックオフィスは`backoffice.tasks`Feature+`backoffice_task.execute`を満たす項目だけ返す)。追加箇所: `IntegrationScopeType`(定数・`values()`)、`McpLinkScopePolicy`(`LABELS`・`REQUIRED_FEATURES`・`REQUIRED_PERMISSIONS`。いずれも更新系ではない)、mcp`config/mcp.php`のラベル(backendと同文言)、frontendの選択肢(`integrationScopes.ts`・許可画面)、docs/25。既存連携は新スコープを持たないので、許可範囲の変更機能(拡大)で付与する(`REQUIRED_*`の登録漏れで検証が素通りしないテストを含める)。
- **段階3: `GET /me/overview`**
  - ルートのabilityは`ability:profile:self:read`(全連携が持つ)。ブロック単位の判定は`MyOverviewComposer`(Controllerに置かない。原則9)が、トークンのability(`currentAccessToken()->can(...)`。`*`は全許可)と`EffectiveAccessResolver`のFeature/Permission(`McpLinkScopePolicy::accessViolations`と同じ判定・`allow_unconfigured_catalog`互換も揃える)で行う。許可の無いブロックは省略し、`blocks_unavailable`に**理由を区別しない**単一の語(`not_available`)で列挙する(権限の有無を限定トークンの持ち主に漏らさない)。`?include=`に許可の無いブロックだけを指定しても200(403にしない)、未知の値は422。ブロック欠落はキー省略+`blocks_unavailable`。
  - Queryサービスの置き場所: `App\Domain\<文脈>\Queries\*`(読み取り専用の公開の口。戻り値は文脈ごとのDTO)。合成役の`MyOverviewComposer`はどの文脈にも属さず`App\Queries\Overview`に置く。アーキテクチャテスト: `WorkflowTablesNotReadByOtherContextsTest`の走査対象に`Queries`を追加し、Composerと`/me/overview`のControllerが他文脈のModel・テーブルを参照しないことを検査する。承認待ち件数はWorkflowのQuery、勤怠の月次承認(`monthsToApprove`)はAttendanceのQueryに分け、**定義: 承認待ち=自分が承認者でstatus=submittedのWorkflow申請の件数+勤怠の月次承認待ち件数(二重計上しないことをシナリオテストで固定)**。
  - 日付境界: today・month・期限・通知の「直近」はすべて同じ`Carbon::today($user->timezone)`(無ければ`default_timezone`)から導き、サーバーのtimezoneを使わない。monthの確定月/未提出月の判定は`/attendance/months/{ym}`と同じ条件(同じCalculator・同じsnapshot規則)を呼び、数字が食い違わないことを同月の2経路比較テストで固定する。`today`の切り出し(`AttendanceController::today`→Query)は既存`/attendance/today`の応答が変わらないテストで固定。
  - 通知の「直近」は最新10件(queued_at降順)と未確認数。副作用(既読化等)は無い。
  - 性能: ブロックごとのクエリ数の上限をテストで固定する(N+1検出)。
  - mcp`get_my_overview`: 遅延ロード側。`ToolScopeCoverageTest`には`profile:self:read`の合成APIとして載せ、ブロック単位の追加スコープは別表で検査する。`LazyLoadingTest`の分類・検索ヒットを維持。

## テスト
- backend: 各ブロックの正常・限定トークンでの省略(`blocks_unavailable`)・`include`・他人の情報が混ざらない・`/me/overview`が他の文脈のテーブルを直接読まない(アーキテクチャテスト=Queryサービス経由)・特別休暇/代休の合計・振替休日が残数に含まれない・新ability付与(限定トークンで200・abilityの無いトークンは403)・新スコープの検証(許可画面・範囲変更)。シナリオ: 休日出勤→代休付与→申請→残数の変化が`/leave/balance/mine`と`/me/overview`に出る。
- mcp: `get_my_overview`・`get_my_leave_balance`(全種別)・`get_my_leave_requests`の`kind`、契約フィクスチャ、`ToolScopeCoverageTest`、`LazyLoadingTest`、検索でのヒット。
- frontend: 新スコープの選択肢・文言(許可画面・範囲変更ダイアログ)。画面のホームは今回は変えない(対象外)。

## 対象外
- overview専用ReadModel(性能問題が出たらブロック単位で検討)、画面ホームのoverview化、時間単位年休(未対応の場合)、休暇の取消・申請系のMCP化、`/paid-leave/balance/mine`の互換維持。

## ユーザー確認事項
1. 通知・タスクのために新スコープ`notifications:self:read`・`tasks:self:read`を追加してよいか(既存の連携に自動では付かない=許可範囲の変更画面で付与)。
2. ブロックは上の6つで足りるか。
3. 残数から「有効期限切れの付与」を除外してよいか(現行の有給残数APIは除外しておらず、充当判定とずれている。今回の新API・overviewだけ除外し、既存APIは別件とする案)。
4. ReadModel化は「today・monthは不可、tasksのみ将来検討、他は既存ReadModelで足りる」でよいか。

## ドキュメントへの影響
- docs/25(UC・ツール表・スコープ)、docs/09・docs/12(休暇)・docs/16(なし)・docs/17(なし)・docs/04(読み取りサービスの境界)、mcp/README.md、OpenAPI。
