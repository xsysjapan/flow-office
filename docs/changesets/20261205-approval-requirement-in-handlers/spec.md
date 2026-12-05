# 承認要否の判定を Controller から Handler に移し、プレースホルダの承認者を廃止する(B1)

ステータス: 完了

## 変更要望(原文)
「代休・産休以外の残タスクを全て対応してください。」(2026-12-05)。対象: `candidates-20261204.md` の B1(承認の要否の判定が Controller に残っている。原則9・17)。承認API統一(`20261205-approval-api-unification`)の設計レビューで、承認者 null の許容が連鎖全体に及ぶと分かり、別の変更セットに分離した。

## 背景・目的
月次勤怠・経費精算の提出で、Controller が `attendance_requires_approval`/`expense_claim_requires_approval` を読み、承認者(`approver_user_id`)の必須性を切り替え、承認不要のときは申請者本人をプレースホルダの承認者に入れる(原則9。休暇4種は入口をエンドポイントで分け、Handler が拒否する形で違反が無い)。プレースホルダは「承認者が申請者本人」という自己承認と見分けがつかず、`20261205-approval-not-required-submit-fix` で見つかった不具合の根本の原因でもある。承認要否の判定を各ドメインの提出 Handler に集め、承認不要のときは承認者なし(null)で提出できるようにする。

## 現状(As-Is)
調査(2026-12-05。設計レビュー済みの事実):
- `AttendanceController::submitMonth`(:804-849)・`ExpenseClaimController::submit`(:320-354)が、承認要否の設定で `approver_user_id` を required/nullable に切り替え(:814-817・:327-330)、未指定なら申請者本人を入れる(:824・:337)。月次は `LeaveApprovalGuard::ensureApproved` を Controller(:828)と Handler(`SubmitAttendanceMonthHandler.php:52`)で二重に呼ぶ。Controller のコメントは、プレースホルダの存在理由を「`ExpenseClaimSubmitOnWorkflowRequestDraftedReactor` の null 承認者ガードの回避」「`AttendanceMonthAggregate::submit()` は承認者が非null必須」と書いている。
- Handler 側: `SubmitAttendanceMonthHandler.php:68-70` は `attendance_requires_approval=false` なら `approve(null)`。`SubmitExpenseClaimHandler.php:53-66` は `$autoApprove`(設定が不要、または全明細が `approval_skip_threshold` 以下)なら `approve(null)`。
- 承認者が null だと連鎖が始まらない: 次の3つの Drafted Reactor は `approverUserId === null` で黙って return する(連鎖の起動条件そのもの)— `Attendance/Reactors/AttendanceMonthLockOnWorkflowRequestDraftedReactor.php`・`ExpenseClaim/Reactors/ExpenseClaimSubmitOnWorkflowRequestDraftedReactor.php`・`ShiftSwap/Reactors/ShiftSwapRequestOnWorkflowRequestDraftedReactor.php`。
- 承認者が non-null の型: `SubmitAttendanceMonth::$approverUserId`(string)・`SubmitExpenseClaim::$approverUserId`(string)・`AttendanceMonthAggregate::submit(string $approverUserId)`・`ExpenseClaimAggregate::submit(string …)`・`WorkflowRequestAggregate::submit(string …)`・`WorkflowRequestSubmitted::$approverUserId`(および `AttendanceMonthSubmitted`・`ExpenseClaimSubmitted`)。`workflow_requests.approver_user_id`(`2026_07_09_150640:22`)と `WorkflowRequestDrafted.approverUserId`(`?string`)は既に nullable。
- `SubmitWorkflowRequestHandler` は承認者 null なら `ValidationException`。Shared Reactor(`SubmitWorkflowRequestOnAttendanceMonthSharedReactor`・`...OnExpenseClaimSharedReactor`)は下書きの `approver_user_id` をそのまま渡す。
- 休暇4種の先例: Controller は設定を読まず、入口を `/requests`・`/requests/workflow` に分け、Handler が `LeaveApprovalRequirement::directRequestRejection`(`RequestPaidLeaveHandler.php:85` ほか)で拒否する。
- 関連: `20261205-approval-not-required-submit-fix`(実装中。提出イベントの `autoApproved`・`SubmitWorkflowRequest.autoApproval`)。本変更はその後に行う。MCP の `SubmitMonthlyAttendanceTool.php:33-35,69-70` は月次提出の入口に `approver_user_id` を送る。

