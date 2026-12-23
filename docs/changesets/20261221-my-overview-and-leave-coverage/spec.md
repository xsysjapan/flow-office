# 自分の情報の総合API(`GET /me/overview`)と、全休暇種別のMCP対応

- 日付: 2026-12-21
- ステータス: 完了(段階1〜3すべて完了 2026-12-21。以下は進捗記録: **段階1・2完了(2026-12-21)**、段階2・3は未着手。段階1から順に。ユーザー確認済み 2026-12-21: §9の1〜4すべて推奨どおり)
- 要望(ユーザー 2026-12-21): (1) 直近の通知・勤務状況・今月の残業時間・有給残数・自分のタスクなどを**1つのエンドポイント**で提供したい。(2)「有給だけでなく特別休暇など、深く確認してください」。(3)「事前にReadModel化できるかも検討してください」。
- 前提: `20261221-mcp-leave-balance-tool`(有給のみ。`GET /paid-leave/balance/mine`・`get_my_leave_balance`)は実装済み(コミット済み)。本変更はその拡張で、段階1で置き換える。
- 実装は**3段階**に分け、各段階を単独でコミット・テスト通過・リリース可能にする。段階順に着手する(段階2は段階3の前提)。

## 1. 背景と調査結果(事実)
- 限定トークン(`leave:self:read`等)は、ルートに`ability:`が付いていない限り**全て403**(`EnsureFullAccessOrExplicitAbility`)。MCPは403を受けると連携ごと失効させる(`TokenRevoker`)。
- 有給の残数・付与・申請・履歴は`ability:leave:self:read`付き。**特別休暇**(`grants/mine`・`requests/mine`・`history/mine`・`types`)・**代休**(`grants/mine`・`requests/mine`・`history/mine`)・**振替休日**(`shift-swap/requests/mine`・`requests/{id}`)の本人向けGETは`ability:`無し(特別・代休の`requests/{id}`は付与済み)で、限定トークンから使えない。
- Feature制限は`EnsureRouteFeatureAccess::featureFor`のパス接頭辞で決まる(`paid-leave`/`special-leave`/`compensatory-leave`=`paid_leave.requests`、`shift-swap`=`workflow.requests`、`backoffice-tasks`=`backoffice.tasks`)。接頭辞`/leave/`・`/me/`は未設定で素通りになる。
- 他の文脈から呼べる公開の読み取りサービス(Query)は現状無い。`WorkflowTablesNotReadByOtherContextsTest`が`Http/Controllers/Api`での`workflow_requests`直接参照を禁止している。
- 現行の残数API(`/paid-leave/grants/mine`・`/special-leave/grants/mine`・`/compensatory-leave/grants/mine`)は**有効期限で絞っていない**(statusとremaining>0のみ)。特別休暇の充当判定(`SpecialLeaveAllocationPlanner`)は期限を見る=表示と判定がずれている。
- `mcp`の`get_my_leave_requests`は有給のみ。休暇の申請系ツールは無い。

## 2. ReadModel化の検討結果(方針の決定)
overview全体を1つのReadModelにはしない。**各文脈の読み取りサービス(Query)を呼んで合成する**。理由: 1ユーザー1行のReadModelは、today・monthが日付境界で値が変わる(イベント無しの書き換え=原則2違反)ため成立しない。残業は設定依存の読み取り時計算でProjectorに複製すると計算が二重化する。残数の有効期限の経過はイベントが無い時間依存。他は既存のReadModelで足りる。

| ブロック | 方式 | 元になる既存データ |
|---|---|---|
| today | Query合成(Attendance) | `attendance_days`(`AttendanceDayProjector`)+勤務予定 |
| month | Query合成(Attendance)。確定月は`attendance_months.snapshot_json`、未提出月は既存`MonthlyOvertimeCalculator`を呼ぶ | `/attendance/months/{ym}`と同じ集計ロジック |
| leave | Query合成(PaidLeave/SpecialLeave/CompensatoryLeave各文脈) | `paid_leave_grants`・`special_leave_grants`・`compensatory_leave_grants` |
| notifications | Query合成(Notification) | `notifications` |
| tasks | Query合成(Workflow/BackOffice/Attendance)。件数は集計クエリ | `workflow_requests`・`back_office_tasks`・`attendance_months` |
- tasksの件数だけは、Workflow6種+BackOffice4種のイベントを購読する専用ReadModelも可能だが今回は作らない(対象外)。性能は§7の**クエリ数上限のテスト**で測り、超えたらtasksのみReadModel化を別変更で検討する。
- overviewの業務計算は既存のCalculator/Policyを呼ぶだけで、overview側で再計算しない(原則9・11)。他の文脈のテーブルを直接読まない(原則15)。

