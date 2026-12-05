# 承認・差戻しを共通の承認APIに統一し、承認要否の判定を Controller から外す(B1・B2)

ステータス: 検討中

## 変更要望(原文)
「経費のAPIに承認があることがおかしいと思いますが申請の承認は必ず承認APIを使えばいいのではないですか?どういう実装になっているのでしょうか」「共通の承認APIに統一する方式で進めてください」(2026-12-05)。B2 は「C案」を選んだが、その後「共通の承認APIに統一する方式」に切り替えた。

## 背景・目的
承認の実体は Workflow 文脈の `ApproveWorkflowRequest`/`ReturnWorkflowRequest` の1つだけだが、経費・振替休日・月次勤怠(と休暇3種)には、ドメイン別の `approve`/`return`/`to-approve` エンドポイントが別にある。経費・振替・月次のものは、Controller が `workflow_requests` を検索して「提出中の申請ID」を探しており(原則15の違反。B2)、承認要否の判定も Controller に残っている(原則9。B1)。承認は共通 API だけに集約し、ドメイン別の入口と検索を廃止する。

## 現状(As-Is)
調査(2026-12-05)による事実:
- 共通: `POST /workflow-requests/{id}/approve|return`(`WorkflowRequestController::approve`:577-587・`return`:596-606、`permission:approval.execute`)。承認者判定は `ApproveWorkflowRequestHandler.php:39-41`(指定承認者以外は422)。応答は `WorkflowRequestResource`。`CommandBus::dispatch` は `DB::transaction` で包み、Reactor は同期。承認後に各ドメインの状態は対応表経由の Reactor が更新する(`ExpenseClaimApprovalOnWorkflowRequestApprovedReactor`・`AttendanceMonthApprovalOnWorkflowRequestApprovedReactor`・`ShiftSwapApprovalOnWorkflowRequestApprovedReactor`・休暇も同様)。
- ドメイン別(廃止候補): `routes/api.php` の `/expense-claims/{}/approve|return`(:256-257)・`/expense-claims/to-approve`(:247)・`/shift-swap/requests/{}/approve|return`(:525-526)・`/shift-swap/requests/to-approve`(:521)・`/attendance-months/{}/approve|return`(:397-398)・`/attendance/months/to-approve`(:374)・休暇3種の `/requests/{}/approve|return`(paid :436-437、special :476-477、compensatory :502-503)と `/requests/to-approve`(:432,472,499)。
- frontend の呼び出し: 経費の承認・差戻しは `api/expenseClaims.ts:98-103` → `hooks/useExpenseClaims.ts:122-139` → `ExpenseClaimDetailPage.tsx:88-89,283-292`。統合承認画面 `hooks/useApprovals.ts:9-31` の `approveBySubject`/`returnBySubject` だけが月次・経費をドメイン API に振り分ける(`ApprovalsPage` 自体は `/workflow-requests/to-approve`)。振替の承認は `api/shiftSwap.ts:27,31,43`・`hooks/useShiftSwap.ts` に定義があるがページからの呼び出しは無い。休暇3種・`to-approve` 3本はフロントからの呼び出しが無い。E2E: `e2e/support/api.ts:183`(有給の承認)・`:507`(月次の承認)。
- Controller の `workflow_requests` 直読み: `ExpenseClaimController::submittedWorkflowRequestId`(:470-484)・`ShiftSwapRequestController::submittedWorkflowRequestId`(:244-256)・`AttendanceController::submittedWorkflowRequestFor`(:925-933。並びが他と違い `latest('submitted_at')`)。`BackOfficeTaskController::detailResource`(:197-202)の `loadMorph('source', ...)` は、遷移判定(`BackOfficeTaskTransitionPolicy::isAllowed`)も `BackOfficeTaskResource` も `source` を使わず不要。`exists:workflow_requests,id` の重複検証が `resubmission_of` の7箇所(`AttendanceController.php:818`・`ExpenseClaimController.php:331`・`CompensatoryLeaveController.php:307`・`PaidLeaveController.php:641`・`ShiftSwapRequestController.php:120`・`SpecialLeaveController.php:507`・`AttendanceController.php:992` の確定取消)にあり、`DraftWorkflowRequestHandler::assertResubmittable`(:81-84)が既に存在を検査している。
- 応答: `ExpenseClaimResource`・`ShiftSwapRequestResource`・`AttendanceMonthResource` は `workflow_request_id` を持たない。休暇3種の Resource は `attachWorkflowRequestIds`(非永続属性)で付与している。対応表 `expense_claim_workflow_links`・`shift_swap_workflow_links`・`attendance_month_workflow_links`(migration `2026_11_29_000050/51/52`)は主キーが `workflow_request_id` のみで、対象ID側の索引・発生順の列が無い。経費・月次は再申請で同じ対象に複数の workflow が紐づく。振替は再申請ごとに新しい対象(1:1)。
- B1: `AttendanceController::submitMonth`(:804-849)・`ExpenseClaimController::submit`(:320-354)が `attendance_requires_approval`/`expense_claim_requires_approval` で `approver_user_id` の必須性を切り替え、承認不要のとき申請者本人をプレースホルダにする。月次は `LeaveApprovalGuard::ensureApproved` を Controller(:828)と Handler(`SubmitAttendanceMonthHandler.php:52`)で二重に呼ぶ。休暇4種は入口を `/requests`・`/requests/workflow` で分け、Handler が `LeaveApprovalRequirement::directRequestRejection` で拒否する形(違反なし)。
- 既決事項との衝突: `docs/changesets/20261128-remaining-entrypoints/spec.md` 論点8は「ドメイン別の入口を残し、中身を Workflow Command に差し替える」と決めている。本変更はそれを置き換える(下記論点1)。
- 関連する不具合修正: `20261205-approval-not-required-submit-fix`(提出イベントの `autoApproved`)。本変更はその後に行う。