## 設計前提の検証
- 正データ/派生: 承認の要否の判断は各ドメインの提出 Handler(`$autoApprove`)が既に行っている。判断の結果は提出イベントの `autoApproved`(別の変更セット)に載る。
- 定義と実態: プレースホルダ(申請者本人)は、「承認不要」と「自己承認」の2つの意味で使われている(不具合の根本)。承認不要は承認者 null、自己承認は承認者=提出者、と区別する。
- イベントの意味: `AttendanceMonthSubmitted`・`ExpenseClaimSubmitted`・`WorkflowRequestSubmitted` の承認者を null 可にする(既存イベントは値を持つので読める。新しく null を持つのは承認不要の提出のみ)。
- 原因の分類: 設計の誤り(承認不要と自己承認が同じ表現)。
- 横展開: 休暇4種・振替休日は入口を分けており対象外(振替は承認者が常に必須で、Controller の検証に残す)。代休の `requestGrantCancellation` の応答の分岐は対象外。
- 監査・通知(承認の記録者の変化): 統合後、承認不要の提出は承認者 null になり、`$isSelfApproval=false` のまま、`ApproveWorkflowRequestOnAttendanceMonthApprovedReactor`・`...OnExpenseClaimAutoApprovedReactor` の `approvedByUserId=null` の経路で承認される。承認の記録者(`approved_by`)は、これまでの「申請者」から null(システム自動承認)に変わる。承認不要設定で承認者を指定してきた場合は、承認者を無視する(記録しない)。通知(承認依頼通知)は、自動承認では送らない(従来の自己承認も送らない)。この差異は docs/10 に明記する。
- 補正・移行: 過去イベントは変更しない(null 可の項目追加のみ)。一覧のページング・項目名の論理名: 該当なし。

## 仕様検討

### 論点1: 承認者必須の判定の置き場所
- 選択肢: A. Workflow の `SubmitWorkflowRequestHandler` に置く。B. 各ドメインの提出 Handler(`SubmitAttendanceMonthHandler`・`SubmitExpenseClaimHandler`)に置く。
- 決定: B。`$autoApprove` が false で承認者が null のとき、`ValidationException`(`approver_user_id`「承認者を指定してください。」)を投げる。
- 理由: 承認要否を知っているのは各ドメインの Handler(Workflow ではない)。A は、Drafted Reactor が null で skip する経路では提出が始まらず、422 が出ない(設計レビューの指摘)。
- 未確定・要確認事項: なし

### 論点2: 連鎖の起動と型の変更
- 決定: 3つの Drafted Reactor(月次・経費・振替)のうち、月次・経費は「承認者 null でも起動」に変える(null で skip しない)。振替は承認者が常に必須のため、Controller の検証(`required`)を残し、Reactor の skip も維持する。承認者を null 可にする型は、`SubmitAttendanceMonth`・`SubmitExpenseClaim` の Command、`AttendanceMonthAggregate::submit`・`ExpenseClaimAggregate::submit`・`WorkflowRequestAggregate::submit`、`AttendanceMonthSubmitted`・`ExpenseClaimSubmitted`・`WorkflowRequestSubmitted` のイベント(既定 null。旧イベントは値があるので読める)、`SubmitWorkflowRequest` の `approverUserId`(既に nullable)。`SubmitWorkflowRequestHandler` は、`autoApproval=true`(提出イベントの `autoApproved` から Reactor が渡す)のとき承認者 null を許し、それ以外で承認者 null なら従来どおり `ValidationException`。Controller は `approver_user_id` を常に `nullable`(判定を持たない)にし、プレースホルダを廃止し、月次の `LeaveApprovalGuard` の先行呼び出し(:828)を削除して Handler の1か所(`SubmitAttendanceMonthHandler.php:52`)にする(`CommandBus::dispatch` は `DB::transaction` のため、Handler の失敗で下書きごと巻き戻る)。
- 理由: 連鎖の起動条件(null で skip)と型の non-null 制約が、プレースホルダを必要にしていた本当の理由である。

