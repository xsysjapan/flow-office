# period-leave-request(段階③b: 期間・複数日の休暇を1つの申請にする)

ステータス: 完了

## 変更要望と決定(ユーザーの回答 2026-11-28)
- 期間の休暇の申請は1つの申請として、どれか1日でも拒否されたら全部申請しない。
- 承認が必要な設定でも、1つの申請(ワークフローも1件)にする。
- 申請の日は今の申請の画面の仕様に合わせる: 期間(開始日〜終了日)の指定と、日を個別に選ぶ指定(週次の選択から `?dates=` で来る複数日を含む)の両方。選んだ日に勤務予定の無い日(所定の休日)を含むと拒否する。
- 既存の「期間でまとめて申請された日ごとの申請」(request_group_id の兄弟)は日ごとのまま残す。
- 前提: ③a(`20261128-returned-is-final`)の後に行う(再提出の経路が無くなっているので、日の一覧に対応させなくてよい)。③c(取消の申請)は本変更の後。

## 現状(As-Is)(調査・設計レビュー 2026-11-28)
- 休暇の申請(有給・特別休暇・代休)は1集約=1日(`targetDate` 等)。画面は日ごとに API を呼び、失敗で止まる(前の日だけが申請済み)。期間は暦日をすべて列挙し、複数日は全日に固定。
- 1日=1申請の前提が入っている箇所(設計レビューで確認):
  - 口座: `DesignatePaidLeaveUsageHandler` は「同じ申請 ID の有効な消化があれば既存を返す」(2日目以降が黙って作られない)。Confirm・Cancel は `usageIdForRequest()` で1件だけを引き、対応表は申請 ID→消化 ID で上書きされる。消化 ID は `LeaveUsageId::for(kind, requestId, 再提出回数)`。Reactor は申請の `requestedDays` をそのまま渡す。特別休暇・代休の口座も同じ。
  - 勤怠: `AttendanceDayLeaves::findByRequest` が1行だけを返し、Apply・Recalculate・Release の各 Handler はその行の日を読む(Command の日を使わない)。承認・差戻し・取消の Command は日を持たない。休暇ビューの Projector の状態の遷移も1行だけ。一意のキーは `(leave_kind, leave_request_id)`。
  - 出勤率: `leave_attendance_rate_leaves`・`special_leave_attendance_rate_leaves` の一意のキーが `(leave_kind, leave_request_id)`、`AbstractLeaveAttendanceRateProjector` も1行の前提(他の文脈の表を読まないと明記)。
  - 取得日数: `LeaveUsageQuery` は申請の行の `target_date` で `requested_days` を合計。
  - `target_date` の利用: 一覧の絞り込み・並べ替え(`PaidLeaveController.php:668-675`、勤怠の日の画面が使う)、`WorkflowRequestController.php:306-436`(subject・`requestGroupDates`)、`WorkflowRequestResource.php:65-86`、承認・申請の一覧の要約(`ApprovalsPage.tsx:75-84`、`WorkflowRequestListPage.tsx:149-158`)、mcp の `GetMyLeaveRequestsTool`。
  - 勤務予定の無い日の拒否は既に勤怠の文脈にある(`LeaveApplicabilityPolicy.php:28-33`。文言に日付が無い)。
  - 旧イベントに必須の引数を足すと復元できない(`EventRestorabilityChecker`。既定値付きなら復元できる)。

## 設計前提の検証
- 正データと派生データ: 休暇の申請の正は休暇の文脈の集約、消化は口座、休暇ビューは勤怠、出勤率は休暇の文脈の派生。各文脈が自分の日ごとの行を持つ(他の文脈の表を読まない。原則15)。
- イベントの意味: 申請のイベントは「この日の一覧の休暇を申請した」という1つの事実。
- data-correction: 旧イベントの読み替えではなく、イベントの形をそろえる方を先に考える(論点5)。

## 仕様検討

### 論点1: 申請の形
- 決定:
  - 休暇の申請の集約が日の一覧(`dates`、並べ替えて正規化)を持つ。1日の申請は日が1つ。集約は重複した日・2日以上で全日でない単位を拒否する。
  - 単位: 2日以上は全日だけ。1日は全日・半日・時間(今と同じ)。申請の日数は日の数(1日の半日・時間は今の換算)。
  - 勤務予定の無い日の判定は、勤怠の文脈の今の判定(`LeaveApplicabilityPolicy`)を使い、文言に日付を加える(「{日付}は勤務予定日ではないため申請できません。」)。休暇の文脈に同じ判定を重ねない。どれか1日でも拒否(衝突・勤務予定なし・締め)なら全体を拒否(連鎖が1つのトランザクションなので全体が戻る)。
- 未確定・要確認事項: なし

