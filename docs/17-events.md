# 17. 主要イベント

勤怠の日別配賦イベントとして `attendance_day.weekly_overtime_allocated` を記録する。このイベントは
週40時間超を対象日の所定内・所定外法定外労働へ移した絶対値を保持する。

`stored_events.event_type` に記録するイベント種別の一覧。新しいイベントを追加する際は
[add-domain-event スキル](../.claude/skills/add-domain-event/SKILL.md) を参照する。

イベントには秘密(パスワード・トークンの値・秘密鍵・APIキー・確認コード等)を入れない。例外は許可リストに理由つきで
載せたものだけ(認証キーの`keyHash`・備品の`qrToken`など)。詳細は [docs/03-architecture.md](./03-architecture.md) 3.12。

## User

- `user.logged_in`
- `user.created_manually` (管理者による手動作成。`attributes.timezone`に、記録時に解決したタイムゾーン(作成時の既定値)を入れる)
- `user.synced_from_ms365` (payloadの`externalTenantId`: 記録時のシステム設定のEntra テナントID。null可。`timezone`: 記録時に解決したタイムゾーン
  (新規作成にならない場合も入れる。Projectorは行を作るときだけ使う)。論点19 決定9)
- `user.onboarded_as_admin` (初回オンボーディング(UC-000)での管理者作成。payloadの
  `auth_method`が`sso`(実際のEntra IDログイン結果で作成、ExternalIdentityリンク済み)か
  `local`(ローカルパスワードで作成)かを区別する。`externalTenantId`は`sso`のときの記録時のEntra テナントID。
  null可。`timezone`は記録時に解決したタイムゾーン。論点19 決定9)
- `user.created_from_sso_login` (UC-001 Microsoft SSOログインで、既存ユーザーに一致しない初回ログインの社員ユーザー作成。
  payloadの`externalTenantId`は記録時のEntra テナントID。null可。`timezone`は記録時に解決したタイムゾーン。論点19 決定9)
- `user.hire_date_set` (UC-P002 有給を自動付与する: 継続勤務期間の基準日を設定する)
- `user.paid_leave_auto_grant_enabled_set` (有給の自動付与をユーザーごとに有効/無効化する。
  docs/changesets/20260904-paid-leave-auto-grant-per-user-toggle/spec.md参照)
- `user.special_leave_auto_grant_enabled_set` (特別休暇の自動付与をユーザーごとに有効/無効化する。
  同上)
- `user.termination_date_set` (退社日を設定または解除する)
- `user.sso_account_linked` (UC-004 ローカルパスワードユーザーが任意のタイミングで
  Microsoft 365アカウントを紐づける。payloadの`externalTenantId`は記録時のEntra テナントID。null可。論点19 決定9)
- 利用者の作成系の5種類(`user.created_manually`・`user.onboarded_as_admin`・`user.created_from_sso_login`・`user.synced_from_ms365`・
  `external_hr.import_applied`(`is_new`が true の行の`rows[i].timezone`))は、記録時に解決したタイムゾーンをイベントに持つ。Projectorは
  システム設定を読まず、行を作るときにタイムゾーンが無ければ例外にする(未補正のイベント)。`externalTenantId`は、イベントの値をそのまま使い
  (null なら null)、再生時の設定値には切り替えない。旧イベントのキーはリリース移行(docs/27 3.15。完了済み・実装は削除済み)で補った
  (変更セット`20261124-user-projection-settings-at-replay`)。
- `external_identity.linked`
- `external_identity.unlinked`
- `user.field_authority_changed`
- `group.created` / `group.updated` / `group.inactivated`
  (`group.created`のpayloadの最後に任意項目`initialRoleId`(int|null、既定null。旧形式は欠落時null)を持つ。AccessControl文脈のReactorが、あれば全社・配下を含まない・期間なしの`role_assignment.created`を記録させる。Projectorは割当を作らない)
- `group_type.created` / `group_type.updated` / `group_type.inactivated`
  (`group_type.created`のpayloadに`isSystem`(bool、既定false。旧形式は欠落時false)を持ち、`group_types.is_system`へ反映する)
- `membership.added` / `membership.removed` / `membership.primary_changed`
- `membership_change_set.created` / `membership_change_set.scheduled` /
  `membership_change_set.applied` / `membership_change_set.failed` /
  `membership_change_set.cancelled`
- `feature.assigned_to_group` / `feature.removed_from_group`
- `user.feature_suspended` / `user.feature_suspension_removed`
- `role.created` / `role.updated` / `role.inactivated`
  (`role.created`のpayloadに`isSystem`(bool、既定false。旧形式は欠落時false)を持ち、`roles.is_system`へ反映する)
- `role.permissions_changed`
- `role.features_changed`(Role→Feature自動適用のFeatureマスタ変更。AccessControl文脈のReactorがこのイベントを受け、そのRoleを保持する
  全グループへ`SyncGroupFeatures`を発行し、`feature.assigned_to_group`・`feature.removed_from_group`を差分だけ記録する)
- `role_assignment.created` / `role_assignment.updated` / `role_assignment.removed`
  (`subject_type='group'`の場合、AccessControl文脈のReactorが対象グループへ`SyncGroupFeatures`を発行し、
  Feature割当を差分同期する。更新・削除のイベントには付与先が無いので、割当の行から引く)
- 注記: 上記のうち`group.created`・`group.updated`・`group_type.created`・`group_type.updated`・`role.created`・
  `role.updated`・`role.permissions_changed`・`role.features_changed`・`role_assignment.created`・
  `feature.assigned_to_group`・`feature.removed_from_group`・`membership.added`・`external_identity.linked`・
  `user.field_authority_changed`の`actorUserId`はnull可。シーダー・イベントを経ずに作られたデータの補完(作り直し)が
  操作者nullで記録する(docs/changesets/20261009-keep-leave-work-type-on-edit/spec.md 論点19)。HTTP経由の操作は従来どおり認証ユーザー。
- 注記: 照合による補完(作り直し。論点19 決定1)が差を埋めるために操作者nullで記録するため、`external_identity.unlinked`・
  `membership.removed`・`role_assignment.updated`・`role_assignment.removed`の`actorUserId`、`company_calendar_year.published`の
  `publishedByUserId`、`.unpublished`の`unpublishedByUserId`、`.archived`の`archivedByUserId`もnull可。
  `user.migrated_from_legacy`のattributesは、fillableに無い`paid_leave_auto_grant_enabled`・`special_leave_auto_grant_enabled`と
  `created_at`(新規作成時のみ。無ければイベントの発生日時)も反映する。
- `system_settings.updated` (システム設定の直接更新と同一トランザクションで記録する監査イベント)

## Workflow (汎用申請)

- `request_type.created` → `RequestTypeCreated`(code・name・description・formSchema・requiresAttachment・attachmentMaxSizeKb・attachmentAllowedExtensions・eligibleRoleCodes・requiresBackofficeTask・backofficeTaskType・backofficeDepartment・allowedStatusTransitions・isActive の全項目。`export_amount_field`は持たない)。集約IDは`uuid5(NAMESPACE_URL, 'request-type:'.code)`(Handlerが`RequestTypeIds::uuid(code)`で決める)。同じ`code`の再作成は`DomainRuleException`(API 422)。
- `request_type.updated` → `RequestTypeUpdated`(同じ全項目。省略された項目は集約の現在値を書く。差分にしない。無効化・有効化は`isActive`の更新)。`code`は変更できない(変更は拒否される)。`RequestTypeProjector`が`request_types`を作る。
- `workflow_request.drafted` (`requestTypeId`は申請種別のUUID文字列(`uuid5(code)`)。過去のイベントの整数はUUIDに書き換え済み(運用コマンド`events:migrate-request-types`。実行済みのため廃止。docs/27 3.17)。任意項目`resubmissionOf`: 「申請し直す」で作った新しい申請の元(差戻しされたワークフローID)。
  既定null。差戻しは最終の結果で同じワークフローは提出し直せないため、再申請は新しいワークフローになる。
  過去の「差戻し→同じワークフローで`workflow_request.submitted`」の並びは旧イベントとして読み続ける。10章 UC-W004)
  任意項目`backofficeTaskSettings`(既定null): 申請種別マスタを持つ申請の、バックオフィスの設定の**申請時点**の値
  (keys: `requiresTask`・`taskType`・`assignedDepartment`・`requestTypeName`・`allowedStatusTransitions`)。起票の入口
  (`DraftWorkflowRequestHandler`)がマスタの値を入れる。承認でタスクを作る・遷移を判定するときは、この値(表`backoffice_workflow_task_settings`)を使う(11章)。
  旧いイベントには無かった。リリース移行(完了済み・実装は削除済み)で、移行の時点のマスタの値を足した(docs/27 3.13)。
  履歴の表示(`workflow_request_history_entries`)は起票者と時刻だけを使うため、この項目で変わらない。
- `workflow_request.submitted` (`approverUserId`は null 可。承認不要の提出は承認者なしで記録する。旧イベントは値を持つ)
- `workflow_request.approved`
- `workflow_request.returned`
- `workflow_request.cancelled`
- `workflow_request.rejected` (最終の結果。取消・同じIDでの提出は不可。再申請は新しい申請。`RejectWorkflowRequest`/
  `WorkflowRequestRejected`。全申請種別で共通。業務側を持つ申請も却下でき、業務側は差戻しと同じ結果になる
  (新しい業務イベントは作らない。変更セット `20261224-rejection-final-state`。docs/10 UC-W003-2))


## BackOffice

- `backoffice_task.created`
- `backoffice_task.assigned`: 担当者が設定された(初回の割当・担当者の変更とも)。`assignedUserId`・`assignedByUserId`・
  `previousAssignedUserId`(直前の担当者。初回はnull)。**ステータスは持たない**(変更セット`20261122-backoffice-task-reassign`。
  それ以前の記録は、割当と同時の確認中への変化を`status_changed`として分けて記録し直した)