## 設計前提の検証
- 正データ/派生: 「提出中の申請」はドメイン側(経費・月次・振替の `status`)と対応表の組で決める。対応表は Workflow の `workflow_request.drafted` を購読する Projector が書く派生データ(再生成可能)。`workflow_requests` は読まない(原則15)。
- 定義と実態: docs/10・12 等は「ドメイン別の承認」を前提にした記述がある可能性がある。実装後に grep して直す。
- イベントの意味: 変更なし。対応表に発生順の列(`drafted_at`)を足すのは、同じ `workflow_request.drafted` の発生時刻を写すだけ(新しい事実を持たない)。
- 原因の分類: 設計の誤り(他文脈のテーブルの直読み・入口の二重化)。対症療法ではなく入口の廃止で正す。
- 横展開: 経費・月次・振替に加え、休暇3種(有給・特別休暇・代休)の承認・差戻し・承認待ち一覧も同じ廃止対象とする(`ui-interaction-patterns` §2.25 の「揃える」に沿う。休暇は既に対応表経由で `workflow_request_id` を使っており、フロントの呼び出しが無い)。対象外: 代休の付与取消の承認(`POST /compensatory-leave/grant-cancellations/{}/approve`。Workflow を経由しない専用テーブルの更新で、workflow 化が前提の別の変更)、月次の確定取消(`revert-confirmation`。承認ではなく救済コマンド)、経費の取消(`cancel`。承認ではない)。
- 廃止で読まれなくなるもの: 上記エンドポイント・`ExpenseClaimController::submittedWorkflowRequestId` ほか3つの検索・フロントの `approveExpenseClaim`/`returnExpenseClaim`/`approveShiftSwapRequest`/`returnShiftSwapRequest`/`fetchMonthsToApprove` 等と対応する hooks・`useApprovals` の振り分け・OpenAPI の operationId 約15件・E2E のヘルパー。使用箇所は実装時に `grep` で全て洗い出し、残さない。
- 補正・移行の実行経路: 対応表の列追加は migration(スキーマのみ)、値の再生成は `read-models:rebuild`(運用コマンド)。データを migration で補正しない。
- 一覧のページング: 変更なし(承認待ち一覧は既存の共通 API)。項目名の論理名: 追加の画面項目なし。

## 仕様検討

### 論点1: 既決事項(20261128 論点8)との関係
- 選択肢: A. ドメイン別の入口を残す(既決事項どおり)。B. 入口を廃止し共通の承認 API に統一する(ユーザー決定 2026-12-05)。
- 決定: B。20261128 論点8は本変更で置き換える(`20261128-remaining-entrypoints/spec.md` の該当論点に「2026-12-05 置き換え済み」の追記を行う)。
- 理由: 入口が二重になると、Controller が他文脈のテーブルを検索する必要が生じる。承認の実体は1つなので、入口も1つにする。
- 未確定・要確認事項: なし