### 論点2: 各文脈の日ごとの対応(設計レビュー H1〜H3)
- 決定:
  - 口座(3種): 消化の対応表を(申請 ID, 日)→消化 ID にする。新しい消化 ID は `{kind}:{requestId}:{date}`(旧式の `{kind}:{requestId}:{n}` と衝突しない)。冪等の判定は(申請 ID, 日)。Confirm・Cancel はその申請の有効な消化をすべてたどる。1日の消化は全日なら1.0、1日の申請の半日・時間は今の換算。旧ストリームは消化の指定のイベントの `usedOn` から(申請 ID, 日)を復元する。
  - 勤怠: Reactor は日ごとに Command を出し、その日を渡す。Handler は(kind, 申請 ID, 日)で行を引く。休暇ビューの一意のキーを `(leave_kind, leave_request_id, work_date)` にし、状態の遷移はその申請のすべての行を更新する。特別休暇・代休の Reactor も同じ。
  - 出勤率: イベントから作るまま、自分のテーブル(`leave_attendance_rate_leaves`・`special_leave_attendance_rate_leaves`)の一意のキーに `work_date` を加える。
  - 取得日数: `LeaveUsageQuery` は休暇の文脈の日の子テーブル(`*_request_days`)から合計する。
  - 申請の行の `target_date` は開始日(日の一覧の最初の日)とし、日付での絞り込みは日の子テーブルで行う。一覧・承認・ワークフローの要約・mcp の応答は日の一覧(`dates`)と日数を含める(`target_date` は互換のため残す)。
  - ワークフロー: 1件。下書きの `formData` に日の一覧。承認の詳細に期間・日の一覧・日数。`RequestGroupNotice` は既存の兄弟の申請の承認の画面だけ。
- 未確定・要確認事項: なし

### 論点3: 入口と画面
- 決定:
  - 直接の申請・ワークフローの申請は本文に `dates`(1日以上)を受け、1つの Command を dispatch する。デプロイの合間の互換のため、当面は `target_date` も受け、`dates:[target_date]` として扱う。新しい申請の `request_group_id` は無視する(兄弟の申請は作らない)。
  - 画面: 期間・個別の日の指定のどちらも、選んだ日を一覧で出し、勤務予定の無い日はその場で示して送れなくする(勤務予定は既存の勤怠の予定の API で取る。実装の最初に確かめる)。送信は1回。
- 未確定・要確認事項: なし

### 論点4: 取消(③c の前の状態)
- 決定: 申請中の申請は申請全体を取り下げる(ワークフローの取消)。承認済みの休暇の取消は、③c までは今と同じく直接(申請の単位=日の一覧全体)。勤怠の日の画面の取消も申請の単位で、確認の文に期間を出す。
- 未確定・要確認事項: なし

### 論点5: 旧イベントの扱い
- 決定: イベントに `dates`(既定値 `[]`)と `targetDate`(既定値 null)の両方を持たせ、`days()` で日の一覧を返す(旧イベントは `[targetDate]`)。3種の各 Reactor・Projector は `days()` だけを使う。`stored_events` の書き換え(移行)はしない(旧イベントは1日の申請のまま正しく、ユーザーの判断で既存の申請は日ごとのまま残すため。data-correction の「読み替えをコードに持たない」に対しては、既定値付きの項目の追加(互換の追加)として扱う)。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)
(設計レビューの後に確定した。以下は実装(2026-11-28)で確定した内容。1回の申請の日数の上限は後から追加: 下の「レビュー履歴」の 2026-12-05 を参照)
- backend: 論点1〜3・5。migration(日の子テーブル `*_request_days`、休暇ビュー・出勤率のテーブルの一意のキー)。
- frontend: 休暇の3画面(日の一覧・勤務予定の無い日・1回の送信)、勤怠の日の画面の取消の文、承認・申請の一覧・詳細の期間の表示。
- テスト(業務シナリオのテスト): 承認不要で複数日の休暇・日ごとの消化・休暇ビュー・出勤率ができる/1日の衝突・勤務予定の無い日・締めで全体が拒否され何も残らない/承認が必要で1件のワークフロー→承認で全日が承認・消化が確定/取下げで全日の消化の取消/飛び飛びの日/重複した日・複数日の半日の拒否/旧イベントの申請・兄弟の申請が作り直しで同じ状態/`target_date` だけの本文の互換。

## 受け入れ条件
- 期間・複数日の休暇が1回の操作・1つの申請(ワークフローも1件)で申請され、どれか1日でも拒否されると何も残らない。
- 口座・勤怠・出勤率・取得日数・一覧・承認の画面が日の一覧に対応する。
- 既存の日ごとの申請・兄弟の申請が今と同じに動き、作り直しで同じ状態になる。
- 上のテストと全件の単体テスト、変えた画面を通る E2E の spec が通る。