- `backoffice_task.status_changed`: ステータスが変わった(`previousStatus`・`newStatus`・`changedByUserId`・`comment`)。
  未着手のタスクへの割当で確認中に進む場合も、割当とは別にこのイベントを記録する
- `backoffice_task.completed`

## CompanyCalendar / Shift

- `company_calendar.created` (会社カレンダー本体の作成)
- `company_calendar.default_changed` (デフォルトカレンダーの切り替え。既存デフォルトの自動解除を
  含む。`changedByUserId`はnull可: イベントの作り直しでマイグレーション由来の既定を補ったもの)
- `company_calendar.fiscal_year_settings_changed` (本体の`fiscal_year_start_month`/
  `fiscal_year_start_day`の変更。既に生成済みの`company_calendar_years`の`starts_on`/
  `ends_on`には影響せず、以後生成される年度にのみ反映される)
- `company_calendar_year.created` (カレンダー年度の作成。下書き)
- `company_calendar_year.batch_generated` (定期バッチ〔UC-C014〕によるカレンダー年度の生成。
  `company_calendar_year.created`と同時に発生し、バッチ起因であることをUC-C011の即時生成と
  区別するための印として記録する)
- `company_calendar_year.duplicated` (既存年度から翌年度への複製)
- `company_calendar.published` (カレンダー年度の公開。旧: 年度と本体が未分離だった頃の名残の
  イベント名だが互換のため維持する)
- `company_calendar_year.unpublished` (公開済み年度を下書きに戻す。締め済み月が無い場合のみ)
- `company_calendar_year.archived` (カレンダー年度の廃止)
- `company_calendar_day.updated` (会社カレンダー日の`schedule_state`個別編集)
- `company_calendar_day.reverted` (会社カレンダー日の個別編集の取消)
- `holiday_calendar_source.registered` (祝日iCalendarソースの登録)
- `holiday_calendar_source.synced` (祝日iCalendar同期の実行。追加/更新/削除件数を含む。`dayChanges`の各要素は
  `company_calendar_day_id`(日の自動採番id。再生で変わり得る)に加え、日を再生でも特定できるよう
  `companyCalendarYearId`(日の年のid)と`date`(`Y-m-d`)を持つ。Projectorは両方があれば「年のid+日付」で日を引き、
  無い旧形式の要素は`company_calendar_day_id`で引く。`synced_at`・`last_synced_at`・出典の`applied_at`はイベントの発生日時)
- `holiday_calendar_source.sync_reverted` (同期実行1回分の取消。`dayReverts`の各要素も`companyCalendarYearId`・`date`を持ち、同じ規則で日を引く)
- `holiday_calendar_source.disabled` (祝日iCalendarソースの無効化)
- `calendar_bulk_operation.applied` (複数従業員予定の一括操作の確定適用。
  `operation_type`〔`calendar_apply`/`rotation_generate`/`bulk_edit`〕を含む)
- `calendar_bulk_operation.reverted` (一括操作の取消。除外件数を含む。
  `revertedTargetIds`・`excludedTargetIds`は、決定的ID〔操作ID+適用イベントの`targets`内の
  0始まりの位置のUUIDv5。`CalendarBulkOperationProjector::TARGET_ID_NAMESPACE`〕を指し、
  ReadModelを作り直しても変わらない。過去分はリリース移行(完了済み・実装は削除済み。docs/27 3.15)で書き換えた。変更セット`20261123-rebuild-drift-fixes`)
- `work_style.created`
- `work_style.default_changed` (会社のデフォルト働き方の切り替え。既存デフォルトの解除も
  同一イベントの`previous_default_work_style_id`に記録する。初回オンボーディングで
  「通常勤務」を作成した際にも`previous_default_work_style_id=null`で発生する)
- `work_style.updated` (勤務形態の設定内容の変更。初回オンボーディングで作成された
  標準の勤務形態(is_system_generated=true)も対象。code・is_default・is_system_generatedは
  このイベントでは変更しない)
- `employee_calendar_entry.assigned` (UC-C003のカレンダー基準一括生成、UC-C004のシフトパターン
  日別割当、UC-C008のローテーションからの一括生成、振替休日の承認による勤務予定の入れ替えのいずれからも発生する。
  任意項目`shiftSwapRequestId`は振替休日の入れ替えのときだけ振替休日申請のIDを持つ(それ以外と旧イベントはnull)。
  集約は適用済みの申請IDを保持し、同じ申請IDの再適用は何も記録しない(入れ替えの冪等性)。
  `SpecialLeaveAttendanceRateProjector`・`AbstractLeaveAttendanceRateProjector`が購読する)
- 振替休日申請(`shift_swap.requested`・`request_approved`・`request_returned`・`request_cancelled`)の購読: 勤怠文脈の
  `AttendanceShiftSwapRequestProjector`(勤怠の振替休日ビューを作る)が4つとも、`EmployeeScheduleOnShiftSwapRequestApprovedReactor`が
  `request_approved`だけを受けて`SwapEmployeeSchedule`を発行し、勤務予定を入れ替える(`employee_calendar_entry.assigned`を2件
  (振替先日の行が未展開なら作成のための1件を加えて)記録する。締め済み・勤務実績あり・働き方を特定できない場合は422で承認ごと取り消す)
- `employee_calendar_entry.plan_changed` (1か月単位変形労働時間制の所定労働時間の事後編集)
- `employee_calendar_entry.published` (UC-C004 手順6: 3交代制シフト表を公開する)
- `employee_calendar_entry.unpublished` (UC-C013: 従業員予定の公開を取り消して下書きに戻す。対象日に
  勤務実績が無い場合のみ)
- `employee_calendar_entry.overridden` (UC-C013: 従業員予定を会社カレンダー・ローテーション等の自動
  生成結果から個別に上書きする。休日出勤〔`HOLIDAY_WORK`〕・振替休日〔`SUBSTITUTE_HOLIDAY`〕
  の登録も同イベントの`entry_type`で区別する)
- `shift_pattern.created`
- `shift_pattern.updated`
- `rotation_pattern.created` (UC-C008: 交代制勤務のローテーションパターンを登録する)
- `employee_rotation.assigned` (UC-C008: 社員のローテーション開始基準(パターン・開始日・
  開始位置)を設定する。既存の基準を上書きした場合も同じイベントで発生する)
- `user_work_style_monthly_assignment.assigned` (ユーザーの月次働き方割当。過去月を壊さず
  対象の年月だけを追加・更新する)
- `user_work_style_monthly_assignment.removed` (指示書13章: 個別指定を取り消し「会社の
  デフォルトを使用」に戻す。対象年月が今月より前の場合は取り消せない)

## Attendance

- `attendance_day.break_auto_inserted` (1日分の勤務が矛盾なく組み立てられた際、働き方の
  auto_break_enabledが有効かつその日に休憩が1件も記録されていない場合に、標準休憩
  (default_break_start_time〜default_break_end_time)を自動でattendance_breaksへ
  補完する。実際に打刻・編集された休憩を上書きすることはない。WEB・端末のどちらの
  経路でも`AttendanceDayPunchSyncer`が同じ規則で発生させる)
- `attendance_day.created` (UC-A016 出勤日を新規作成する)
- `attendance_day.edited`
- `attendance_day.deleted` (UC-A015 日次勤怠を削除する)
- `attendance_day.calculated`
- `attendance_day.daily_calculation_adjusted` (日次登録後、区分ごとの時間を手動で補正する。
  実績が再編集され`attendance_day.calculated`が再発生すると解除される)
- `attendance.legal_holiday_designated` (UC-C007 法定休日「決めない方式」の週の法定休日を指定する)
- `attendance.submission_reminder_excluded` (管理者が特定の社員×年月を勤怠未提出督促
  (WarnUnsubmittedAttendanceHandler)の対象から個別に除外する。誤ってその月を提出対象に
  してしまった場合等の例外的対応で、usage_start_date/hire_dateによる除外条件とは別の
  汎用的な除外リストとして持つ)
- `attendance_punch.recorded` (payloadに`isTimeSpecified`(?bool。既定null。時刻指定の区別。
  入口ごとの値は docs/07 UC-A012。過去イベントの`null`は旧データで判別できないこと。変更セット
  20261224-punch-time-specified。過去の`recorded`は(運用コマンド`attendance:backfill-punch-time-specified`。実行済みのため廃止)
  `device:*`・`system`・`integration*`を`false`に作り直す。`source=web`は`punchedAt`の秒以下が全て0なら`true`、
  0でなければ`false`に作り直す)を追加。
  旧移行で、訂正の打刻に同じ内容の記録が重複して付いたもの(変更セット20261226-punch-duplicate-recorded-event)は、
  同じ運用コマンドで`stored_events`から取り除く(記録イベントを削除するのはこの補正だけ。通常の経路では削除しない)。
  payloadに`deviceId`/`authenticationKeyId`/`actorUserId`/
  `integrationId`/`isOffline`/`idempotencyKey`/`requestId`を追加。docs/23〜docs/25の端末・
  認証キー・アプリ連携経由の打刻に対応するための追記であり、イベント種別自体は増やさない。
  これらのフィールドを持たない過去のイベントはnull相当として扱う。ただし`isOffline`は既定値を持たず、
  欠けた過去イベントは復元できないため`EventRestorabilityChecker`で報告される(要確認。変更セット
  20261220-input-source-display 参照))。`source`は`web`・`integration:<client_type>`・`device:<device_type>`の
  いずれか(リクエストの申告値は使わない)
- `attendance_punch.corrected` (UC-A013 打刻ログを訂正する。payloadの`reason`は任意(nullable)。payloadに`integrationId`・`isTimeSpecified`(?bool。
  訂正後の行は常に`true`。過去の訂正も運用コマンドで`true`に作り直した)を含む。
  訂正後の行の`source`・`integrationId`は、訂正した操作の入力元(`PunchInputSource`)で決める。
  元の打刻の入力元は引き継がない(変更セット 20261224-punch-time-specified 決定10。過去の訂正の行は変更しない))
