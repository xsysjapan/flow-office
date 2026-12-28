# 16. 主要テーブル案

このテーブル一覧はマイグレーション作成前のドラフト。列の型・NULL可否・インデックスは
実装時のマイグレーションで確定させる。`created_at` / `updated_at` は全テーブル共通。

**日時カラムの扱い**: `_at` で終わるカラムはタイムゾーン情報を持たない壁時計表記で保存する。
ReadModel(Projection)の`_at`列は`DATETIME`で持ち、表で最初のTIMESTAMP列をNOT NULL・既定値なしにしない。
MySQL(`explicit_defaults_for_timestamp=OFF`)では、そうした最初のTIMESTAMP列に`ON UPDATE CURRENT_TIMESTAMP`が
自動で付き、投影のUPDATE(その列を含まない)で更新時刻に上書きされるため(2026_10_14_000002で該当列をDATETIMEに変更)。
API境界(リクエスト・レスポンスの両方)では常にオフセット付きISO8601形式で日時をやり取りし、
変換は `App\Support\LocalDateTime` に集約する(詳細は docs/03-architecture.md 3.4)。
どのオフセットで解釈するかは2系統ある。

- 一般的な日時(`users.last_login_at`, `workflow_requests.submitted_at` 等): システムの
  デフォルトタイムゾーン(`system_settings.default_timezone`)で解釈する。画面表示は
  `users.timezone`(ユーザーごとの表示用タイムゾーン設定)に変換して見せる。
- 勤怠の勤務実績(`attendance_days` / `attendance_breaks` / `attendance_punches`): 固定の
  タイムゾーン名ではなく、その勤務日・打刻自身が保持するUTCオフセット(`utc_offset_minutes`、
  分単位の整数)で解釈する。海外出張などで勤務日ごとに現地時刻(オフセット)が変わるため。
  画面表示もこのオフセットのまま(ユーザーの既定タイムゾーンには変換しない)。

## stored_events (EventStore / 正)

全ドメインイベントの記録。Projectionはここから再生成可能。

- id
- event_id
- aggregate_type
- aggregate_id
- version
- event_type
- payload
- metadata
- occurred_at
- created_at / updated_at

## users

ユーザー・外部ID・グループ・所属・Feature・Role/Permissionの新規基盤については、
[docs/31](./31-user-group-access-foundation.md)のエンティティ定義を正本とする。実装時には以下の
既存`users`列を直ちに破壊的変更せず、`ExternalIdentity`、`Group`、`Membership`等への移行手順と
互換期間を別途定義する。社員番号、メールアドレス、Microsoft Object IDを新しい内部主キーには
使用しない。

- id
- name
- email
- job_title (所属とは独立した表示用プロフィール項目。管理元は`field_authorities`で決定する)
- account_status (`PENDING` / `ACTIVE` / `SUSPENDED` / `LEAVE` / `RETIRED` / `DISABLED`)
- source_type (`LOCAL` / `MICROSOFT_ENTRA` / `EXTERNAL_HR` / `IMPORT`)
- timezone (IANAタイムゾーン識別子。例: `Asia/Tokyo`。新規作成時は `system_settings.default_timezone`
  を初期値とする。MS365同期では上書きしない)
- hire_date (入社日。MS365に対応する属性がないため同期対象外で、管理者が個別に設定する。
  有給の自動付与(docs/09-usecases-paid-leave.md UC-P002)の継続勤務期間の基準日に使う)
- termination_date (退社日。未設定なら在籍中。入社日以降の日付だけを設定でき、月次勤怠の
  表示対象は入社月から退社月または当月までとする)
- paid_leave_auto_grant_enabled (boolean, default true。有給の自動付与バッチ(UC-P002)の
  対象からユーザー個別に除外するためのフラグ。false の間は付与ルールの他の条件を満たしても
  自動付与されない。手動付与には影響しない。
  docs/changesets/20260904-paid-leave-auto-grant-per-user-toggle/spec.md参照)
- special_leave_auto_grant_enabled (boolean, default true。特別休暇の自動付与バッチ
  (`GrantScheduledSpecialLeaveHandler`)の対象からユーザー個別に除外するためのフラグ。
  特別休暇種別を問わず一括で判定する。手動付与には影響しない。
  docs/changesets/20260904-paid-leave-auto-grant-per-user-toggle/spec.md参照)
- last_login_at
- created_at / updated_at

## user_credentials (ローカルログインの資格情報)

- user_id (主キー。`users.id`。外部キーは張らない。usersをイベントから再生成しても残すため)
- password (nullable。初回オンボーディング(UC-000)でSSOを設定しなかった場合のローカル
  パスワードログイン用のハッシュ。`hashed`キャストで自動ハッシュ化して保存する。SSOで
  ログインするユーザーは行が無いかnull)
- remember_token (nullable)
- created_at / updated_at

`system_settings`と同じく、イベントではなく直接更新する正データ(Projectorの書き込み先では
ない)。パスワードの平文・ハッシュは`stored_events`に記録しない。旧`users.password`・
`users.remember_token`から移行済み(論点19 決定7)。`ReadModelTableLister`の
対象外。

## system_settings (システム全体設定。単一行)

- id
- default_timezone (新規作成ユーザーの初期タイムゾーン。既定値 `Asia/Tokyo`)
- default_work_style_id (nullable。`work_styles`への外部キー。`user_work_style_monthly_assignments`
  にも該当月の割当が無いユーザーの勤怠計算で使うフォールバック用の働き方)
- attendance_submission_deadline_day / attendance_month_close_deadline_day (docs/13-usecases-notification.md UC-N001)
- m365_tenant_id / m365_client_id / m365_client_secret (SSOログイン(UC-001)・MS365ユーザー
  同期(UC-002)・Graphメール送信(UC-N001)で共有するEntra IDアプリ登録の資格情報。
  `m365_client_secret`は平文で保持せず暗号化して保存する。初回オンボーディング(UC-000)で
  登録し、以後はUC-003のシステム設定画面から変更できる)
- m365_mock_enabled (ローカル開発用モックOIDC(mock-oidc/)を使うかどうか。この値はモック
  サーバーへの切替だけでなく、開発専用の危険なエンドポイント(DB初期化)のゲートも兼ねる。
  未認証の初回オンボーディングからも書き込める値のため、DBの値だけに依存せず
  `Ms365ConfigResolver::mockEnabled()`が`APP_ENV`が`local`/`testing`の場合のみtrueを返す
  ように強制する。本番・検証環境ではこの列の値に関わらず常にfalse扱いになる)
- onboarding_started_at (nullable。初回オンボーディング(UC-000)のSSOモードが開始済みかどうか。
  `onboarding_completed_at`とは別に持つことで、設定保存→実際のEntra IDログイン待ち、という
  2リクエストにまたがる状態を表現する。開始から10分経っても完了していなければ再クレームを
  許可する)
- onboarding_completed_at (nullable。初回オンボーディング(UC-000)が完了済みかどうか。
  未設定の間のみ`POST /api/onboarding/sso`・`POST /api/onboarding/local`を未認証で受け付ける)
- notification_mail_enabled (メール通知の有効/無効。falseまたはm365資格情報・送信元アドレスが
  未設定の場合は送信しない)
- notification_mail_sender_address / notification_mail_sender_name (送信元メールボックス)
- created_at / updated_at