### 論点3: 実施順
- 決定: `20261205-approval-not-required-submit-fix`(提出イベントの `autoApproved`)の後に行う。リリース順序は `docs/changesets/release-order-20261205.md`。

## 仕様確定事項(まとめ)
1. 型: `SubmitAttendanceMonth`・`SubmitExpenseClaim`・各 Aggregate の `submit`・`WorkflowRequestAggregate::submit`・`AttendanceMonthSubmitted`・`ExpenseClaimSubmitted`・`WorkflowRequestSubmitted` の `approverUserId` を `?string`(イベントは既定 null)にする。
2. Reactor: `AttendanceMonthLockOnWorkflowRequestDraftedReactor`・`ExpenseClaimSubmitOnWorkflowRequestDraftedReactor` の null skip を外す。`ShiftSwapRequestOnWorkflowRequestDraftedReactor` は変更しない。
3. Handler: `SubmitAttendanceMonthHandler`・`SubmitExpenseClaimHandler` が `!$autoApprove && approver===null` で `ValidationException`(`approver_user_id`)。`SubmitWorkflowRequestHandler` は `autoApproval=true` のとき承認者 null を許し、`$isSelfApproval` は false、承認は既存の `approvedByUserId=null` の Reactor 経路に任せる。承認者が指定されていて `autoApproval=true` の場合は、承認者を記録せず null にする。
4. Controller: `AttendanceController::submitMonth`・`ExpenseClaimController::submit` から、設定の参照・required/nullable の切替・プレースホルダ・月次の `LeaveApprovalGuard` の先行呼び出しを削除する。`approver_user_id` は常に `nullable`。OpenAPI 更新。MCP の `SubmitMonthlyAttendanceTool` は送る項目が変わらないため互換(テストで確認)。
5. テスト(権限は `tests/Support/GrantsApprovalPermission.php::revokeApprovalBaseline` で外した一般社員も含む): 承認要設定で承認者なし→422(`approver_user_id`。月次・経費)、承認要設定で承認者あり→提出(承認待ち)、承認不要設定で承認者なし→提出と同時に承認済み(承認の記録者が null)、承認不要設定で承認者を指定→承認者は無視され承認済み、閾値自動承認(承認要設定で全明細が閾値以下)、月次の `LeaveApprovalGuard` 失敗で下書きごと巻き戻る、自己承認(承認要設定で承認者に自分自身)は承認権限が無ければ422(A2 の回帰)、`approver` が null の `AttendanceMonthSubmitted`/`ExpenseClaimSubmitted` を再生・作り直しても Projector が壊れない、旧イベント(承認者あり)の再生。`20261205-approval-not-required-submit-fix` の `ApprovalNotRequiredWithoutPermissionTest` が引き続き PASS する。
6. docs: `docs/10-usecases-workflow.md`(承認不要の提出と承認の記録者・通知の差異)、`docs/17-events.md`(承認者の null 可)、`docs/03-architecture.md`(B1 の記録があれば是正済みに)、`docs/changesets/candidates-20261204.md`(B1 完了)。

## 受け入れ条件
- Controller(`AttendanceController::submitMonth`・`ExpenseClaimController::submit`)が `attendance_requires_approval`/`expense_claim_requires_approval` を読まず、プレースホルダの承認者を作らない。
- 承認要設定で承認者なしの提出は422、承認不要設定は承認権限の無い一般社員でも提出でき承認済み(承認の記録者は null)になる。月次の承認前ガードで失敗すると下書きごと巻き戻る。
- 旧イベントの再生と、`approver` が null のイベントを含む作り直しが壊れない。
- backend の全テスト(CIと同じ条件)、MCP のテスト(`mcp/tests/Feature/Mcp/MonthlyAttendanceDraftFlowTest.php`)が PASS する。

