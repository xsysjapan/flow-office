# 3. アーキテクチャ方針

## 3.1 書き込みと読み取りを分離する

書き込みは Command → CommandHandler → EventStore の流れにする。

読み取りは Projection Table を参照する。

```
Command
  ↓
CommandHandler
  ↓
EventStore
  ↓
Projector
  ↓
Projection Table
  ↓
Controller / UI
```

## 3.2 EventStore を正とする

業務イベントは `stored_events` に保存する。

Projection は画面表示用の派生データであり、再生成可能なものとして扱う。

直接書いてよい表は次の例外に限る(それ以外の正データ・ReadModelは Command → EventStore を経由して書く。一覧は docs/16 の「テーブル分類」)。
- `system_settings`: 管理者専用APIから直接更新する。同一トランザクションで監査イベントを `stored_events` へ記録する。
- `device_heartbeats`: 端末の疎通確認の状態(最終通信日時・アプリのバージョン)。業務の事実ではない観測値のため、イベント化せず直接書く。Projector が書かないので作り直しの対象外。

## 3.3 勤怠の正は日次実績・勤務予定・有給付与

勤怠では以下を正とする。

- 勤務予定: `employee_calendar_entries`
- 勤務実績: `attendance_days` / `attendance_breaks`
- 有給付与: `paid_leave_grants`
- イベント履歴: `stored_events`

月次勤怠はこれらの集計結果であり、直接の入力元にはしない。

`attendance_punches` (打刻ログ) は正ではない。ICカード端末やモバイル端末など複数の経路から
届く打刻を、矛盾があっても必ず記録できる参考ログであり、矛盾なく1日分の勤務として組み立て
られた場合にのみ `attendance_days` / `attendance_breaks` に反映される
(docs/07-usecases-attendance.md UC-A012)。日次の記録(`attendance_days`)こそが最終的な
整合性を保証する正データであることに変わりはない。

## 3.4 日時の扱い: 内部はナイーブ、APIは常にオフセット付き、勤務実績は勤務日ごとに現地時刻を持つ

システムは複数のタイムゾーンで働く社員、および海外出張などで勤務日ごとに現地時刻が変わる
社員を前提とする。日時の扱いは以下のルールに統一する。

- **DB内部はタイムゾーンなし(ナイーブ)の壁時計時刻で保存する**。datetimeカラムはDBカラム
  自体にタイムゾーンを持たせず、常に「その値の文脈における現地時刻」の数字をそのまま保存する。
- **APIで使われる日時型は、リクエスト・レスポンスの両方で必ずオフセット付きISO8601
  (例: `2026-07-10T21:00:00+09:00`)とする**。オフセットなしの日時文字列はAPIの入力として
  拒否する。ただし、どのオフセットを使うかは以下の2系統に分かれる。

### 一般的な日時(last_login_at, submitted_at 等)

- ナイーブな壁時計時刻は、**システムのデフォルトタイムゾーン**(`system_settings.default_timezone`)
  における現地時刻として保存・解釈する。API出力時のオフセットもこのタイムゾーンを使う。
- **タイムゾーンはユーザーごとに保持する**(`users.timezone`)。これは画面表示専用の設定であり、
  APIが返す絶対時刻(ISO8601)を画面でどのタイムゾーンに変換して見せるかを決める
  (画面表示する時間はユーザーのタイムゾーンの時間)。