- `attendance_punch.deleted` (UC-A014 打刻ログを削除する。payloadの`reason`は任意(nullable)。利用者が理由を言った場合のみ入れる)
- `attendance_day.synced_from_punches`
- `attendance_day.live_status_synced` (打刻ログがまだ矛盾なく1日分の勤務として組み立て
  られない間(出勤のみ・休憩開始のみ等)に、最新の打刻から`attendance_days.status`のみを
  反映する。WEB画面・端末のどちらの打刻でも発生しうる。既に退勤済みの日には発生しない)
- `attendance_month.submitted` (`approverUserId`は null 可。承認不要の提出は承認者なしで記録する。旧イベントは値を持つ)
- `attendance_month.shared` (提出時に対象月の日次勤怠一式を承認者へ開示する。payloadは`sharedWithUserId`(承認不要の提出は null。共有の記録は作らない)・`sharedByUserId`・
  `autoApproved`。`autoApproved`は承認不要設定(`attendance_requires_approval=false`)による自動承認の提出かを表し、
  Workflow側の`SubmitWorkflowRequestOnAttendanceMonthSharedReactor`が承認権限の判定を省く根拠に使う。
  過去のイベントには無いため既定値`false`で読む。変更セット`20261205-approval-not-required-submit-fix`)
- `attendance_month.approved`
- `attendance_month.returned`
- `attendance_month.closed`
- `attendance.month_reopened` (救済コマンド: 管理者専用。締め済みの月次勤怠の締めを取り消し、
  承認済み状態に戻す。docs/07-usecases-attendance.md UC-A017)
- `attendance.month_confirmation_reverted` (承認済みの月次勤怠の確定を取り消し、未提出状態に戻す。
  「勤怠確定取消依頼」の承認で即時に記録される場合は`workflow_request_id`に申請IDが入り、
  確定取消の権限を持つ担当者が直接戻した場合はnullになる。payloadは実行者ID・理由・`workflow_request_id`。
  docs/07-usecases-attendance.md UC-A018)

### 休暇に伴う勤怠の記録(休暇まわりの連携)

休暇の反映・解除は勤怠文脈が自分のCommandで行い、勤怠日・日次計算を通常のイベントとして記録する
(変更セット`20261009-keep-leave-work-type-on-edit`の論点3・15)。休暇の値は`work_type`へ書き込まない。
休暇の有無は休暇ビュー(`attendance_day_leaves`)から判定する。

- `attendance_day.created` (`source=leave`): 休暇だけの日に、勤怠日が無い場合に勤怠が記録する
  (status=not_started、実績なし)。`createdByUserId`は連鎖の起点の操作者(休暇の申請者・承認者・取消者。
  システム処理で操作者がいない場合は申請者)。打刻・日次編集で通常どおり上書きでき、
  打刻の取り込みで`source=punch`に変わる。
- `attendance_day.calculated`: 休暇の申請・承認・差戻し・取消のたびに日次計算を記録する。
  代休口座の同期のため、利用者・勤務日・日区分・実労働分を末尾に持つ(計算イベントの項目追加)。
- `attendance_day.deleted`: 休暇の差戻し・取消で、`source=leave`の日に実績(出退勤・休憩・不就労区間・
  作業内容・勤務形態区分・備考)・手動調整・週40時間配賦のいずれも無い場合に記録する(論点15)。
  `deletedByUserId`は連鎖の起点の操作者。これ以外は日次計算をやり直す(`attendance_day.calculated`)。

## Device (docs/23-usecases-devices.md)

- `device.registered` (共有端末の登録、または個人端末の本人登録)
- `device.paired` (ペアリングコード/QRコードによる端末鍵確立の完了)
- `device.pairing_reissued` (ペアリング済み(active)端末に対する再ペアリング用claim tokenの
  再発行。Androidアプリの削除等で端末が打刻できなくなった場合の復旧手段。端末は一旦
  `pending_pairing`に戻り、再ペアリング完了で`device.paired`が改めて記録される)
- `device.disabled` (管理者・本人による一時停止)
- `device.enabled` (停止(disabled)中の端末を`pending_pairing`に戻し、UC-D002のペアリングを
  やり直せるようにする。失効(revoked)端末には使えない)
- `device.revoked` (紛失・盗難等による失効。再度使うには新規登録が必要)
- `device.deleted` (停止・失効済み端末の一覧からの論理削除。監査証跡は`stored_events`に残る)
- `device.role_assigned` (端末役割(`device_roles`)の追加・変更)
- `device.scope_granted` (外部端末へのAPIスコープ(`device_scopes`)付与)
- `device.settings_updated` (設置場所・自動反映する勤務形態区分など端末設定の変更)
- `device_admin_session.started` (UC-D006: 管理者ICカードをかざす、またはブートストラップ
  経路により端末が管理者モードになった)
  ブートストラップ経路で認証キーを同時に登録するときは、任意の項目`registered_key_type`・`registered_key_display_name`・
  `registered_key_hash`(ハッシュのみ。生の値は入れない)と、`authentication_key_id`(入口が作る認証キーのID)を持つ。
  認証キーの文脈のReactorがこれを受けて`authentication_key.issued`を同じIDで記録する(冪等。旧イベントは項目なし)。
- `device_admin_session.ended` (UC-D006: 管理者モードの明示的な終了、または新しいセッション
  による置き換え)

## AuthenticationKey (docs/24-usecases-authentication-keys.md)

- `authentication_key.issued` (本人または管理者代理による認証キー登録。`key_hash`の発行を含む)
- `authentication_key.disabled` (紛失・退職・交換時の無効化。`disabledByUserId`・`disabledAt`)
- `authentication_key.enabled` (無効化したキーの有効化。`enabledByUserId`・`enabledAt`。同じ値の有効な行が他にあれば拒否する)
- `authentication_key.deleted` (認証キーの削除。論理削除で`deleted_at`を設定する。`deletedByUserId`・`deletedAt`)

## Integration (docs/25-usecases-integrations-mcp.md)

- `application_integration.registered` (個人または組織のAPI/MCP連携登録。スコープは登録時に
  選択するため、`scope_granted`という別イベントは持たず`registered`のpayloadに含める)
  - `operationRoute`(nullable。操作経路。AIクライアントの承認ページ経由のMCP連携(UC-I004。`client_type=mcp_client`)は`mcp`、
    手動登録はnull。以前のイベントにはこの項目が無くnullとして扱う)。承認ページからの入口は`AuthorizeMcpLink`を1回dispatchし、
    このイベントが1回だけ記録される(新しいイベントは作らない。ワンタイムコードは`mcp_link_codes`。docs/16)
  - `clientId`・`preRegistered`・`claimScopes`(nullable。MCP連携の署名のclient_id・verified(事前登録のクライアント=DCRでないか。旧称`isClientVerified`)・要求範囲。個人トークンはnull。
    docs/changesets/20261220-integration-scope-edit 決定8)
  - `redirectUris`(nullable。MCP連携の署名のリダイレクトURL。個人トークンはnull)。`clientId`・`preRegistered`・`redirectUris`は、OAuth2クライアントの初回の記録で自動信頼ルールを評価する入力(同期Reactor `RecordOAuthClientOnIntegrationRegistered`が読む。信頼の判定には使わない)
  - 旧イベントの`isClientVerified`は`preRegistered`へ作り直した(移行。実行済みのため移行コマンドは廃止。docs/27 10.1。changeset 20261227-oauth-client-trust)
- `application_integration.scopes_changed` (連携の許可する操作(スコープ)の変更。`previousScopes`・`scopes`(変更後の全体)・
  `changedByUserId`(本人または管理者)・`operationRoute`(nullable)。差分が無ければ記録しない。トークンの`abilities`を同じトランザクションで更新する。
  docs/25 UC-I002・UC-I007)
