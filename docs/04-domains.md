# 4. 主要ドメイン

- Auth
- UserManagement(User、ExternalIdentity、FieldAuthority、GroupType、Group、Membership、
  MembershipChangeSet、外部HR取込。人物・利用主体と所属グループを管理する。
  docs/31-user-group-access-foundation.md)
- AccessControl(Feature、Role、Permission、Scope。利用機能と操作権限を分離して扱う。
  docs/31-user-group-access-foundation.md)
- Workflow
- BackOffice
- Attendance
- CompanyCalendar
- Shift
- PaidLeave
- Attachment
- Notification
- Audit
- Export
- Device(端末。共有Android打刻リーダー・個人端末・外部端末を共通のモデルで扱う。
  docs/23-usecases-devices.md)
- AuthenticationKey(認証キー。NFC・生体認証端末の外部ID・QR・FIDO等をユーザーに紐付ける。
  docs/24-usecases-authentication-keys.md)
- Integration(個人/組織のAPI・MCP連携。MCPサーバーはこのドメインのクライアントとして
  勤怠管理APIを呼び出す。docs/25-usecases-integrations-mcp.md)。OAuth2クライアントの信頼・ブロック・リフレッシュトークンの更新方式
  (`OAuthClient`集約。UC-I005)と、リダイレクトURL(完全一致)ごとの自動信頼ルール(`OAuthAutoTrustRule`集約。初回の登録のときだけ評価する初期設定)もこのドメインに置く
  (changeset 20261227-oauth-client-trust)。権限は既存の`oauth_client.trust`(表示名「自動信頼ルールとブロックの管理」。自動信頼ルールの登録・変更・削除とブロックだけに必要)を流用し、新しい権限は作らない。
  信頼・信頼解除・リフレッシュトークンの更新方式の変更はログイン済みの全ユーザーが行える(自分が関わるOAuth2クライアントに限る)。連携の許可する操作(スコープ)の変更は
  UC-I002・UC-I007(`ChangeIntegrationScopes`。拡大は本人のみ・管理者は縮小のみ)。信頼の依頼の申請(旧`subject_type=mcp_client`のワークフロー)は廃止した
  (完了済みの過去の申請の表示は残る)
- AttendanceImport(作業報告書等から月次勤怠下書きを作成する。docs/26-usecases-monthly-import.md)

## 休暇まわりの文脈の責務(変更セット `20261009-keep-leave-work-type-on-edit`)

休暇まわりは次の文脈に分け、各文脈は自分の集約・テーブルだけを書き込む。他の文脈へはイベントで伝え、
他の文脈の変化にはReactor(自文脈のCommandを発行)またはProjector(自文脈の読み取りビューを作る)で反応する
(docs/03-architecture.md 3.10)。

- **申請・承認**(Workflow): 誰が・何を・いつ申請し誰が承認するかの進行状況(`workflow_requests`)。業務固有の
  判断(残数・衝突・締め)は持たない。業務側(`subject_type`)を持つ申請も却下でき、業務側は差戻しと同じ結果になる(10章 UC-W003-2)。信頼の依頼(旧`subject_type=mcp_client`)は廃止した。完了済みの過去の申請の表示だけが残る。
- **休暇申請**(PaidLeaveRequest・SpecialLeave・CompensatoryLeave の申請部分): 休暇の申請状態
  (申請中・差戻し・承認済み・取消)。申請Handlerは他文脈の集約・テーブルを読み書きしない。
  ワークフローIDから申請への対応表(`leave_request_workflow_links`)を持つ。
- **残数・使用**(PaidLeaveAccount・SpecialLeaveAccount・CompensatoryLeaveAccount): 利用者単位の口座集約。
  付与の残数・消化記録(作成・確定・取消)・充当。承認時の残数不足は拒否せず、充当できた分だけ充当する。
- **勤怠**(Attendance): 勤怠日・日次計算、休暇の勤怠への反映(休暇ビュー`attendance_day_leaves`)、
  同じ日の休暇の衝突判定、締め判定。休暇だけの日は勤怠が`source=leave`で記録する。
  月次集計・給与連携・Excelは勤怠の文脈が持つ。
- **出勤率**(PaidLeaveSchedule・SpecialLeave): 出勤率の判定に使う出勤・休暇のビュー
  (`leave_attendance_rate_*`・`special_leave_attendance_rate_*`)を、勤怠と休暇申請のイベントから作る。

## 読み取りQuery(文脈の境界)(変更セット `20261221-my-overview-and-leave-coverage` 段階1)

- 文脈の読み取りは、その文脈の`Queries/`(`App\Domain\<文脈>\Queries\`)の読み取り専用クラスで行う。Controllerは
  Queryを呼んで応答の形に整えるだけで、判定・計算を置かない(原則9・11)。
- Queryは自文脈の集約・テーブル(休暇の残数は`paid_leave_grants`・`special_leave_grants`・`compensatory_leave_grants`・
  `special_leave_types`)だけを読み、他の文脈のテーブル・モデル(ワークフロー・勤怠・通知等)を読まない。
  書き込み・Command dispatch・イベントの追記をしない(テスト`LeaveQueriesReadOnlyTest`で検査)。
- 複数の文脈にまたがる合成は、Queryの外側の合成クラスで行う(休暇横断は`App\Queries\Leave\MyLeaveBalanceComposer`)。
  合成クラスは各文脈のQueryを呼ぶだけで、他の文脈のテーブルを直接読まない。
- 休暇の残数の期限判定(当日は有効・利用者のタイムゾーン基準)は`App\Domain\Leave\Support\LeaveGrantExpiry`の1か所に置き、
  有給・特別休暇・代休の一覧と残数の合計で共通に使う。

## 自分の情報の総合(overview)の合成(変更セット `20261221-my-overview-and-leave-coverage` 段階3)

- `GET /me/overview` は `App\Queries\Overview\MyOverviewComposer` が、各文脈の読み取りQueryを呼んで1つにまとめる。
  overview専用のReadModelは作らない(今日・今月は日付で値が変わるため、イベント無しの書き換えになる)。
- 各文脈のQueryは自文脈のテーブルだけを読み、他の文脈のモデル・テーブルを読まない(`MyOverviewDoesNotReadOtherContextsTest`で検査)。
  今日は`App\Domain\Attendance\Queries\MyTodayQuery`、月次は`MyMonthSummaryQuery`(提出以降はsnapshot、未提出は既存Calculator)、
  月次承認待ちは`MyMonthlyApprovalPendingQuery`、通知は`App\Domain\Notification\Queries\MyNotificationsQuery`(既読にしない)、
  申請は`App\Domain\Workflow\Queries\MyWorkflowRequestsQuery`、業務タスクは`App\Domain\BackOffice\Queries\MyBackOfficeTasksQuery`。
  休暇は既存の`App\Queries\Leave\MyLeaveBalanceComposer`を使う。
- 承認待ちは、申請(Workflow)と勤怠の月次承認を足す。月次の提出は同じ月の申請(`subject_type=attendance_month`)も作るため、
  その月は申請側の件数で1回だけ数える(二重計上の除外は合成クラスで行う)。
- 許可の判定(ブロック・項目)は合成クラスが行い、Controllerに置かない。判定は`McpLinkScopePolicy::accessViolations`と同じ
  (Feature・Permission。`allow_unconfigured_catalog`の互換モードも同じ)。
- 日付の基準は`LeaveGrantExpiry::today()`(利用者のタイムゾーン、無ければ既定)に統一する。