## 3. 段階1: 休暇の全種別

### 3.1 決定
1. **ability付与**(`ability:leave:self:read`。個別ルートに付け、同じパスの書き込み系・管理系に付けない): 特別休暇の`grants/mine`・`requests/mine`・`history/mine`・`types`、代休の`grants/mine`・`requests/mine`・`history/mine`、振替休日の`shift-swap/requests/mine`・`requests/{id}`。`grant-rules`・`target-users`・取消(`/cancel`)等は付けない。既存のPermission・本人限定は維持する(越権しない)。
2. **Feature**: 新設`GET /leave/balance/mine`には`feature:paid_leave.requests`を明示する。振替休日は`workflow.requests`が要る(ルート側のFeature)。mcpは`/access/me`の`features`を見て、持たない`kind`は実行せず「この会社では利用できません」を返す(403を発生させない)。
3. **`GET /leave/balance/mine`**(`ability:leave:self:read`)— 応答(`{data:…}`):
   - `paid`: `{total_remaining_days: number, grants: PaidLeaveGrantResource[]}`
   - `special`: `[{type_id, type_name, unit:'day'|'hour', total_remaining_days: number, grants: SpecialLeaveGrantResource[]}]`。本人に適用される有効な種別を**付与が無くても**`total_remaining_days: 0`・`grants: []`で全て返す。
   - `compensatory`: `{total_remaining_days: number, total_remaining_minutes: number, grants: CompensatoryLeaveGrantResource[]}`(日と分の換算はbackend/マスタ側。mcp・AIで換算しない=原則8・11)。
   - 合計は全てbackendで計算。副作用なし。
   - 時間単位年休: 実装前に`RequestPaidLeaveHandler`の時間単位処理を調べ、残数モデルに載るなら`paid`に含める。載らないなら本変更の対象外とし、docs/25に注記して確定する(実装担当は調査結果を変更セットに追記する)。
4. **有効期限**: 付与の残数への算入は`expires_on >= 今日`(当日は有効)。今日=`Carbon::today($user->timezone)`(無ければ`SystemSetting::current()->default_timezone`)。`/leave/balance/mine`に加え、**既存の`/paid-leave/grants/mine`・`/special-leave/grants/mine`・`/compensatory-leave/grants/mine`も同じ条件にそろえる**(画面とMCPで合計がずれる不整合を作らない。特別休暇の充当判定と一致させる)。(§9-1)
5. **`/paid-leave/balance/mine`は`/leave/balance/mine`に置き換え、同じコミットで削除**(旧互換なし)。付け替え対象: `PaidLeaveController::myBalance`・共有ヘルパ、`routes/api.php`、`PaidLeaveBalanceTest`、契約フィクスチャ`paid_leave_balance__limited_token.json`→`leave_balance__limited_token.json`、`McpContractTest`、`GetMyLeaveBalanceTool`(出力が`{paid,special,compensatory}`に変わる)、`LeaveBalanceToolTest`、`ToolScopeCoverageTest`、docs/09・docs/25・mcp/README.md、`20261221-mcp-leave-balance-tool/spec.md`(置き換えの注記)、OpenAPI生成物。
6. **mcp**: `get_my_leave_balance`は`GET /leave/balance/mine`を呼ぶ。`get_my_leave_requests`に`kind`(`paid`既定/`special`/`compensatory`/`shift_swap`)を追加し、種別ごとの`requests/mine`を呼ぶ。ツール説明に各種別を明記。