- **新規ユーザーはシステム設定のデフォルトタイムゾーンで作成する**(`system_settings.default_timezone`)。
  SSO初回ログイン・MS365同期のどちらで作成される場合も同じ既定値を使う。既存ユーザーの
  タイムゾーンはMS365同期・SSO再ログインで上書きしない([UC-002](./06-usecases-auth.md#uc-002-ms365ユーザーを同期する))。
  管理者は [UC-003](./06-usecases-auth.md#uc-003-システム設定default_timezoneを管理する) で
  デフォルトタイムゾーンを変更できる。

### 勤怠の勤務実績(attendance_days / attendance_breaks / attendance_punches)

- 勤務実績の日時(`actual_start_at` / `actual_end_at` / 休憩 / 打刻)は、社員本人の既定
  タイムゾーン(`users.timezone`)ではなく、**その勤務日自身が保持するUTCオフセット**
  (`attendance_days.utc_offset_minutes` / `attendance_punches.utc_offset_minutes`、分単位の整数)
  で解釈する。海外出張などで深夜残業の判定に使う「現地時刻」が勤務日ごとに変わるため、
  固定のタイムゾーン名では表現できない。
- 画面から入力・打刻デバイスから送信されるオフセット付きISO8601は、タイムゾーン変換をせず
  「入力された通りの現地時刻」としてそのまま保存し、そのオフセットを勤務日/打刻に記録する。
  1つの勤務日に複数の異なるオフセットが混在することは許さない(1回の編集で送る全ての時刻は
  同じオフセットである必要がある。打刻は複数件が集まって初めて1日分の勤務として組み立てる
  ため、その全件のオフセットが一致しない場合は矛盾ありとして日次勤怠に反映しない)。
- 画面表示も、社員本人の既定タイムゾーンには変換せず、その勤務日に記録されたオフセットの
  ままの時刻を表示する(※勤務時間は当該作業日のオフセット時間で表示)。

いずれの系統も、変換ロジックは `App\Support\LocalDateTime` に集約し、個々のCommandHandler・
Controller・Resourceが直接タイムゾーン変換を書かないようにする。

「今日」の判定(出勤時にどの `work_date` に属するか等)は、サーバーやUTCの日付ではなく、
その社員の `users.timezone` における現在の日付を基準に行う(勤務実績のオフセットとは別の
話であることに注意。「今日」の判定は今まさに出勤しようとしている社員本人の基準時刻であり、
既に確定した勤務実績のオフセットは事後的に勤務日ごとへ個別に記録される)。

## 実装上のポイント

- CommandHandler はドメインルールを検証した上で、必ず1つ以上のイベントを `stored_events` に
  追記する。イベントを書かない状態変更は存在しない。
- Projector はイベントを購読し、Projection Table (読み取り専用の非正規化テーブル) を更新する。
  Projection は障害時・スキーマ変更時にイベントから再生成できる設計にする
  (再生成コマンド `projections:rebuild` のようなものを Phase 1 で用意する)。
- Controller / UI は Projection Table のみを参照し、書き込みは Command 経由のみとする。
- `attendance_daily_calculations` や `attendance_months.snapshot_json` のような集計結果も
  Projection の一種であり、日次実績・勤務予定・有給付与から再計算可能であることを保証する。

### 集約ルート自体をProjector化する場合は主キーをUUIDにする

`workflow_requests` / `backoffice_tasks` のように、テーブル自体が集約ルート(行の作成イベントも
含めて全ライフサイクルをイベントから再生成したい対象)である場合、主キーをDB自動採番の
連番にしてはいけない。CommandHandlerは「行を作ってIDを確定させてからイベントに書く」しか
できず、作成イベント自体はProjectorの再生パスに乗らない(Projectorはイベントを見てから行を
作る側なので、イベントに書くべきIDがまだ存在しないという鶏卵問題になる)。

そのため、こうした集約ルートは主キーをコマンド側で生成できるUUID(Eloquentの`HasUuids`)に
する。UUIDはDBへの書き込みなしに生成できるため、CommandHandlerは行を直接作らず「UUIDを
発番してイベントに積む」だけで済み、行の新規作成も含めて対応するProjectorに完全に委ねられる。
`WorkflowRequestProjector` / `BackOfficeTaskProjector` がこのパターンの実装例
(`.claude/skills/add-projection`参照)。

一方、1回のCommandHandlerが複数の文脈(集約・テーブル)にまたがる副作用を持つ場合は、
CommandHandlerが他の文脈の正データを直接読み書きせず、自文脈の集約だけを書き込み、
他の文脈へはイベントで伝える(3.10節・設計原則15)。以前の「複数集約にまたがる副作用は
CommandHandlerが直接読み書きする」という方針は、休暇まわりの変更(変更セット
`20261009-keep-leave-work-type-on-edit`)で廃止した。休暇の申請Handlerは勤怠日・残数・他の
休暇申請を直接読み書きせず、それぞれの文脈がReactorで反応する。

## 3.5 操作経路と業務ロジックを分離する(Web/Android打刻リーダー/個人端末/外部端末/API/MCP共通)

勤怠を操作できる入口(操作経路、`OperationChannel`)は複数存在する。

- Webアプリ画面 (`web`)
- モバイルアプリ・個人端末 (`personal_device`)
- 共有Android打刻リーダー等の組織共有端末 (`shared_device`)
- NFCリーダー・生体認証端末などの外部端末 (`external_device`)
- 個人が登録するAPI/MCPクライアント (`api` / `mcp`)
- 管理者のWeb操作 (`admin_web`)

**入口ごとに勤怠計算ロジックを持たせない**。どの経路から来た操作であっても、最終的には
必ず既存の Command → CommandHandler → EventStore の流れ(3.1節)に集約し、`AttendanceCalculator`
等の計算ロジックは1つだけに保つ。新しい経路(端末、MCPサーバー等)を追加する際、その経路専用の
Controller/認証層を用意すること自体は構わないが、その先で呼び出す `RecordAttendancePunch` /
`EditAttendanceDay` 等のCommand・Handlerは既存のものを再利用し、経路ごとに計算ロジックを
複製・分岐させない(`docs/23-usecases-devices.md` の端末ドメイン、`docs/25-usecases-integrations-mcp.md`
のMCPサーバーの責務を参照)。

具体例: WEB画面の出退勤ボタン(UC-A001〜A004)も、共有端末・個人端末(UC-A020)と同じ
`RecordAttendancePunch`コマンド・`AttendanceDayPunchSyncer`を経由する(`WebPunchDispatcher`)。
WEB画面のControllerフォームHandlerで持つのは「本日は既に出勤処理済み」等の画面固有の事前
検証のみで、状態遷移・休憩の組み立て・標準休憩の自動補完・日次計算のロジックは
`AttendanceDayPunchSyncer`の1箇所に保つ。

操作主体(誰が)と操作経路(どこから)・対象ユーザー(誰の勤怠か)は、`attendance_punches`
その他の正データ・イベントpayloadに常に区別して記録する(3.7節、`docs/17-events.md`参照)。
共有端末では認証キーから解決した本人が操作主体、管理者が代理操作した場合は管理者が操作主体、
MCP経由の場合はユーザー本人(Claude等のAIアプリはあくまでクライアントであり操作主体にはならない)
となる。

## 3.6 打刻と勤怠編集を区別する

「打刻」と「勤怠編集」は目的が異なる別の操作として扱う。

- **打刻**: その場で発生した事実の記録(出勤・休憩開始・休憩終了・退勤)。`attendance_punches`
  への追記のみで、既存行を削除・上書きしない(UC-A012〜UC-A014、docs/07参照)。
- **勤怠編集**: 過去または任意日時に対する勤怠情報の作成・修正(出退勤時刻の補完、休憩時間の
  追加、勤務場所の登録、作業内容の登録、月次勤怠の一括作成、修正申請)。`attendance_days`を
  対象とし、打刻ログを参照しながら日次勤怠を補正する操作として扱う(UC-A005/UC-A016参照)。

月次一括作成(`docs/26-usecases-monthly-import.md`)や作業報告書インポートも「勤怠編集」に
分類され、打刻ログを書き換えることはない。

## 3.7 AIは勤怠ルールを決定しない

Claude等のAIアプリケーション・MCPサーバーが担当してよいのは次に限る。

- 作業報告書の読解・日別勤務情報の抽出
- 勤怠入力候補(下書き)の生成
- 不足情報や矛盾のユーザーへの説明
- MCPツールの選択、ユーザーとの対話

次の判定・計算は必ず勤怠管理API(既存の`AttendanceCalculator`・CommandHandler群)側で行い、
AIやMCPサーバー側に重複実装しない。

- 所定労働時間・法定内残業・法定外残業・深夜時間・休日労働の判定/計算
- 休憩不足・重複打刻・休暇との矛盾の検出
- 月次締め状態の確認、勤怠申請可否の判定
- 権限判定

## 3.8 承認は状態遷移の橋渡しであり、承認という行為自体は取り消さない

承認(`*.approved`イベント)は「未確定→確定」等のステータス遷移を引き起こすトリガーに
過ぎない。承認そのものを取り消す・書き換える操作は設けない。状態を巻き戻したい場合は、
「承認取消」ではなく差戻し・取消・巻戻しといった別の専用Command/Eventとして新しい状態
遷移を`stored_events`に追記する(3.2節参照)。既存の承認イベントは削除・書き換えの対象と
しない。

締め後(ロック後)の状態を戻す操作は権限を限定する(例: 管理者・バックオフィス担当者のみ)。
申請者自身の通常操作としては提供しない(`CancelPaidLeaveRequestHandler`の
`isAdminAction`分岐、`docs/09-usecases-paid-leave.md`「実装上のポイント」参照)。

そのため`AI_INFERRED`(AI推定)な値は、それだけでは正データとして確定させず、必ず
`field_provenances`(項目ごとの値の出所、docs/26参照)で出所を保持し、ユーザー確認
(`USER_CONFIRMED`)を経てから月次勤怠として申請できるようにする(docs/26-usecases-monthly-import.md
「AI生成値の出所管理」参照)。

## 3.9 「申請(ワークフロー)」と「業務」を分離する

「申請」(誰が・何を・いつ申請し、誰が承認するかという進行状況)はドメインを横断して
統合的に扱う仕組み(`workflow_requests`)として設計する。一方、各ドメイン固有の
未確定ステート・金額計算・残高計算・確定処理などの「業務」ロジックは、統合ワークフロー
側に混入させず専用ドメイン(`App\Domain\PaidLeave`/`CompensatoryLeave`/`ShiftSwap`/
`Expense`等)に留める。両者は`workflow_requests.subject_type`/`subject_id`のような
ポリモーフィック関連で連携するに留め、統合ワークフロー側のテーブル・イベントに業務固有の
詳細な計算結果を持たせない(docs/10-usecases-workflow.md「実装上のポイント」の
振替休日申請・代休申請の実装例を参照)。

業務によっては、承認ワークフローを経由せず直接処理される「申請不要」のケースがある
(例: 代休の「付与」は勤怠実績から自動導出されるため申請不要だが、「消化」は申請制、
`compensatory_leave_requests`テーブルのコメント参照)。統合ワークフローの仕組みは
「申請が実際に発生したケースのみ」を扱うものとして設計し、申請不要で自動導出・自動確定
される業務データを無理に`workflow_requests`側に取り込まない。

## 3.10 文脈間はイベントで連携する(コレオグラフィー、設計原則15)

文脈(集約・テーブルの所有単位)は、自分の集約・テーブルだけを書き込む。他の文脈の集約を
操作したり、他の文脈のテーブル(ReadModelを含む)を直接読み書きしたりしない。他の文脈の
変化には、そのイベントを購読して次のいずれかで反応する。

- Reactor: 自文脈のCommandを発行する(正データを変える)。
- Projector: 自文脈の読み取りビューを作る(派生データ)。

休暇まわりの文脈とその連携は次のとおり(変更セット`20261009-keep-leave-work-type-on-edit`の
文脈と責務)。

```
[申請・承認]  workflow_request.drafted/submitted/approved/returned/cancelled
      │ Reactor(休暇申請側)
      ▼
[休暇申請]   *_leave_request.requested/approved/returned/cancelled
      │ Reactor(残数側)                    │ Reactor(申請・承認側): 休暇申請の取消→ワークフロー取消
      ▼
[残数・使用] 利用者単位の口座集約(有給・特別・代休): 消化記録の作成・確定・取消、付与の残数

[休暇申請] ──Projector(勤怠側の休暇ビュー)・Reactor(勤怠側: 衝突・締めの検証、日次再計算)──▶ [勤怠]
             休暇ビュー(attendance_day_leaves)・月次集計は休暇ビューを読む
```

連携の向きは「申請・承認→休暇申請→残数・使用→勤怠」の一方向を基本とする。承認済みの休暇の取消の申請
(変更セット`20261128-leave-cancellation-request`)も同じ向きで、取消の申請のワークフロー
(`*_leave_cancellation`)の下書き・承認・差戻し・取消を休暇の文脈のReactor(休暇の申請自身のワークフローを受けるReactorとは
購読を分ける)が受け、休暇の集約の取消の申請の開始・終わり(承認なら休暇の取消)を記録する。対応表の用途(申請・取消)で、
取消の申請のワークフローが休暇の申請の連鎖(差戻し・取消・承認)に作用しない。逆方向は次の4つだけである。

- 休暇申請の申請(`*.shared`)→ワークフローの提出
- 取消の申請の開始(`*.cancellation_requested`)→取消の申請のワークフローの提出
- 休暇申請の承認(まとめ申請の兄弟)→兄弟ワークフローの承認
- 休暇申請の取消→ワークフローの取消(管理者の取消などで休暇が取り消されたとき、申請中の取消の申請のワークフローも自動で取り下げる)

このほか、勤怠→代休の口座(日次計算からの代休付与の同期、月次提出での付与確定)は、休暇の連鎖とは
別の向きの連携として維持する。

### 連携の横断ルール

- **入口は1つのCommand(設計原則17)**: API・MCP等の入口は、1回の呼び出しで1つのCommandだけをdispatchする。
  複数の集約・文脈にまたがる変更は、入口で複数のCommandを並べず、そのCommandのイベントを起点とする同期Reactorの
  連鎖で整合させる(全体が1トランザクションになり、途中の拒否で全体が戻る)。複数の変更を1回で受ける操作(まとめて
  保存等)は、その単位を1つのCommand(とイベント)として設計する。承認の要否などの業務の判定は入口に置かず、
  ドメイン(Handler・Aggregate・判定クラス)に置く。根拠: ユーザーの指示(2026-11-27)。
  - 既存の例外(入口で複数のCommandを発行している): 2026-11-28 時点で是正済み。
    - 変更セット`20261128-single-command-entrypoints`: 利用者詳細・ロール詳細のまとめて保存、ロールの複製、経費の明細のまとめて登録、
      週の残業の振分、休暇・振替休日の申請、付与予定の再判定。
    - 変更セット`20261128-bulk-operations`: 一括操作(バックオフィスの一括完了・担当の一括変更、申請の一括取消・承認の一括、
      休暇の手動付与、付与予定の一括付与、備品の一括操作)。一括は1つのCommandで、各件を同じ文脈の1件のCommandで行い、
      1件でも失敗したら全体を戻す(`BulkItemRunner`・`BulkOperationRejected`)。
    - 変更セット`20261128-remaining-entrypoints`: 利用者の作成と所属、カレンダーの作成と年度・年度の作り直し、端末の管理者の初回の登録と
      認証キー、グループの作成と初期ロール、経費の明細と添付、月次勤怠の承認・差戻し(ワークフローの経路だけ)。
  - 原則15の残り(経費・振替休日・月次勤怠)は解消済み(変更セット`20261129-workflow-link-tables`、2026-11-29): 経費精算・振替休日・勤怠の各文脈が
    自分の対応表(`expense_claim_workflow_links`・`shift_swap_workflow_links`・`attendance_month_workflow_links`・
    `attendance_confirmation_revert_workflow_links`)を`workflow_request.drafted`から作り、承認・差戻し・取消・確定取消依頼の
    Reactorはその表だけを読む(`workflow_requests`・`request_types`を読まない)。業務のCommandを発行するReactorは業務の`Reactors/`へ移した。
    アーキテクチャテスト`WorkflowTablesNotReadByOtherContextsTest`が他の文脈のコードを検査する。
  - 振替休日の承認が勤怠の集約(`EmployeeCalendarEntryAggregate`)を直接書いていた違反は是正済み(変更セット`20261205-month-submit-guard-and-shiftswap-reactor`、
    2026-12-05。この節に元の記述は無く、是正の記録として足す): `ShiftSwapRequestApprover`は承認の記録(`shift_swap.request_approved`)だけを行い、
    勤怠文脈のReactor(`EmployeeScheduleOnShiftSwapRequestApprovedReactor`)が勤怠の振替休日ビュー(`attendance_shift_swap_requests`)から社員・日付を引いて
    `SwapEmployeeSchedule`で勤務予定を入れ替える(両日の締め判定・実績判定・振替先日の行の作成も勤怠側。失敗は承認ごと取り消す)。
    アーキテクチャテスト`ShiftSwapDoesNotWriteAttendanceEntriesTest`が、ShiftSwap文脈が`EmployeeCalendarEntryAggregate`を参照しないこと、勤務予定のモデルを
    書かないことを検査する。残り: 申請時の検証(`RequestShiftSwapHandler`)は勤務予定(`employee_calendar_entries`)を読む(読み取りのみ。別の変更で勤怠側の読み取りビューへ置き換える)。
  - 備品の貸出の申請とバックオフィスのタスク作成は、対応表(`asset_loan_workflow_links`・`backoffice_workflow_task_settings`)を読むように直した
    (解消。変更セット `20261129-workflow-link-tables`。申請時点の設定と移行は docs/27 の3.13)。バックオフィスの遷移の判定も申請時点の設定で行う。
  - 原則15の残りの候補(未解消。別の変更で扱う): Controller・Consoleの`workflow_requests`の読み取り(`ExpenseClaimController::submittedWorkflowRequestId`・
    `ShiftSwapRequestController`・`AttendanceController::submittedWorkflowRequestFor`・`BackOfficeTaskController`の`loadMorph`・
    `RepairCancelledAttendanceMonthsCommand`)は、「提出済み」などの状態を引くため対象外として残す(変更セット `20261129-workflow-link-tables` の対象外)。
  - 特別休暇の種別の読み取り(未解消。別の変更セットで扱う。変更セット `20261129-special-leave-type-events`): 勤怠の月次集計(`MonthlyOvertimeCalculator`)・
    勤怠の休暇の一覧(`AttendanceController`)・Export(`AttendanceExcelBuilder`)は、特別休暇の種別の表(`special_leave_types`。特別休暇の文脈のProjectionだが
    他の文脈が直接読む)を読む。種別の表は作り直しでのみ変わるため、読み取りの整合は保たれるが、対応表(勤怠の文脈の読み取りビュー)への置き換えは未了。
  - **一括操作の同期・非同期**(ユーザーの指示 2026-11-28): 一括操作は、対象を画面で選んで(IDを指定して)行うのを基本とし、
    同期で処理する。非同期(DBキュー・cron)にするのは、IDを指定せず条件で数千件を処理するような一括処理を作るときだけ
    (現状は該当なし)。期間の休暇の申請は1つの申請として扱い、どれか1日でも拒否されたら全部申請しない。

- **同期実行と1トランザクション**: Reactorは同期実行する。1回の利用者操作から始まる連鎖全体を
  1トランザクションとし、途中のReactor/Handlerで例外が出れば全体を取り消して利用者にエラーを返す。
  業務ルール違反(締め済み・同じ日の休暇の衝突等)は、そのルールを持つ文脈が自分のCommand内で例外を
  投げて表す。
- **実行者と認可**: 利用者・管理者の操作は入口(Controller・入口のCommand)で認可する。Reactorが発行する
  Commandは`initiatedByUserId`(連鎖の起点となった操作者。起点イベントのpayloadの操作者IDを引き継ぐ。
  システム処理ではnull)と`viaReactor=true`を持ち、利用者向けの本人確認・権限チェックは行わず、状態の
  ガードのみを行う。
- **冪等性**: `viaReactor=true`のCommandは、対象が既に目的の状態なら何もせず正常終了する(例外にしない)。
  利用者の操作として同じCommandが来た場合は従来どおり状態不正を例外にする。双方向の連動(ワークフローの
  取消と休暇の取消)はこの冪等性で無限連鎖を防ぐ。同じイベントを2回処理しても各文脈の状態は変わらない。
- **Reactorの独立性**: 同じイベントを購読するReactorが複数あっても、互いの結果に依存しない(実行順に
  依存しない)。通知は状態を確定させた文脈が出し、同じ利用者操作の連鎖で同じ通知を二重に出さない。
- **リビルド**: ReadModel(Projector)は、自文脈のイベントと購読している他文脈のイベントだけから、空の状態から
  再生成できる。Projectorは再生順に依存しない(行の存在を前提とする更新は、行が無ければ何もしない)。
  replayではReactorは走らないため、Reactorが発行するCommandの結果は、そのCommandが記録したイベントだけで
  再現できる必要がある。
- **テスト**: 業務ルール(計算・状態遷移の可否・判定)は、テストで直接呼べる単位(Aggregate・判定クラス)に
  置いてPHPUnitで網羅する。文脈間の連鎖は、ユースケースの操作(APIまたはCommand)から関係する全文脈の状態まで
  を確かめるUI非依存のシナリオテストで確かめる(`.claude/skills/domain-test`、設計原則16)。
