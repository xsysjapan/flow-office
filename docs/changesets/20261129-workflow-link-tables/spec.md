# workflow-link-tables(他の文脈が `workflow_requests` を直接読むのをやめ、業務ごとの対応表をイベントから作る)

ステータス: 完了

## 変更要望と決定(ユーザーの回答 2026-11-29)
- 原則15の残りの違反(経費・振替休日・月次勤怠・備品の貸出・バックオフィスが Workflow 文脈のテーブル `workflow_requests` / `request_types` を読む)を、備品・バックオフィスを含めて全部直す。
- 業務の Command を発行する Reactor が `Workflow/Reactors/` にあるものは、業務の名前空間へ移す(前例 `PaidLeaveRequest/Reactors/`)。
- バックオフィスのタスク自動作成が読む申請種別マスタの設定は、申請時点の値を Drafted イベントに入れる(承認時点のマスタの値ではなく申請時点の値になる)。

## 現状(As-Is)(調査 2026-11-29、investigator)
- Approved・Returned・Cancelled のイベントは subject を持たない(subject は Drafted だけ)。そのため以下の Reactor が `workflow_requests` で対象の業務データを引いている。

| 文脈 | 箇所 | 読む目的 |
|---|---|---|
| ExpenseClaim | `ExpenseClaim/Reactors/CancelExpenseClaimOnWorkflowRequestCancelledReactor`、`Workflow/Reactors/ExpenseClaim{Approval,Return}On…`・`ExpenseClaimSubmitOnWorkflowRequestDraftedReactor` | subject(経費の ID)の特定(Drafted のものは payload だけで足りる) |
| ShiftSwap | `ShiftSwap/Reactors/CancelShiftSwapRequestOnWorkflowRequestCancelledReactor`、`Workflow/Reactors/ShiftSwap{Approval,Return}On…`・`ShiftSwapRequestOnWorkflowRequestDraftedReactor` | 同上 |
| Attendance(月次) | `Workflow/Reactors/AttendanceMonth{Approval,Return,Cancel,Lock,RevertOnConfirmationRevertRequestApproved}…`、`Attendance/Handlers/RevertApprovedAttendanceMonthHandler`(存在確認のみ) | subject(月次の ID)の特定。Lock は更に `AttendanceMonth`(Attendance のテーブル)も読む |
| Asset | `Asset/Reactors/AssetLoanRequestOnWorkflowRequestReactor`(提出時) | 申請種別(asset_loan)・form_data.asset_id/purpose・申請者 |
| BackOffice | `BackOffice/Handlers/CreateBackOfficeTaskFromApprovalHandler`(承認時) | 申請種別マスタ(`requires_backoffice_task`・`backoffice_task_type`・`backoffice_department`・`name`)と title |
- 休暇側の前例: `leave_request_workflow_links`(workflow_request_id → 業務の ID)を Drafted から Projector で作り、Reactor はその表だけを読む(`LeaveRequestLink`、`PaidLeaveRequest/Reactors/`)。
- Workflow 自身の Reactor が自分の `workflow_requests` を読むのは問題なし(対象外)。

## 設計前提の検証
- 原則15: 各文脈は自分のテーブルだけを読み書きする。Workflow のイベント(Drafted・Submitted・Approved…)を購読し、自文脈の Projector で対応表を作る。
- 原則2: 対応表は Projector が書く派生データ(作り直しで同じ結果)。新しい Drafted の項目は旧イベントに無いため、データ移行(論点3)で `stored_events` を作り直す。
- 原則14: 業務の判定・処理は各業務の文脈に置き、ワークフローとは subject の対応で連携する(今と同じ)。

## 仕様検討