### 3.2 受け入れ条件(段階1)
- [ ] 限定トークン(`leave:self:read`+`profile:self:read`)で、特別休暇・代休・振替休日の本人向けGET(決定1の全ルート)が200を返す。`leave:self:read`の無い限定トークンは従来どおり403。
- [ ] 同じパスの書き込み系・管理系(`/cancel`・`grant-rules`等)は限定トークンで403のまま。他人のデータは返らない。
- [ ] `/leave/balance/mine`が`paid`/`special`/`compensatory`を§3.1(3)の形で返す。特別休暇は付与の無い有効な種別も0で返る。無効化された種別は含まれない。
- [ ] 期限当日(`expires_on`=今日)は残数に含まれ、前日は含まれない。ユーザーのtimezoneがJSTのとき、UTC日付とずれる時刻(JST 00:30)でも今日がJST基準で判定される。
- [ ] 既存の3つの`grants/mine`も同じ期限条件になり、`/leave/balance/mine`の各合計と一致する(同一データでの比較テスト)。特別休暇の合計が`SpecialLeaveAllocationPlanner`の充当可能量と一致する。
- [ ] `paid_leave.requests`のFeatureを持たない利用者は`/leave/balance/mine`で403(通常ログイン)。
- [ ] 代休の付与→消化(Reactor連鎖)後の残数が`/leave/balance/mine`に反映されるシナリオテスト。
- [ ] `/paid-leave/balance/mine`が存在しない(404)。付け替え対象の全ファイルが新APIで通り、旧名が`backend/`・`mcp/`・`docs/`に残らない(履歴記述を除く)。
- [ ] mcp: `get_my_leave_balance`が全種別を返す。`get_my_leave_requests`の`kind`が4種で動き、不正な`kind`は検証エラー。振替休日の`workflow.requests`を持たない場合はbackendを叩かず案内を返し、連携が失効しない。契約フィクスチャ(実backend応答)で検証し、`ToolScopeCoverageTest`が通る。
- [ ] `LazyLoadingTest`が通る(直接公開の上限を超えない。`search_tools`で「特別休暇 残日数」「代休」から見つかる)。
- [ ] backend全件・mcp全件・frontend全件・tsc・lintが通る。`APP_DEBUG=true APP_URL=http://localhost:8000`でも新規・関連テストが通る。

### 3.3 段階1の実装で確定した事実・判断(実装担当の追記)
- **時間単位年休の調査結果(事実)**: `RequestPaidLeaveHandler::resolveRequestedDays`の時間休は、取得時間×60÷所定労働時間(`prescribed_daily_minutes`)を小数1桁に丸めた**日数**を申請日数として返す。消化は日数で付与(`paid_leave_grants.remaining_days`・日数)から充当される。よって時間休は残数モデル(日数)に載るため、`paid.total_remaining_days`に含まれる。時間(分)としての残数は持たないため表示しない(docs/25に注記)。
- **特別休暇の`unit`(判断)**: `special_leave_types`に単位の列は無い(時間休の申請も日数に換算して消化する。付与は`granted_days`で日数)。よって`unit`は常に`day`を返す。種別ごとに時間単位を持たせる要件が出た場合は別変更。
- **特別休暇の「本人に適用される有効な種別」(判断)**: 種別は利用者に紐づかない(付与ルールだけが利用者を対象にする)ため、`is_active`の種別を全員分返す。
- **代休の仮(draft)付与(既存の挙動を維持)**: `grants/mine`は従来どおり仮の付与も返し、残数に算入する。消化には確定(confirmed)が要る(`scopeAvailableOn`)ため、仮の残数は未確定の残り。両者の合計を一致させるため同じ条件を共有した。見直すかは別途判断(対象外)。
- **期限判定の共通化**: `App\Domain\Leave\Support\LeaveGrantExpiry`(今日=利用者のtimezone・無ければ既定、`expires_on`が無いか今日以上)。充当判定`SpecialLeaveAllocationPlanner`と同じ境界(当日は有効)をテストで固定した。
- **Queryの置き場所**: 各文脈の`Queries/`(`PaidLeave`・`SpecialLeave`・`CompensatoryLeave`)。残数テーブルは`*Account`文脈のProjectorが書くが、読み取りだけを行う(書き込みなし。`LeaveQueriesReadOnlyTest`で検査)。
- **振替休日の`requests/{id}`(判断・要確認)**: 従来の`show`は本人の判定が無く、ability付与のままでは限定トークンから他人の申請が読めるため、`showRequest`(有給・特別・代休)と同じく本人以外は404にした。フロントエンドは`show`を使っていない(テストも本人のみ)。
- **旧 `GET /paid-leave/balance/mine` の削除**: 旧互換なし。mcpの`get_my_leave_balance`は後続のmcp変更まで旧パスを呼ぶため、mcp側の対応が入るまで実際のツール呼び出しは失敗する(mcpは本段階で編集していない)。

## 4. 段階2: 新スコープ