### 論点2: 詳細画面が承認する申請ID(`workflow_request_id`)をどう得るか
- 選択肢: A. 経費・振替・月次の応答に `workflow_request_id` を付ける(対応表に発生順の列と索引を足し、最新を引く)。B. 共通の一覧の応答に `subject_id` を足して画面が引く。C. 各ドメインの ReadModel に `current_workflow_request_id` を持たせ、Workflow の状態変化(提出・差戻し・承認・取消)を購読して更新する。
- 決定: A。
- 理由: 画面の詳細・一覧の応答は既にドメインの Resource で、1往復で申請IDが得られる。「最新」は対応表の `drafted_at`(`workflow_request.drafted` の発生時刻)の最大で決め、状態の判定はドメイン自身の `status`(経費の承認待ち、月次の申請中、振替の申請中)で行う(画面は承認待ちのときだけボタンを出す)。C は Workflow の4種のイベントを各ドメインが購読する必要があり規模が大きい。B は振替の `subject_summary` が null で足りない。
- 未確定・要確認事項: 1つの対象に `SUBMITTED` の申請が同時に2つあることは、提出時の状態ガードと同一トランザクションにより起きない(調査の推測)。実装で、ドメインの状態が承認待ちのときの最新の申請が必ず `SUBMITTED` であることを、経費・月次・振替の差戻し→再申請→承認のシナリオテストで確かめる。

### 論点3: 対応表の変更
- 決定: 3つの対応表(`expense_claim_workflow_links`・`shift_swap_workflow_links`・`attendance_month_workflow_links`)に、`drafted_at`(timestamp。イベントの発生時刻)と、対象ID側の索引(`claim_id`・`shift_swap_request_id`・`attendance_month_id` と `drafted_at` の複合)を足す。各 Projector は `workflow_request.drafted` の発生時刻を書く。既存行の `drafted_at` は `read-models:rebuild`(運用コマンド)で埋める。migration は NOT NULL にせず nullable で足し、再生成後に Resource が使う(再生成前は `created_at` で代替しない)。リリース手順(docs/27)に「デプロイ後に `read-models:rebuild` を実行する」を書く。
- 理由: 派生データの列の追加・再生成は、原則2・`data-correction` に沿う。

### 論点4: B1(承認要否の判定を Controller から外す)
- 選択肢: A. 1エンドポイントのまま、承認者の必須判定を Handler(`SubmitWorkflowRequestHandler`)に移す。B. 休暇のように入口を `/submit` と `/submit/workflow` に分ける。
- 決定: A。
- 理由: 経費は明細単位の閾値自動承認があり、画面が閾値を知る必要が生じる(原則9・11に反する)ため B は不向き。承認の要否を知っているのは各ドメインの提出 Handler(`$autoApprove`)で、その結果は `20261205-approval-not-required-submit-fix` により提出イベントの `autoApproved` に載る。
- 内容: Controller は `approver_user_id` を常に `nullable`(提出時の必須判定を持たない)にし、プレースホルダ(申請者本人)を廃止する。`DraftWorkflowRequestHandler` は subject 付きの下書きで承認者 null を許す。`SubmitWorkflowRequestHandler` は、`autoApproval=true`(各ドメインの提出イベントの `autoApproved` から Reactor が渡す)のとき承認者 null を許し、それ以外で承認者が無ければ `ValidationException`(`approver_user_id`「承認者を指定してください。」)を返す(例外で連鎖全体=月次提出・経費提出ごと巻き戻る)。`autoApproval=true` のとき、Workflow は `approvedByUserId=null` のセンチネルで承認済みにする既存の仕組み(`ApproveWorkflowRequestOnAttendanceMonthApprovedReactor`・`...OnExpenseClaimAutoApprovedReactor`)に従う。`AttendanceController::submitMonth` の `LeaveApprovalGuard::ensureApproved` の先行呼び出し(:828)は削除し、Handler 側(`SubmitAttendanceMonthHandler.php:52`)の1か所にする(`CommandBus::dispatch` は `DB::transaction` のため、Handler の失敗で下書きごと巻き戻る。テストで確かめる)。
- 未確定・要確認事項: `workflow_requests.approver_user_id` と `WorkflowRequestAggregate::submit` が承認者 null を許すか(許さなければ列を nullable にする migration と Aggregate の変更が要る)を実装時に確かめ、必要なら本変更に含める。`AttendanceMonthLockOnWorkflowRequestDraftedReactor.php:31`・`ExpenseClaimSubmitOnWorkflowRequestDraftedReactor.php:30` が `approverUserId === null` で skip する現状の意味(プレースホルダ廃止後は null が正常値になる)を確かめ、skip が誤動作しないことをテストで確かめる。