### 論点1: 業務ごとの対応表
- 決定:
  - 各文脈が自分の対応表を持つ。Drafted(subjectType・subjectId・requestTypeCode・formData・applicantUserId)を購読する Projector が作る。
    | 文脈 | 表 | 作る条件 | 列 |
    |---|---|---|---|
    | ExpenseClaim | `expense_claim_workflow_links` | subjectType = expense_claim | workflow_request_id(主キー)・claim_id |
    | ShiftSwap | `shift_swap_workflow_links` | subjectType = shift_swap_request | workflow_request_id・shift_swap_request_id |
    | Attendance(月次の提出) | `attendance_month_workflow_links` | subjectType = attendance_month | workflow_request_id・attendance_month_id |
    | Attendance(確定取消依頼) | `attendance_confirmation_revert_workflow_links` | **subjectType が null で requestTypeCode = attendance_confirmation_revert**(汎用の申請種別。subject を持たない。設計レビュー H2) | workflow_request_id・applicant_user_id・target_year_month・reason(Reactor が今読む form_data の項目) |
    | Asset | `asset_loan_workflow_links` | requestTypeCode = asset_loan かつ form_data.asset_id が null でない(null なら作らず、提出時に何もしない今の挙動を維持) | workflow_request_id・asset_id・applicant_user_id・purpose |
    | BackOffice | `backoffice_workflow_task_settings` | `backofficeTaskSettings` があり `requiresTask = true` の Drafted だけ(行が無ければ Reactor・遷移の判定は何もしない/制限なしと扱わない=下記) | workflow_request_id・task_type・assigned_department・request_type_name・allowed_status_transitions(JSON)・title |
  - 承認・差戻し・取消・提出を受ける Reactor は、自文脈の対応表だけを読む。対応表が無い(subject が別の業務)なら何もしない。
  - 各表の主キーは workflow_request_id(UUID)。Projector は `updateOrCreate` で冪等にする(前例 `LeaveRequestWorkflowLinkProjector`)。Reactor は自文脈の対応表だけを読み、対応表を作る Projector は同じイベントで Reactor より先に走る(Approved・Returned・Cancelled・Submitted を受ける Reactor は、Drafted で作られた表を読む)。
  - **Drafted を受ける Reactor**(`ExpenseClaimSubmit…`・`ShiftSwapRequest…`・`AttendanceMonthLock…OnWorkflowRequestDrafted`)は対応表ではなく `$event`(WorkflowRequestDrafted)の payload(subjectId・applicantUserId・approverUserId・title・formData)を使い、`workflow_requests` を読まない(順序に依存しない。設計レビュー H5)。月次の Lock が title から復元している年月も payload から取る。
  - 経費・勤怠の自動承認(`approvedByUserId` が null)の折り返し、Workflow ⇄ 業務の往復の冪等性は、移動の後も二重にならないことをテストで確かめる。
- 未確定・要確認事項: なし

### 論点2: Reactor の移動と整理
- 決定:
  - 業務の Command を発行する Reactor(`Workflow/Reactors/` の `ExpenseClaim*`・`ShiftSwap*`・`AttendanceMonth*`、BackOffice の `CreateBackOfficeTaskOnApprovalReactor`)を各業務の `Reactors/` へ移す(クラス名は変えず namespace だけ)。`config/event-sourcing.php` は自動探索で登録の修正は不要。移動で直すのは、参照(use・コメント・テスト・docs の旧名。例 `SubmitAttendanceMonth` のコメント、`RepairCancelledAttendanceMonthsTest`、`ExpenseClaimController`・`ShiftSwapRequestController`・`RepairCancelledAttendanceMonthsCommand`、`ApproveWorkflowRequestHandler`・`WorkflowRequestApproved` のコメント)で、grep で洗い直す。過去の変更セットの言及は履歴なので触らない。
  - 既に各文脈の `Reactors/` にある `CancelExpenseClaimOnWorkflowRequestCancelledReactor`・`CancelShiftSwapRequestOnWorkflowRequestCancelledReactor` は移動ではなく読み替えだけ(冪等な Command `viaReactor: true` はそのまま)。
  - `RevertApprovedAttendanceMonthHandler` の `WorkflowRequest::findOrFail` は存在確認のみ。確定取消依頼の対応表(`attendance_confirmation_revert_workflow_links`)の存在確認に置き換える(対応表に無ければ今と同じエラー)。`AttendanceMonthRevertOnConfirmationRevertRequestApprovedReactor` は対応表の applicant_user_id・target_year_month・reason を使う。
  - `AttendanceMonthLockOnWorkflowRequestDraftedReactor` は Attendance 文脈へ移れば `AttendanceMonth` を読んで問題ない。
  - 備品: `AssetLoanRequestOnWorkflowRequestReactor` の提出時の処理は `asset_loan_workflow_links` から asset_id・申請者・purpose を取る。
- 未確定・要確認事項: なし

