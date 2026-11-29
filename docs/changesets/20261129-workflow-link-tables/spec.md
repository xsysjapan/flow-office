# workflow-link-tables(他の文脈が `workflow_requests` を直接読むのをやめ、業務ごとの対応表をイベントから作る)

ステータス: レビュー中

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
    | Attendance | `attendance_month_workflow_links` | subjectType = attendance_month(確定取消依頼の種別も含めるかは実装時に subject_type を確かめる) | workflow_request_id・attendance_month_id・purpose(提出/確定取消依頼) |
    | Asset | `asset_loan_workflow_links` | requestTypeCode = asset_loan | workflow_request_id・asset_id・applicant_user_id・purpose |
    | BackOffice | `backoffice_workflow_task_settings` | 全ての Drafted | workflow_request_id・requires_task・task_type・assigned_department・request_type_name・title |
  - 承認・差戻し・取消・提出を受ける Reactor は、自文脈の対応表だけを読む。対応表が無い(subject が別の業務)なら何もしない。
  - 子の表の主キーは workflow_request_id(UUID)。
- 未確定・要確認事項: Attendance の確定取消依頼の subject_type(`AttendanceMonthRevertOnConfirmationRevertRequestApprovedReactor` が読む形)。実装時に確かめて purpose の値を決める。

### 論点2: Reactor の移動と整理
- 決定:
  - 業務の Command を発行する Reactor(`Workflow/Reactors/` の `ExpenseClaim*`・`ShiftSwap*`・`AttendanceMonth*`)を各業務の `Reactors/` へ移す(クラス名は変えず namespace だけ。`config/event-sourcing.php` の登録・テストの参照を直す)。
  - `RevertApprovedAttendanceMonthHandler` の `WorkflowRequest::findOrFail` は存在確認のみ。Attendance の対応表の存在確認に置き換える(対応表に無ければ今と同じエラー)。
  - `AttendanceMonthLockOnWorkflowRequestDraftedReactor` は Attendance 文脈へ移れば `AttendanceMonth` を読んで問題ない。
  - 備品: `AssetLoanRequestOnWorkflowRequestReactor` の提出時の処理は `asset_loan_workflow_links` から asset_id・申請者・purpose を取る。
- 未確定・要確認事項: なし

### 論点3: バックオフィスの申請時点の設定
- 決定(ユーザーの回答):
  - `WorkflowRequestDrafted` に任意の項目 `backofficeTaskSettings`(最後の引数・既定値 null。`requiresTask`・`taskType`・`assignedDepartment`・`requestTypeName`)を足す。申請種別マスタを持つ申請の Drafted で、起票の入口(Handler)が**その時点のマスタの値**を入れる。
  - BackOffice の Projector が Drafted からその値を `backoffice_workflow_task_settings` に写す。承認(Approved)を受ける BackOffice の Reactor は、この表と title だけでタスクを作る(マスタを読まない)。
  - 既存の Drafted にはこの項目が無い。データ移行(運用コマンド `events:backfill-workflow-drafted-backoffice-settings`、管理画面から実行・試し実行が既定、`MAINTENANCE_COMMANDS`、data-correction に従い `stored_events` の Drafted の payload を作り直す)で、**承認前(Approved・Rejected・Returned・Cancelled が無い)の Drafted だけ**に、その時点のマスタの値を入れる。終わっている申請は触らない(承認済みの分のタスクは作成済みで、再生でも Reactor は走らない)。
  - 移行の前は `LegacyWorkflowDraftedDetector`(承認前の Drafted で、申請種別マスタを持つのに `backofficeTaskSettings` が無いもの)が補正待ちとして作り直しを拒否する(前例 `LegacyGrantRuleDetector`)。
  - 承認時点のマスタの値ではなく申請時点の値でタスクを作る挙動の変更を、docs/10・docs/11 に書く。
- 未確定・要確認事項: なし

### 論点4: 既存の DB への反映
- 決定:
  - 対応表は新しい表。マイグレーションで作るだけでは空なので、リリースの手順で、マイグレーションの後に `read-models:rebuild` を実行する(docs/27 3.11 と同じ。ただし論点3の移行コマンドを先に実行する)。
  - 申請前の移行と作り直しの間の空白で承認・差戻し・取消が起きないよう、リリースはメンテナンス中に行う(docs/27 の既存の手順)。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)
(設計レビューの後に確定する)
- backend: 論点1の対応表5つ(migration・Projector・モデル)、論点2のReactor移動と読み替え、論点3の Drafted の項目・起票の入口・移行コマンド・検出器、docs/03 3.10 の「原則15の残りの候補」を解消した記述、docs/16・docs/17・docs/27・docs/10・docs/11。
- frontend: 変更なし。
- テスト(業務シナリオのテスト): 各業務で 申請の起票→承認/差戻し/取消 が対応表経由で業務側に伝わる(今と同じ結果)/ 他の業務の subject では動かない/ 作り直しで対応表が同じ/ バックオフィスは申請時点のマスタの値でタスクができる(承認の前にマスタを変えても申請時点の値)/ 移行コマンド(試し実行で何も変えない・本実行で承認前の Drafted にだけ入る・2回目は何もしない・検出器が移行前に作り直しを拒否)/ `workflow_requests`・`request_types` を Workflow 以外の文脈の Reactor・Handler が読んでいないことを確かめるテスト(grep 相当のアーキテクチャテスト)。

## 受け入れ条件
- Workflow 以外の文脈の Reactor・Handler が `workflow_requests`・`request_types` を読まない。
- 既存のシナリオ(経費・振替休日・月次勤怠・備品・バックオフィス)の結果が今と同じ(バックオフィスの設定値だけ申請時点になる)。
- 上のテストと全件の単体テスト、変えた画面(申請・承認・経費・振替休日・月次勤怠・備品)を通る E2E の spec が通る。

## 対象外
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
- 2026-11-29 初版(ユーザーの回答: 備品・バックオフィスを含めて全部/Reactor を業務の名前空間へ/申請時点の設定をイベントに入れる)。

## 実装結果
未着手