- `application_integration.token_reissued` (アクセストークンの再発行)
- `application_integration.revoked` (連携の停止。`revokedByUserId`(操作者)と`reason`(nullable。停止の理由。
  `IntegrationRevocationReason`の許可値: `user`(本人)・`admin`(管理者)・`account_inactive`(利用者の退職・無効化。Reactor
  `RevokeIntegrationsOnAccountDeactivatedReactor`。導入前の退職者の連携を停止した運用コマンド`integrations:revoke-for-inactive-accounts`は実行済みのため廃止)・`mcp_token_revoked`
  (mcpが連携を失効したことの通知)・`replaced`(再接続で旧連携を置き換え)・`unlinked`(期限切れまで交換されなかった)・
  `revoke_all`(運用コマンド`integrations:revoke-all-mcp`)・`client_deleted`(OAuth2クライアントの削除。`oauth_client.deleted`のReactor。
  変更セット 20261224-admin-oauth-client-management 決定6・R4)。以前のイベントにはこの項目が無くnullとして扱う。
  既に停止済みの連携は記録しない(冪等)。changesets/20261223-integration-revocation-sync 決定6)。
  画面では「削除」と呼ぶ(内部名は失効のまま。docs/25 UC-I003の対応表。changeset 20261224-integration-disable-enable-delete 決定1)。
  `disabled`(無効化中)の連携にも効く。
- `application_integration.disabled` (連携の無効化。`disabledByUserId`(本人)と`disabledAt`(`Y-m-d H:i:s`)。トークンは残し、
  無効な間は連携トークンでの呼び出しを403`integration_disabled`で拒否する。既に無効なら記録しない(冪等)。削除済みへの無効化は拒否。
  changeset 20261224-integration-disable-enable-delete 決定3)
- `application_integration.enabled` (連携の有効化(無効化の取り消し)。`enabledByUserId`と`enabledAt`。同じトークンで再び使える。
  既に有効なら記録しない(冪等)。削除済みへの有効化は拒否。changeset 20261224-integration-disable-enable-delete 決定3)

### OAuth2クライアントの信頼・ブロック(UC-I005。docs/25 UC-I005、changeset 20261227-oauth-client-trust)

集約はOAuth2クライアントの`client_id`単位(`OAuthClientAggregate`)。同じ状態への変更(信頼済みへの信頼・通常へのブロック解除・同じリフレッシュトークンの更新方式)は記録しない(冪等)。
`trustBasis`(信頼の根拠)は`rule`(自動信頼ルール)・`pre_registered`(事前登録のクライアント)・`admin_registered`(管理者の登録)・`manual`(利用者・管理者が信頼した)・`migrated`(移行)・`none`(信頼していない)。
- `oauth_client.recorded` (backendがDCRのクライアントを初めて知った事実と初期状態。最初のMCP連携の許可のとき、同期Reactor `RecordOAuthClientOnIntegrationRegistered`が`RecordOAuthClient`を発行して記録する。未記録のときだけ。冪等)
  - `clientId`・`clientName`・`redirectUris`(配列)・`trusted`・`trustBasis`・`ruleIds`(評価に使った自動信頼ルールのID)・`ruleSnapshots`(ルールのURL・名前の写し。ルール削除後も根拠を出せる)・`refreshTokenPolicy`(`rotate`・`reuse`)
- `oauth_client.registered` (管理者がOAuth2クライアント(公開・機密)を登録した。mcpが発番した`client_id`が集約のキー。変更セット 20261224-admin-oauth-client-management。旧`mcp_client.registered`を改名)
  - `clientId`・`clientName`・`redirectUris`(配列)・`isConfidential`・`trusted`(登録と同時に信頼済みにするか。旧`certify`。basis=`admin_registered`)・`refreshTokenPolicy`
  - `registeredByUserId`・`registeredByUserName`・`registeredAt`(`Y-m-d H:i:s`)
  - クライアントシークレットは含めない(登録の応答にだけ返す。再表示不可)
- `oauth_client.trusted` / `oauth_client.untrusted` (OAuth2クライアントを信頼した/信頼を解除した。ログイン済みの全ユーザー。未記録なら先に`recorded`を作る=記録と信頼を1回で)
  - `clientId`・`trustBasis`(変更後の根拠。`manual`・`migrated`)・`changedByUserId`・`changedByUserName`
- `oauth_client.blocked` / `oauth_client.unblocked` (ブロック・ブロック解除。管理者のみ(`oauth_client.trust`)。信頼とは別の状態で、連携の無効化・クライアントの削除とも別)
  - `clientId`・`changedByUserId`・`changedByUserName`・`note`(nullable)
- `oauth_client.refresh_policy_changed` (リフレッシュトークンの更新方式の変更。ログイン済みの全ユーザー。同じ値なら記録しない)
  - `clientId`・`previousRefreshTokenPolicy`・`refreshTokenPolicy`・`changedByUserId`・`changedByUserName`
- `oauth_client.updated` (OAuth2クライアントの名前・リダイレクトURLを変えた。管理者。DCR由来は変えられない(422)。旧`mcp_client.updated`を改名)
  - `clientId`・`clientName`・`redirectUris`・`updatedByUserId`
- `oauth_client.deleted` (OAuth2クライアントを削除した。mcp側のトークン・クライアントは削除済み。同じ連鎖で、そのclient_idの有効・無効化中の連携を`client_deleted`で削除する(同期Reactor `RevokeIntegrationsOnOAuthClientDeletedReactor`)。削除の2回目は記録しない。旧`mcp_client.deleted`を改名)
  - `clientId`・`clientName`(分かっている最後の名前。不明なら空文字)・`deletedByUserId`

### 自動信頼ルール(UC-I005。changeset 20261227-oauth-client-trust)

集約は正規化したリダイレクトURLのキー(`OAuthRedirectUrl`。UUIDv5。1URL=1ルール)単位(`OAuthAutoTrustRuleAggregate`)。
ルールは、OAuth2クライアントが初めて記録されたときだけ評価する(`AutoTrustRulePolicy::initialStateFor`)。ルールの登録・変更・削除は、すでに記録されたクライアントに影響しない。
- `oauth_auto_trust_rule.registered` (ルールを登録した。管理者の登録、または新しいリダイレクトURLの自動作成(同期Reactor `EnsureAutoTrustRulesOnOAuthClientRecorded`。`oauth_client.recorded`・`registered`を購読。未信頼・毎回更新。冪等))
  - `ruleId`・`redirectUrl`(正規化済み)・`label`・`initialTrusted`・`initialRefreshTokenPolicy`(`rotate`・`reuse`)
  - `source`(`admin`・`auto`・`migrated`)・`createdByUserId`・`createdByUserName`(`auto`はnull)・`firstClientId`(nullable。自動作成のきっかけのクライアント)
- `oauth_auto_trust_rule.initial_state_changed` (初期の信頼・初期のリフレッシュトークンの更新方式を変えた。管理者のみ。同じ値なら記録しない)
  - `ruleId`・`previousInitialTrusted`・`previousInitialRefreshTokenPolicy`・`initialTrusted`・`initialRefreshTokenPolicy`・`changedByUserId`・`changedByUserName`
- `oauth_auto_trust_rule.deleted` (ルールを削除した。管理者のみ。同じURLを次に認識したときは、未信頼のルールが自動作成される)
  - `ruleId`・`redirectUrl`・`deletedByUserId`・`deletedByUserName`

### 廃止・改名したイベント(旧→新。changeset 20261227-oauth-client-trust)

旧イベント(`mcp_client.*`・`mcp_destination.*`)は、移行(docs/27)の後に`stored_events`へ1件も残らない(再生での読み飛ばしの互換は作らない)。

| 旧 | 新・扱い |
|---|---|
| `mcp_client.registered` | `oauth_client.registered`(改名。`certify`→`trusted`。`refreshTokenPolicy`・`registeredByUserName`を追加) |
| `mcp_client.updated` | `oauth_client.updated`(改名) |
| `mcp_client.deleted` | `oauth_client.deleted`(改名) |
| `mcp_client.trusted` / `mcp_client.untrusted` | `oauth_client.trusted` / `oauth_client.untrusted`(`client_id`単位の認定を移した。根拠=`migrated`。元の認定者・日時を引き継ぐ) |
| `mcp_client.trust_requested` | 廃止(信頼の依頼を廃止。docs/10) |
| `mcp_destination.trusted` / `mcp_destination.refresh_policy_changed` | `oauth_auto_trust_rule.registered`(`initialTrusted=true`・`source=migrated`。リフレッシュトークンの更新方式は最後の値) |
| `mcp_destination.untrusted` | `oauth_auto_trust_rule.deleted` |
| (無し。新しいURLの未信頼のルール) | `oauth_auto_trust_rule.registered`(`initialTrusted=false`・`source=auto`) |
| (無し。DCRのクライアントを初めて知ったとき) | `oauth_client.recorded` |
| `application_integration.registered`の`isClientVerified` | 同イベントの`preRegistered`(項目の改名) |

## AttendanceImport / MonthlyAttendanceDraft (docs/26-usecases-monthly-import.md)

- `attendance_import_session.created`
- `attendance_import_session.data_uploaded` (Claudeが構造化した作業報告書データの受け入れ)
- `attendance_import_session.previewed` (差異検出・検証結果の生成)
- `attendance_import_session.applied` (下書きへの反映)
- `attendance_import_session.cancelled`
- `monthly_attendance_draft.created`
- `monthly_attendance_draft.updated` (`bulk_update_attendance_days`相当の一括更新を含む)
- `monthly_attendance_draft.validated`
- `monthly_attendance_draft.submitted` (ユーザーの明示的な指示による月次申請。UC-A008の
  月次提出フローへ引き渡す)
- `monthly_attendance_draft.submission_cancelled`
- `field_provenance.recorded` (AI推定値・ユーザー確認等、項目ごとの出所の記録)
- `field_provenance.confirmed` (ユーザーがAI推定値を確認したことの記録)

## PaidLeave(旧。作り直しで削除)

年次有給休暇は2026年9月の`PaidLeaveAccountAggregate`への再設計(cutover、
docs/changesets/20260906-paid-leave-domain-redesign/spec.md)で、旧`paid_leave.*`イベント群は廃止された。
2026-10-11の`stored_events`の作り直し(変更セット論点18。コマンドは本番で実行済みのため削除済み)で、旧イベント列は
新しいイベント構成(`paid_leave_request.*`・`paid_leave_account.*`)へ変換済みであり、`paid_leave.*`は現在の
`stored_events`に記録されない。旧イベント(`paid_leave.rule_created`・`granted`・`requested`・`usage_designated`・
`request_approved`・`used`・`grant_revoked`等)は削除した。

## PaidLeaveAccount(現行、`App\Domain\PaidLeaveAccount\Events\`)

`App\Domain\PaidLeaveAccount\Aggregates\PaidLeaveAccountAggregate`
(AggregateId = `PaidLeaveAccountAggregate::streamIdFor(userId)`。`UserManagementStreamId::for('paid_leave_account', userId)`の派生ID)が発行する。
全イベントが`userId`(社員ID)を持つ(社員の集約・付与予定の集約とストリームを共有しないため、社員IDを`aggregate_uuid`から逆算しない)。`config/event-sourcing.php`に`paid_leave_account.*`
エイリアスで登録される(実クラス名は`PaidLeaveAccount`接頭辞を持たず、設定側で
`use ... as PaidLeaveAccountXxx`のエイリアスにより`paid_leave.*`時代の同名クラスとの
衝突を避けている)。詳細は docs/09-usecases-paid-leave.md「PaidLeaveAccountAggregateの
内部モデル」を参照。

- `paid_leave_account.grant_created` → `PaidLeaveGrantCreated`
  (userId, grantId, grantedOn, expiresOn, grantedDays, grantReason, source)。`source`は`manual`・`scheduled_batch`・
  `carried_over`(作り直しで作るcutoverの持ち込み残高)。新規Grant発行(手動・自動付与とも共通)。
- `paid_leave_account.grant_amount_changed` → `PaidLeaveGrantAmountChanged`
  (userId, grantId, newGrantedDays, reason, changedByUserId)。最新Grantの日数変更
  (Allocation合計を下回る減額は不可)。
- `paid_leave_account.grant_date_changed` → `PaidLeaveGrantDateChanged`
  (userId, grantId, newGrantedOn, reason, changedByUserId)。最新Grantの付与日変更。
- `paid_leave_account.grant_expiry_changed` → `PaidLeaveGrantExpiryChanged`
  (userId, grantId, newExpiresOn, reason, changedByUserId)。最新Grantの有効期限変更
  (Allocation済みGrantの短縮は不可)。
- `paid_leave_account.grant_revoked` → `PaidLeaveGrantRevoked`
  (userId, grantId, revokedByUserId, reason)。UC-P008。最新Grantの取消(全Allocationを解除)。
- `paid_leave_account.grant_warning_raised` → `PaidLeaveGrantWarningRaised`
  (userId, grantId, warningType, message)。UC-P005/UC-P006の警告記録専用(`warningType`が
  `expiry`/`five_day_obligation`)。残高等の不変条件には関与しない。
- `paid_leave_account.usage_designated` → `PaidLeaveUsageDesignated`
  (userId, usageId, workflowRequestId, attendanceDayId, usedOn, usedDays, usageType,
  paidLeaveRequestId, approverUserId, reason, requestGroupId, hours)。申請時点
  (承認前)に未確定Usageを1件作成する。`usageType`/`paidLeaveRequestId`等はAggregateの
  不変条件には使わず、`paid_leave_requests`Projection再構築用に運ぶだけ。
  (2026-10-10の変更以降、申請状態は`paid_leave_request.*`(下記「PaidLeaveRequest」節)が持ち、
  残数側のProjectorは`paid_leave_requests`を更新しない。`paidLeaveRequestId`は申請IDから
  消化記録を特定する対応にのみ使う。申請の作成・承認・差戻し・取消は`PaidLeaveAccount`に
  `usage_designated`/`usage_confirmed`/`usage_cancelled`を記録するReactorで行う。)
- `paid_leave_account.usage_confirmed` → `PaidLeaveUsageConfirmed`
  (userId, usageId, confirmedByUserId)。承認によりUsageを確定し、続けてAllocationを実行する。
- `paid_leave_account.usage_cancelled` → `PaidLeaveUsageCancelled`
  (userId, usageId, cancelledByUserId, reason)。Usage取消(事前に全Allocationを解除する
  `usage_allocation_released`が発行される)。
- `paid_leave_account.usage_allocated` → `PaidLeaveUsageAllocated`
  (userId, usageId, grantId, allocatedDays)。`AllocationPlanner`の算出結果に基づき、
  UsageとGrantを充当する(1件のUsage確定で複数件発行されうる)。
- `paid_leave_account.usage_allocation_released` → `PaidLeaveUsageAllocationReleased`
  (userId, usageId, grantId, releasedDays)。Grant取消・Usage取消時にAllocationを解除する。
- (`paid_leave_account.migrated`は削除。cutover時点の残高は作り直しで`grant_created`(`source=carried_over`)に変換済み。
  docs/09-usecases-paid-leave.md UC-P010参照)

## PaidLeaveRequest(有給申請の申請状態、`App\Domain\PaidLeaveRequest\Events\`)

有給申請の集約`PaidLeaveRequestAggregate`(AggregateId = 申請ID)が発行する。申請状態
(申請中・差戻し・承認済み・取消)だけを持ち、残数・消化記録は`PaidLeaveAccount`が持つ
(docs/09-usecases-paid-leave.md、変更セット`20261009-keep-leave-work-type-on-edit`の論点4)。
イベントクラス名は旧`PaidLeave\Events\PaidLeaveRequestApproved`等との衝突を避けて
`PaidLeaveRequestLifecycle{Requested,Shared,Approved,Returned,Resubmitted,Cancelled}`
とし、`config/event-sourcing.php`で`paid_leave_request.*`に対応づける。
作り直し後は、申請の`requested`・`resubmitted`が`userId`・`hours`・`approverUserId`・`reason`・`requestGroupId`・`workflowRequestId`を持ち、
承認・差戻し・取消は`userId`を持つ(旧イベントに無い項目は作り直しで補完する)。

- `paid_leave_request.requested` → `PaidLeaveRequestLifecycleRequested`
  (userId, leaveType, hours, requestedDays, approverUserId, reason, requestGroupId,
  workflowRequestId, targetDate, dates)。申請の作成(申請中)。日は`dates`(昇順。期間・複数日の申請)。
  旧イベントは`dates`が無く`targetDate`(1日)だけで、どちらも既定値付きで持ち`days()`が日の一覧を返す
  (旧イベントは[targetDate]。購読側は`days()`だけを使う。`stored_events`は書き換えない)。
  `special_leave.requested`・`compensatory_leave.requested`も同じ(変更セット`20261128-period-leave-request`)。
- `paid_leave_request.shared` → `PaidLeaveRequestLifecycleShared`(workflowRequestId)。
  申請・承認文脈のReactor(`SubmitWorkflowRequestOnPaidLeaveRequestSharedReactor`)がワークフローを提出する。
- `paid_leave_request.approved` → `PaidLeaveRequestLifecycleApproved`(approvedByUserId, userId)。
- `paid_leave_request.returned` → `PaidLeaveRequestLifecycleReturned`(returnedByUserId, comment, userId, isRejection)。
  差戻し。申請前の状態に戻り、残数側は未確定の消化記録を取り消す。
- `paid_leave_request.resubmitted` → `PaidLeaveRequestLifecycleResubmitted`(resubmittedByUserId,
  userId, targetDate, leaveType, hours, requestedDays, approverUserId, reason, requestGroupId,
  workflowRequestId)。過去のイベントとして読めるだけで、新規には記録しない(差戻しされた休暇は「再申請」で新しい申請を作る)。
- `paid_leave_request.cancelled` → `PaidLeaveRequestLifecycleCancelled`(cancelledByUserId, reason, userId)。
  申請中・承認済みからの取消。承認済みの取消でも承認(ワークフロー)は取り消さない(設計原則13)。
- `paid_leave_request.cancellation_requested` → `PaidLeaveRequestLifecycleCancellationRequested`(userId, workflowRequestId, approverUserId, reason)。
  承認済みの休暇の取消の申請の開始(変更セット`20261128-leave-cancellation-request`)。workflowRequestIdは取消の申請のワークフロー
  (subject_type=`paid_leave_cancellation`、subject_idは元の休暇の申請ID)。休暇の状態は変わらない。申請中は2つ目を出せない。
  `special_leave.cancellation_requested`・`compensatory_leave.cancellation_requested`も同じ。
- `paid_leave_request.cancellation_ended` → `PaidLeaveRequestLifecycleCancellationEnded`(userId, workflowRequestId, outcome, endedByUserId)。
  取消の申請の終わり。outcomeは`approved`(承認。続けて`cancelled`を理由「取消の申請の承認による取消」で記録する)・`returned`(差戻し)・
  `cancelled`(取下げ・休暇の取消に伴う自動の取下げ)。`returned`・`cancelled`では休暇は承認済みのまま。
  `special_leave.cancellation_ended`・`compensatory_leave.cancellation_ended`も同じ。
- (`paid_leave_request.migrated`は削除。本変更前の申請は作り直しで`paid_leave_request.*`の状態機械のイベントに変換済み)

## SpecialLeaveAccount(特別休暇の利用者単位の口座集約、`App\Domain\SpecialLeaveAccount\Events\`)

特別休暇の付与の残数と消化記録(作成・確定・取消)を持つ口座集約
(`SpecialLeaveAccountAggregate`)が発行する。AggregateIdは
`UserManagementStreamId::for('special_leave_account', userId)`の派生ID(有給の口座と
`userId`が衝突しないため)。申請の状態は`special_leave.*`(申請文脈)が持つ。

- `special_leave_account.grant_registered` → `SpecialLeaveAccountGrantRegistered`
  (grantId, specialLeaveTypeId, grantedOn, expiresOn, grantedDays, grantReason, userId)。付与の登録。
- `special_leave_account.grant_amount_changed` → `SpecialLeaveAccountGrantAmountChanged`
  (grantId, newGrantedDays, reason, changedByUserId)。管理者による付与日数の変更(変更前の日数は持たない)。
  使用済みの日数を下回る日数・取消済みの付与は拒否し、同じ日数なら記録しない。増やしても未充当は充当し直さない。
- `special_leave_account.grant_revoked` → `SpecialLeaveAccountGrantRevoked`(grantId, revokedByUserId, reason)。
- `special_leave_account.usage_designated` → `SpecialLeaveAccountUsageDesignated`
  (usageId, requestId, specialLeaveTypeId, usedOn, usageType, usedDays, usedMinutes, userId)。
  申請時の消化記録の作成(`SpecialLeaveUsageOnSpecialLeaveRequestReactor`)。
- `special_leave_account.usage_confirmed` → `SpecialLeaveAccountUsageConfirmed`
  (usageId, allocations, unallocatedDays)。承認時に付与へ充当する。残数が不足していても確定し、
  充当できなかった分を`unallocatedDays`に記録する(論点17)。
- `special_leave_account.usage_cancelled` → `SpecialLeaveAccountUsageCancelled`
  (usageId, releasedAllocations, reason)。差戻し・取消で消化記録を取り消し、充当を解除する。
- (`special_leave_account.migrated`は削除。既存の付与・消化は作り直しで`special_leave_account.*`に変換済み)

## CompensatoryLeaveAccount(代休の利用者単位の口座集約、`App\Domain\CompensatoryLeaveAccount\Events\`)

代休の付与の残数と消化記録を持つ口座集約(`CompensatoryLeaveAccountAggregate`)が発行する。
AggregateIdは特別休暇の口座と同じく種類ごとの派生IDを使う。付与は勤怠の日次計算に同期される
(`attendance_day.calculated`等を受けるReactor)。

- `compensatory_leave_account.grant_synced` → `CompensatoryLeaveAccountGrantSynced`
  (userId, grantId, sourceWorkDate, grantedDays, grantedMinutes)。休日出勤の日次計算からの付与の同期
  (`SyncCompensatoryLeaveAccountGrantOnAttendanceDayCalculatedReactor`)。
- `compensatory_leave_account.grant_removed` → `CompensatoryLeaveAccountGrantRemoved`(userId, grantId, reason)。
- `compensatory_leave_account.grant_confirmed` → `CompensatoryLeaveAccountGrantConfirmed`
  (userId, grantId, confirmedAt, expiresOn)。月次勤怠の提出時の付与の確定
  (`ConfirmCompensatoryLeaveGrantsOnAttendanceMonthSubmittedReactor`。判定は日付範囲)。
- `compensatory_leave_account.grant_manually_granted` → `CompensatoryLeaveAccountGrantManuallyGranted`
  (userId, grantId, sourceWorkDate, grantedDays, grantedMinutes, expiresOn, grantReason)。管理者の手動付与。
  休日出勤の確認は口座側の休日出勤ビュー(`compensatory_holiday_work_days`)で行う。
- `compensatory_leave_account.grant_cancelled` → `CompensatoryLeaveAccountGrantCancelled`
  (userId, grantId, cancelledByUserId, reason)。付与の取消(申請・承認に伴う取消を含む)。
- `compensatory_leave_account.usage_designated` → `CompensatoryLeaveAccountUsageDesignated`
  (userId, usageId, requestId, usedOn, usageType, usedDays, usedMinutes)。申請時の消化記録の作成。
- `compensatory_leave_account.usage_confirmed` → `CompensatoryLeaveAccountUsageConfirmed`
  (userId, usageId, allocations, unallocatedDays, unallocatedMinutes)。承認時の充当。不足分は記録する(論点17)。
- `compensatory_leave_account.usage_cancelled` → `CompensatoryLeaveAccountUsageCancelled`
  (userId, usageId, releasedAllocations, reason)。差戻し・取消で消化記録を取り消す。
- `compensatory_leave_account.unallocated_usage_allocated` → `CompensatoryLeaveAccountUnallocatedUsageAllocated`
  (userId, usages[usageId, allocations(grantId, allocatedDays, allocatedMinutes), unallocatedDays, unallocatedMinutes])。
  付与の確定後の未充当の消化の再計画(口座単位で1回の再計画につき1件)。承認済み(confirmed)で未充当が残る消化へ、
  確定済みの付与を利用日の昇順・同日は登録順・失効日の近い順(無期限は最後)に部分充当する。`usages`は充当できた消化ごとの内訳と、
  再計画後の残りの未充当(代入で反映)。Reactor(`AllocateUnallocatedUsagesOnCompensatoryGrantConfirmedReactor`)が
  `compensatory_leave_account.grant_confirmed`を購読して発行する(`viaReactor`・冪等)。既存の未充当の再計画に使った運用コマンド
  `compensatory-leave:allocate-unallocated-usages`は実行済みのため廃止した。
  `compensatory_leave_account.usage_designated`(申請時)・`usage_confirmed`(承認時)の項目は変更しない(申請中の消化は再計画の対象外)。
- (`compensatory_leave_account.migrated`は削除。既存の付与・消化は作り直しで`compensatory_leave_account.*`に変換済み)

## 業務側の差戻しと却下の区別(isRejection)

変更セット`20261224-rejection-display-business`。業務側の差戻しのイベントは、承認者が却下したことによる差戻しかを示す
項目`isRejection`(bool。既定値 false。末尾の引数)を持つ。状態は`returned`のまま。ワークフローの`workflow_request.rejected`を
受けるReactorは`true`を渡し、`workflow_request.returned`を受けるReactorは既定値(false)のまま渡す。
印を持たない旧イベントは差戻し(false)として読む(公開前のため、却下由来の差戻しは存在しない前提。移行は不要)。
対象: `paid_leave_request.returned`・`special_leave.request_returned`・`compensatory_leave.request_returned`、
`paid_leave_request.cancellation_ended`・`special_leave.cancellation_ended`・`compensatory_leave.cancellation_ended`(outcome=`returned`のとき)、
`shift_swap.request_returned`・`attendance_month.returned`・`expense_claim.returned`。
`expense_claim.returned`で`isRejection`=trueのときは、経費の履歴(`expense_claim_history_entries`)の`action`を`rejected`(却下)として残す。

## 経費・振替休日・勤怠の申請との連携(購読関係、原則15)

変更セット`20261129-workflow-link-tables`(2026-11-29)。経費精算・振替休日・月次勤怠の申請は、ワークフローのイベント
(`workflow_request.drafted/submitted/approved/returned/cancelled`)を各文脈の対応表(docs/16)経由で受ける。
承認・差戻し・取消のイベントは業務側のIDを持たないため、Reactorは対応表でワークフローIDから業務のIDを引く。

- 起票 → 業務: `workflow_request.drafted`の`ExpenseClaimSubmitOnWorkflowRequestDraftedReactor`・
  `ShiftSwapRequestOnWorkflowRequestDraftedReactor`・`AttendanceMonthLockOnWorkflowRequestDraftedReactor`は、
  イベントのpayload(subjectId・申請者・承認者・タイトル・form_data)から業務のCommandを発行する(対応表は使わない)。
- 承認・差戻し・取消 → 業務: `ExpenseClaimApprovalOn…`・`ExpenseClaimReturnOn…`・`CancelExpenseClaimOn…`、
  `ShiftSwapApprovalOn…`・`ShiftSwapReturnOn…`・`CancelShiftSwapRequestOn…`、`AttendanceMonthApprovalOn…`・
  `AttendanceMonthReturnOn…`・`AttendanceMonthCancelOn…`、確定取消依頼の`AttendanceMonthRevertOnConfirmationRevertRequestApprovedReactor`は、
  自文脈の対応表に行が無ければ何もしない(別の業務の申請)。
- 業務 → 申請: 経費・振替休日・月次勤怠の提出・取消の業務側のイベントを、`SubmitWorkflowRequestOn…`・`CancelWorkflowRequestOn…`の
  Workflow側Reactorが受ける(従来どおり。`viaReactor`で往復しない)。
- `expense_claim.shared` (提出時に明細を含むclaim全体を承認者へ開示する。payloadは`sharedWithUserId`(承認不要の提出は null。共有の記録は作らない)・`sharedByUserId`・
  `autoApproved`。`autoApproved`は承認不要設定・`approval_skip_threshold`以下による自動承認の提出かを表し、
  `SubmitWorkflowRequestOnExpenseClaimSharedReactor`が`autoApproval`として渡す。過去のイベントには無いため既定値`false`で読む。
  変更セット`20261205-approval-not-required-submit-fix`)

## 休暇まわりの連携(購読関係、原則15)

休暇の申請・承認・残数・勤怠は、互いのテーブルを直接読み書きせず、以下のイベントの購読
(Reactor/Projector)で連動する(変更セット`20261009-keep-leave-work-type-on-edit`の仕様確定事項A〜E)。

- 申請・承認 → 休暇申請: `workflow_request.drafted/submitted/approved/returned/cancelled`を、
  休暇申請文脈のReactor(`*RequestOnWorkflowRequest*Reactor`・`*ApprovalOnWorkflowRequestReactor`)が受ける。
  ワークフローIDから申請への対応は休暇申請文脈の対応表(`leave_request_workflow_links`)で引く。
  まとめ申請の兄弟承認は、休暇申請の`*.approved`を申請・承認文脈の
  `ApproveWorkflowRequestOn*RequestApprovedReactor`が受けて兄弟のワークフローを承認する(逆方向)。
- 有給の付与 → 残数: `paid_leave_account.grant_created`を`UnallocatedUsageOnPaidLeaveGrantReactor`が受け、
  `AllocateUnallocatedPaidLeaveUsages`(`viaReactor`)で未充当の消化記録へ確定の古い順にその付与の残りの範囲で
  `usage_allocated`を記録する(付与時の未充当の充当。変更セット論点19 決定10-1。充当できるものが無ければ何もしない)。
- 休暇申請 → 申請・承認: 休暇申請の`*.shared`を`SubmitWorkflowRequestOn*RequestSharedReactor`が受けて提出する。
  休暇申請の`*.cancelled`を`CancelWorkflowRequestOn{PaidLeave,SpecialLeave,CompensatoryLeave}RequestCancelledReactor`
  が受けてワークフローを取り消す(`viaReactor`。承認済みは変えない)。
- 休暇申請 → 残数・使用: 有給は`paid_leave_request.requested/resubmitted`で`DesignatePaidLeaveUsage`、
  `.approved`で`ConfirmPaidLeaveUsage`、`.returned/.cancelled`で`CancelPaidLeaveUsage`。特別・代休は
  `*_leave_request.requested/resubmitted`・`approved`・`returned/cancelled`を受けて各口座集約に消化記録を作成・確定・取消する
  (`SpecialLeaveUsageOnSpecialLeaveRequestReactor`・`CompensatoryLeaveUsageOnCompensatoryLeaveRequestReactor`
  ・`PaidLeaveUsageOnPaidLeaveRequestReactor`)。
- 休暇申請 → 勤怠: 休暇申請のイベントを受けた勤怠の休暇ビュー(`attendance_day_leaves`)のProjectorと、
  `AttendanceDayOn{PaidLeave,SpecialLeave,CompensatoryLeave}RequestReactor`が勤怠のCommand
  (`ApplyLeaveToAttendanceDay`/`ReleaseLeaveFromAttendanceDay`)を発行する。締め判定・同じ日の衝突は
  勤怠側で行い、違反は連鎖全体を取り消す(論点7・14)。
- 勤怠 → 代休口座: `attendance_day.calculated`・`attendance_day.daily_calculation_adjusted`・
  `attendance_day.deleted`を代休口座の同期Reactorが受ける(計算イベントの利用者・勤務日・日区分・実労働分で判定)。
  `attendance_month.submitted`で代休付与の確定を行う。

## PaidLeaveSchedule(`App\Domain\PaidLeaveSchedule\Events\`)

`App\Domain\PaidLeaveSchedule\Aggregates\PaidLeaveScheduleAggregate`
(AggregateId = `PaidLeaveScheduleAggregate::streamIdFor(userId)`。`UserManagementStreamId::for('paid_leave_schedule', userId)`の派生ID)
が発行する。全イベントが`userId`(社員ID)を持つ。`config/event-sourcing.php`に`paid_leave_schedule.*`エイリアスで登録される。
将来付与予定Schedule・出勤率Assessmentを扱う(Phase A、
docs/changesets/20260906-paid-leave-schedule-assessment/spec.md参照)。

- `paid_leave_schedule.entry_created` → `PaidLeaveScheduleEntryCreated`
  (userId, scheduleEntryId, scheduledOn, category, candidateGrantDays, isDeterminate, nominalServiceMonths)。
  `nominalServiceMonths`は名目の継続勤務月数(?int。古いイベントには無くnull)。行は(scheduledOn, nominalServiceMonths)の
  組で見分ける。新規Schedule
  エントリ作成(新入社員展開・月次ローリング生成・再計算での再作成のいずれからも発行される)。
  `isDeterminate=false`の場合、エントリは`Scheduled`ではなく`NeedsReview`状態で作成される
  (候補日数を確定できない場合。`docs/changesets/20260914-port-to-pr112/spec.md`参照)。
- `paid_leave_schedule.entry_superseded` → `PaidLeaveScheduleEntrySuperseded`
  (userId, scheduleEntryId, reason, previousScheduledOn, previousCategory,
  previousCandidateGrantDays, previousNominalServiceMonths)。再計算により既存エントリが置き換えられたことを記録する
  (置き換え前の内容も監査用に保持)。
- `paid_leave_schedule.assessment_recorded` → `PaidLeaveScheduleAssessmentRecorded`
  (userId, scheduleEntryId, assessmentId, periodStart, periodEnd, denominatorDays, attendanceDays,
  excludedDays, attendanceRate, policyVersion, automaticResult, deemedAttendanceDays)。出勤率Assessment結果を記録し、
  エントリの状態を`automaticResult`(Eligible/NotEligible/NeedsReview)へ遷移させる。`deemedAttendanceDays`は
  前倒しで短縮された期間のみなし出勤日数(既定0。古いイベントには無く、0として読む)で、`denominatorDays`/`attendanceDays`には
  含めない。`policyVersion`は`v2`(判定期間を前回(初回は入社日)から付与予定日の前日までにし、みなし出勤を加えた)。
- `paid_leave_schedule.assessment_overridden` → `PaidLeaveScheduleAssessmentOverridden`
  (userId, scheduleEntryId, assessmentId, finalResult, reason, operatorUserId)。管理者による判定結果の
  上書き(理由必須)。
- `paid_leave_schedule.entry_manually_edited` → `PaidLeaveScheduleEntryManuallyEdited`
  (userId, scheduleEntryId, changes, reason, operatorUserId)。Scheduleエントリの個別修正
  (`PATCH /paid-leave/schedule-entries/{entry}`、区分・候補日数のみ。付与予定日は対象外)。
  `changes`のキーは`category`(`normal`/`proportional`/`shift`)と`candidateGrantDays`のみ。
  以後の自動再計算(`recalculateFutureSchedule`)の対象から除外される。ただし付与ルール・
  法定付与ポリシーの再適用(`overrideManualEdits=true`、`docs/changesets/20260916-paid-leave-policy-change-reapply`)
  では、未確定(`Granted`/`Cancelled`以外)の行は個別修正も含めて新しい内容で作り直される
  (その場合、修正前の内容は`entry_superseded`で記録される)。
- `paid_leave_schedule.entry_granted` → `PaidLeaveScheduleEntryGranted`
  (userId, scheduleEntryId, grantId, operatorUserId)。管理者の一括付与操作でEligibleエントリを
  Grantedへ遷移させる(実際の`PaidLeaveAccount\Commands\GrantPaidLeave`発行はHandlerが担う)。
- `paid_leave_schedule.entry_cancelled` → `PaidLeaveScheduleEntryCancelled`
  (userId, scheduleEntryId, reason)。エントリが不要になった場合の取消(再計算での削除・
  管理者操作の両方から発行されうる)。

### 有給の付与ルール・法定の付与表(変更セット 20261128-grant-rules-events。`App\Domain\PaidLeaveSchedule\Events\`)

- `paid_leave_grant_rule.created` → `PaidLeaveGrantRuleCreated`(ruleId・name・workStyleId・minAttendanceRate・firstGrantAfterMonths・
  grantCycleMonths・grantCycleType・isActive・steps)。1ルール=1集約(集約IDはルールのUUID)。段(steps)は全件を持つ
  (要素は grant_category・continuous_service_months・grant_days)。既定値(80・6・12・年度はじめ一斉付与・有効)はHandlerが決める。
- `paid_leave_grant_rule.updated` → `PaidLeaveGrantRuleUpdated`(created と同じ項目の全件。送られなかった項目は現在の値で補う)。
- `paid_leave_grant_rule.deleted` → `PaidLeaveGrantRuleDeleted`(ruleId)。無効なルールだけ削除できる。
  Projectorが`paid_leave_grant_rules`・`paid_leave_grant_rule_steps`を作る(作成日時はイベントの発生時刻)。
- `paid_leave_grant_policy.version_published` → `PaidLeaveGrantPolicyVersionPublished`(version・effectiveFrom(null可)・isActive・rows)。
  法定の通常付与表の版。集約IDは固定のUUID5(`paid-leave-grant-policy`)。版は`v<最大+1>`で集約が採番する。
- `paid_leave_proportional_grant_policy.version_published` → `PaidLeaveProportionalGrantPolicyVersionPublished`(同じ項目。rowsは
  weekly_scheduled_days_category を持つ)。集約IDは固定のUUID5(`paid-leave-proportional-grant-policy`)。
- 上の4種類のイベントは、`ReapplyPaidLeaveSchedulePolicyOnGrantChangedReactor`が`ReapplyPaidLeaveSchedulePolicyJob`を`afterCommit()`で発行する(作り直しでは発行しない)。

## SpecialLeave

申請の状態(申請・差戻し・再申請・承認・取消・提出)は`special_leave.*`が持つ。付与・消化(残数)は
`SpecialLeaveAccount`の`special_leave_account.*`が持つ(上記「SpecialLeaveAccount」節)。

- `special_leave.requested`
- `special_leave.request_shared` (申請の提出。申請・承認文脈のReactorがワークフローを提出する)
- `special_leave.request_resubmitted` (`SpecialLeaveRequestResubmitted`。過去のイベントとして読めるだけで、新規には記録しない。
  差戻しされた申請の再申請は新しい申請になる。論点8)
- `special_leave.request_approved`
- `special_leave.request_returned`
- `special_leave.request_cancelled`
- `special_leave.cancellation_requested`・`special_leave.cancellation_ended` (承認済みの取消の申請の開始・終わり。`paid_leave_request.cancellation_*`と同じ)

旧イベント(`special_leave.granted`・`usage_designated`・`used`・`usage_reversed`・`grant_revoked`)は削除した。
作り直しで`special_leave_account.*`へ変換済みであり、現在の`stored_events`には記録されない。

作り直し後の`requested`・`resubmitted`は`userId`・`targetDate`・`specialLeaveTypeId`・`leaveType`・`hours`・`requestedDays`・
`approverUserId`・`reason`・`requestGroupId`を持ち、承認・差戻し・取消は`userId`・`targetDate`・`specialLeaveTypeId`・`leaveType`・
`hours`・`requestedDays`を持つ(旧イベントに無い項目は作り直しで補完する)。

### 特別休暇の種別(1種別=1集約。集約IDは種別のUUID。`App\Domain\SpecialLeave\Events\`)

- `special_leave_type.created` → `SpecialLeaveTypeCreated`(name・isActive・requiresGrant)。種別のIDはHandlerがUUIDv4で発番して集約IDにする。
  既定値(有効・事前付与が必要)はHandlerが決めてイベントに全項目を書く。Projectorが`special_leave_types`を作る(created_at・updated_atはイベントの発生時刻)。
- `special_leave_type.updated` → `SpecialLeaveTypeUpdated`(name・isActive・requiresGrant の全項目。省略された項目は集約の現在値を書く。差分にしない)。
  Projectorが`special_leave_types`を更新する(行が無ければ何もしない)。更新の履歴は残る。
- 種別IDを持つイベント(`special_leave.requested`・`special_leave.request_*`・`special_leave_grant_rule.created`・
  `special_leave_account.grant_registered`・`special_leave_account.usage_designated`)の種別IDは文字列(UUID)。
  種別の移行(リリース移行。完了済み・実装は削除済み)より前の旧イベントは整数だった。読み取り時に文字列へ直す互換を残している(`string|int`を受けて`(string)`に正規化する)。
  移行で`stored_events`のpayloadを書き換えるため、移行の後は全て文字列になる。

### 特別休暇の付与ルール(1ルール=1集約。集約IDはルールのUUID。`App\Domain\SpecialLeave\Events\`)

- `special_leave_grant_rule.created` → `SpecialLeaveGrantRuleCreated`(specialLeaveTypeId・name・workStyleId・minAttendanceRate・
  firstGrantAfterMonths・grantCycleMonths・expiresAfterMonths・isActive・steps(continuous_service_months・grant_days の全件)・
  actorUserId(システムが作る場合はnull))。既定値(80・0・12・失効なし・有効)はHandlerが決めてイベントに書く。
  Projectorが`special_leave_grant_rules`・`special_leave_grant_rule_steps`を作る。更新・削除のイベントは無い。

## CompensatoryLeave

申請の状態(申請・差戻し・再申請・承認・取消・提出)は`compensatory_leave.*`が持つ。付与・消化(残数)は
`CompensatoryLeaveAccount`の`compensatory_leave_account.*`が持つ(上記「CompensatoryLeaveAccount」節)。
休日出勤の勤怠実績からの付与は、勤怠の日次計算に同期される。

- `compensatory_leave.requested`
- `compensatory_leave.request_shared`
- `compensatory_leave.request_resubmitted` (`CompensatoryLeaveRequestResubmitted`。過去のイベントとして読めるだけで、
  新規には記録しない。差戻しされた申請の再申請は新しい申請になる。論点8)
- `compensatory_leave.request_approved`
- `compensatory_leave.request_returned`
- `compensatory_leave.request_cancelled`
- `compensatory_leave.cancellation_requested`・`compensatory_leave.cancellation_ended` (承認済みの取消の申請の開始・終わり。`paid_leave_request.cancellation_*`と同じ)

旧イベント(`compensatory_leave.grant_synced`・`grant_removed`・`grant_confirmed`・`grant_cancelled`・
`usage_designated`・`used`・`usage_reversed`・`manually_granted`)は削除した。作り直しで`compensatory_leave_account.*`へ
変換済みであり、現在の`stored_events`には記録されない。

作り直し後の`requested`・`resubmitted`は`userId`・`targetDate`・`leaveType`・`hours`・`requestedDays`・`requestedMinutes`・
`approverUserId`・`reason`・`requestGroupId`を持ち、承認・差戻し・取消は`userId`を持つ(旧イベントに無い項目は作り直しで補完する)。

## Attachment / Notification / Export (横断)

- `attachment.uploaded`(経費の明細の追加に添付が付くときは、`expense_claim.item_added`の`attachments`(添付の参照の一覧。
  `attachmentId`・`storedPath`・`fileName`・`mimeType`・`fileSize`・`uploadedByUserId`)を添付の文脈のReactor
  `UploadAttachmentsOnExpenseItemAddedReactor`が受け、`attachmentId`を指定して記録する。`item_added`の`attachments`は
  任意の項目(最後。旧イベントは空)。同じ添付のIDが既にあれば何もしない)
- `attachment.downloaded` (UC-F002: 閲覧ログを監査ログに残す)
- `notification.queued` (payloadに`recipientUserId`/`notificationType`/`subjectType`/
  `subjectId`/`title`/`summary`/`detailUrl`を持つ。docs/13-usecases-notification.md)
- `notification.sent`
- `notification.confirmed` (本人が通知一覧またはメール内リンクから確認した)
- `export.created` (UC-E001/UC-E002: CSV/Excel出力の履歴。`exportType`で出力種別を区別する。
  `idempotencyKey`はnullable(後方互換。経費の証跡アーカイブ以外では未使用))
- `internal_archive.created` (UC-X012: 経費の証跡アーカイブExcelを`InternalArchivePublisher`で
  内部保存したことを記録する。`idempotencyKey`は「対象データID+出力種別+実行回数」から
  決定的に導出する。外部システムへの送信は行わない)
- `external_integration.published` (docs/33-usecases-attendance-external-api.md: 勤怠月次確定
  データ(`attendance_months`)をfreee/moneyforward等の外部APIへ`ExternalApiPublisher`経由で
  送信したことを記録する。`idempotencyKey`は「対象データID(attendance_months.id)+連携先+
  出力種別+実行回数」から決定的に導出する。送信に成功した場合のみ記録し、失敗はAPIレスポンスの
  `failures`で通知する(イベントは記録しない)。フェーズ3(docs/30-usecases-expense.md UC-X012)
  では経費申請(承認済み)の外部API送信でも同一イベントクラスをそのまま再利用する
  (新規イベントは追加しない)。対象データIDフィールド(`attendanceMonthId`)には
  `expense_claims.id`を渡し、`exportType`/`idempotencyKey`の接頭辞
  (`attendance_external_api_*`/`expense_external_api_*`)で対象種別を区別する)

## Asset (docs/34-usecases-asset-management.md)

`AssetAggregate`1つのみが発行する。貸出申請専用のイベントは持たず、申請の進行状況は
上記`workflow_request.submitted`/`.approved`/`.rejected`/`.withdrawn`/`.cancelled`のみで
表現する(`asset_loan_requests`Projectionはこれらを購読するReactorが更新する)。

- `asset.registered` (`assetNo`/`name`/`category`/`serialNumber`/`managementType`/
  `lendingMethod`/`defaultLocationText`/`qrToken`/`notes`/`registeredByUserId`)
- `asset.details_updated` (`name`/`category`/`serialNumber`/`notes`/`updatedByUserId`)
- `asset.deleted` (`deletedByUserId`。Projectionからは物理削除するが`stored_events`は削除しない)
- `asset.management_type_changed` (`managementType`/`changedByUserId`)
- `asset.lending_method_changed` (`lendingMethod`/`changedByUserId`)
- `asset.qr_code_reissued` (`qrToken`/`reissuedByUserId`。`qr_token`のみ差し替え、`asset_no`・
  履歴は変更しない)
- `asset.default_location_set` (`locationText`/`setByUserId`。貸出品のみ)
- `asset.loaned` (`loanId`/`borrowerUserId`/`lentByUserId`/`expectedReturnAt`(nullable)/
  `loanRequestId`(nullable。`approval`方式で承認済み申請に基づく貸与の場合のみ)/`loanedAt`。
  `self_service`/`backoffice`/`approval`いずれもこの1つのイベントで表現する)
- `asset.returned` (`loanId`/`returnedByUserId`/`returnNote`(nullable)/`returnedAt`)
- `asset.installed` (`locationText`/`installedByUserId`/`installedAt`。設置品のみ)
- `asset.relocated` (`locationText`/`relocatedByUserId`/`relocatedAt`。設置済み状態での設置場所
  変更、設置品のみ)
- `asset.removed_from_installation` (`removedByUserId`/`removedAt`。撤去→保管、設置品のみ)
- `asset.repair_started` (`note`(nullable)/`startedByUserId`。貸出品・設置品共通)
- `asset.repair_completed` (`note`(nullable)/`completedByUserId`。貸出品・設置品共通)
- `asset.reported_lost` (`note`(nullable)/`reportedByUserId`。貸出中の場合も借用者情報
  (`current_loan_id`/`asset_loans`)は保持したまま`lending_status`のみ`lost`へ遷移する)
- `asset.recovered_from_lost` (`wasLoanedBeforeLoss`/`recoveredByUserId`。発見時点で貸出中扱い
  だったかにより`lending_status`が`loaned`/`available`のどちらへ戻るかを決める)
- `asset.disposed` (`note`(nullable)/`disposedByUserId`。廃棄はProjection上の行を残し
  `status=disposed`のまま検索・一覧対象にも表示する)

管理番号の自動採番(`asset_number_rules`、docs/34-usecases-asset-management.md参照)は
監査専用の別Aggregate(`AssetNumberRuleAuditAggregate`)から以下を発行する。
`asset_number_rules`自体はEloquentが正のマスタであり、これらのイベントから
Projectionを再生成する対象ではない。

- `asset_number_rule.configured` (`assetNumberRuleId`/`category`(nullable。`null`は
  デフォルトルール)/`prefix`/`digitCount`/`isActive`/`isDefault`/`actorUserId`)
- `asset_number.issued` (`assetNumberRuleId`/`category`/`issuedNumber`/`assetNo`/
  `actorUserId`。カテゴリ一致ルールまたはデフォルトルールいずれから採番したかは
  `assetNumberRuleId`から判別する)

## 命名規則

`user.roles_changed`と`user.roles_migrated_from_legacy`は、旧ユーザーロール機構で記録済みの
StoredEventを復元するための履歴互換イベントである。旧機構の廃止後は新規発行しない。
本番履歴補正では、この2種を同時刻の `membership.added` / `membership.removed` に変換する。
詳細は[32-stored-event-history-normalization.md](./32-stored-event-history-normalization.md)を参照する。

- `<aggregate>.<past_tense_verb>` 形式 (例: `attendance_punch.`)。
- 集約(aggregate)は `aggregate_type` + `aggregate_id` で一意に識別する
  (例: `attendance_day` + `attendance_days.id`)。
- イベントは追記のみ。既存イベントの意味を変える場合は新しいイベント種別を追加し、
  旧イベントは残す(イミュータブル)。
  ただし休暇の旧イベントは例外で、作り直し(`docs/32`「休暇まわりの補正」。`stored_events`の作り直し)で
  新しいイベント構成に変換して置き換えた。

ただし、本番カットオーバー処理が業務事実と異なる合成イベントや逆転した日時を作った場合に限り、
承認済みの一回限りのデータ補正として、原本DBバックアップと専用バックアップテーブルを作成した上で
履歴を再構成できる。通常のアプリケーション処理から既存イベントを更新してはならない。

### 日次計算5区分への履歴補正

本番で実施済み(コマンド`attendance:normalize-calculation-events`・「勤怠5区分データ移行」(`attendance:migrate-work-classifications`)は削除済み。
変更セット`remove-finished-migration-commands`)。対象は`attendance_day.calculated`・`work_style.created`・`work_style.updated`で、
5区分と作業日境界のメタデータを既存イベントへ追記した。再実行は不要。開発・ステージングの古いDBは`migrate:fresh --seed`で作り直す。