### 論点3: バックオフィスの申請時点の設定
- 決定(ユーザーの回答):
  - `WorkflowRequestDrafted` に任意の項目 `backofficeTaskSettings`(最後の引数・既定値 null。`requiresTask`・`taskType`・`assignedDepartment`・`requestTypeName`・`allowedStatusTransitions`)を足す。ステータス遷移の判定(`BackOfficeTaskTransitionPolicy` が `request_types.allowed_status_transitions` を読んでいる。設計レビュー H1)も `backoffice_workflow_task_settings` の `allowed_status_transitions` を、タスクの `source_id`(= workflow_request_id)で引いて判定する。`ChangeBackOfficeTaskStatusHandler` の source の遅延ロードも同様に直す。申請種別マスタを持つ申請の Drafted で、起票の入口(Handler)が**その時点のマスタの値**を入れる。
  - BackOffice の Projector が Drafted からその値を `backoffice_workflow_task_settings` に写す。承認(Approved)を受ける BackOffice の Reactor は、この表と title だけでタスクを作る(マスタを読まない)。
  - 既存の Drafted にはこの項目が無い。データ移行(運用コマンド `events:backfill-workflow-drafted-backoffice-settings`、管理画面から実行・試し実行が既定、`MAINTENANCE_COMMANDS`、data-correction の「部分的な書き換えの安全手順」(バックアップ・補正ログ・試し実行・基準値との比較)に従い `stored_events` の Drafted の payload を作り直す)で、**申請種別マスタを持つ(requestTypeId が null でない)全ての Drafted**(承認済み・終了済みを含む。設計レビュー H4: 承認済みのタスクの遷移の判定も `backoffice_workflow_task_settings` を読むため)に、**その時点のマスタの値**を入れる(過去の申請時点の値は決められない部分。data-correction の判断手順4)。`requiresTask` が false の申請は表に行を作らない。下書きのままの申請も対象に含める。再生では Reactor は走らないので、既に作成済みのタスクは変わらない。
  - 検出器 `LegacyWorkflowDraftedDetector`(Drafted のうち requestTypeId が null でなく `backofficeTaskSettings` が無いものの件数。前例 `LegacyGrantRuleDetector` の `whereNotExists` 形式・必要ならインデックス)を、`ReadModelRebuilder::rebuild` の拒否と `CorrectionPendingService::detect()` の両方に加える(補正待ちの間もログインと運用コマンドは動く。`MAINTENANCE_COMMANDS` に載せる理由も docs/27 に書く。設計レビュー H3)。移行コマンドだけが拒否を外せる。
  - 承認時点のマスタの値ではなく申請時点の値でタスクを作る挙動の変更を、docs/10・docs/11 に書く。
- 未確定・要確認事項: なし

### 論点4: 既存の DB への反映
- 決定:
  - 対応表は新しい表。マイグレーションで作るだけでは空なので、docs/27 に次の順で書く(設計レビュー M8): (1) 新コードの配備(メンテナンス開始。移行コマンドは Drafted の項目を足す新コードを含むため新コードで動かす) → (2) マイグレーション → (3) 移行コマンドの試し実行 → (4) バックアップ・本実行(ユーザーの許可が必要) → (5) `read-models:rebuild` → (6) 対応表と `workflow_requests`(`subject_type`/`subject_id`/`request_type`)の突き合わせ(SELECT を docs/27 に載せる) → (7) メンテナンス解除。基準値は旧コードの `workflow_requests`。
  - 移行から作り直しの間に承認・差戻し・取消が起きないよう、メンテナンス中に行う。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)
(設計レビューの後に確定する)
- backend: 論点1の対応表6つ(migration・Projector・モデル)、論点2のReactor移動と読み替え、論点3の Drafted の項目・起票の入口・移行コマンド・検出器、docs/03 3.10 の「原則15の残りの候補」を解消した記述、docs/16・docs/17・docs/27・docs/10・docs/11。
- frontend: 変更なし。
- テスト(業務シナリオのテスト): 追加: 確定取消依頼の起票→承認→月次の確定取消/別の subject_type・別の申請種別では対応表ができず Reactor が動かない/replay の前後で対応表が同じ/旧イベントの生の行を入力に 試し実行→本実行→全 Projector の replay→状態確認(data-correction)/バックオフィスのステータス遷移の判定が申請時点の値で効く/経費・勤怠の自動承認の折り返しが二重にならない/移行後に `workflow_request_history_entries` の表示が同じ(履歴 Projector が Drafted の payload をどう使うかを実装時に確かめて結果をここに書く)。各業務で 申請の起票→承認/差戻し/取消 が対応表経由で業務側に伝わる(今と同じ結果)/ 他の業務の subject では動かない/ 作り直しで対応表が同じ/ バックオフィスは申請時点のマスタの値でタスクができる(承認の前にマスタを変えても申請時点の値)/ 移行コマンド(試し実行で何も変えない・本実行で承認前の Drafted にだけ入る・2回目は何もしない・検出器が移行前に作り直しを拒否)/ `workflow_requests`・`request_types` を Workflow 以外の文脈の Reactor・Handler・Projector が読んでいないことを確かめるテスト(grep 相当のアーキテクチャテスト。走査範囲は `app/Domain` の Reactors・Handlers・Projectors・Support で、Workflow 自身を許可。Controller・Console は対象外)。