### 論点5: B2 のその他の整理
- 決定: ① `BackOfficeTaskController` の `loadMorph` を削除する(`BackOfficeTaskAllowedStatusesTest` で挙動が変わらないことを確かめる)。② `resubmission_of` の `exists:workflow_requests,id`(7箇所)を Controller から外し、`DraftWorkflowRequestHandler::assertResubmittable` の検査(存在・同種・状態)に任せる(エラーメッセージが変わる箇所はテストを直す)。③ `RepairCancelledAttendanceMonthsCommand` は `20261205-release-migration-removal` で削除するので本変更では扱わない。④ アーキテクチャテスト `WorkflowTablesNotReadByOtherContextsTest` の走査範囲を `app/Http/Controllers/Api`(Workflow 文脈自身の Controller=`WorkflowRequestController`・`AttachmentController` 等は許可リストで除く)と `app/Console` に広げ、違反ゼロにする。
- 理由: 検査の抜け(Http・Console は対象外と明記されていた)を塞ぐ。

### 論点6: API・frontend の互換
- 決定: 経費・振替・月次(と休暇3種)の `approve`/`return`/`to-approve` を、非推奨期間を置かず一括で廃止する。frontend と backend は同じリリースで配置する(`docs/27` に追記)。
- 理由: 廃止する入口に対する frontend の呼び出しは経費の詳細と統合承認画面だけで、同時に置き換える。
- 未確定・要確認事項: 外部の呼び出し元(MCP・端末アプリ・外部連携)が廃止する入口を使っていないことを `grep`(`mcp/`・端末アプリ向けの API)で確かめる。使っていれば本変更で置き換える(`mcp/app/Mcp/Tools/MonthlyDraft/SubmitMonthlyAttendanceTool.php` は提出の入口で、`approver_user_id` を送る形のまま互換)。

### 論点7: 承認後の画面の更新と応答の型
- 決定: 共通の承認 API の応答(`WorkflowRequestResource`)に変わるので、経費の詳細画面は承認・差戻しの成功後に、経費の詳細(`/expense-claims/{id}`)を再取得(クエリの無効化)して最新の状態を表示する。承認ボタンは、経費の `status` が承認待ちで `workflow_request_id` があり、利用者が承認者のときだけ出す(既存の表示条件を維持)。
- 理由: 画面は承認後の状態をドメインの応答から表示している。