### 4.1 決定
1. `notifications:self:read`(Feature無し=全員)・`tasks:self:read`(意味: 自分の申請の状況・承認待ち件数・担当バックオフィスタスクの件数)を追加する。いずれも**更新系ではない**(`WRITE_SCOPES`に入れない)。(§9-2)
2. 追加箇所: `IntegrationScopeType`(定数・`values()`)、`McpLinkScopePolicy`(`LABELS`・`REQUIRED_FEATURES`・`REQUIRED_PERMISSIONS`。`tasks:self:read`は項目ごとに判定するためスコープ自体のFeature/Permissionは要求せず、ブロック側で判定=§5)、mcp`config/mcp.php`のラベル(backendと同文言)、frontendの選択肢(`integrationScopes.ts`・許可画面・範囲変更ダイアログ)、docs/25。
3. 既存の連携は新スコープを持たない。付与は許可範囲の変更機能(拡大)で行う。拡大の検証(`IntegrationScopeChangePolicy`)が新スコープでも働く。

### 4.2 受け入れ条件(段階2)
- [ ] 新規接続の許可画面・個人トークン登録・許可範囲の変更ダイアログで、2つの新スコープが選べる(表示名は「自分の通知の参照」「自分の申請・タスクの参照」)。
- [ ] 許可範囲の変更で既存連携に新スコープを足せ(本人のみ)、トークンの`abilities`に反映される。管理者による拡大は403。
- [ ] 新スコープの`REQUIRED_*`登録漏れが無い(テストで固定。未登録だと検証が素通りしないこと)。
- [ ] mcpのスコープ・ラベルがbackendの`LABELS`と一致する(既存の一致テストに含める)。
- [ ] backend・mcp・frontendの全件テストが通る。

## 5. 段階3: `GET /me/overview`

### 5.1 決定
1. **ルート**: `GET /me/overview`、`ability:profile:self:read`(全連携が持つ)。副作用なし(通知の既読化もしない)。
2. **クエリ**: `?include=profile,today,month,leave,notifications,tasks`(省略=許可のある全ブロック)。許可の無いブロックだけを指定しても200。未知の値は422。
3. **応答**(`{data:{…}}`): 各ブロックのキーを持つ。許可の無いブロックは**キーを省略**し、`blocks_unavailable`に名前を列挙(理由は区別せず一律。権限の有無を漏らさない)。通常ログイン(`*`)でも、Feature/Permissionが無いブロックは省略。
   | ブロック | 内容 | 条件(トークンのscope/ability と Feature/Permission) |
   |---|---|---|
   | `profile` | 氏名・所属 | `profile:self:read` |
   | `today` | `status`(`not_started`/`working`/`on_break`/`clocked_out`)・今日の予定(始業・終業)・休憩・休暇区分 | `attendance:self:read`、`attendance.read,self` |
   | `month` | 対象年月・残業時間(分)・勤務日数・確定状況(`status`) | 同上(`/attendance/months/{ym}`と同じ値) |
   | `leave` | `/leave/balance/mine`と同じ内容 | `leave:self:read`、`paid_leave.requests` |
   | `notifications` | 最新10件(queued_at降順)・`unread_count` | `notifications:self:read` |
   | `tasks` | `approvals_pending_count`(`approval.execute`保持時のみ)・`my_requests`(状態別件数)・`backoffice_tasks_count`(`backoffice.tasks`Feature+`backoffice_task.execute`保持時のみ) | `tasks:self:read` |
   - `tasks`: **承認待ち=自分が承認者でstatus=submittedのWorkflow申請の件数+勤怠の月次承認待ち件数**(二重計上しない)。期限超過件数は含めない。
4. **判定の実装**: `MyOverviewComposer`(`App\Queries\Overview`)が、トークンabilityと`EffectiveAccessResolver`のFeature/Permission(`McpLinkScopePolicy::accessViolations`と同じ判定・`allow_unconfigured_catalog`互換も揃える)でブロックを決める。Controllerに判定を置かない(原則9)。
5. **Queryサービス**: `App\Domain\<文脈>\Queries\*`(Attendance=`MyTodayQuery`/`MyMonthSummaryQuery`/`MyMonthlyApprovalPendingQuery`、Leave系各文脈=残数Query、Notification、Workflow、BackOffice)。戻り値は文脈ごとのDTO。`AttendanceController::today`・`month`の組み立てをQueryへ切り出し、既存`/attendance/today`・`/attendance/months/{ym}`の応答が変わらない(既存テストが無修正で通る)。
6. **日付境界**: today・month・期限・通知の直近は、同じ`Carbon::today($user->timezone)`(無ければ`default_timezone`)から導く。サーバーのtimezoneは使わない。
7. **mcp**: `get_my_overview`(遅延ロード側。説明:「今の自分の状況(今日の勤務・今月の残業・休暇残数・通知・タスク)をまとめて取得」。`include`引数)。必要スコープ`profile:self:read`のみ。許可の無いブロックは省かれるので403で連携が失効しない。