## 受け入れ条件
- Workflow 以外の文脈の Reactor・Handler が `workflow_requests`・`request_types` を読まない。
- 既存のシナリオ(経費・振替休日・月次勤怠・備品・バックオフィス)の結果が今と同じ(バックオフィスの設定値だけ申請時点になる)。
- 上のテストと全件の単体テスト、変えた画面(申請・承認・経費・振替休日・月次勤怠・備品)を通る E2E の spec が通る。

## 対象外
- Controller・Console の `workflow_requests` の読み取り(`ExpenseClaimController::submittedWorkflowRequestId`・`ShiftSwapRequestController`・`AttendanceController::submittedWorkflowRequestFor`・`BackOfficeTaskController` の `loadMorph`・`RepairCancelledAttendanceMonthsCommand`。「提出済み」の状態を引くため対応表だけでは足りない。別の候補として記録する)
- `WorkflowRequestNotificationContent` の定数を他の文脈の Reactor が use すること(読み取りテーブルではない)
- 申請種別マスタ(`request_types`)自体のイベント化
- Workflow 自身の Reactor が自分の `workflow_requests` を読むこと

## ドキュメントへの影響
- docs/03-architecture.md 3.10、docs/10-usecases-workflow.md、docs/11-usecases-backoffice.md、docs/16-database-schema.md、docs/17-events.md、docs/27-release-runbook.md

## モック・アセット
なし

## 実装対象
- backend: `app/Domain/{ExpenseClaim,ShiftSwap,Attendance,Asset,BackOffice,Workflow,EventSourcing}`、`app/Console/Commands`、migration、config、テスト

## 検証方法
- backend: `DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress` 全件(JSON の failed 0)
- E2E: 申請・承認・経費・振替休日・月次勤怠・備品を通る spec(grep で特定)

## レビュー履歴
- 2026-11-29 実装前の独立設計レビュー(general-purpose)を反映: 高 H1(バックオフィスの遷移の判定)・H2(確定取消依頼は別の表)・H3(`CorrectionPendingService::detect()`)・H4(移行は承認済みを含む全 Drafted)・H5(Drafted を受ける Reactor は payload を使う)、中 M1〜M8、低 L1〜L5。
- 2026-11-29 初版(ユーザーの回答: 備品・バックオフィスを含めて全部/Reactor を業務の名前空間へ/申請時点の設定をイベントに入れる)。

## 実装結果
- 対応表6つ(`expense_claim_workflow_links`・`shift_swap_workflow_links`・`attendance_month_workflow_links`・`attendance_confirmation_revert_workflow_links`・`asset_loan_workflow_links`・`backoffice_workflow_task_settings`)を Drafted から Projector で作成。Approved/Returned/Cancelled/Submitted を受ける Reactor は自文脈の対応表だけを読み、Drafted を受ける Reactor は payload を使う。Reactor 14本を業務の名前空間へ移動(クラス名は同じ)。`RevertApprovedAttendanceMonthHandler` の存在確認は確定取消依頼の対応表に。
- `WorkflowRequestDrafted.backofficeTaskSettings`(申請時点の申請種別マスタの値)を追加。バックオフィスのタスク作成・ステータス遷移の判定は `backoffice_workflow_task_settings` を読む。
- 移行: 運用コマンド `events:backfill-workflow-drafted-backoffice-settings`(試し実行が既定、`MAINTENANCE_COMMANDS`)、検出器 `LegacyWorkflowDraftedDetector`(`CorrectionPendingService::detect()` と `ReadModelRebuilder::rebuild` の拒否)。手順は docs/27 3.13。
- アーキテクチャテスト `WorkflowTablesNotReadByOtherContextsTest`(Workflow 以外の Reactors・Handlers・Projectors・Support が `workflow_requests`・`request_types` を読まない)。
- 実装中に決めたこと: 移行の値は移行時点のマスタ(過去の申請時点の値は決められない)/ 検出器は Drafted を PHP 側で全件読む(補正待ち判定は60秒キャッシュ。件数の多い本番では負荷を確認)/ 対応表に外部キーは付けない。
- 検証: backend 全件 2579件成功、E2E(scenario-02・04・05・09・14・99)29件成功。本番での移行・`read-models:rebuild` は未実施(ユーザーの許可が必要)。
- 残る候補: Controller・Console の `workflow_requests` の読み取り(提出済みの判定など)、`request_types` 自体のイベント化、検出器の SQL 化。