## 仕様確定事項(まとめ)
実装の順序(依存の少ない順):
1. 【backend: 対応表】3つの migration(`drafted_at`・索引)、3つの Projector(`drafted_at` の書き込み)、3つの Resource(`ExpenseClaimResource`・`ShiftSwapRequestResource`・`AttendanceMonthResource` に `workflow_request_id`=対象の対応表で `drafted_at` が最大の行。無ければ null)。OpenAPI 更新。テスト: 各ドメインで「提出→差戻し→再申請」の後、最新の申請IDが返ること(経費・月次)、振替は新しい対象の1:1であること。
2. 【backend: B1】論点4の内容。`AttendanceController::submitMonth`・`ExpenseClaimController::submit`・`DraftWorkflowRequestHandler`・`SubmitWorkflowRequestHandler`・Reactor の null skip の見直し。テスト(`tests/Support/GrantsApprovalPermission.php::revokeApprovalBaseline` で権限を外した一般社員も含む): 承認要設定で承認者なし→422(`approver_user_id`)、承認要設定で承認者あり→提出、承認不要設定で承認者なし→提出と同時に承認済み、閾値自動承認、月次の `LeaveApprovalGuard` 失敗で下書きごと巻き戻る。
3. 【backend: 廃止】論点1・6の対象エンドポイントとルート・Controller メソッド・OpenAPI の削除、`submittedWorkflowRequestId` ほか3つの検索の削除、`loadMorph` の削除、`exists:workflow_requests` の削除。テスト: 廃止したエンドポイントを呼ぶ既存テスト(経費 `ExpenseClaimFlowTest`・`ExpenseClaimReturnAndCancelTest`・`ExpenseClaimLockAndShareTest`、振替 `ShiftSwapRequestTest`・`ShiftSwapAttendanceReactorTest`・`AttendanceShiftSwapRequestRebuildTest`・`MonthSubmitGuardScenarioTest`、月次(approve 11ファイル・return 4ファイル)、休暇(paid 21・special 8・compensatory 7ファイル))は、共通ヘルパー `tests/Support/ApprovesWorkflowRequests.php`(例: `approveRequest($subjectType, $subjectId)` が対応表から `workflow_request_id` を引き、`/api/workflow-requests/{id}/approve` を呼ぶ。対応表は読み取りに限る)を経由する呼び出しへ書き換える。`to-approve` を呼ぶテストは共通の `/api/workflow-requests/to-approve` へ。
4. 【frontend】`api/expenseClaims.ts`・`api/attendance.ts`・`api/shiftSwap.ts` から廃止分の関数を削除、`hooks/useApprovals.ts` の `approveBySubject`/`returnBySubject` の振り分けを削除して全て共通 API に、`hooks/useExpenseClaims.ts`・`hooks/useShiftSwap.ts`・`hooks/useAttendance.ts` の廃止分の hooks を削除、`ExpenseClaimDetailPage.tsx` は共通の承認 hook と `workflow_request_id` を使う、`api/types.ts` に `workflow_request_id` を足す。Vitest・stories(`ApprovalsPage.stories.tsx`・`HomeDashboardPage.stories.tsx`)の直し。
5. 【E2E】`e2e/support/api.ts:183,507` を共通の承認 API に変える。経費の承認・月次の承認を通る spec(`grep` で特定し、その spec だけ流す。全件は流さない)。
6. 【アーキテクチャテスト・docs】論点5④。`docs/03-architecture.md` 3.10(既存の例外から B1・B2 を削除し是正済みと記録)、`docs/10-usecases-workflow.md`・`docs/07`・`docs/09`・`docs/12`(承認の入口)、`docs/testing/scenario-tests.md`、`docs/27-release-runbook.md`(frontend と同時配置・デプロイ後の `read-models:rebuild`)、`docs/changesets/20261128-remaining-entrypoints/spec.md`(置き換えの追記)、`docs/changesets/candidates-20261204.md`(B1・B2 を完了)。

## 受け入れ条件
- 経費・振替・月次・休暇3種の承認・差戻し・承認待ち一覧のドメイン別エンドポイントが存在せず、全ての承認が `POST /workflow-requests/{id}/approve|return` で行われる。
- Controller(`app/Http`)と Console が `workflow_requests` を読まない(アーキテクチャテストが `app/Http/Controllers/Api`〔Workflow 自身を除く〕と `app/Console` を走査して PASS)。
- 経費・振替・月次の詳細・一覧の応答に `workflow_request_id` が含まれ、差戻し→再申請の後も最新の申請を指す(テスト)。
- 承認要設定で承認者なしの提出は422、承認不要設定は承認権限の無い一般社員でも提出でき承認済みになる。月次の承認前ガード(申請中の休暇)で失敗すると下書きごと巻き戻る(テスト)。
- 経費の詳細画面から承認・差戻しができ、成功後に最新の状態が表示される(Vitest。承認を通る E2E spec が PASS)。
- backend の全テスト(CIと同じ条件)、frontend の全 Vitest・型チェック・lint が PASS する。
- 廃止した関数・hooks・OpenAPI の operationId が `grep` で0件。

## 対象外
- 代休の付与取消の承認(Workflow 非経由の別の仕組み)の workflow 化。月次の確定取消の救済コマンド。経費の取消。
- `compensatory_leave_requires_approval` による `CompensatoryLeaveController::requestGrantCancellation` の応答の分岐(表示の分岐のみ。別の変更)。
- 承認種類ごとの承認者の設定(E1)、`system_settings` の業務設定のドメインへの移行(別の変更セット)。
- `RepairCancelledAttendanceMonthsCommand`(`20261205-release-migration-removal` で削除)。

## ドキュメントへの影響
仕様確定事項6のとおり。`docs/16-database-schema.md`(3つの対応表の `drafted_at`・索引)、`docs/17-events.md`(変更なし。`autoApproved` は別の変更セット)も更新する。

## モック・アセット
なし