## 対象外
- 休暇4種・振替休日の入口。代休の `requestGrantCancellation` の応答の分岐。承認種類ごとの承認者設定(E1)・`system_settings` の業務設定の移行(E6)。

## ドキュメントへの影響
仕様確定事項6のとおり。

## モック・アセット
なし

## 実装対象
backend(Command・Aggregate・イベント・Handler・Reactor・Controller・OpenAPI・テスト)、docs。MCP のテスト確認。

## 検証方法
`cd backend && DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress`(全件。CIと同じ条件も)、`cd mcp && php artisan test`(月次勤怠の提出)。

## レビュー履歴
- 初版(2026-12-05)
- 設計レビュー(独立, 2026-12-05)の指摘と対応: 重大(承認者 null の許容が連鎖全体に及ぶ→B1 を別の変更セットに分離、`StoredEventCorrector` は過去への挿入ができない→末尾追記に変更、migration での ID 置換は旧整数と code の対応が消える→型変更のみにして運用コマンドで書き換え、`drafted_at` は同一秒で順序が決まらない→`stored_event_id`、再生成の順序の矛盾→`release-order-20261205.md` で固定)と要修正(確認事項の丸投げの解消・E5 の所有者チェックの先例の誤り・E4 の builder の署名・CI の検証手順・規約の原則1の改訂など)を反映した。

## 実装結果
- 型: `SubmitAttendanceMonth`・`SubmitExpenseClaim`・各 Aggregate の `submit`・`WorkflowRequestAggregate::submit`・`AttendanceMonthSubmitted`・`ExpenseClaimSubmitted`・`WorkflowRequestSubmitted` の `approverUserId` を `?string`(イベントは末尾の既定 null。旧イベントは値があるので読める)に。**仕様の型一覧に無い追加**: `AttendanceMonthShared`・`ExpenseClaimShared` の `sharedWithUserId` も `?string`(Shared が連鎖の起点で承認者をそのまま渡すため)。2つの Projector は `sharedWithUserId` が null のとき `entity_shares` を作らない(承認者がいないので開示先が無い)。
- Reactor: 月次・経費の Drafted Reactor の null skip を削除。振替は変更なし。
- Handler: 月次・経費の Handler が `!$autoApprove && approver===null` で `ValidationException`(`approver_user_id`「承認者を指定してください。」)。承認不要のときは承認者が指定されても null で提出(承認の記録者も null)。`SubmitWorkflowRequestHandler` は `viaReactor && autoApproval` のとき承認者を null にし `$isSelfApproval=false`(承認は既存の `approvedByUserId=null` の Reactor 経路)。承認依頼通知は承認者 null では送らない。
- Controller: `submitMonth`・`submit` から設定の参照・required/nullable の切替・プレースホルダ・月次の `LeaveApprovalGuard` 先行呼び出しを削除(`approver_user_id` は常に nullable。Guard は Handler の1か所)。OpenAPI 更新。
- 承認不要で承認者を指定した場合、`workflow_request.drafted` には指定された承認者が残るが、Submitted で null になり ReadModel も null で上書きされる(仕様どおり)。
- テスト: `ApprovalRequirementInHandlersTest`(17件。権限を外した一般社員を含む。承認要+承認者なし→422で下書きも残らない、承認要+承認者あり→承認待ち、承認不要→提出と同時に承認済み・記録者 null、承認者を指定しても無視、閾値自動承認、自己承認の権限なし→422〔A2の回帰〕、月次の Guard 失敗で下書きごと巻き戻る、null の Submitted/Shared の再生)、`ApprovalNotRequiredRebuildTest`(承認不要・承認要を混ぜた履歴の作り直しで差分なし・2回目 changed_tables=0)。既存テストの修正は不要だった。
- 検証(メインで再実行): backend 全件をCI相当で 2667件 PASS、E2E(scenario-02・04・99)17件 PASS。
- 未実施: MCP のテスト(`mcp/tests/Feature/Mcp/MonthlyAttendanceDraftFlowTest.php`)は `mcp/vendor` が無く未実行(送る項目は変わらず互換のはず。mcp の依存を入れた環境で確認する)。