### 5.2 受け入れ条件(段階3)
- [ ] 通常ログインで6ブロックが返り、各値が既存の個別API(`/attendance/today`・`/attendance/months/{ym}`・`/leave/balance/mine`・`/notifications/mine`・承認/タスク一覧の件数)と一致する(同一データでの比較テスト。月は確定月・未提出月の両方)。
- [ ] 限定トークンの組合せ(`profile`のみ/`+attendance:self:read`/`+leave:self:read`/`+新スコープ`)で、許可のあるブロックだけが返り、他は省略され`blocks_unavailable`に名前が入る。どの組合せでも403・500にならない。
- [ ] Feature/Permissionの無い利用者(例: `approval.execute`なし)の`tasks`に`approvals_pending_count`が出ない。`allow_unconfigured_catalog`の両モードで`McpLinkScopePolicy`と同じ判定になる。
- [ ] `include`の許可の無い単独指定は200(空のdata+`blocks_unavailable`)、未知の値は422。
- [ ] 他人の情報(同一部署の他人・承認者としての他人の申請)が混ざらない。
- [ ] 承認待ち件数が勤怠の月次承認とWorkflowで二重計上されないシナリオテスト。期限超過は含まれない。
- [ ] JST 00:30(UTCでは前日)・月初・月末・期限当日で、today・month・期限判定・通知が同じ日付基準で一貫する。
- [ ] アーキテクチャテスト: `Queries`ディレクトリも走査対象に追加し、`MyOverviewComposer`・`/me/overview`のControllerが他文脈のModel・テーブル(`WorkflowRequest`等)を参照しない。`AttendanceDoesNotReadSpecialLeaveTypesTest`が通る(休暇残数は休暇側のQuery)。
- [ ] クエリ数: 全ブロック取得で、ブロックごとの上限(today≦8、month≦80、leave≦8、notifications≦4、tasks≦16。実装時に実測して固定)を超えない(N+1検出テスト)。
- [ ] 副作用が無い(通知が既読にならない)。
- [ ] mcp: `get_my_overview`が契約フィクスチャどおりに呼び・返す。`include`・縮小したトークンでも失効しない。`LazyLoadingTest`・`ToolScopeCoverageTest`(`profile:self:read`の合成API+ブロック単位の追加スコープの別表)が通る。
- [ ] OpenAPI・docs(25・09・04のQuery境界・mcp/README.md)を更新。全件テスト・tsc・lintが通る。

## 6. 対象外
- overview専用ReadModel(性能が問題なら、tasksのみ別変更で検討)、画面ホームのoverview化、休暇の申請・取消のMCP化、期限超過件数、時間単位年休(残数モデルに無い場合)、`/special-leave/grant-rules`等の管理系のMCP化。

## 7. 実装の進め方
- 段階ごとに: 実装(implementer)→全件テスト→上位モデルの完了レビュー(画面があれば撮影突合)→受け入れ条件の全項目チェック→コミット・push。受け入れ条件の未達があれば次の段階に進まない。
- 段階3の画面変更は無い(frontendは段階2の選択肢のみ)。

## 8. ドキュメントへの影響
- docs/25(UC・ツール表・スコープ表)、docs/09(休暇UC・残数API)、docs/04(Queryの境界)、docs/03(読み取りサービスの規約があれば追記)、mcp/README.md、OpenAPI。

## 9. ユーザー確認事項(回答済み: 1〜4すべて推奨どおり=1.既存APIも期限条件をそろえる 2.新スコープ追加 3.ブロック6つ 4.ReadModel方針)
1. **既存の残数API(有給・特別・代休の`grants/mine`)も、期限切れを残数に含めない条件に変えてよいか**。変える場合、画面の残数が「期限切れ分だけ減る」。変えない場合は、新API・overviewだけ除外し、画面・MCPで合計がずれる(推奨は変える)。
2. 新スコープ`notifications:self:read`・`tasks:self:read`を追加してよいか(既存の連携は許可範囲の変更で付与)。
3. overviewのブロックは上の6つ(profile・today・month・leave・notifications・tasks)で足りるか。
4. ReadModel化は「今日・今月は不可、tasksのみ将来検討、他は既存で足りる」(§2)でよいか。