## 対象外
- 複数日の半日・時間の申請、取消の申請(③c)、既存の兄弟の申請の移行

## ドキュメントへの影響
- `docs/09-usecases-paid-leave.md`、特別休暇・代休の節、`docs/07-usecases-attendance.md`(休暇ビューの日ごとの行)、`docs/16-database-schema.md`(日の子テーブル・一意のキー)、`docs/17-events.md`

## モック・アセット
なし

## 実装対象
- backend: 休暇3種の文脈・口座3種・`app/Domain/Attendance`・`app/Domain/Leave`・`app/Domain/PaidLeaveSchedule`(出勤率)・`app/Domain/Workflow`・Controller・migration・テスト
- frontend: 休暇の3画面、勤怠の日の画面、承認・申請の一覧・詳細
- mcp: `GetMyLeaveRequestsTool` の説明(応答の形)

## 検証方法
- backend: CI と同じ条件で全件
- frontend: tsc、単体テスト全件
- E2E: 休暇・承認・勤怠の日の画面を通る spec(grep で特定)

## レビュー履歴
- 2026-11-28 初版(期間の申請・差戻し・取消をまとめた案)。
- 2026-11-28 設計レビュー(general-purpose)の勧めで3つに分け(③a 差戻しの最終化、③b 本変更、③c 取消の申請)、本変更に H1〜H3・M1〜M5 を反映した。ユーザーの回答で、申請の日は今の画面の仕様に合わせ、飛び飛びの日も1つの申請にできるとした。
- 2026-12-05 変更セット `20261205-candidates-cleanup-b-c`(B6): 1回の申請の日数の上限を40日(勤務日の件数)とした。上限は `LeaveRequestDates::MAX_DATES`(休暇3種・全入口に効く。41日以上は422)。ユーザー決定。

## 実装結果
完了(frontend・backend・テストの内容は下の項目のとおり。E2E は 2026-11-28 に確認済み)。
- frontend(2026-11-28): 休暇3画面は期間・個別の日のどちらも選んだ日を `LeaveTargetDates` で一覧にし、`dates` で1回だけ送信(日ごとのループ・`request_group_id` を廃止)。勤務予定の無い日は `useLeaveNonWorkingDates`(既存の `useShiftAssignments`=`/employee-calendar-entries` の `is_working_day === false`)でその場に示して送信不可。422は `dates` の項目の下に表示。
- 期間の表示: 申請の一覧・承認の詳細(`WorkflowRequestSubjectDetail`)・承認/申請一覧の要約・履歴の文・申請し直す(`?dates=`)・勤怠の日の取消の確認文(`AttendanceDayLeave.request_dates` が2日以上のとき)を `formatLeavePeriod` に統一(`utils/leaveDates.ts`)。
- テスト: 3画面・`LeaveTargetDates`・`leaveDates`・承認の要約・詳細・勤怠の日の取消・resubmission・statusLabels を追加/更新。tsc・関連 vitest 565件 通過。当時の未解決のうち、`AttendanceDayLeave.request_dates`(勤怠の日のAPI)は下の backend の項で実装済み、e2e の休暇申請 spec(scenario-03 ほか)は下の委譲元の検証で8本すべて通過により解消。


backend(2026-11-28 実装):
- 休暇3種の申請(集約・イベント(`dates`・`targetDate`・`days()`)・Command・Handler・Projector・日の子テーブル `*_request_days`)、口座3種(消化の対応表を(申請 ID, 日)→消化 ID、`LeaveUsageId::forDate`)、勤怠(Reactor が日ごとに Command、`AttendanceDayLeaves::findByRequest` に日、休暇ビューの一意のキー)、出勤率(一意のキーに work_date)、`LeaveUsageQuery`、API(`dates`・`target_date` 互換・応答の `dates`)、ワークフローの subject、勤怠の日の応答の `request_dates`、mcp の説明。
- migration 2本(`2026_11_28_000030`・`000031`)。既存の申請の日の子テーブルは `read-models:rebuild` で作られる(migration では作らない)。
- テスト: `tests/Feature/Leave/PeriodLeaveRequestScenarioTest.php`・`PeriodLeaveRebuildTest.php`、`tests/Unit/Leave/LeaveRequestDatesTest.php` ほか既存テストの更新。
- 委譲元の検証: backend 全件(CI と同じ条件)2415件成功、frontend 単体 1910件成功(初回は backend と同時に流して1件タイムアウト、単独で成功)、tsc 成功。E2E 8本(scenario-02・03・06・07・09・15・16・99)34件すべて成功、spec の修正なし。コミット: `c2c88139`。リリースの手順は docs/27 の 3.11(migrate の直後に ReadModel の作り直し)。