常に1行のみ存在するシングルトン設定。管理者専用APIから直接更新する
([UC-003](./06-usecases-auth.md#uc-003-システム設定default_timezone等を管理する))が、同一
トランザクションで`system_settings.updated`監査イベントを`stored_events`へ追記する。
初回作成(`m365_*`・`onboarding_started_at`・`onboarding_completed_at`)は
[UC-000](./06-usecases-auth.md#uc-000-初回オンボーディングを実行する)経由(未認証で呼べる
`StartOnboardingSso`/`CompleteOnboardingWithLocalPassword`コマンド)で行う。これらのコマンドは
「読んでから書く」二段階処理によるレース条件を避けるため、`SystemSetting::claimOnboarding()`/
`completeOnboarding()`という単一UPDATE文で条件判定と書き込みを同時に行うヘルパーを使う
(通常のEloquentモデル経由の更新のようにmutator/castsを自動適用しないクエリビルダ直書きの
ため、`encrypted`キャストの列は`SystemSetting`側で自前で暗号化してから書き込む)。

日次勤怠の入力画面で、打刻・勤務予定のいずれも無い日の初期値(「システムの初期設定」)は、
`system_settings`自体に列を追加せず、`default_work_style_id`が指すデフォルト働き方の
`default_start_time`/`default_end_time`/`default_break_start_time`/`default_break_end_time`
を使う(`AttendanceDayDefaultsResolver`参照)。`AttendanceCalculator`の働き方フォールバック
(その月の割当 → デフォルト働き方)と同じ解決順序を`WorkStyleFallbackResolver`として共有する。

## workflow_requests

- id
- request_type_id
- title
- applicant_user_id
- approver_user_id
- status
- form_data
- submitted_at
- approved_at
- returned_at
- cancelled_at
- rejected_at (nullable。汎用「却下」機能(`RejectWorkflowRequest`/`WorkflowRequestRejected`)で
  設定する終端状態`REJECTED`の却下日時。docs/34-usecases-asset-management.md参照)
- rejection_reason (nullable, text。却下理由)
- subject_type / subject_id (nullable。業務側を持つ申請の種類・ID)
- resubmission_of (nullable, uuid。「申請し直す」で作った新しい申請の元の(差戻しされた)ワークフローID。`workflow_request.drafted`の`resubmissionOf`から埋める)
- created_at / updated_at

## request_types

申請種別マスタ。正は`request_type.created`・`request_type.updated`のイベント(1種別=1集約。集約ID=主キー)。この表は`RequestTypeProjector`
だけが書く派生データで、`read-models:rebuild`で作り直せる。管理画面(`POST`・`PUT /api/admin/request-types`)は`CreateRequestType`・
`UpdateRequestType`のCommandを1つだけ発行する。削除のAPIは無い(無効化=`is_active`の更新のみ)。

- id(UUID文字列。`uuid5(NAMESPACE_URL, 'request-type:'.code)`で`code`から決まる。環境によらず同じ。`App\Domain\Workflow\Support\RequestTypeIds`)
- code(unique。作成後に変更できない。同じ`code`の再作成は拒否される)
- name
- description
- form_schema
- requires_attachment / attachment_max_size_kb / attachment_allowed_extensions
- eligible_role_codes
- requires_backoffice_task
- backoffice_task_type
- backoffice_department
- allowed_status_transitions
- is_active
- created_at / updated_at(イベントの発生時刻。作り直しで同じ値になる)

`export_amount_field`(廃止済み)の列は、変更セット`20261205-request-type-events`で削除した(経費精算は専用ドメイン(`expense_claims`)に統合済み)。
`workflow_requests.request_type_id`は、この表の`id`(UUID)を指す(nullable。他ドメインを対象とする申請では null)。

## backoffice_tasks

- id
- source_type
- source_id
- task_type
- title
- status
- assigned_department
- assigned_user_id
- due_on
- completed_at
- created_at / updated_at

## company_calendars(カレンダー本体)

年度に依存しない継続設定のみを持つ。年度依存フィールド(`fiscal_year`/`starts_on`/`ends_on`)
は`company_calendar_years`が持つ(旧: `company_calendars`が直接保持していたが分離した)。本社・
支店で祝日の扱いや週起算曜日が異なる場合は本体を複数作る(単一組織前提のシステムであり、
`company_id`のようなテナント列は導入しない)。

- id
- name
- week_starts_on
- timezone(既定`Asia/Tokyo`)
- fiscal_year_start_month(1〜12。既定`4`。年度開始月)
- fiscal_year_start_day(1〜31。既定`1`。年度開始日。`fiscal_year_start_month`の月内で
  有効な日であること(2月30日等は不可)をバリデーションする)
- is_default(組織の既定カレンダーかどうか。常に高々1件のみtrue)
- holiday_calendar_source_id(nullable。`holiday_calendar_sources`への参照。未設定なら祝日
  自動同期を行わない)
- status(本体としての有効/廃止)
- created_at / updated_at

`work_styles.company_calendar_id`は本テーブル(本体)を参照する。年度が切り替わっても勤務形態側の
再設定は不要。

`fiscal_year_start_month`/`fiscal_year_start_day`は本体の設定であり、変更しても既存の
`company_calendar_years`の`starts_on`/`ends_on`には遡って影響しない(年度生成時点の設定値から
計算して確定値として保存するため)。以後新しく生成される年度にのみ新しい設定が反映される。

## company_calendar_years(カレンダー年度)

`company_calendars`1件に対する年度ごとの版。

- id
- company_calendar_id
- fiscal_year
- starts_on / ends_on(本体の`fiscal_year_start_month`/`fiscal_year_start_day`から生成時点で
  計算した確定値。本体側の設定を後から変更しても、生成済みの年度のこれらの値は変わらない)
- status(`draft` / `published` / `archived`)
- generated_from(`manual` / `standard_template`。オンボーディングでの即時生成(UC-C011)・
  定期バッチ生成(UC-C014)はいずれも標準ルールによる生成のため`standard_template`。バッチに
  よる生成か即時生成かは`company_calendar_year.batch_generated`イベントの有無で区別する)
- published_at / published_by_user_id
- created_at / updated_at

`company_calendar_id` + `fiscal_year`のunique制約(同一本体で年度重複不可)。

## company_calendar_days

祝日属性(外部由来の事実)と会社の勤務区分判断(会社の意思決定)を分離して持つ。

- id
- calendar_id(`company_calendar_years.id`への参照)
- date
- is_public_holiday(祝日か否か。外部祝日ソースまたは手動登録による事実情報。会社の勤務
  区分とは独立)
- public_holiday_name(nullable。祝日名)
- schedule_state(`WORK`=勤務日 / `OFF`=所定休日。会社としての勤務区分判断。祝日=自動的に
  `OFF`ではなく上書き可能)
- is_legal_holiday(法定休日の事前設定。UC-C001手順3で登録。固定労働制はこの値をそのまま
  法定休日として使う。シフト制の法定休日判定は別途`employee_calendar_entries.is_legal_holiday`
  を使う(UC-C005参照)ため、本カラムはシフト制には使わない)
- note
- created_at / updated_at

旧`day_type`/`is_working_day`/`is_company_holiday`は`schedule_state`+`is_public_holiday`の
組み合わせから導出できるため廃止し、日次勤怠計算等の参照箇所は`schedule_state`ベースの
判定に置き換える(移行は置き換え・回帰確認後に別マイグレーションで旧カラムを削除する
2段階で行う)。

## company_calendar_day_sources(会社カレンダー日の生成元)

- id
- company_calendar_day_id
- source_type(`standard_template` / `holiday_sync` / `manual`)
- source_ref(生成元の参照情報。例: `holiday_calendar_events.id`)
- applied_at
- applied_by_user_id(nullable。自動処理の場合はnull)
- created_at(DATETIME・NOT NULL・既定値なし。投影が必ず値を入れる)

1つの会社カレンダー日に複数の生成元履歴が残りうる(標準生成→祝日同期→手動変更、等)。
最新の1件がその日の生成元として画面に表示される。

## holiday_calendar_sources(祝日iCalendarソース)

- id
- name
- ics_url
- sync_status(`pending` / `synced` / `failed`)
- last_synced_at
- last_error
- created_at / updated_at

1つの会社カレンダー本体には1つの祝日ソースまで紐づけられる
(`company_calendars.holiday_calendar_source_id`)。

## holiday_calendar_events(祝日iCalendar同期結果)

- id
- holiday_calendar_source_id
- date
- name
- ics_uid(iCalendarのUID。冪等な再同期のためのキー)
- synced_at
- created_at / updated_at

## calendar_bulk_operations(複数従業員予定の一括操作)

- id
- operation_type(`calendar_apply`=会社カレンダー基準の一括適用〔UC-C003相当〕 /
  `rotation_generate`=ローテーション一括生成〔UC-C008相当〕 / `bulk_edit`=対象社員・日を
  任意指定する一括編集)
- target_scope(対象範囲〔部署・従業員リスト・対象期間〕をJSONで保持)
- conflict_policy(`skip_existing`=対象日に既に`employee_calendar_entries`の行が存在する
  場合はスキップし、行が無い日のみ新規作成する〔既定〕 / `overwrite`=個別上書き済みかどうか
  にかかわらず既存の行を新しい内容で上書きする / `fail_on_conflict`=プレビュー時点で対象範囲
  内に1件でも既存行(競合)があれば一括操作全体を実行不可にする〔1件も適用しない〕。
  いずれのポリシーでも実績あり・締め済みの日は常にスキップする)
- status(`applied` / `reverted`。プレビューは永続化しないため状態を持たない)
- requested_by_user_id
- applied_at / reverted_at
- reason(変更理由。必須)
- created_at / updated_at

## calendar_bulk_operation_targets(一括操作の対象明細)

- id
- calendar_bulk_operation_id
- user_id
- work_date
- employee_calendar_entry_id(適用後に生成・更新された`employee_calendar_entries.id`)
- result(`applied`=適用済み / `skipped_existing`=既存行のためスキップ〔実績あり・締め済み
  による保護スキップも含む〕 / `failed`=適用失敗。プレビュー時点で検出済みの競合は
  `skipped_existing`になるため、`failed`はプレビュー後・確定適用までの間に対象データが
  変化した場合(対象社員の退職・無効化、対象日を含む月の締め完了、対象社員が一括操作の
  権限スコープ外になった等の競合)にのみ発生する。`failed`が1件でもあっても
  `calendar_bulk_operations.status`は`applied`のまま(部分適用)とし、失敗件数を結果画面に
  表示する)
- error_code(nullable。`result=failed`の場合の理由コード)
- previous_snapshot(上書き前の従業員予定の内容。JSON。取消時にこの内容へ戻す)
- created_at(DATETIME・NOT NULL・既定値なし。投影が必ず値を入れる)

## employment_categories

- id
- code (`regular` / `contract` / `part_time` / `temporary` / `commissioned` / `other`)
- name
- created_at / updated_at

雇用区分マスタ。労働時間制度(`work_styles.work_time_system`)とは独立した軸として管理し、
雇用区分だけで残業計算・適用除外を決定しない。

## work_styles

- id
- employment_category_id (雇用区分。nullable。「正社員・通常」「パート・シフト勤務」のように
  雇用区分と労働時間制度の組み合わせを`work_styles`の1レコードとして表現する)
- code
- name
- work_time_system (`fixed`=通常勤務 / `monthly_variable`=1か月単位変形労働時間制 /
  `discretionary`=裁量労働制 / `manager_supervisor`=管理監督者 / `flex`=フレックスタイム制。
  シフト制かどうかは`work_time_system`ではなく`is_shift_based`で表現する。旧値
  `shortened`/`shift_based`はデータ移行済みで新規作成時は受け付けない)
- prescribed_daily_minutes
- prescribed_weekly_minutes
- workday_boundary_type (`work_date`=AttendanceDayの作業日基準 / `midnight`=0時基準 /
  `custom`=指定時刻基準。いずれも1件のAttendanceDayに保持できる実績は最大24時間)
- workday_boundary_time (`workday_boundary_type=custom`の場合の作業日開始時刻。それ以外はnull)
- deemed_daily_minutes (裁量労働制のみなし時間。`work_time_system=discretionary`のみ使用。
  8時間を超える設定の場合、超過分は毎稼働日の法定時間外として自動計上する)
- default_start_time
- default_end_time
- default_break_minutes
- rounding_unit_minutes (nullable。`5`/`10`/`15`/`30`のいずれか。日次勤怠の入力画面で
  打刻内容を初期値として反映する際の丸め単位。未設定(またはnull)は丸めない)
- rounding_mode (nullable。`nearest`(四捨五入)/`shorten`(勤務時間が短くなる方向。始業・
  休憩終了は繰り上げ、終業・休憩開始は繰り下げ)/`lengthen`(勤務時間が長くなる方向。
  始業・休憩終了は繰り下げ、終業・休憩開始は繰り上げ)のいずれか。未設定は`nearest`扱い)
- default_break_start_time / default_break_end_time (標準休憩の開始・終了時刻。勤務予定・
  打刻のいずれも無い日の初期値(システムの初期設定)として使う。未設定なら休憩の初期値は
  表示しない)
- company_calendar_id (nullable。シフト制などカレンダーに依存しない勤務形態を許容する)
- is_shift_based
- is_default (会社のデフォルト働き方かどうか。常に高々1件のみtrue。切り替え時は
  `SetDefaultWorkStyle`コマンドで既存のデフォルトを解除してから設定する。
  `system_settings.default_work_style_id`(勤怠計算のフォールバック先)と同期させる。
  未設定(=デフォルトがどの働き方にも設定されていない)状態と、デフォルトが適用されている
  状態は明確に区別し、未設定を暗黙的な固定時間勤務として扱わない)
- is_system_generated (初回オンボーディングで自動生成された働き方であることの印。
  編集後も通常の働き方として利用でき、この値自体が変わることはない)
- legal_holiday_rule (`weekly`=毎週1日 / `four_weeks_four_days`=4週4日以上の変形休日制 /
  `undetermined`=決めない方式(UC-C007参照)。`is_shift_based`の勤務形態にのみ意味を持つ。
  UC-C005参照)
- four_week_period_start_date (`legal_holiday_rule`が`four_weeks_four_days`の場合の
  4週間の起算日)
- variable_period_start_day (`work_time_system=monthly_variable`の変形期間の起算日。
  暦月の何日を起算日にするか(1〜31)。1なら暦月と一致。他の労働時間制度では未使用)
- max_consecutive_work_days (nullable。3交代制シフト表(UC-C004)の公開前チェックで使う
  連続勤務日数の警告しきい値。法令上の一律の上限は無いため会社の就業規則次第でマスタ化
  する。未設定ならチェックしない)
- settlement_start_day (`work_time_system=flex`の清算期間の起算日。暦月の何日を起算日に
  するか(1〜31)。未設定なら1日。`variable_period_start_day`と同じ考え方だが、変形労働時間制
  とフレックスタイム制は別の制度のため列を分けている)
- core_time_enabled (フレックスタイム制でコアタイムを設定するかどうか)
- core_time_start / core_time_end (コアタイムの開始・終了時刻。`core_time_enabled=true`の
  場合は両方必須。勤務可能時間帯(`flexible_time_start`/`flexible_time_end`)が設定されて
  いる場合はその範囲内でなければならない)
- flexible_time_start / flexible_time_end (勤務可能時間帯。任意設定で、フルフレックス
  (時間帯を限定しない)の場合は未設定のままでよい)
- created_at / updated_at

労使協定・本人同意の管理は本システムのスコープ外とする(適法性の証跡管理ではなく、勤怠を
正しく計算することを目的とするため)。管理監督者・裁量労働制も、みなし時間・適用除外の
計算ロジックのみを実装し、協定期限・同意状態のチェックは行わない。

### 一覧画面の集計列(指示書16.1節)

`GET /api/work-styles`(働き方一覧)は、`WorkStyleUsageSummaryCalculator`が以下を都度計算し
レスポンスに含める。他のエンドポイント(作成・デフォルト設定等、単体のWorkStyleを返す経路)
ではこれらの値は含まれない(`null`/空配列)。

- applied_employee_count (今月時点でこの働き方が適用される社員数。
  `user_work_style_monthly_assignments`で明示的にこの働き方を指定している社員数に加え、
  対象がデフォルト働き方の場合は「今月どの働き方も明示的に指定していない全社員」も含める)
- active_shift_pattern_count (`is_shift_based`の働き方のみ。`employee_calendar_entries`で
  実際に使われている`shift_pattern_id`の種類数。シフト制でない場合はnull)
- configuration_warnings (設定不備の警告文の配列。現状は「シフト制なのに勤務予定に
  一度も使われていない」の1種類のみ実装。指示書16.1節・19章・20章が挙げるその他の警告
  (夜勤シフト不足等)は未実装)

指示書16.1節・16.2節が求める「有効期間」「状態(下書き/有効/将来有効/無効/廃止)」は、
`work_styles`にライフサイクル管理の概念(`is_active`・バージョニング等)が無いため未対応
(働き方は物理削除しない方針(指示書24章)自体は既に守られているが、無効化・廃止の状態遷移
そのものが未実装)。

## shift_patterns

- id
- code
- name
- start_time
- end_time
- crosses_midnight
- break_minutes
- break_start_time / break_end_time (休憩の開始・終了時刻。日次勤怠の初期値(勤務予定の
  休憩を含めて表示する)に使う。未設定なら休憩の開始・終了時刻は初期値に反映しない
  (`break_minutes`のみでは開始・終了時刻を算出できないため)。深夜勤の休憩が日付を跨ぐ
  場合、`break_end_time`が`break_start_time`以前ならシフト割当時に自動的に翌日扱いにする)
- prescribed_work_minutes
- created_at / updated_at

## rotation_patterns (UC-C008: 交代制勤務のローテーションパターン)

- id
- work_style_id (シフト制の勤務形態のみ登録できる)
- name
- cycle_length (周期の長さ。`rotation_pattern_items`の件数と一致させる)
- created_at / updated_at

A勤・B勤・C勤・休のような繰り返し周期を1つの働き方の中でまとめて管理する
(A勤・B勤・C勤を別々の働き方として作らない、指示書8.1節)。

## rotation_pattern_items (ローテーションパターンを構成する各順序)

- id
- rotation_pattern_id
- sequence (0始まり。`rotation_pattern_id`との組でunique)
- shift_pattern_id
- created_at / updated_at

## employee_rotation_assignments (社員ごとのローテーション基準。正データ)

- id
- user_id (unique。1人につき現在有効な基準は1件のみ)
- rotation_pattern_id
- rotation_start_date (この日にrotation_start_position番目のパターンが適用される)
- rotation_start_position (0始まり)
- assigned_by_user_id
- created_at / updated_at

指定日がローテーション周期の何番目にあたるかは
`(rotation_start_position + rotation_start_dateからの経過日数) % cycle_length` で機械的に
算出する(`EmployeeRotationAssignment::sequenceIndexFor`)。将来の班単位管理(複数社員へ
同じローテーションを一括割当てる、指示書8.6節)を妨げないよう、社員個別の基準として
独立させている。

## employee_calendar_entries (勤務予定の正)

- id
- user_id
- work_date
- work_style_id
- shift_pattern_id
- day_type(旧カラム。廃止対象。下記参照)
- is_working_day(旧カラム。廃止対象。下記参照)
- is_legal_holiday
- is_company_holiday(旧カラム。廃止対象。下記参照)
- planned_start_at
- planned_end_at
- planned_break_minutes
- planned_break_start_at / planned_break_end_at (nullable。休憩の開始・終了時刻。
  `planned_break_minutes`(合計分数)とは別に持つ。カレンダー基準の一括生成(UC-C003)は
  `work_styles.default_break_start_time`/`default_break_end_time`から、3交代制シフト
  パターン割当(UC-C004)は`shift_patterns.break_start_time`/`break_end_time`から設定する。
  日次勤怠の入力画面で「打刻が無く勤務予定がある日は、その予定(休憩を含む)を初期値として
  表示する」ために使う(docs/07-usecases-attendance.md参照))
- is_published (3交代制シフトパターン割当(UC-C004)の下書き/公開フラグ。カレンダー基準の
  一括生成(UC-C003)からの行は常にtrue。シフトパターン日別割当は公開されるまでfalse)
- is_manually_overridden (UC-C004のシフトパターン個別割当を経由した日はtrue。ローテーション
  からの一括生成(UC-C008)は、既定(UC-C008手順6「未編集日のみ再生成する」)では
  `is_manually_overridden=true`の日だけを保護し、それ以外の既存行(前回のローテーション
  生成結果)は新しい生成結果で上書きする。`calendar_bulk_operations`経由で実行する場合も
  `operation_type=rotation_generate`はこのUC-C008固有の判定(行の有無ではなく
  `is_manually_overridden`の値を見る)を使い、`calendar_apply`/`bulk_edit`の
  `skip_existing`(行の有無で判定)とは競合判定基準が異なる。ローテーション生成自体は
  `is_manually_overridden=false`のまま書き込む)
- schedule_state(`UNASSIGNED`=未割当 / `WORK`=勤務 / `OFF`=休み / `LEAVE`=休暇。固定労働制
  では会社カレンダー日からの例外〔`UNASSIGNED`以外の行〕のみを保持し、シフト制では該当日
  ごとに主データとして保持する)
- entry_type(`OVERRIDE`=固定労働制の会社カレンダーからの個別上書き / `SHIFT_ASSIGNMENT`=
  シフト制の予定割当〔UC-C004〕 / `HOLIDAY_WORK`=休日出勤の予定 / `SUBSTITUTE_HOLIDAY`=
  振替休日の予定 / `MANUAL_ADJUSTMENT`=UC-C006の所定労働時間個別編集等)
- source_type(`calendar_generated`=UC-C003相当のカレンダー基準一括生成 /
  `rotation_generated`=UC-C008相当のローテーション一括生成 / `bulk_operation`=一括操作経由 /
  `manual`=個別編集)
- bulk_operation_id(nullable。`calendar_bulk_operations.id`。一括操作由来の行を特定し
  取消できるようにする)
- revision(同一`user_id`+`work_date`に対する編集の連番。1始まり。実体の履歴は
  `legacy_stored_events`が正であり、この列は最新版の連番を素早く参照するための非正規化列)
- created_at / updated_at

`is_legal_holiday`は「決める方式」(`work_styles.legal_holiday_rule`が`weekly`/
`four_weeks_four_days`)でのみ意味を持つ事前設定値。「決めない方式」(`undetermined`)では
この列を使わず、`LegalHolidayResolver`が`legal_holiday_designations`または
`schedule_state=OFF`(旧`is_working_day=false`)の自動推定から都度解決する(UC-C007参照)。

旧`day_type`/`is_working_day`/`is_company_holiday`は`schedule_state`(`UNASSIGNED`/`WORK`/
`OFF`/`LEAVE`)から導出可能なため廃止し、日次勤怠計算等の参照箇所は`schedule_state`ベースの
判定に置き換える(`company_calendar_days`の旧カラム廃止と同様、移行は置き換え・回帰確認後に
別マイグレーションで旧カラムを削除する2段階で行う)。

## user_work_style_monthly_assignments (ユーザーの月次働き方割当。正データ)

- id
- user_id
- year_month (`YYYY-MM`)
- work_style_id
- assigned_by_user_id
- created_at / updated_at

ユーザーがどの月にどの働き方(`work_styles`)に属するかを月単位で記録する正データ。
例えば10月までは通常勤務、11月からシフト勤務のように働き方を切り替えても、過去月の
割当は変更されずに履歴として残る(`user_id` + `year_month`のunique制約。月次で
`AssignUserWorkStyleForMonth`コマンドにより追加・更新する)。

月次の割当は自動的には後続の月へ引き継がれない(対象の年月に行が無ければ
`system_settings.default_work_style_id`にフォールバックする)ため、恒常的な切り替えは
対象月以降の各月を個別に割り当てる必要がある。フロント(`WorkStylesAndShiftsPage.tsx`
`MonthlyWorkStyleAssignmentCard`)は保存前に、対象月の現在の働き方→変更後の働き方の
差分と、次の2点を影響範囲として表示する(指示書 14章)。

- 対象月より前の月の割当・勤怠には影響しない。
- 対象月内で既に打刻・日次編集済みの日の`attendance_daily_calculations`は、働き方の
  割当を変更しただけでは自動的に再計算されない(`AttendanceCalculator`はClockOut/
  EditAttendanceDay等のコマンド実行時にのみ呼ばれるため)。反映するには対象日を
  日次編集から保存し直す必要がある。

保存時に「この働き方をもとに勤務予定を自動生成する」を選択すると、対象月の1日〜末日で
`GenerateEmployeeCalendarEntries`(UC-C003)を続けて実行する。この一括生成は既存の
`employee_calendar_entries`を条件なく上書きするため(打刻・実績の有無を見ない)、
既に実績のある日を含む月に対して安易に使わないよう画面上で明示する。

指示書 13章: 社員個別の画面(`UserRoleEditPage.tsx`)では、今月について
「●会社のデフォルトを使用/○別の働き方を指定」の二択で表示・編集できる。「別の働き方を
指定」を選んで保存すると`AssignUserWorkStyleForMonth`で今月の行を作成・更新し、
「会社のデフォルトを使用」に戻すと`RemoveUserWorkStyleMonthlyAssignment`で今月の行を
削除する(=システムのデフォルト働き方へのフォールバックに戻す)。過去月の履歴を書き換え
させないため、対象年月が今月より前の行は削除できない(`RemoveUserWorkStyleMonthlyAssignmentHandler`
がガードする)。削除も`user_work_style_monthly_assignment.removed`イベントとして記録するため、
「デフォルトを使用する場合でも適用結果が追跡可能」という指示書13章の要件を満たす。

`employee_calendar_entries`にその日の`work_style_id`が無い場合、勤怠計算
(`AttendanceCalculator`)はまずその勤務日が属する年月の本テーブルの割当を参照し、
それも無ければ`system_settings.default_work_style_id`にフォールバックする。

## legal_holiday_designations (法定休日「決めない方式」の指定。正データ)

- id
- user_id
- week_start_date (指定対象の週の起算日)
- designated_date (その週の法定休日として指定する日。week_start_dateから7日以内)
- reason
- designated_by (指定した社員のuser_id)
- created_at / updated_at

同一user_id・week_start_dateへの再指定は既存の指定を置き換える(unique制約)。
`work_styles.legal_holiday_rule=undetermined`の勤務形態にのみ意味を持つ。

## attendance_days (勤務実績の正)

- id
- user_id
- work_date
- shift_assignment_id
- status
- source (`live` / `manual` / `punch`。actual_start_at等をどの経路で最後に確定したか)
- actual_start_at
- actual_end_at
- utc_offset_minutes (actual_start_at/actual_end_at/breaksに適用されたUTCオフセット(分)。
  例: `+09:00` なら540、`-05:00` なら-300。社員本人の既定タイムゾーン(users.timezone)とは
  別に、勤務日ごとに保持する。海外出張などで現地時刻が変わるため(docs/03-architecture.md 3.4))
- work_type (作業内容。自由入力の文字列。休暇は表さない。変更セット`20261009-keep-leave-work-type-on-edit`
  の論点10で休暇値(`paid_leave_full`/`paid_leave_am_half`/`paid_leave_pm_half`/`paid_leave_hourly`)の
  書き込み・解釈を廃止した。休暇は`attendance_day_leaves`から判定する。過去イベントの休暇値は読まない)
- work_location_type (勤務形態区分。`office`=出社 / `remote`=在宅 / `client_site`=客先 /
  `business_trip`=出張 / `direct_to_site`=直行 / `direct_from_site`=直帰 / `other`=その他。
  nullable。`work_type`(作業内容)とは別軸のため列を分ける。
  法令で変動する値ではないためマスタ化せず、`PunchType`と同様の定数クラス
  (`WorkLocationType`)で列挙する。時間計算には一切影響しない分類情報。共有Android打刻
  リーダー(docs/23-usecases-devices.md)経由の打刻が日次勤怠に反映される際、使用した
  端末の`devices.default_work_location_type`から自動反映されるほか、日次編集(UC-A005)・
  出勤日新規作成(UC-A016)で手動選択もできる)
- day_classification (`working_day`=労働日 / `prescribed_holiday`=所定休日 /
  `legal_holiday`=法定休日。nullable。`AttendanceCalculator`が日次計算のたびに判定・
  保存し直す派生値で、`employee_calendar_entries.schedule_state`+`is_legal_holiday`の3値
  簡略版。時間計算自体には影響しない。docs/07-usecases-attendance.md「日次勤怠の区分」参照)
- note
- (`locked_at`列は廃止した。日次の編集可否は月次の状態`attendance_months.status`とロック表`attendance_locks`で
  `AttendanceEditGuard`が判定する。変更セット`20261009-keep-leave-work-type-on-edit`論点19)
- created_at / updated_at

## attendance_breaks

- id
- attendance_day_id
- break_start_at
- break_end_at
- created_at / updated_at

## attendance_leave_segments (勤怠の正の一つ。docs/07-usecases-attendance.md「不就労時間の処理区分」)

勤務予定のうち勤務しなかった時間帯を、有給休暇以外の理由(欠勤・特別休暇)でどう処理したかを
時間帯単位で保持する。実績(`attendance_days.actual_start_at`/`actual_end_at`)の内側・
外側どちらの時間帯も表現できる。日次編集・作成のたびに全件入れ替える
(`attendance_breaks`と同じ扱い)。有給休暇(全休・半休・時間単位)はこのテーブルの対象外で、
有給・特別休暇・代休は、休暇申請・残数の文脈の正データから作る`attendance_day_leaves`(休暇ビュー)で管理する
(`attendance_days.work_type`は休暇を表さない)。

- id
- attendance_day_id
- category (`absence`=欠勤 / `special_leave`=その他特別休暇)
- start_at
- end_at
- note
- created_at / updated_at

## attendance_punches (打刻ログ。参考情報、勤務実績の正ではない)

- id
- user_id
- work_date (打刻元が明示的に指定する所属業務日。例: 21:00出勤〜翌6:00退勤の夜勤は両方同じwork_date)
- punch_type (`clock_in` / `break_start` / `break_end` / `clock_out`)
- punched_at (実際に打刻が発生した日時)
- utc_offset_minutes (punched_atに適用されたUTCオフセット(分)。打刻元から送信された通りの
  値をタイムゾーン変換せずそのまま保持する (docs/03-architecture.md 3.4))
- source (打刻の入力元。リクエストの申告値は使わず、認証情報からサーバーが決める。値は次の3形式のみ
  (変更セット 20261220-input-source-display 決定1・3。実装は`PunchInputSource`)。
  - `web`: ログイン済みのWeb画面・SPA・セッション
  - `integration:<client_type>`: 連携トークン経由。`client_type`は`mcp_client`・`api_client`・
    `ai_application`・`external_application`。client_typeの無い限定トークンは`integration`
  - `device:<device_type>`: 端末(共有Android打刻リーダー・個人端末・IC読取端末など)経由。
    `<device_type>`は`devices.device_type`(`android`・`nfc_reader`など)
  - `system`: HTTPリクエストの外(CLI・キューのジョブ・schedule)からの打刻
  どの端末・認証キー・連携経由かの正確な参照は下記`device_id`/`authentication_key_id`/`integration_id`
  を使う。`source`は表示用の簡易ラベル。過去の行には旧い値(`ic_card`・`mobile`など)が残る)
- note
- is_time_specified (nullable boolean。打刻の時刻指定の区別(変更セット 20261224-punch-time-specified 決定1・2)。
  `true`=利用者が時刻を指定して記録した打刻(`POST /attendance-punches`・訂正後の行・MCPの時刻指定)、
  `false`=押した瞬間の時刻の打刻(`/attendance/clock-in`等の打刻ボタン・端末・system)。
  `null`=旧データで判別できない(旧い自由記述の`source`の行)。`source=web`の過去の打刻は、`punchedAt`の秒以下が
  全て0なら`true`、0でなければ`false`としてイベントを作り直して反映した(運用コマンド`attendance:backfill-punch-time-specified`。実行済みのため廃止)。nullable にするのは、このNULLが「判別できない過去の行」を
  表すため(推測で埋めない)。`is_offline`・`source`とは独立。画面は`true`の行だけに「時刻指定」を出す)
- status (`active` / `corrected` / `deleted`。既定値 `active`。
  docs/07-usecases-attendance.md UC-A013/UC-A014)
- correction_reason (訂正・削除の理由。`status` が `corrected` / `deleted` の行にのみ設定。任意のため null のことがある)
- corrected_by_user_id (訂正・削除を行った社員。nullable)
- corrected_at (訂正・削除が行われた日時。nullable)
- superseded_by_punch_id (訂正後の打刻ログのid。`status=corrected` の行にのみ設定。
  自己参照の nullable 外部キー)
- device_id (nullable。`devices`への外部キー。共有Android打刻リーダー・個人端末・外部端末を
  経由した打刻の場合に設定する。「どこから打刻したか」の正の記録。Web画面からの打刻は
  null のまま)
- authentication_key_id (nullable。`authentication_keys`への外部キー。NFCカード・生体認証等の
  認証キーで身元を解決した打刻の場合に設定する)
- actor_user_id (nullable。操作主体の社員。対象社員(`user_id`)と異なる場合がある
  (管理者代理操作、UC-A012の「本人または管理者」原則)。共有端末で認証キーから解決した
  本人が打刻した場合は`user_id`と同じ値になる)
- integration_id (nullable。`application_integrations`への外部キー。連携トークン経由
  (`source`が`integration:*`・`integration`)の打刻の場合に、その連携のidを設定する。連携行が
  引けない限定トークンの場合はnull。Claude等のAIアプリ自体は操作主体にならない(docs/03-architecture.md 3.5))
- is_offline (boolean。既定値false。端末がオフライン時にローカルキューされ、後から送信された
  打刻かどうか。docs/23-usecases-devices.md「オフライン対応」参照)
- idempotency_key (nullable。端末・クライアントが生成する冪等性キー。同一キーでの再送を
  重複登録として扱わない。unique制約を張るが、nullは複数許容する(MySQL/SQLite共通の挙動)。
  検証自体はCommandHandlerが「同じキーの行が既に存在するか」を確認して行う(DB制約だけに
  依存しない、既存コードベースの「業務ルールはHandlerで検証する」方針に合わせる))
- request_id (nullable。リクエスト追跡用のID。監査ログ・障害調査で使う)
- metadata_json (nullable。位置情報など、上記に当てはまらない付随情報を格納する。
  法務判断・計算に使う値をここに紛れ込ませない(あくまで参考の付随情報))
- created_at / updated_at

同一user_id・work_dateに対して重複・矛盾した打刻が記録されることを前提とし、一意制約は
設けない。全ての打刻が同一のutc_offset_minutesであることも「矛盾がない」ことの条件の1つと
する(オフセットが混在すると壁時計時刻どうしの前後比較に意味がなくなるため)。矛盾なく1日分
の勤務として組み立てられた場合のみ `attendance_days` / `attendance_breaks` に反映される
(docs/07-usecases-attendance.md UC-A012)。

打刻ログは追記のみで、既存の行を直接書き換えない。訂正(UC-A013)は元の行を`status=corrected`
にした上で、訂正後の値を新しい行として追記する。削除(UC-A014)は行を物理削除せず
`status=deleted` にするだけで、どちらも理由・実行者・日時を保持したまま参照できる。
`status=active` の行のみが日次勤怠への反映(組み立て直し)の対象になる。

## 端末・認証キー・アプリ連携(マスタ/正データ)

打刻専用の端末エンティティを作らず、共有Android打刻リーダー・個人端末・外部端末(NFCリーダー、
生体認証端末、入退室管理端末、他社勤怠システム等)を共通の`devices`モデルで扱う
(docs/23-usecases-devices.md)。ユーザーに紐づく認証手段(NFC・生体認証端末の外部ID・QR・
FIDO等)は`authentication_keys`で、NFCカード専用の列を`users`に持たせない
(docs/24-usecases-authentication-keys.md)。個人/組織のAPI・MCP連携は`application_integrations`
で扱う(docs/25-usecases-integrations-mcp.md)。3つは互いに独立した概念であり、1つのテーブルに
まとめない(CLAUDE.mdの設計原則12)。

### devices (端末マスタ。正データ)

- id
- owner_type (`organization_shared` / `personal`)
- owner_user_id (nullable。`owner_type=personal`の場合のみ設定。個人端末の所有者)
- activated_by_user_id (nullable。UC-D002のペアリング用一時トークン(claim token)を発行した
  管理者。UC-D006の管理者ICカード初回登録(ブートストラップ)時に、アクティベーションを
  行った本人を判定するために使う)
- name (表示名。例:「本社1階受付」「田中太郎のスマートフォン」)
- device_type (`android` / `ios` / `web_browser` / `windows` / `macos` / `linux` /
  `nfc_reader` / `fingerprint_reader` / `face_recognition_device` / `access_control_device` /
  `iot_device` / `external_system` / `other`)
- status (`pending_pairing` / `active` / `disabled` / `revoked`)
- site_id (nullable。所属事業所。事業所マスタが未実装の間は自由文字列でも可)
- location_name (設置場所の表示名。例:「本社1階受付カウンター」。「どこから打刻したか」を
  残すための表示用情報)
- default_work_location_type (nullable。この端末で打刻した場合に`attendance_days.work_location_type`
  へ自動反映する値。上記列挙値。未設定なら自動反映しない)
- timezone (端末設置場所のタイムゾーン。未設定なら`system_settings.default_timezone`)
- allowed_punch_types (json、nullable。この端末で許可する打刻種別の制限。未設定なら全種別許可)
- allows_offline (boolean。オフライン時のローカルキュー・後日同期を許可するか)
- requires_location (boolean。打刻時に位置情報の送信を必須にするか)
- punch_type_auto_detection_enabled (boolean。現在の勤怠状態から次の打刻種別を自動判定するか
  (true)、複数候補を選択させるか(false)。docs/23「自動判定と手動選択」参照)
- paired_at (nullable。ペアリング完了日時。最終通信日時・アプリのバージョンは`device_heartbeats`(下記)にある)
- disabled_at / revoked_at (nullable)
- created_at / updated_at

`organization_shared`は管理者が設定する共有端末、`personal`はユーザー本人が登録・削除する
端末という性質の違いはあるが、どちらもCommand/EventStore経由で更新する。テーブル自体は
1つに統合する(役割・権限の違いは
`owner_type`と下記`device_roles`/`device_scopes`で表現し、テーブルを分けない)。

### device_heartbeats (端末の疎通確認の状態。直接書く観測値)

- device_id (主キー。`devices.id` を指す。外部キーにしない: 作り直しの間は `devices` を空にするため、カスケードで疎通確認の行が消えてしまう)
- last_seen_at (nullable。最終通信日時)
- app_version (nullable。端末アプリのバージョン)
- created_at / updated_at

端末アプリの疎通確認(`POST /devices/heartbeat`。docs/23)が直接更新する。イベントを経ず、Projector も書かない
(業務の事実ではない観測値)。そのため `ReadModelTableLister` の作り直しの対象外で、作り直しの後も値が残る。
最終通信の警告(`WarnStaleDevicesHandler`)はこの表を読む。
`devices` の `last_seen_at`・`app_version` 列は、この表へ値を写したうえで削除した(migration `2026_12_04_000010`。
変更セット `20261204-release-migration-rehearsal-fixes`)。

### device_roles (端末役割。1端末に複数可)

- id
- device_id
- role_type (`attendance_reader` / `authentication_device` / `access_control` /
  `personal_operation` / `admin_operation` / `external_event_source`)
- settings_json (役割ごとの追加設定)
- created_at / updated_at

### device_scopes (外部端末に付与するAPIスコープ)

- id
- device_id
- scope (例: `attendance:clock` / `attendance:read_current_state` / `attendance:read_result` /
  `identity:resolve` / `device:heartbeat`)
- created_at / updated_at

外部端末からは月次締めや管理者補正を実行できないよう、`attendance:clock`等の限定スコープ
のみを付与する(docs/23-usecases-devices.md「外部端末登録」参照)。`admin:mode`は
UC-D006の管理者モード(社員証NFCの現地登録)専用のスコープで、他の管理系APIへは
アクセスできない。

### device_admin_sessions (端末の管理者モード。UC-D006)

- id
- device_id
- admin_user_id (管理者モードを開始した管理者本人)
- authentication_key_id (nullable。NFCタップで開始した場合の認証キー。ブートストラップ
  経路の場合はnull)
- source (`bootstrap` / `nfc_tap`)
- started_at
- expires_at (有効期限。切れると管理者モードは自動的に終了する)
- ended_at (nullable。明示的な終了、または新しいセッションによる置き換え)
- created_at / updated_at

ある端末について「有効な(`ended_at`がnullかつ`expires_at`が未来の)」行が同時に
複数存在することはない(新しいセッション開始時に既存の有効なセッションを終了させる)。

### authentication_keys (認証キー。正データ)

- id
- user_id
- key_type (`nfc_uid` / `employee_card_id` / `qr_code` / `barcode` /
  `fingerprint_external_id` / `face_recognition_external_id` / `fido_credential` /
  `bluetooth_device_id` / `external_system_user_id` / `custom`)
- display_name (利用者が付けるラベル。例:「本社ICカード」「右手人差し指」)
- key_hash (認証キーの生値は保存しない。`HMAC-SHA256(app_secret, normalize(input))`のハッシュ値
  のみを保存し、検索・照合はハッシュ値で行う。docs/24-usecases-authentication-keys.md参照)
- status (`active` / `disabled`。無効化・有効化で切り替える)
- valid_from / valid_until (nullable。有効期間)
- metadata_json (nullable。生体認証端末が発行した外部利用者IDなど、`key_hash`とは別に
  保持したい付随情報。**指紋画像・顔画像・特徴量データ等の生体情報そのものは一切含めない**)
- registered_by_user_id (本人 or 代理登録した管理者)
- registered_at
- disabled_at (nullable。無効化の時刻。有効化で空に戻す)
- deleted_at (nullable。論理削除の時刻。削除した行は一覧・身元解決から除外し、行・イベントは残す。SoftDeletesは使わず、クエリで明示的に除外する)
- created_at / updated_at

同一の認証キー(同一`key_type`+同一の生値からハッシュ化した`key_hash`)は、有効な
(`status=active`・削除されていない・かつ有効期間内の)行として複数ユーザーに重複登録できない
(`RegisterAuthenticationKeyHandler`が登録時に検証する。docs/24参照)。生体情報そのものを
保存しない方針(CLAUDE.mdの設計原則12)を徹底するため、指紋認証・顔認証は必ず外部の
生体認証端末側でテンプレート照合を完結させ、その端末が発行した「認証済み外部利用者ID」
(`fingerprint_external_id`/`face_recognition_external_id`)だけをここに登録する。

### authentication_key_device_rules (認証キーの利用制限)

- id
- authentication_key_id
- device_id (nullable。特定端末のみに制限する場合)
- site_id (nullable。特定事業所のみに制限する場合)
- allows_use (boolean。既定値true。明示的に拒否するルールも表現できるようにする)
- created_at / updated_at

行が1件も無ければ制限なし(全端末・全事業所で利用可能)として扱う。

### application_integrations (個人/組織のAPI・MCP連携。正データ)

- id
- owner_type (`personal` / `organization`)
- owner_user_id (nullable。`owner_type=personal`の場合のみ設定)
- client_type (`api_client` / `mcp_client` / `ai_application` / `external_application`)
- client_name (利用者が付けるラベル。例:「Claude連携」)
- purpose (利用目的。任意入力)
- personal_access_token_id (この連携が発行したSanctumトークンへの外部キー)
- status (`active` / `disabled` / `revoked`。`disabled`は無効化中(トークンは残す。有効化で`active`に戻る)、`revoked`は削除済み(画面の「削除」=内部の失効。一覧に返さない)。changeset 20261224-integration-disable-enable-delete)
- revoked_reason (nullable。削除の理由。`application_integration.revoked`の`reason`からProjectorが書く。旧イベント由来はnull)。
  値は`IntegrationRevocationReason`の許可値(`user`・`admin`・`account_inactive`・`mcp_token_revoked`・`replaced`・`unlinked`・
  `revoke_all`・`client_deleted`)。`client_deleted`は管理者がOAuthアプリを削除したとき(`oauth_client.deleted`のReactorが付ける。変更セット 20261224-admin-oauth-client-management)
- last_used_at (nullable)
- expires_at (nullable)
- registered_by_user_id
- client_id (nullable。MCP連携の署名のclient_id。個人トークン・旧連携はnull)
- claim_scopes (nullable json。MCP連携がクライアントの要求した範囲。許可する操作の拡大の上限。旧連携・個人トークンはnull)
- created_at / updated_at

`client_id`・`claim_scopes`は`application_integration.registered`の同名の項目からProjectorが書く(docs/17)。
以前あった`is_client_verified`・`redirect_uris`の列は廃止した(マイグレーション`2026_12_28_000030`。changeset 20261227-oauth-client-trust)。
信頼はOAuth2クライアントの状態(下の`oauth_client_states`)が持ち、連携の行からは判定しない。値はイベントにだけ残る
(`application_integration.registered`の`preRegistered`・`redirectUris`。OAuth2クライアントの初回の記録で自動信頼ルールを評価する入力)。

個人連携(`owner_type=personal`)では、原則として連携を登録した本人の情報だけを操作可能とする
(docs/25-usecases-integrations-mcp.md「個人連携の権限」参照)。管理職であっても個人トークンへ
自動的に部下の閲覧権限を付与しない。

### integration_scopes (連携に付与するスコープ)

- id
- integration_id
- scope (例: `attendance:self:read` / `attendance:self:clock` / `attendance:self:draft` /
  `attendance:self:update` / `attendance:self:validate` / `attendance:self:submit` /
  `leave:self:read` / `leave:self:create` / `schedule:self:read` / `report:self:import` /
  `notifications:self:read` / `tasks:self:read`(参照系。Feature・Permissionは要求しない) /
  `approver:search`(承認者候補(氏名・所属)を検索する。`GET /users/search`のみ。参照系。このスコープの限定トークンは承認者候補(`permission=approval.execute`・承認ルートの範囲)に固定され、メールアドレスは返さず・q一致の対象にもしない(20261220-approver-search-hardening)))
- created_at / updated_at

`application_integration.registered`で作られ、`application_integration.scopes_changed`で置き換えられる(IntegrationProjectorは削除して作り直す)。
トークンの`abilities`は同じ変更の中で更新する(トークン文字列は変えない)。`integration_scopes`とトークンの`abilities`は、補正・作り直しで乖離しうる(運用で揃えるコマンドは対象外。docs/25 UC-I007)。

### oauth_client_states (OAuth2クライアントの状態。Projection)

OAuth2クライアント(`client_id`を持つ登録情報)の信頼・ブロック・リフレッシュトークンの更新方式(UC-I005。docs/25、changeset 20261227-oauth-client-trust)。
正は`oauth_client.*`イベント(`OAuthClientProjector`が書く。作り直しで同じ行が再生成される)。マイグレーション`2026_12_28_000010`。
`client_id`だけをキーにし、mcp側の`oauth_clients`とは結合しない。外部キーは置かない(作り直しで全表を空にして再生するため)。
OAuth2クライアントが初めて記録されたとき(`oauth_client.recorded`・`oauth_client.registered`)に作られる。DCRのクライアントは、最初の許可(MCP連携の登録)の同じトランザクションで記録される。

- client_id (主キー。mcpが発番した`client_id`)
- client_name (記録時・管理者の変更時の名前。自己申告のことがある)
- redirect_uris (json。リダイレクトURL)
- trusted (boolean。信頼済みか。既定false)
- trust_basis (`rule`・`pre_registered`・`admin_registered`・`manual`・`migrated`・`none`。信頼の根拠。既定`none`)
- rule_snapshots (json。記録のときに評価した自動信頼ルールのURL・名前の写し。ルールを削除しても「信頼の根拠: 自動信頼ルール「Muse」」を出せる)
- blocked (boolean。ブロック中か。信頼とは別の軸。既定false)
- refresh_token_policy (`rotate`(既定。更新のたびに新しいリフレッシュトークンを発行する。画面では「毎回更新」)・`reuse`(固定。画面では「固定」。規格から外れる例外。docs/25))
- is_confidential (nullable boolean。機密クライアントか。管理者の登録で記録。DCR・不明はnull)
- recorded_at (記録の発生日時)
- trusted_changed_by_user_id・trusted_changed_by_user_name・trusted_changed_at (最後に信頼・信頼解除した人と日時。nullable)
- blocked_changed_by_user_id・blocked_changed_by_user_name・blocked_changed_at (最後にブロック・解除した管理者と日時。nullable)

削除(`oauth_client.deleted`)で行も消える。画面・許可・API・MCPの呼び出しの判定は、この表を`client_id`(主キー)で引く(`ApplicationClientTrustPolicy::stateOf`)。

### oauth_auto_trust_rules (自動信頼ルール。Projection)

リダイレクトURL(完全一致)ごとの、新しく記録されるOAuth2クライアントの初期設定(UC-I005。changeset 20261227-oauth-client-trust)。
正は`oauth_auto_trust_rule.registered`・`oauth_auto_trust_rule.initial_state_changed`・`oauth_auto_trust_rule.deleted`イベント(`OAuthAutoTrustRuleProjector`が書く)。マイグレーション`2026_12_28_000020`。
主キーは正規化したURLから決まるUUIDv5(1URL=1ルール)。URLは完全一致(パスまで。末尾のスラッシュも別物)で判定する。

- rule_id (主キー。UUIDv5。string 36)
- redirect_url (text。正規化済みのURL。一意性は主キーで保証する。MySQLの索引の長さの上限(2048字)を超えるため一意索引は付けない)
- label (管理用の名前(メモ)。自動作成のときは、そのクライアントが名乗った名前(自己申告))
- initial_trusted (boolean。初期の信頼。既定false)
- initial_refresh_token_policy (`rotate`(既定)・`reuse`)
- source (`admin`(管理者の登録)・`auto`(新しいURLの自動作成。未信頼・毎回更新)・`migrated`(移行))
- created_by_user_id・created_by_user_name (登録した管理者。`auto`はnull)
- first_client_id (string nullable。自動作成のきっかけのOAuth2クライアントのID。`registered`の`firstClientId`。管理者の登録はnull。マイグレーション`2026_12_28_000050`)
- created_at
- initial_state_changed_by_user_id・initial_state_changed_by_user_name・initial_state_changed_at (初期設定を最後に変えた管理者と日時。nullable)

外部キーは張らない。ルールは、OAuth2クライアントが**初めて記録されるときだけ**評価され、結果は`oauth_client_states`に残る。ルールの登録・変更・削除は、すでに記録されたクライアントに影響しない。
一覧の「クライアント数」は、`oauth_client_states.redirect_uris`を正規化して数える(表の列ではない)。

### 廃止したテーブル(changeset 20261227-oauth-client-trust)

信頼を`oauth_client_states`(OAuth2クライアントの状態)・`oauth_auto_trust_rules`(自動信頼ルール)に一本化したため、次のテーブルを廃止する。
旧テーブルの削除は、過去のイベント履歴を新しい構成へ移行(docs/27)した後の別のマイグレーションで行う。移行の完了までは行が残るが、アプリは読み書きしない。

| 廃止するテーブル | 旧: 内容 | 置き換わり先 |
|---|---|---|
| `mcp_trusted_clients` | `client_id`単位の認定の一覧(`mcp_client.trusted`・`untrusted`) | `oauth_client_states.trusted` |
| `mcp_trusted_destinations` | 認定した接続先(リダイレクトURI)とリフレッシュトークンの更新方式(`mcp_destination.*`) | `oauth_auto_trust_rules`(初期の信頼・初期のリフレッシュトークンの更新方式) |
| `mcp_trust_request_links` | 認定の依頼と申請の対応表(依頼のワークフロー) | なし(信頼の依頼を廃止) |

### mcp_link_codes (MCP連携のワンタイムコード。認証手続きの保持領域)

AIクライアントのMCP連携(UC-I004。docs/25)で、承認ページ(フロント`/mcp-link`)から`mcp/`へ連携トークンを
1回だけ受け渡すための一時的な保管領域。**認証手続きの技術的な記録であり、連携の許可の判断(誰がどのクライアントに
どのスコープを許可したか)は`application_integration.registered`イベントが正**である。イベントを経ず、Projectorも
書かない(`ReadModelTableLister`の作り直しの対象外)。`application_integrations`への外部キーは張らない
(作り直しで`application_integrations`を空にしても行が消えない・TRUNCATEが拒否されないようにするため)。

- id
- code_hash (unique。ワンタイムコード(ランダム64桁)のsha256。平文は保存しない)
- nonce (unique。`mcp/`が署名付きrequestに入れたnonce。リプレイ防止。交換時にセッション由来のnonceと照合する)
- integration_id (承認で作られた`application_integrations`のid。索引のみ)
- encrypted_token (nullable。Crypt(`APP_KEY`)で暗号化した平文の連携トークン。交換時に復号して返し、nullにする)
- expires_at (発行から2分)
- used_at (nullable。交換で条件付きUPDATE(`used_at is null and expires_at > now`)により原子的に設定)
- created_at

期限切れで`used_at`がnullのコードは、スケジュールコマンド`integrations:prune-unlinked-mcp`(1分ごと)が、紐づく連携を
`RevokeIntegration`で停止したうえで削除する。

### external_integration_connections (勤怠API連携の認可情報。正データ)

docs/33-usecases-attendance-external-api.md参照。`application_integrations`(AIアプリ・MCPが
flow-officeを「呼び出す側」の連携)とは別概念であり、本テーブルはflow-office自身がfreee/
moneyforward等の外部クラウドAPIを「呼び出す側」として使う認可情報を保持する。

- id
- provider (`freee` / `moneyforward`。unique)
- external_office_id (nullable。MoneyForwardクラウド経費APIのURLパスに含まれるオフィスID。
  freeeでは未使用)
- auth_type (`oauth2` / `api_key`)
- status (`active` / `disconnected`)
- publishing_enabled (boolean。既定false。trueかつ`status=active`の行から勤怠月次確定データの送信先を選ぶ。docs/33参照)
- access_token (encrypted。OAuth2のみ)
- refresh_token (encrypted。OAuth2のみ)
- api_key (encrypted。APIキー方式のみ)
- client_id / client_secret (encrypted。OAuth2アプリ登録情報)
- token_expires_at (nullable)
- connected_by_user_id (nullable)
- connected_at (nullable)
- created_at / updated_at

トークン・APIキーは平文で保存しない(Laravelの`encrypted`キャスト。`system_settings.m365_client_secret`
と同じ方式)。

### external_employee_mappings (勤怠API連携の従業員番号マッピング。正データ)

flow-officeの`user_id`と、連携先(freee/moneyforward)側の従業員番号の対応表。連携先ごとに
1レコード(`unique(provider, user_id)`)。MoneyForwardクラウド経費APIでは、この値が
`ex_transactions`作成URLの`office_member_id`としてそのまま使われる。

- id
- provider (`freee` / `moneyforward`)
- user_id
- external_employee_code
- created_at / updated_at

### external_account_mappings (MoneyForward経費API向け科目・税区分マッピング。正データ)

docs/30-usecases-expense.md参照。MoneyForwardクラウド経費APIの`ex_item_id`(経費科目id)・
`dr_excise_id`(税区分id)はコードではなくMoneyForward内部の管理IDであるため、
`expense_categories.account_code`/`tax_category`からMoneyForward内部IDへの対応を保持する。

- id
- provider (`moneyforward`。将来的に他連携先が増えても使える汎用マッピングとして持たせる)
- mapping_type (`ex_item` / `dr_excise`)
- source_code (`expense_categories.account_code` または `tax_category` の値)
- external_id (MoneyForward側の内部ID)
- created_at / updated_at
- unique(provider, mapping_type, source_code)

## attendance_daily_calculations (Projection: 日次集計)

- id
- attendance_day_id
- planned_work_minutes
- work_minutes (実労働時間。健康管理用。常に実際の時刻から計算する)
- deemed_work_minutes (裁量労働制のみなし時間。対象外の日はnull。docs/07-usecases-attendance.md
  「裁量労働制・管理監督者」参照)
- payroll_work_minutes (給与計算上使用する労働時間。通常はwork_minutesと同じだが、
  裁量労働制はdeemed_work_minutesを採用する)
- prescribed_work_minutes (その日の所定労働時間=労働義務の時間。働き方の`prescribed_daily_minutes`で、休暇(全休・半休・時間休)では
  減らさない。法定休日・所定休日は0。半休の日の残業判定の基準値(所定の半分)は保存しない。フレックス・管理監督者は5区分を全て所定内法定内にする)
- statutory_within_overtime_minutes
- statutory_excess_overtime_minutes
- prescribed_statutory_within_work_minutes / non_prescribed_statutory_within_work_minutes
- prescribed_statutory_excess_work_minutes / non_prescribed_statutory_excess_work_minutes
- late_night_prescribed_statutory_within_work_minutes / late_night_non_prescribed_statutory_within_work_minutes
- late_night_prescribed_statutory_excess_work_minutes / late_night_non_prescribed_statutory_excess_work_minutes
  (所定内外×法定内外の4区分と、それぞれの深夜内数。法定休日はこの4区分に入れず
  `legal_holiday_work_minutes`へ計上する。旧3区分列は画面・CSVの後方互換集計用に併存する)

物理名では、`prescribed` / `non_prescribed` を「所定内 / 所定外」、
`statutory_within` / `statutory_excess` を「法定内 / 法定外」として別々の軸に固定する。
`prescribed_statutory_*`を「法定所定」のような一語として解釈しない。5区分の対応は次の通り。

- 所定内法定内: `prescribed_statutory_within_work_minutes`
- 所定外法定内: `non_prescribed_statutory_within_work_minutes`
- 所定内法定外: `prescribed_statutory_excess_work_minutes`
- 所定外法定外: `non_prescribed_statutory_excess_work_minutes`
- 法定休日: `legal_holiday_work_minutes`

既存データの移行(管理画面の「勤怠5区分データ移行」)は本番で実施済みで、コマンド(`attendance:migrate-work-classifications`)は削除済み。
Projectionを旧集計値から
SQLだけで推測変換しないため、日次実績とイベント履歴から再生成できる。
- late_night_work_minutes
- late_night_prescribed_work_minutes (深夜のうち所定労働にあたる分。late_night_work_minutesの内訳)
- late_night_statutory_within_overtime_minutes (深夜のうち法定内残業にあたる分。late_night_work_minutesの
  内訳)
- late_night_statutory_excess_overtime_minutes (statutory_excess_overtime_minutesのうち深夜時間帯
  (22:00〜05:00)と重なる分。late_night_work_minutesの内訳であり別枠の加算ではない。
  late_night_prescribed_work_minutes + late_night_statutory_within_overtime_minutes +
  late_night_statutory_excess_overtime_minutes = late_night_work_minutes)
- legal_holiday_work_minutes
- prescribed_holiday_work_minutes
- late_night_legal_holiday_work_minutes
- late_night_prescribed_holiday_work_minutes (所定休日労働のうち深夜時間帯にかかった分。
  late_night_legal_holiday_work_minutesの所定休日版で、late_night_work_minutesには含まない)
- is_manually_adjusted (日次登録後、区分ごとの時間を手動で補正したかどうか。実績
  (actual_start_at/actual_end_at/breaks)が再編集され再計算(`attendance_day.calculated`)
  されると、falseに戻る)
- adjusted_by_user_id / adjusted_at (手動補正した社員・日時。`is_manually_adjusted=false`
  の場合はnull)
- has_core_time_violation (フレックスタイム制(`work_time_system=flex`)でコアタイムを設定した日、
  実際の勤務がコアタイムを全てカバーしていないかどうか。労働時間の不足とは別枠の警告として
  扱う。フレックス以外の勤務形態、および出退勤の実績が無い日は常にfalse。docs/07-usecases
  -attendance.md「フレックスタイム制」参照)
- absence_minutes (欠勤時間(分)。`attendance_leave_segments`(category=absence)の区間の
  合計時間。docs/07-usecases-attendance.md「不就労時間の処理区分」参照)
- special_leave_minutes (その他特別休暇の時間(分)。同(category=special_leave)の合計時間)
- paid_leave_days (全休・半休の有給日数。勤怠の休暇ビュー(`attendance_day_leaves`)の有給から算出する
  全休=1.0・半休=0.5。時間単位有給はここに含めずpaid_leave_minutesで表す)
- paid_leave_minutes (時間単位有給の消化時間(分)。休暇ビューの有給(時間単位)の分数の合計。有給消化の正データは
  口座の消化記録(`paid_leave_usages`)のままで、ここは日次集計を1テーブルで完結させるための非正規化)
- created_at / updated_at

`attendance_day.daily_calculation_adjusted`イベント(手動補正)で更新される列
(`prescribed_work_minutes`/`statutory_within_overtime_minutes`/`statutory_excess_overtime_minutes`/
`legal_holiday_work_minutes`/深夜内訳)も、
イベントの再生成で同じ値を再構築できる(=Projectionの原則を破らない)。実績が再編集され
`attendance_day.calculated`が再発生すると、以降のイベント再生ではその再計算結果で上書き
されるため、手動補正はあくまで「直近の実績編集以降に加えられた最新の上書き」として扱われる。

週40時間(労基法32条)の超過量自体は独立したProjectionを持たない。週次勤怠は日次勤怠の編集ビューであり
月のような集計単位ではないため、`App\Domain\Attendance\Services\WeeklyOvertimeCalculator` が
月次確認画面の表示のたびに `attendance_daily_calculations` から都度計算する参考情報として扱う
(docs/07-usecases-attendance.md「週40時間判定」、UC-C005の法定休日要件チェックと同じ考え方)。
日別の法定外区分へ振り分けた結果だけは`attendance_weekly_overtime_allocations`へProjectionとして
保持する。40時間を超えた所定外法定内は週後半の日から自動配賦し、40時間ちょうどなら配賦しない。
所定内法定内を法定外へ移す必要がある場合は対象日をユーザーが選ぶ。未振分があれば、月を跨ぐ
7日間の週も含めて月次提出・承認・確定を拒否する。日次を再計算した場合、その日の振分は解除する。

## attendance_weekly_overtime_allocations (Projection: 週40時間超の日別振分)

- attendance_day_id (unique)
- week_start_date
- prescribed_minutes / non_prescribed_minutes
- late_night_prescribed_minutes / late_night_non_prescribed_minutes (各振分の内数)
- allocated_by_user_id / created_at / updated_at
同様に、フレックスタイム制の清算期間ダッシュボード(必要労働時間・残り労働時間等)も
`App\Domain\Attendance\Services\FlexSettlementSummaryCalculator` が表示のたびに都度計算する
参考情報であり、独立したProjectionを持たない。

月60時間超残業(労基法37条)も同様に独立したProjectionを持たない。`statutory_excess_overtime_minutes`
を月初から都度合算する参考情報として `App\Domain\Attendance\Services\MonthlyOvertimeCalculator`
が日次勤怠取得のたびに計算し、`AttendanceDayResource.monthly_overtime` として返す
(docs/07-usecases-attendance.md「月60時間超残業判定」参照)。

月次確認画面(UC-A007)には、同じ`MonthlyOvertimeCalculator::calculateCategoryTotals()`が
対象月全体の区分(所定労働時間・法定内残業時間・法定外残業時間・60時間以内/超・
深夜所定労働時間・深夜法定内残業時間・深夜法定外残業時間・法定休日労働時間・
深夜法定休日労働時間)に加え、欠勤日数(absence_days)・欠勤時間(absence_minutes)・
有給日数(paid_leave_days)・有給時間(paid_leave_minutes)・その他特別休暇時間
(special_leave_days)・その他特別休暇時間(special_leave_minutes)を合算した結果を
`monthly_calculation_totals`として都度計算して返す(勤務予定ベースの所定労働日数`prescribed_work_days`・所定労働時間
`scheduled_prescribed_work_minutes`も含む。既存の`prescribed_work_minutes`は入力済みの日の日次の合計)(`AttendanceController::month()`。
提出前でも進捗の目安として表示する)。欠勤日数は、欠勤時間がその日の所定労働時間以上に
なった日を「終日欠勤」として数える(1時間の欠勤を1日欠勤として扱わないため)。
特別休暇日数も、特別休暇時間がその日の所定労働時間以上になった日を数える。
週40時間判定とは異なり、この60時間以内/超の按分は`statutory_excess_overtime_minutes`の単純な
按分であり別の集計軸との二重計上が起きないため、提出時(UC-A008)は同じ集計結果を
`attendance_months.snapshot_json`にも確定値として保存する。

## attendance_months (イベント駆動の状態テーブル。正データ)

- id
- user_id
- year_month
- status
- approver_user_id
- submitted_at
- approved_at
- returned_at
- return_comment(差戻し理由。`attendance_month.returned`で設定し、提出でnullに戻す)
- is_rejection(boolean、既定false。差戻しが承認者の却下によるか。提出・確定取消で`false`に戻す)
- revert_comment(未提出に戻した理由。`attendance.month_confirmation_reverted`で設定し、提出でnullに戻す。UC-A018)
- closed_at
- snapshot_json
- created_at / updated_at

`attendance_month`はspatie/laravel-event-sourcingへ移行済みで、`AttendanceMonthAggregate`
(`SubmitAttendanceMonthHandler`/`ApproveAttendanceMonthHandler`/`ReturnAttendanceMonthHandler`/
`CloseAttendanceMonthHandler`/`RecalculateAttendanceMonthSnapshotHandler`が操作)が
`stored_events`へ記録したイベントを`AttendanceMonthProjector`が反映して`attendance_months`を
更新する(`projections:rebuild AttendanceMonthProjector`で再生成できる)。
`snapshot_json`は提出時(`attendance_month.submitted`)の集計スナップショットで、対象月の日次
実績が確定した後(提出時にロック済み)に集計ロジックを追加・修正した場合は
`attendance:recalculate-month-snapshots`コマンドで再計算できる(日次実績自体は変わらないため
安全に再計算できる。`attendance_month.snapshot_recalculated`イベント)。

## 作業報告書からの月次勤怠作成(docs/26-usecases-monthly-import.md)

作業報告書等から月次勤怠を作成する機能の下書き・インポートセッションのデータ
(`monthly_attendance_drafts`/`attendance_import_sessions`/`attendance_import_items`/
`field_provenances`相当)は、backend/の本テーブル群には含めない。この機能はMCPサーバー
(`mcp/`)経由でのみ使う想定であり、backend/には「AI下書き段階のためだけの正データ」を
持たせず、MCPの一時的な業務(下書き作成・差異照合)をbackendの本来の勤怠データに持ち込まない
(CLAUDE.mdの設計原則9)。該当データは`mcp/`自身の独立したDBで保持する。詳細は
`mcp/README.md`とdocs/26を参照。

backend/側は、既存の日次編集(UC-A005)・月次提出(UC-A008)のAPIと、`AttendanceCalculator`を
再利用したステートレスな検証エンドポイント(何も保存せず、入力に対する計算結果のみを返す)を
提供するだけで、この機能専用のテーブル・エンドポイントを追加しない。

## paid_leave_grant_rules

主キーはUUID(文字列)。1ルール=1集約で、作成・編集・削除は Command → イベント(`paid_leave_grant_rule.*`)→ Projector で作る派生データ(変更セット 20261128-grant-rules-events)。作り直し(ReadModelRebuilder)の対象。

- id
- name
- work_style_id
- min_attendance_rate
- first_grant_after_months
- grant_cycle_months
- grant_cycle_type(`mass_grant_month`(既定。年度はじめに一斉付与。一斉付与日は既定の会社カレンダーの年度開始日に連動する。
  日付の計算は`ScheduleCandidateGenerator::massGrantScheduledDates()`参照)/
  `anniversary`(入社日を基準に付与する、hire_date起算の周年サイクル))
- is_active
- created_at / updated_at

`mass_grant_month`列(一斉付与の月)は削除した。一斉付与日は`paid_leave_fiscal_year_settings`(下記)の年度開始月日を使う。

`work_style_id IS NULL`の全社共通ルール「全社共通(年度はじめ一斉付与)」が1件、migrationで冪等に投入される
(`grant_cycle_type=mass_grant_month`)。付与日数の表(`paid_leave_grant_rule_steps`)には法定の写し(全区分)が入っている。
対象社員に一致する有効なルールが(work_style固有・全社共通のいずれも)存在しない場合、その社員の
Schedule候補は生成されない(`docs/changesets/20260914-port-to-pr112/spec.md`参照)。
ルールの選択は、勤務形態のルール→全社ルールの順、同じ種類は`created_at`→`id`の古い方
(`PaidLeaveGrantRuleResolver`)。

## paid_leave_grant_rule_steps

`rule_id`は親(`paid_leave_grant_rules`)のUUIDを参照する。段の主キーは連番。段は親のイベントの全件から作り直す。

- id
- rule_id
- grant_category(string, NOT NULL, 既定`normal`。付与日数の表の区分: `normal`/`proportional_4`/`proportional_3`/
  `proportional_2`/`proportional_1`)
- continuous_service_months
- grant_days
- created_at / updated_at

unique(rule_id, grant_category, continuous_service_months)。

## paid_leave_fiscal_year_settings(有給の一斉付与日に使う年度開始日。付与予定の文脈の読み取りビュー)

既定の会社カレンダーの年度開始月日を、有給(付与予定)の文脈へ写した1行(id=1)のビュー。
`PaidLeaveFiscalYearSettingsProjector`が`company_calendar.created`・`updated`・`default_changed`・`deleted`のイベントから
作る(勤怠の文脈のテーブルは読まない)。`FiscalYearStartResolver`が読み、行が無ければ4月1日として扱う。
初期値は、migrationで今の既定の会社カレンダーから入れる(既定のカレンダーが無ければ行を作らない)。

- id(tinyint, 主キー。常に1)
- company_calendar_id(uuid, nullable。既定の会社カレンダー。既定のカレンダーが削除されたらnull)
- fiscal_year_start_month(tinyint)
- fiscal_year_start_day(tinyint)
- last_changed_event_id(bigint, nullable。年度開始月日、または既定のカレンダーが実際に変わったイベントの`stored_events.id`。
  `ReapplyScheduleOnFiscalYearStartChangedReactor`が、名前だけの変更と区別して付与予定を作り直すために使う)
- created_at / updated_at

## paid_leave_schedule_entries(将来の付与予定のProjection)

`App\Domain\PaidLeaveSchedule\Aggregates\PaidLeaveScheduleAggregate`(AggregateId =
`PaidLeaveScheduleAggregate::streamIdFor(userId)`。`UserManagementStreamId::for('paid_leave_schedule', userId)`の派生ID)
のイベントから再構築するProjection。`ScheduleCandidateGenerator`
(`backend/app/Domain/PaidLeaveSchedule/Support/`)が対象社員の`paid_leave_grant_rules`・
`WorkStyle`から将来の候補日・区分・候補日数を算出し、`RollPaidLeaveSchedulesCommand`
(cron)がCommandを発行してエントリを作成する。

- id(uuid、scheduleEntryId)
- user_id
- scheduled_on(付与予定日)
- category(区分。`GrantCategoryClassifier`の定数: `normal`(通常付与)/`proportional`(比例付与)/
  `shift`(シフト勤務)/`needs_review`(区分を判定できない・要確認))
- candidate_grant_days(付与候補日数。区分・日数が確定できない場合は0)
- nominal_service_months(名目の継続勤務月数。何回目の付与か。unsigned small int、nullable。古いイベントには無い。
  行は(scheduled_on, nominal_service_months)の組で見分け、同じ日に月数の違う行を持てる)
- status(`Scheduled` / `AssessmentPending` / `Eligible` / `NotEligible` / `NeedsReview` /
  `Granted` / `Cancelled`。対象ルールのsteps/法定Policyに該当する行が無く候補日数を
  確定できない場合は`Scheduled`ではなく`NeedsReview`で作成される。
  `docs/changesets/20260914-port-to-pr112/spec.md`参照)
- latest_assessment_id(最新の`paid_leave_schedule_assessments`の行を指す)
- is_manually_overridden(区分・候補日数の個別修正(`ManuallyEditScheduleEntry`)済みかどうか。
  `PaidLeaveScheduleEntryManuallyEdited`で`true`になる。判定結果のOverrideでは立たない)/
  manual_override_reason / manual_override_by_user_id / manual_override_at
- grant_id(付与確定後、`paid_leave_grants`側のIDを紐付け)
- cancelled_reason
- created_at / updated_at

## paid_leave_schedule_assessments(出勤率Assessmentの版履歴Projection)

1つの付与予定(`paid_leave_schedule_entries`)に対して、出勤率Assessmentの実行(再判定・
Override)ごとに1行を持つ。どの判定を根拠に、誰が上書きしたかを監査できるように残す
(docs/09-usecases-paid-leave.md UC-P012・UC-P014)。

- id (uuid)
- schedule_entry_id (`paid_leave_schedule_entries.id`)
- period_start / period_end (判定対象期間)
- denominator_days (判定の分母(勤務予定日数))
- attendance_days (判定の分子(出勤日数))
- excluded_days (除外日数。既定0)
- deemed_attendance_days (前倒しで短縮された期間のみなし出勤日数。既定0。`denominator_days`/`attendance_days`には含めない。
  出勤率 = (attendance_days + deemed_attendance_days) ÷ (denominator_days + deemed_attendance_days))
- attendance_rate (nullable。出勤率)
- policy_version (判定に用いた`paid_leave_grant_policies`等の版)
- automatic_result (自動判定結果)
- final_result (Override後の最終結果。未Overrideなら自動判定と同値)
- override_reason (nullable)
- overridden_by_user_id (nullable)
- created_at / updated_at

## paid_leave_grant_policies(通常付与の法定日数マスタ)

労働基準法第39条第1項・第2項の通常付与日数表。`continuous_service_months`
(継続勤務月数)ごとに`grant_days`を持ち、`version`で世代管理する(過去の
Assessment/Grantの根拠を変えずに新版を追加できるようにするため。CLAUDE.md原則8)。

- id
- version(`v1`, `v2`, ...の文字列。`currentVersion()`が最大versionを採用)
- continuous_service_months
- grant_days
- effective_from(nullable)
- is_active
- created_at / updated_at

管理画面(`/admin/paid-leave`)から`GET/POST /paid-leave/grant-policies`で参照・
新バージョン作成ができる。POSTは全行を受け取り新versionとして一括insertし、
既存versionの行は変更しない(`docs/changesets/20260914-port-to-pr112/spec.md`参照)。

## paid_leave_proportional_grant_policies(比例付与の法定日数マスタ)

労働基準法第39条第3項・労働基準法施行規則第24条の3・別表第1の比例付与日数表。
`weekly_scheduled_days_category`(週所定労働日数区分、`'1'`〜`'4'`)×
`continuous_service_months`ごとに`grant_days`を持つ。versionでの世代管理は
`paid_leave_grant_policies`と同様。

- id
- version
- weekly_scheduled_days_category
- continuous_service_months
- grant_days
- effective_from(nullable)
- is_active
- created_at / updated_at

`GET/POST /paid-leave/proportional-grant-policies`(上記と同様の参照・新バージョン
作成パターン)。

## special_leave_types (特別休暇の種別。Projection)

- 種別の正は`special_leave.`のイベントではなく`special_leave_type.created`・`special_leave_type.updated`(1種別=1集約)。
  表はProjectorが書く(直接書き込みは無い)。作り直しで同じ行を作る。
- 主キー: `id` (string・UUID。Handlerが発番し集約IDにする。`$incrementing=false`・`$keyType='string'`)、name、is_active (boolean)、
  requires_grant (boolean)、timestamps(作成・更新日時はイベントの発生時刻)。
- 種別IDを持つ全ての表の`special_leave_type_id`は文字列(UUID)。対象は`special_leave_types`の子の
  `special_leave_grant_rules`・`special_leave_requests`・`special_leave_grants`(外部キーあり)、
  `attendance_special_leave_shortages`・`attendance_day_leaves`(外部キーなし。`attendance_day_leaves`は種別ではない休暇の行で null を持つため nullable)。
  マイグレーション`2026_11_29_000070`で型を変えた(値は移行の運用コマンドまで '1','2' のまま)。

## paid_leave_grants (有給付与の正のProjection)

`App\Domain\PaidLeaveAccount\Aggregates\PaidLeaveAccountAggregate`(AggregateId = `PaidLeaveAccountAggregate::streamIdFor(userId)`)の
Grant系イベント(`PaidLeaveGrantCreated`等)から`PaidLeaveUsageAllocationProjector`が
再構築する。行自体はProjection(表示専用)であり、業務判定はCommandHandlerが
Aggregateをreplayして行う(docs/changesets/20260906-paid-leave-domain-redesign/spec.md参照)。

- id (uuid。`PaidLeaveGrantCreated.grantId`)
- user_id
- granted_on
- expires_on
- granted_days
- allocated_days (`paid_leave_usage_allocations`の合計の非正規化キャッシュ。Source of Truthは
  `paid_leave_usage_allocations`側で、この列はあくまで表示用)
- used_days (旧ドメイン互換のため存続。`allocated_days`と同じ意味の値を保持)
- remaining_days (`granted_days - allocated_days`の非正規化キャッシュ。取り消した付与(`status=revoked`)は0)
- grant_reason
- source (`manual`(手動付与) / `scheduled_batch`(定期の自動付与) / `carried_over`(cutoverでシステム外から持ち込んだ残高。
  `stored_events`の作り直しで作る)。付与の区別に使う。`original_granted_days`・`cutover_metadata`は撤去した(移行の情報はイベントの`meta`に残る))
- expiry_warned_at (UC-P005: 消滅警告を通知済みの日時。重複通知防止用)
- five_day_obligation_warned_at (UC-P006: 年5日取得義務警告を通知済みの日時。重複通知防止用)
- status (`active` / `revoked`。UC-P008: 管理者による付与取消。デフォルト`active`)
- revoked_at (nullable)
- revoked_by_user_id (nullable)
- revoke_reason (nullable)
- created_at / updated_at

`special_leave_grants`も同じ`status`/`revoked_at`/`revoked_by_user_id`/`revoke_reason`を持つ
(UC-P008参照。列構成はこの表と`special_leave_type_id`の有無以外は同じ。特別休暇は今回の
再設計の対象外で、引き続き旧構造のまま実装されている)。取り消した付与(`status=revoked`)は
`remaining_days`も0になる。

## paid_leave_request_days・special_leave_request_days・compensatory_leave_request_days (休暇申請の日の子テーブル。Projection)

期間・複数日の1つの申請が持つ日(1日の申請は1行)。各休暇申請のProjectorが申請のイベント(`days()`)から作る。
外部キーは付けない(作り直しは外部キーの検査を切って全表を空にして再生するため)。

- id、request_id (申請ID)、work_date (`Y-m-d`)
- unique(request_id, work_date。`plr_days_request_date_unique`・`slr_days_...`・`clr_days_...`)、index(work_date)
- 自分の申請一覧の`target_date`絞り込み・取得日数(`LeaveUsageQuery`)・応答の`dates`はこの表から作る。

## paid_leave_requests (有給申請の申請テーブル。Projection)

- id
- request_group_id (nullable。既存の「期間でまとめて申請された日ごとの申請」(1日1行)を束ねるID。
  新しい期間・複数日の申請は1行で、このIDを持たない。承認者がこのうち1件を承認すると、同じIDを持つ他の提出中の行も
  まとめて承認される)
- user_id
- approver_user_id
- status (`submitted` / `approved` / `returned` / `cancelled`)
- leave_type (`full` / `am_half` / `pm_half` / `hourly`)
- target_date (日の一覧の最初の日。日の一覧は`paid_leave_request_days`)
- hours (leave_type=hourlyのときのみ使用)
- requested_days (取得日数。full=1.0、half=0.5、hourly=hours÷所定労働時間から計算。期間・複数日は日の数)
- reason
- submitted_at / approved_at / returned_at / cancelled_at
- cancellation_workflow_request_id (nullable。承認済みの休暇の取消の申請(ワークフロー)の最新のID。変更セット`20261128-leave-cancellation-request`)
- cancellation_status (nullable。取消の申請の状態。申請中は`submitted`、終わりは`approved`(承認)・`returned`(差戻し)・`cancelled`(取下げ))
- is_rejection (boolean、既定false。`status`=`returned`が承認者の却下によるか。変更セット`20261224-rejection-display-business`。印なしの旧イベントは差戻し)
- cancellation_is_rejection (boolean、既定false。取消の申請の終わり(`returned`)が却下によるか)
- created_at / updated_at

特別休暇(`special_leave_requests`)・代休(`compensatory_leave_requests`)も、`cancellation_workflow_request_id`・`cancellation_status`を同じ意味で持つ
(休暇3種の申請の表。値は`App\Domain\Leave\Support\LeaveCancellationRequestStatus`)。特別休暇・代休も`is_rejection`・`cancellation_is_rejection`を同じ意味で持つ。

汎用申請(workflow_requests)・バックオフィス処理(backoffice_tasks)と同様、独立した
ステータス系列で管理する (docs/09-usecases-paid-leave.md UC-P003/UC-P004)。申請の状態の正は
`paid_leave_request.*`イベント(休暇申請文脈の`PaidLeaveRequestAggregate`)で、この表は
休暇申請文脈の`PaidLeaveRequestProjector`だけが更新する(残数側の`PaidLeaveUsageAllocationProjector`は
この表を更新しない。変更セット論点4・仕様確定事項C)。リリース時は`paid_leave_requests`・
`leave_request_workflow_links`を空にして一緒にリビルドする。


## paid_leave_usages

`PaidLeaveAccountAggregate`のUsage系イベント(`PaidLeaveUsageDesignated`/
`PaidLeaveUsageConfirmed`/`PaidLeaveUsageCancelled`)から`PaidLeaveUsageAllocationProjector`が
更新する。

- id (内部連番。既存互換のため残置)
- usage_id (uuid、unique。新ドメインのUsage識別子。`PaidLeaveUsageDesignated.usageId`)
- user_id
- attendance_day_id (nullable。勤怠日への外部キーは撤去した(変更セット論点6・12)。新規の消化記録には設定しない)
- paid_leave_grant_id (nullable。旧ドメインが単一Grant参照に使っていた列。新ドメインの
  Allocationは`paid_leave_usage_allocations`側で複数Grantにまたがって持つため、この列は
  cutover後は使われないが、既存Projection互換のため列自体は削除せず残置している)
- paid_leave_request_id (nullable。申請テーブルへの外部キーは撤去した)
- used_on
- used_days
- used_minutes (nullable)
- usage_type (nullable。full / am_half / pm_half / hourly)
- is_confirmed (boolean, default false。承認によりUsageが確定済みかどうか。`PaidLeaveUsageDesignated`で false、`PaidLeaveUsageConfirmed`で true)
- is_cancelled (boolean, default false。取消済みかどうか。`PaidLeaveUsageCancelled`で true。行は物理削除せず残す)
- created_at / updated_at

行のライフサイクル: 申請時点(承認前)で`PaidLeaveUsageDesignated`イベントにより
`is_confirmed=false`の行が1件作られる(勤怠は休暇ビュー`attendance_day_leaves`から休暇を判定し、この行を読まない)。承認時、`PaidLeaveUsageConfirmed`イベントが`is_confirmed=true`にする。取消時は
`PaidLeaveUsageCancelled`イベントが`is_cancelled=true`にする(行は物理削除しない。監査可能に
残す)。実際にどのGrantへ何日充当されたかは`paid_leave_usage_allocations`(下記)を参照する。

特別休暇・代休の消化記録は口座集約が持つ(下記「休暇まわりの新設テーブル」)。

## paid_leave_usage_allocations (Usage↔Grantの充当関係の正)

`PaidLeaveUsageAllocated`/`PaidLeaveUsageAllocationReleased`イベントから
`PaidLeaveUsageAllocationProjector`が作成・更新する。UsageとGrantの充当関係のSource of
Truthであり、`paid_leave_grants.allocated_days`/`remaining_days`や`paid_leave_balances`は
ここからの非正規化キャッシュに過ぎない(docs/changesets/20260906-paid-leave-domain-redesign/spec.md
論点7)。

- id
- usage_id (uuid。`paid_leave_usages.usage_id`)
- grant_id (uuid。`paid_leave_grants.id`)
- allocated_days
- created_at / updated_at

`(usage_id, grant_id)`のユニーク制約を持つ(同じUsage×Grantの組は1行に集約する。
複数回のAllocation/解除で増減する)。1件の承認済みUsageが複数のGrantにまたがって充当される
場合、Grantの数だけ行が存在する。

## paid_leave_grant_policies (通常付与の法定日数表)

労働基準法39条の通常付与日数表。`version`で版管理し、現在有効な版は「最大version」とする
(`App\Models\PaidLeaveGrantPolicy::currentVersion()`)。将来法改正があっても過去に確定した
Assessment・Grantの根拠(`policyVersion`)を変えずに新版を追加できる
(docs/changesets/20260906-paid-leave-schedule-assessment/spec.md論点4)。

- id
- version
- continuous_service_months (継続勤務月数)
- grant_days
- created_at / updated_at

`(version, continuous_service_months)`のユニーク制約を持つ。

## paid_leave_proportional_grant_policies (比例付与の法定日数表)

労働基準法39条3項。週所定労働日数区分×継続勤務年数の比例付与日数表。`version`で版管理し、
現在有効な版は「最大version」とする。

- id
- version
- weekly_scheduled_days (週所定労働日数)
- continuous_service_months
- grant_days
- created_at / updated_at

`(version, weekly_scheduled_days, continuous_service_months)`のユニーク制約を持つ。

## paid_leave_balances (社員単位の現在残高キャッシュ)

`PaidLeaveAccountAggregate`のGrant/Usage/Allocationイベントから`PaidLeaveBalanceProjector`が
都度再集計する表示専用のProjection(判定の根拠には使わない。判定は必ずCommandHandlerが
Aggregateをreplayして行う)。

- user_id (uuid, primary key)
- available_days (現在利用可能な残高)
- pending_days (未確定(designated、confirmed前)Usageの合計)
- unallocated_days (確定済みだが未充当のUsage合計)
- next_grant_scheduled_on (nullable。`PaidLeaveScheduleAggregate`(Phase 7以降、今回は
  対象外)導入まで常にnull)
- created_at / updated_at

## compensatory_leave_grants (代休付与。追加カラムのみ抜粋)

休日出勤の勤怠実績からの自動導出に加えて、管理者による手動付与を区別するため
以下を追加する(docs/09-usecases-paid-leave.md「代休の手動付与・管理者直接取消」参照)。

- source (`attendance` / `manual`。デフォルト`attendance`。既存行はすべて`attendance`)
- grant_reason (nullable。手動付与時の理由)
- attendance_day_id (nullable。変更セット論点6・仕様確定事項Dにより、ユニーク制約と勤怠日への外部キーを撤去した。
  付与の同期は勤怠の計算イベントから行い、勤怠日のテーブルを読まない)

## 休暇まわりの新設テーブル(変更セット `20261009-keep-leave-work-type-on-edit`)

休暇の申請・残数・勤怠の連携のために新設・変更したテーブル(マイグレーション
`2026_10_10_000001`〜`000009`)。Projectionは`stored_events`から再生成できる。口座集約の
テーブル(`*_usages`・`*_usage_allocations`)の行は口座集約のイベント(`*_account.*`)から作る。

- `leave_request_workflow_links` (Projection。休暇申請文脈): workflow_request_id (PK)、leave_kind
  (paid/special/compensatory)、leave_request_id (index)、purpose (`request`=休暇の申請のワークフロー、`cancellation`=承認済みの休暇の取消の申請のワークフロー。既定`request`。
  取消の申請の行の`leave_request_id`は元の休暇の申請ID)。ワークフローIDから休暇申請を引く対応表。
  `workflow_request.drafted`と各休暇の`*.shared`から作り、`workflow_requests`を読まない。
- 業務の対応表(原則15。変更セット`20261129-workflow-link-tables`。Projection。各文脈が持つ。主キーは`workflow_request_id`(ワークフローのUUID)で、
  `workflow_request.drafted`から`updateOrCreate`で作る。承認・差戻し・取消の Reactor はこの表だけを読む):
  - `expense_claim_workflow_links` (経費精算文脈): workflow_request_id (PK)、claim_id(経費精算ID)、stored_event_id (bigint nullable。`workflow_request.drafted` を記録した stored_events の id。変更セット`20261205-approval-api-unification`で追加)。
    索引: `(claim_id, stored_event_id)`(明示名 `expense_claim_wf_links_claim_event_index`)。同じ経費に再申請で複数の行があるとき、`stored_event_id` が最大の行を最新とする(応答の`workflow_request_id`)。subject_type=expense_claim の申請のみ。
  - `shift_swap_workflow_links` (振替休日文脈): workflow_request_id (PK)、shift_swap_request_id。索引: `shift_swap_request_id`(明示名 `shift_swap_wf_links_request_index`)。
    振替休日は再申請のたびに新しい対象(1:1)のため、`stored_event_id` は持たない。subject_type=shift_swap_request の申請のみ。
  - `attendance_month_workflow_links` (勤怠文脈): workflow_request_id (PK)、attendance_month_id、stored_event_id (bigint nullable。経費精算と同じ意味)。
    索引: `(attendance_month_id, stored_event_id)`(明示名 `attendance_month_wf_links_month_event_index`)。最新の選び方は経費精算と同じ。subject_type=attendance_month の申請のみ。
    `stored_event_id` は、配備から `read-models:rebuild` までの間は null(応答の`workflow_request_id`も null)。
  - `attendance_confirmation_revert_workflow_links` (勤怠文脈): workflow_request_id (PK)、applicant_user_id、target_year_month、reason。
    確定取消依頼(subject を持たず requestTypeCode=attendance_confirmation_revert の申請)のみ。申請者・対象年月・理由は form_data から写す。
  - `asset_loan_workflow_links` (備品文脈): workflow_request_id (PK)、asset_id、applicant_user_id、purpose。requestTypeCode=asset_loan かつ
    form_data.asset_id が null でない申請のみ(下書きの時点で作る)。提出の貸出申請の行は、この表から作る。
  - `backoffice_workflow_task_settings` (バックオフィス文脈): workflow_request_id (PK)、task_type、assigned_department、request_type_name、
    allowed_status_transitions (JSON・null は制限なし)、title。起票イベントの`backofficeTaskSettings`(申請時点の値)があり requiresTask=true の申請のみ。
    承認によるタスクの作成と遷移の判定は、この表だけを読む(申請種別マスタを読まない)。
  - 外部キーは付けない(自動名がMySQLの64文字制限を超えるため)。`workflow_requests`・`request_types`は読まない。
  - リリース時(対応表を新設した配備)は、既存の申請から作るため`read-models:rebuild`で全件作り直す(対応表は空で始まるため必須)。
- `attendance_day_leaves` (Projection。勤怠の休暇ビュー): id、leave_kind、leave_request_id、user_id、
  work_date、unit (full/am_half/pm_half/hourly)、hours、minutes、special_leave_type_id、workflow_request_id、
  request_status (submitted/approved/returned/cancelled)、cancellation_status (nullable。取消の申請中は`submitted`、終わったら`null`)、timestamps。unique(leave_kind, leave_request_id, work_date)、index(user_id, work_date)。期間・複数日の申請は日ごとに1行。
  差戻し・取消では行を削除せずrequest_statusを更新する(その申請の全行を更新する)(画面で履歴を追えるようにするため)。
  読み手は申請中・承認済みの行だけを扱う。`work_type`・勤怠日の休暇値の代わりに休暇の有無・種類・取得単位を持つ。
- `attendance_shift_swap_requests` (Projection。勤怠の振替休日ビュー。変更セット`20261205-month-submit-guard-and-shiftswap-reactor`): id、
  request_id (uuid。振替休日申請のID。一意)、employee_id (uuid)、target_date (date)、substitute_date (date)、
  status (pending/approved/returned/cancelled)、timestamps。unique(request_id)、index(employee_id, status)(明示名)。外部キーは付けない。
  `AttendanceShiftSwapRequestProjector`が振替休日申請文脈のイベント(`shift_swap.requested`で作成、`request_approved`/`request_returned`/
  `request_cancelled`で status を更新)だけから作る。承認・差戻し・取消でも行は削除せず、承認後も日付を保持する。
  読み手は月次勤怠の提出ガード(申請中=pendingで target_date または substitute_date が対象月に入る行。月をまたぐ振替は両月)、
  申請時の二重申請の判定(同じ日付のpendingがあれば拒否)、承認時の勤務予定の入れ替えのReactor(社員・対象日・振替先日を引く)。
  ShiftSwap文脈の`shift_swap_requests`は他の文脈が読まない。リリース時は新設の派生テーブルとして、リリース移行(完了済み・実装は削除済み。docs/27 3.15)の作り直しで既存の申請から作った。
- `attendance_special_leave_shortages` (Projection。勤怠側の特別休暇の残数不足ビュー。マイグレーション`2026_10_11_000003`): usage_id (PK)、
  user_id、work_date、special_leave_request_id、special_leave_type_id、used_days、used_minutes (nullable)、
  unallocated_days (承認で確定したときの未充当日数。0より大きい行が残数不足)。index(user_id, work_date)(明示名`att_sl_shortages_user_date_index`)。
  特別休暇口座のイベント(`special_leave_account.usage_designated`で行を作り、`usage_confirmed`で未充当日数を記録し、`usage_cancelled`で行を削除する)
  から勤怠のProjectorが作る。月次APIの`special_leave_balance_warnings`はこのビューを読み、`special_leave_usages`は読まない。
- `attendance_special_leave_types` (Projection。勤怠側の特別休暇の種別の読み取りビュー。マイグレーション`2026_12_05_000030`): id (PK・string(36)。種別のUUID)、
  name、requires_grant (boolean・既定 true)、is_active (boolean・既定 true。絞り込みには使わず、無効な種別の名前も引ける)、timestamps(作成・更新日時はイベントの発生時刻)。
  特別休暇の種別のイベント(`special_leave_type.created`で行を作る(upsert)・`special_leave_type.updated`で更新する(行が無ければ何もしない))から
  `AttendanceSpecialLeaveTypeProjector`が作る。勤怠の月次集計・残数警告(`SpecialLeaveBalanceWarningPolicy`)・Exportは`special_leave_types`を読まず、このビューを読む。
  作り直しは`read-models:rebuild`で埋める(デプロイ後に実行する。docs/27 3.16)。
- (撤去) `attendance_day_leave_paid_usages`・`paid_leave_request_usage_links`: 書き込み・読み取りが無くなったため
  マイグレーション`2026_10_11_000002`で撤去した(downで空のテーブルを復元する)。
- `paid_leave_usages`: `attendance_day_id`・`paid_leave_request_id`の外部キーと`stored_event_id`列を撤去(リリース時の
  撤去順は外部キー→索引。docs/32参照)。
- `special_leave_usages`: `usage_id` (nullable、unique)、`unallocated_days` (default 0) を追加。
  `attendance_day_id`をnullableにし、`attendance_day_id`・`special_leave_request_id`の外部キーと`stored_event_id`列を撤去。
- `special_leave_usage_allocations` (新設。口座の充当): id、usage_id (index)、grant_id (special_leave_grantsへの外部キー)、
  allocated_days、timestamps。unique(usage_id, grant_id)。
- `compensatory_leave_usages`: `usage_id` (nullable、unique)、`unallocated_days`・`unallocated_minutes` (default 0) を追加。
  `attendance_day_id`をnullableにし、`attendance_day_id`・`compensatory_leave_request_id`の外部キーと`stored_event_id`列を撤去。
- `compensatory_leave_usage_allocations` (新設。口座の充当): id、usage_id (index)、grant_id (index。外部キーなし)、
  allocated_days、allocated_minutes、timestamps。unique(usage_id, grant_id)。
- `compensatory_holiday_work_days` (新設。代休の口座側の休日出勤ビュー。計算イベントから作る。手動付与の
  休日出勤の確認に使う): id、user_id (users)、work_date、is_holiday_day、work_minutes、timestamps。
  unique(user_id, work_date)。
- `compensatory_leave_grants`: `attendance_day_id`のユニーク制約と外部キーを撤去。
- `compensatory_grant_day_views` (Projection。勤怠側の代休付与表示): grant_id (PK)、user_id (index)、work_date、
  granted_days、granted_minutes (nullable)、status (draft/confirmed/cancelled)、used_days、used_minutes (nullable)、
  index(user_id, work_date)。月次APIの代休付与表示を利用者×日付で持つ。
- `compensatory_grant_day_view_allocations` (Projection): (usage_id, grant_id) (PK)、allocated_days、
  allocated_minutes、index(grant_id)。
- `leave_attendance_rate_days` (Projection。有給の出勤率ビュー、利用者×日付): id、user_id、work_date、
  is_working_day (分母)、has_attended (分子の出勤)、full_leave_kinds・partial_leave_kinds (json)。unique(user_id, work_date)。
- `leave_attendance_rate_leaves` (Projection): id、leave_kind、leave_request_id、user_id、work_date、unit、
  workflow_request_id (nullable)、request_status。
  unique(leave_kind, leave_request_id, work_date)、index(user_id, work_date)。期間・複数日の申請は日ごとに1行。
- `leave_attendance_rate_attendance_days` (Projection): id (勤怠日ID、PK)、user_id、work_date、has_clocked_out。
  index(user_id, work_date)。
- `special_leave_attendance_rate_days`・`special_leave_attendance_rate_leaves`・`special_leave_attendance_rate_attendance_days`
  (特別休暇の出勤率ビュー、有給と同じ列。`special_leave_attendance_rate_days`は`work_style_id` (nullable。自動付与の
  勤務形態の絞り込み用)を持つ)。索引名は64文字制限内に明示名を付けている。

### 作り直しで撤去した列(マイグレーション `2026_10_11_000001`)

`stored_events`の作り直し(変更セット論点18。`docs/27-release-runbook.md` 3.1)で旧系統が不要になったため、次の列を撤去した。
撤去の際は索引を先に外す(これらの列に外部キーは付いていない)。

- `paid_leave_grants`: `original_granted_days`・`cutover_metadata`(移行の監査列。cutoverの情報はイベントの`meta`に残る)。`source`は残す。
- `paid_leave_requests`: `input_source`(申請の入力系統)。
- `paid_leave_usages`・`special_leave_usages`・`compensatory_leave_usages`: `stored_event_id`(旧系統の冪等性列。口座集約の消化記録は`usage_id`で冪等にする)。
- `attendance_day_leaves`: `source`(休暇ビューの系統)。
- `leave_attendance_rate_leaves`・`special_leave_attendance_rate_leaves`: `source`(出勤率ビューの系統)・`usage_id`(cutover後の有給の消化記録→行の対応)。

## expense_categories (経費区分マスタ。イベントソーシング対象外の通常のEloquent CRUD)

- id
- code (一意)
- name
- description (nullable)
- entry_mode (`batch` = 交通費専用のまとめ入力ツール / `single` = 区分専用の1件入力フォーム)
- field_definitions (nullable, JSON。区分固有の入力項目定義
  `[{key, label, type, required, options?}, ...]`。`expense_items.attributes`に保存できる
  キーをここで定義したものだけに限定する)
- evidence_type_default (`fact_reference_available` / `receipt_required` / `receipt_optional`)
- account_code (nullable。freee/MoneyForward等の会計クラウドに取り込む際の勘定科目コード。
  UC-X012の会計CSV出力で使用)
- tax_category (nullable。税区分。インボイス制度の適格請求書等区分を含む。法務判断が必要な値の
  ためマスタ側に持たせ、コードにハードコードしない)
- receipt_required_threshold (nullable)
- approval_skip_threshold (nullable)
- is_active
- created_at / updated_at

## expense_claims (経費精算ヘッダー。正データ)

UC-X010〜UC-X012: 通勤費・業務交通費・その他経費すべてを扱う単一ドメイン。主キーはUUID
(`ExpenseClaimAggregate`が発番)。承認とバックオフィス処理は別ステータス系列
(`backoffice_tasks`)で管理するため、ここでの`status`は承認フローのみを表す
(docs/06〜/30-usecases-expense.md)。

- id (UUID)
- is_rejection (boolean、既定false。`status`=`returned`が承認者の却下によるか。印なしは差戻し。変更セット`20261224-rejection-display-business`)
- employee_id (→ users)
- title (nullable)
- period_from / period_to (明細の`usage_date`の最小値・最大値から算出する派生値)
- status (承認フローの状態)
- approver_user_id (nullable, → users)
- total_amount
- submitted_at / approved_at (nullable)
- locked_at / unlocked_at (nullable。提出時ロック中かどうかの判定に使う)
- created_at / updated_at

## expense_items (経費明細。正データ)

UC-X004〜UC-X009: 通勤費・業務交通費・その他経費(宿泊費・会食・消耗品等)を単一のデータ構造で
表現する。添付ファイルは新規テーブルを持たず、`attachments`を`owner_type='expense_item'`として
再利用する。

- id (UUID)
- claim_id (→ expense_claims)
- category_id (→ expense_categories)
- usage_date (nullable)
- description (nullable)
- amount
- project_id (nullable)
- evidence_type
- fact_reference_type / fact_reference_id (nullable)
- commuting_deduction_amount (定期区間との重複自己申告分の控除額)
- payment_bearer (`employee` / `company` / `corporate_card` / `customer` / `other`)
- reimbursement_amount (会社から社員への返金額。派生値。`payment_bearer`が`employee`の場合のみ)
- attributes (nullable, JSON。区分固有の入力項目値。`expense_categories.field_definitions`で
  許可されたキーのみ)
- created_at / updated_at

## assets (備品本体。正データ)

docs/34-usecases-asset-management.md参照。`App\Domain\Asset\Aggregates\AssetAggregate`
(UUID主キー、呼び出し元採番)がこのテーブルに対応する唯一のAggregate。貸出品・設置品を
`management_type`で1つのテーブルにまとめ、状態は貸出用・設置用で別カラム
(`lending_status`/`installation_status`)を持つ(`changesets/20260830-equipment-management/spec.md`
論点3)。

- id (UUID)
- asset_no (一意。管理番号。不変。手入力または`asset_number_rules`による自動採番で
  登録時に確定する)
- name
- category
- serial_number (nullable)
- management_type (`lending` / `installation`)
- lending_status (nullable。`available` / `loaned` / `repair` / `lost` / `disposed`。
  `management_type=lending`の場合のみ値を持つ)
- installation_status (nullable。`stored` / `installed` / `repair` / `lost` / `disposed`。
  `management_type=installation`の場合のみ値を持つ)
- lending_method (nullable。`self_service` / `backoffice` / `approval`。貸出品のみ)
- default_location_text (nullable, text。貸出品の通常配置場所。貸出中でも不変。履歴は
  `asset_default_location_changes`で追跡する。`self_service`にするにはこれが設定済みである
  必要がある)
- qr_token (一意。QRコードの中身となるランダムトークン。再発行(`ReissueAssetQrCode`)時のみ
  値を差し替える。`asset_no`・履歴は変更しない)
- current_loan_id (nullable, UUID, → asset_loans。現在アクティブな貸出。`asset_loans`テーブル
  作成後に外部キー制約を追加)
- notes (nullable, text)
- created_at / updated_at

削除(`DeleteAsset`)はこのテーブルから物理削除するが、`stored_events`は変更しない。廃棄
(`DisposeAsset`)は行を残し`status=disposed`のまま検索・一覧対象にも表示する。

## asset_number_rules (管理番号の自動採番ルール。マスタ)

docs/34-usecases-asset-management.md「管理番号の自動採番」参照。カテゴリごとに1行、
加えて`is_default=true`の行を最大1件持てる(未一致カテゴリ用のフォールバック)。
`AssetNumberRule`はEloquentモデルであり`stored_events`を正とするテーブルではないが、
作成・変更・連番払い出しは`AssetNumberRuleConfigured`/`AssetNumberIssued`イベントとして
`stored_events`にも監査目的で記録する(`changesets/20260831-asset-management-refinement/spec.md`
論点1・論点10)。

- id
- category (nullable, unique。`is_default=true`の行のみ`NULL`。`is_default`行を複数
  作れないことはアプリ層(`ConfigureAssetNumberRuleHandler`)で保証し、DB制約では
  持たない)
- prefix (例: `NPC`)
- digit_count (unsigned tinyint。既定5。ゼロパディング桁数)
- next_number (unsigned int。既定1。次に払い出す連番。行ロックしてから払い出し・
  インクリメントする)
- is_active (boolean。既定true。falseのルールは採番に使わず、デフォルトへフォールバックしない)
- is_default (boolean。既定false)
- created_at / updated_at

## asset_default_location_changes (貸出品の通常配置場所の変更履歴)

- id
- asset_id (→ assets)
- location_text (text)
- changed_by_user_id (→ users)
- changed_at(DATETIME・NOT NULL・既定値なし)

## asset_placements (設置品の設置/保管場所の履歴。現在有効な1件+履歴)

貸出品の`default_location_text`(単一の現在値)とは意味が異なり、設置品は「開始/終了」を
持つ区間の連続として設置場所を表現する(spec 論点5)。

- id
- asset_id (→ assets)
- location_text (text)
- started_at(DATETIME・NOT NULL・既定値なし)
- ended_at (nullable。nullなら現在有効な設置)
- started_by_user_id (→ users)
- ended_by_user_id (nullable, → users)

## asset_loans (貸出の正データ)

`asset.loaned`イベントの`loanId`をそのまま主キーにする。`self_service`/`backoffice`/`approval`
いずれの貸出方式でも同じ形状で記録する(spec 論点1)。

- id (UUID。`asset.loaned`の`loanId`)
- asset_id (→ assets)
- user_id (→ users。借用者)
- loan_request_id (nullable, UUID。`approval`方式で承認済み申請に基づいて貸与した場合のみ
  `asset_loan_requests.id`を指す。外部キー制約なし)
- loaned_at(DATETIME・NOT NULL・既定値なし)
- expected_return_at (nullable)
- loaned_by_user_id (→ users)
- returned_at (nullable)
- returned_by_user_id (nullable, → users)
- return_note (nullable, text)

## asset_loan_requests (貸出申請。読み取り専用Projection)

書き込みロジックを持たない純粋なProjection。`request_types.code=asset_loan`の
`workflow_requests`側イベント(`workflow_request.submitted`/`.approved`/`.rejected`/
`.withdrawn`/`.cancelled`)と`asset.loaned`(`loanRequestId`あり)を購読する
`App\Domain\Asset\Reactors\AssetLoanRequestOnWorkflowRequestReactor`/
`AssetLoanRequestOnAssetLoanedReactor`が更新する。`id`は`workflow_requests.id`と同一(1対1)。

- id (UUID。`workflow_requests.id`と同一)
- asset_id (→ assets)
- applicant_user_id (→ users)
- approver_user_id (nullable, → users)
- status (`pending` / `approved` / `rejected` / `withdrawn` / `cancelled` / `lent`)
- purpose (nullable, text)
- submitted_at (nullable)
- approved_at (nullable)
- rejected_at (nullable)
- rejection_reason (nullable, text)
- withdrawn_at (nullable)
- cancelled_at (nullable)
- lent_at (nullable。`asset.loaned`の`loanRequestId`がこの申請を指した時点)
- created_at / updated_at

## attachments

- id
- owner_type
- owner_id
- uploaded_by
- file_name
- stored_path
- mime_type
- file_size
- created_at / updated_at

## agreement_36_rules (36協定ルールマスタ)

- id
- name
- monthly_limit_minutes (原則: 月45時間=2700分)
- monthly_limit_with_special_clause_minutes (特別条項発動時の月間上限。例: 100時間=6000分)
- yearly_limit_minutes (年間上限。例: 720時間=43200分)
- special_clause_max_times_per_year (特別条項を適用できる回数の上限。例: 6回)
- effective_from / effective_to
- created_at / updated_at

法定外残業の月次累計に対する警告閾値の判定に使う (docs/13-usecases-notification.md UC-N001)。
値は法令・労使協定の内容に応じて変わるため、`MonthlyOvertimeCalculator`の月60時間
(労基法37条の割増率区分、docs/07-usecases-attendance.md)とは別のマスタとして扱う。
最終的な数値設定は社労士確認を前提とする (docs/08-usecases-calendar-shift.md、
docs/20-implementation-notes.md と同様の注記)。

## notifications (通知一覧のProjection)

- id
- recipient_user_id
- notification_type (`approval_request` / `return` / `approval_completed` /
  `backoffice_task_assigned` / `paid_leave_expiry_warning` / `five_day_obligation_warning` /
  `month_end_unsubmitted` / `month_close_deadline_warning` / `punch_inconsistency` /
  `overtime_36agreement` / `pending_approval_reminder`)
- subject_type / subject_id (対象への参照。例: `attendance_day` / `workflow_request`)
- title
- summary
- detail_url
- queued_at(DATETIME・NOT NULL・既定値なし。`notification.queued`の`queuedAt`をそのまま入れる)
- sent_at (nullable)
- confirmed_at (nullable。本人が通知一覧またはメールのリンクから確認した日時)
- resolved_at (nullable。対象の不備・申請そのものが解消された日時。confirmed_atとは独立に更新される)
- created_at / updated_at

`stored_events`の`notification.queued` / `notification.sent` / `notification.confirmed`
イベントから再生成できるProjection (docs/13-usecases-notification.md)。`resolved_at`は
対象ドメイン側の状態変化(日次編集の完了、申請の承認等)をトリガーに更新する。

## admin_command_runs (運用コマンド・自動判定の実行の記録)

運用コマンド画面(`#[AdminExecutable]`のコマンド)の実行履歴と、有給付与予定の自動判定(`paid-leave:assess-schedules`)・
ReadModelの作り直し(`read-models:rebuild`)の実行の記録。運用の記録で、業務の状態ではない(イベントにしない)。運用コマンドの記録は実行役`admin-commands:run-pending`(`AdminCommandRunner`)が、自動判定のコマンド自身が更新する。作り直しはCLIから直接実行した場合に自分で記録(依頼者なし)を作る。

- id (uuid)
- command_name
- parameters (json。自動判定は`{"trigger": "schedule"|"manual"}`、作り直し(`command_name = 'read-models:rebuild'`)は`{"dry-run": bool}`(オプション名。CLIからの直接実行の記録も同じ)
- status (`queued`/`running`/`succeeded`/`failed`。既定`queued`)
- requested_by_user_id (nullable。`users.id`。定期実行(自動判定のスケジュール)はnull)
- started_at / finished_at (nullable)
- exit_code (nullable)
- output (nullable。先頭の100000文字だけを残す)
- error_message (nullable)
- summary (json nullable。コマンドが書く集計。自動判定は`{targets, assessed, eligible, not_eligible, needs_review, failed}`の件数。
  出力の切り詰めに左右されない。作り直し(コマンドが書く。出力の表と同じ内容)は`{"dry_run": bool, "tables": [{"table", "before", "after", "changed"}], "changed_tables": int}`。
  `before`/`after`は作り直し前後の行数、`changed`は`ReadModelFingerprinter`のハッシュが変わったか。一覧外(`NOT_READ_MODELS`)のテーブルは含めない)
- created_at / updated_at
- index(command_name, status)

作り直しの`running`の記録は、心拍(`Cache::store('file')`のキー`read-model-rebuild:heartbeat`。DBキャッシュはトランザクションの中の書き込みが
他から見えないため使わない)が10分以内の間だけ「実行中(メンテナンス中)」とみなす(判定は読むだけで、記録は書き換えない)。
実行役は起動時に残っている`running`の記録(運用コマンドのもの)をすべて失敗(「応答がないため失敗とみなしました」)にする。
`admin_command_runs`は作り直しの対象(`ReadModelTableLister`の一覧)ではなく、作り直しで空にならない。

## テーブル分類の考え方

| 分類 | テーブル | 特徴 |
|---|---|---|
| EventStore (正) | `stored_events` | 全ドメインイベントの唯一の正。削除・改変しない。 |
| マスタ | `request_types`, `company_calendars`, `company_calendar_years`, `company_calendar_days`, `company_calendar_day_sources`, `holiday_calendar_sources`, `holiday_calendar_events`, `employment_categories`, `work_styles`, `shift_patterns`, `rotation_patterns`, `rotation_pattern_items`, `system_settings`, `device_roles`, `device_scopes`, `agreement_36_rules`, `expense_categories` | 管理者が設定するデータ。規約上の分類は下表(CLAUDE.md 原則18・docs/03 3.11)。`system_settings`は直接更新するが監査イベントを記録する(業務設定は例外ではなく候補E6で移す対象)。 |
| 正データ (書き込み対象) | `users`, `workflow_requests`, `backoffice_tasks`, `employee_calendar_entries`, `employee_rotation_assignments`, `calendar_bulk_operations`, `calendar_bulk_operation_targets`, `attendance_days`, `attendance_breaks`, `attendance_leave_segments`, `legal_holiday_designations`, `paid_leave_grants`, `attachments`, `authentication_keys`, `application_integrations`, `integration_scopes`, `monthly_attendance_drafts`, `attendance_import_sessions`, `attendance_import_items`, `field_provenances`, `expense_claims`, `expense_items` | Command経由でのみ更新。 |
| 参考ログ (正ではない) | `attendance_punches` | 矛盾があっても記録される生ログ。矛盾なく組み立てられた場合のみ正データ (`attendance_days`) に反映される。 |
| 観測値(直接書く。イベントを経ない) | `device_heartbeats` | 端末の疎通確認の状態(`POST /devices/heartbeat` が直接書く)。業務の事実ではなく、Projector も書かないため、作り直しの対象外(`ReadModelTableLister` に入らない)。 |
| Projection (再生成可能) | `oauth_client_states`(OAuth2クライアントの信頼・ブロック・リフレッシュトークンの更新方式。`oauth_client.*`イベントが正), `oauth_auto_trust_rules`(自動信頼ルール。`oauth_auto_trust_rule.*`イベントが正), `devices`(owner_type を問わない)・`paid_leave_usages`・`authentication_key_device_rules`(イベントが正。表はProjectorが書くReadModel。`authentication_key_device_rules`は書き手が無く読み取りのみ), `attendance_daily_calculations`, `attendance_months`, `notifications`, `paid_leave_requests`(休暇申請文脈のProjector)、`attendance_day_leaves`・`leave_request_workflow_links`・出勤率ビュー・代休の付与ビュー(下記「休暇まわりの新設テーブル」) | `stored_events` + 正データから再計算できる派生データ。`projections:rebuild`で再生成できる。 |

#### マスタの規約上の分類(CQRS・Event Sourcing 適用規約。docs/03 3.11)

分類: 業務マスター(イベント管理) / 参照用名称マスター(規約2の6条件を全て満たす。イベント管理の対象外) / 非業務設定(技術設定。対象外) / 技術的な記録。判断できないものは「要確認」とし、本表では分類を確定させない。

| テーブル | 規約上の分類 | 根拠・備考 |
|---|---|---|
| `request_types` | 業務マスター | 申請種別(適用例: 必要)。申請の識別・制御に使う。`request_type.created/updated`のイベントで管理し、`RequestTypeProjector`が書く(変更セット `20261205-request-type-events`)。 |
| `company_calendars` | 業務マスター | 会社カレンダー(適用例: 必要)。営業日・休日の決定。spatie方式のアグリゲートでイベント管理済み。 |
| `company_calendar_years` | 業務マスター | 会社カレンダーの年度。同上。 |
| `company_calendar_days` | 業務マスター | 会社カレンダーの日。同上。 |
| `company_calendar_day_sources` | 業務マスター | 会社カレンダー日の生成元。休日判定の根拠になるため業務データ。 |
| `holiday_calendar_sources` | 要確認 | 祝日iCalendarの取得元(外部サービスの接続先として非業務設定に当たる面がある)と、休日判定の入力としての面がある。どちらに置くかは未決定。 |
| `holiday_calendar_events` | 要確認 | 祝日iCalendarの同期結果。休日判定に使われるため業務データに当たる面がある。`holiday_calendar_sources` と合わせて未決定。 |
| `employment_categories` | 業務マスター | 雇用区分。残業計算・適用除外の判断の入力に当たる(docs/16 の記述では単独では決定しない)。判断への影響があるため業務ドメイン。 |
| `work_styles` | 業務マスター | 勤務形態(適用例: 必要)。勤怠計算。 |
| `shift_patterns` | 業務マスター | 勤務予定の基になるパターン。勤怠の判断に使う。 |
| `rotation_patterns` | 業務マスター | 交代制勤務のローテーションパターン。勤務予定に影響。 |
| `rotation_pattern_items` | 業務マスター | 同上(`rotation_patterns` の明細)。 |
| `system_settings` | 要確認 | 項目ごとに業務設定と非業務設定が混在する。業務設定の項目は例外ではなくE6で各ドメインのイベントへ移す。項目ごとの分類は E6 の変更セットで行い、本変更では分類しない。 |
| `device_roles` | 業務マスター | 端末の役割。端末の操作の権限に当たる(適用例: ロール・権限 = 必要)。 |
| `device_scopes` | 業務マスター | 外部端末に付与するAPIスコープ。権限に当たる。 |
| `agreement_36_rules` | 業務マスター | 36協定の上限ルール。残業の制約に当たる(原則8: 法務判断の値)。 |
| `expense_categories` | 業務マスター | 経費種別(適用例: 必要)。現状は `expense_categories` 節のとおりイベント管理の対象外で直接更新しており、規約上は違反。是正は候補E7で扱う。 |

会社カレンダー・従業員予定関連(`company_calendars`/`company_calendar_years`/`company_calendar_days`/
`employee_calendar_entries`/`calendar_bulk_operations`等)の状態変更は、既存の
`CompanyCalendarAggregate`(現行の`WorkCalendarAggregate`)・`EmployeeCalendarEntryAggregate`
(現行の`EmployeeShiftAssignmentAggregate`)が**既にspatie方式(`Spatie\EventSourcing\AggregateRoots\AggregateRoot`
+ `ShouldBeStored`、新`stored_events`テーブル)で実装済み**のため、新設する
`CompanyCalendarYearAggregate`・`HolidayCalendarSourceAggregate`・`CalendarBulkOperationAggregate`
等もこれに揃えてspatie方式を使う(`legacy_stored_events`は使わない)。docs/29の移行方針の
「未移行ドメインはレガシー方式のまま」という原則の例外ではなく、このドメインは既に移行済み
という位置づけになる。