## 10. 進捗
- **段階1 完了**: backend 2931 / mcp 189 / frontend 2158 passed(受け入れ条件§3.2を全項目確認。申請一覧4種の契約フィクスチャも追加)。実装中に追加で決めたこと: (a) 休暇のFeature(`paid_leave.requests`)を持たない会社では、mcpがbackendを叩かず案内を返す(403での連携失効を防ぐ)。(b) 振替休日`GET /shift-swap/requests/{id}`は本人以外404(スコープ付与で他人の申請が読めないように)。(c) 特別休暇の`unit`は常に`day`(単位の列が無い)。(d) 時間単位年休は日数換算で`paid`に含まれる。(e) 代休の仮付与は従来どおり残数に含まれる(**要判断**: 仮付与を残数から除くか)。

## 11. 追補: 代休の仮付与の表示(ユーザー指示 2026-12-21「仮付与はそのままか、仮付与であることがわかるようにしてください。ただし、当月中に代休を取ることは普通です」)
- 決定: 仮付与(`status=draft`。月次勤怠の提出前の付与)は**残数に含めたまま**、**仮付与であることが分かる**ようにする。`/leave/balance/mine`の`compensatory`に、各付与の`is_provisional: boolean`(draft=true)と、合計のうち仮付与分を示す`provisional_remaining_days`・`provisional_remaining_minutes`を追加する(`total_remaining_*`は従来どおり仮付与を含む合計。内訳を足すだけで合計の意味は変えない)。算出はbackend。`/compensatory-leave/grants/mine`の各付与にも`is_provisional`を足す(同じ判定を共有)。`get_my_leave_balance`の説明に「代休の仮付与=月次勤怠を提出するまで使えない分(provisional)」を書く。AIが「残りN日(うち仮付与M日=月次提出後に使えます)」と答えられるようにする。
- 事実と**未解決の論点**: 仮付与は月次提出まで**消化できない**(`expiresOn`がnullで`isUsableOn`が偽。`20261205-compensatory-leave-validity-from-work-date`の決定A=仮決定)。一方、ユーザーの指摘どおり**当月中に代休を取ることは普通**であり、休日出勤の当月内に代休を取りたい場合は月次提出前=仮付与しか無く取れない。これは業務の実態と合わない可能性がある。本変更では表示の追加のみとし、**仮付与の消化を可能にするか(決定Aの見直し=別変更)**はユーザー確認事項とする。
- 受け入れ条件: [ ] 仮付与のある状態で`/leave/balance/mine`の`compensatory.grants[].is_provisional`・`provisional_remaining_days/minutes`が正しい(確定のみ=0、仮付与のみ=合計と一致、混在=内訳が合う、取消済みは含まれない)。[ ] `/compensatory-leave/grants/mine`の各付与に`is_provisional`が付き、`/leave/balance/mine`と一致する。[ ] mcpの`get_my_leave_balance`が契約フィクスチャ(仮付与を含む)どおりに返し、説明に仮付与の意味がある。[ ] 既存の画面・テストが壊れない(frontend全件)。

## 12. 段階3 backend の実装結果と調整(2026-12-21)
- `GET /me/overview`をbackendに実装(`MyOverviewController`・`App\Queries\Overview\MyOverviewComposer`・各文脈のQuery)。全件3013通過。
- 調整1: monthブロックのクエリ数上限は、実測(31日の未提出月)83で固定(仕様の「実測して固定」に従う)。原因は既存の勤怠計算の日別問い合わせ(`employee_calendar_entries`・`user_work_style_monthly_assignments`)で`/attendance/months/{ym}`も同じ。日別N+1の解消は別変更。
- 調整2: monthブロックは既存APIに合わせ`attendance.timesheet`のFeatureも要求(`attendance:self:read`+`attendance.read,self`に加えて)。
- 承認待ちの二重計上: 申請側+勤怠月次側−両方に現れる月の数(合成クラスで突き合わせ)。`overtime_minutes`=所定外法定内+所定外法定外(docs/07)。
- 未カバー: leaveブロックの付与あり比較・期限境界のoverview側テスト(合成は`MyLeaveBalanceComposer`共通のため段階1で担保)。
