# 承認・差戻しを共通の承認APIに統一する(B2。承認要否の判定の移動=B1は別の変更セット)

ステータス: 完了

## 変更要望(原文)
「経費のAPIに承認があることがおかしいと思いますが申請の承認は必ず承認APIを使えばいいのではないですか?どういう実装になっているのでしょうか」「共通の承認APIに統一する方式で進めてください」(2026-12-05)。B2 は「C案」を選んだが、その後「共通の承認APIに統一する方式」に切り替えた。

## 背景・目的
承認の実体は Workflow 文脈の `ApproveWorkflowRequest`/`ReturnWorkflowRequest` の1つだけだが、経費・振替休日・月次勤怠(と休暇3種)には、ドメイン別の `approve`/`return`/`to-approve` エンドポイントが別にある。経費・振替・月次のものは、Controller が `workflow_requests` を検索して「提出中の申請ID」を探している(原則15の違反。B2)。承認は共通 API だけに集約し、ドメイン別の入口と検索を廃止する。承認要否の判定が Controller に残る件(B1)は、承認者 null の許容が連鎖全体(Reactor・Command・Aggregate・イベントの型)に及ぶため、設計レビューの指摘により `20261205-approval-requirement-in-handlers` に分離した。

## 現状(As-Is)
調査(2026-12-05)による事実:
- 共通: `POST /workflow-requests/{id}/approve|return`(`WorkflowRequestController::approve`:577-587・`return`:596-606、`permission:approval.execute`)。承認者判定は `ApproveWorkflowRequestHandler.php:39-41`(指定承認者以外は422)。応答は `WorkflowRequestResource`。`CommandBus::dispatch` は `DB::transaction` で包み、Reactor は同期。承認後に各ドメインの状態は対応表経由の Reactor が更新する(`ExpenseClaimApprovalOnWorkflowRequestApprovedReactor`・`AttendanceMonthApprovalOnWorkflowRequestApprovedReactor`・`ShiftSwapApprovalOnWorkflowRequestApprovedReactor`・休暇も同様)。
- ドメイン別(廃止候補): `routes/api.php` の `/expense-claims/{}/approve|return`(:256-257)・`/expense-claims/to-approve`(:247)・`/shift-swap/requests/{}/approve|return`(:525-526)・`/shift-swap/requests/to-approve`(:521)・`/attendance-months/{}/approve|return`(:397-398)・休暇3種の `/requests/{}/approve|return`(paid :436-437、special :476-477、compensatory :502-503)と `/requests/to-approve`(:432,472,499)。`/attendance/months/to-approve`(:374、`AttendanceController::monthsToApprove`:1068-1084)は、`attendance.update` 権限者に確定待ち(status=APPROVED)も返し、共通の `/workflow-requests/to-approve` に無い観点を持つ(論点6)。
- frontend の呼び出し: 経費の承認・差戻しは `api/expenseClaims.ts:98-103` → `hooks/useExpenseClaims.ts:122-139` → `ExpenseClaimDetailPage.tsx:88-89,283-292`。統合承認画面 `hooks/useApprovals.ts:9-31` の `approveBySubject`/`returnBySubject` だけが月次・経費をドメイン API に振り分ける(`ApprovalsPage` 自体は `/workflow-requests/to-approve`)。振替の承認は `api/shiftSwap.ts:27,31,43`・`hooks/useShiftSwap.ts` に定義があるがページからの呼び出しは無い。休暇3種・`to-approve` 3本はフロントからの呼び出しが無い。E2E: `e2e/support/api.ts:183`(有給の承認)・`:507`(月次の承認)。
- Controller の `workflow_requests` 直読み: `ExpenseClaimController::submittedWorkflowRequestId`(:470-484)・`ShiftSwapRequestController::submittedWorkflowRequestId`(:244-256)・`AttendanceController::submittedWorkflowRequestFor`(:925-933。並びが他と違い `latest('submitted_at')`)。`BackOfficeTaskController::detailResource`(:197-202)の `loadMorph('source', ...)` は、遷移判定(`BackOfficeTaskTransitionPolicy::isAllowed`)も `BackOfficeTaskResource` も `source` を使わず不要。`exists:workflow_requests,id` が `resubmission_of` の6か所(`AttendanceController.php:818`・`ExpenseClaimController.php:331`・`CompensatoryLeaveController.php:307`・`PaidLeaveController.php:641`・`ShiftSwapRequestController.php:120`・`SpecialLeaveController.php:507`)と、確定取消の `workflow_request_id`(`AttendanceController.php:992`。意味は別)にある。`resubmission_of` の6か所は `DraftWorkflowRequestHandler::assertResubmittable`(:81-84)が既に存在を検査している。`:992` は `RevertApprovedAttendanceMonthHandler.php:38` が対応表で検証している。
- 応答: `ExpenseClaimResource`・`ShiftSwapRequestResource`・`AttendanceMonthResource` は `workflow_request_id` を持たない。休暇3種の Resource は `attachWorkflowRequestIds`(非永続属性。`LeaveRequestWorkflowLinks`)で付与している。対応表 `expense_claim_workflow_links`・`shift_swap_workflow_links`・`attendance_month_workflow_links`(migration `2026_11_29_000050/51/52`)は主キーが `workflow_request_id` のみで、対象ID側の索引・順序の列が無い。経費・月次は再申請で同じ対象に複数の workflow が紐づく。振替は再申請ごとに `Str::uuid()` で新しい対象(1:1。`ShiftSwapRequestController.php:85`)。
- 既決事項との衝突: `docs/changesets/20261128-remaining-entrypoints/spec.md` 論点8は「ドメイン別の入口を残し、中身を Workflow Command に差し替える」と決めている。本変更はそれを置き換える(論点1)。
- 関連: `20261205-approval-not-required-submit-fix`(承認不要の提出イベントの `autoApproved`)は先に行う。`20261205-leave-resubmission-reason-and-lookup`(休暇3種の個別取得 API)と同じ休暇3つの Controller・routes・テストを変えるため、そちらを先に行う(論点7)。

## 設計前提の検証
- 正データ/派生: 「提出中の申請」はドメイン側(経費・月次・振替の `status`)と対応表の組で決める。対応表は Workflow の `workflow_request.drafted` を購読する Projector が書く派生データ(再生成可能)。`workflow_requests` は読まない(原則15)。Resource が自文脈の対応表を読むのは原則15に反しない。
- 定義と実態: docs/10・12 等の「ドメイン別の承認」の記述を、実装後に grep して直す。
- イベントの意味: 変更なし。対応表に足す `stored_event_id` は、`workflow_request.drafted` を記録した stored_events の id(新しい事実を持たない)。
- 原因の分類: 設計の誤り(他文脈のテーブルの直読み・入口の二重化)。対症療法ではなく入口の廃止で正す。
- 横展開: 経費・振替・月次に加え、休暇3種(有給・特別休暇・代休)の承認・差戻し・承認待ち一覧も同じ廃止対象とする(`ui-interaction-patterns` §2.25 に揃える。休暇は既に対応表経由で `workflow_request_id` を使っており、フロントの呼び出しが無い)。対象外: 代休の付与取消の承認(`POST /compensatory-leave/grant-cancellations/{}/approve`。Workflow を経由しない専用テーブルの更新)、月次の確定取消(`revert-confirmation`。承認ではなく救済コマンド)、経費の取消(`cancel`。承認ではない)、`/attendance/months/to-approve`(確定待ちの一覧を含む。論点6)。
- 廃止で読まれなくなるもの: 上記エンドポイント・3つの検索・frontend の `approveExpenseClaim`/`returnExpenseClaim`/`approveShiftSwapRequest`/`returnShiftSwapRequest` 等と対応する hooks・`useApprovals` の振り分け・OpenAPI の operationId・E2E のヘルパー。使用箇所は実装時に `grep` で全て洗い出し、残さない。
- 補正・移行の実行経路: 対応表の列追加は migration(スキーマのみ)、値の再生成は `read-models:rebuild`(運用コマンド)。データを migration で補正しない。リリース順序は `docs/changesets/release-order-20261205.md` に従う。
- 一覧のページング: 変更なし。項目名の論理名: 追加の画面項目なし。

## 仕様検討

### 論点1: 既決事項(20261128 論点8)との関係
- 決定: ドメイン別の入口を廃止し共通の承認 API に統一する(ユーザー決定 2026-12-05)。20261128 論点8は本変更で置き換え、`20261128-remaining-entrypoints/spec.md` の該当論点に「2026-12-05 置き換え済み(20261205-approval-api-unification)」と追記する。
- 理由: 入口が二重になると、Controller が他文脈のテーブルを検索する必要が生じる。承認の実体は1つなので、入口も1つにする。

### 論点2: 詳細画面が承認する申請ID(`workflow_request_id`)をどう得るか
- 選択肢: A. 経費・月次の応答に `workflow_request_id` を付ける(対応表に順序の列と索引を足し、最新を引く)。B. 共通の一覧の応答に `subject_id` を足して画面が引く。C. 各ドメインの ReadModel に `current_workflow_request_id` を持たせ、Workflow の状態変化を購読して更新する。
- 決定: A。振替は1:1のため、対応表の順序の列は不要で、`shift_swap_request_id` で引く(索引は足す)。
- 理由: 画面の詳細・一覧の応答は既にドメインの Resource で、1往復で申請IDが得られる。状態の判定はドメイン自身の `status` で行う(画面は承認待ちのときだけボタンを出す)。C は Workflow の4種のイベントを各ドメインが購読する必要があり規模が大きい。B は振替の `subject_summary` が null で足りない。
- 未確定・要確認事項: なし(順序の列は論点3で決定)。

### 論点3: 対応表の変更(順序の決め方)
- 選択肢: A. `drafted_at`(イベントの発生時刻)の最大。B. `stored_event_id`(単調増加)の最大。
- 決定: B。経費・月次の対応表に `stored_event_id`(bigint、nullable。`workflow_request.drafted` イベントの `storedEventId()`)を足し、「最新」は `ORDER BY stored_event_id DESC` の先頭とする。振替の対応表には足さない。3つの対応表に、対象ID側の索引(`claim_id`・`attendance_month_id`・`shift_swap_request_id`。経費・月次は `(対象ID, stored_event_id)` の複合)を足す。既存行の `stored_event_id` は `read-models:rebuild`(運用コマンド)で埋める。
- 理由: `stored_events.created_at` は秒精度で、差戻し→再申請が同一秒に起きると `drafted_at` の最大が決まらない(テストでは通常起きる)。`ReadModelFingerprinter` は `stored_event_id` という列名を比較から除くので、作り直しの差分も出ない。
- 未確定・要確認事項: なし

### 論点4: Resource の `workflow_request_id`
- 決定: `ExpenseClaimResource`・`AttendanceMonthResource` に `workflow_request_id`(対象の対応表で `stored_event_id` が最大の行。無ければ null)、`ShiftSwapRequestResource` に `workflow_request_id`(対応表の1行。無ければ null)を付ける。一覧では N+1 を避けるため、対応表を対象ID一括(サブクエリまたは join)で引く。休暇系の既存の `LeaveRequestWorkflowLinks` と同じ形に揃える。配備から `read-models:rebuild` までの間は、経費・月次の `workflow_request_id` が null(承認ボタンが出ない)。同じリリースで `read-models:rebuild` を行い、その間は統合承認画面(`/workflow-requests/to-approve`)から承認できる(`docs/27` に記載)。
- 理由: 自文脈の対応表の読み取りで、原則15に反しない。

### 論点5: B2 のその他の整理
- 決定: ① `BackOfficeTaskController` の `loadMorph` を削除する(`BackOfficeTaskAllowedStatusesTest` で挙動が変わらないことを確かめる)。② `resubmission_of` の `exists:workflow_requests,id`(6か所)と確定取消の `workflow_request_id` の `exists:workflow_requests,id`(`AttendanceController.php:992`)を Controller から外し、前者は `assertResubmittable`、後者は `RevertApprovedAttendanceMonthHandler` の検査に任せる(エラーメッセージが変わる箇所はテストを直す)。③ `RepairCancelledAttendanceMonthsCommand` は `20261205-release-migration-removal` で削除するので扱わない。④ アーキテクチャテスト `WorkflowTablesNotReadByOtherContextsTest` の走査範囲を `app/Http/Controllers/Api` と `app/Console` に広げる(走査の needle は `workflow_requests`・`RequestType::`・`request_types`・`WorkflowRequest::`)。許可リストは Workflow 文脈自身の Controller(`WorkflowRequestController`・`AttachmentController`・`RequestTypeController` ほか実装時に洗い出した最小限)に限り、それ以外は違反ゼロにする。コメントのみの記述(`ExportController.php:617` の `request_types.export_amount_field` のコメント)は、既存の除去ロジックで通ることを確かめる(通らなければコメントを直す)。
- 理由: 検査の抜け(Http・Console は対象外と明記されていた)を塞ぐ。

### 論点6: `/attendance/months/to-approve`
- 決定: 廃止しない(対象外)。承認(`approve`/`return`)のエンドポイントだけを廃止する。確定待ち(status=APPROVED)の一覧を含み、共通の承認待ち一覧に無い観点を持つため。フロントの `useMonthsToApprove`(呼び出しなし)は、確定の入口一覧が別にあることを確かめたうえで、別の変更で整理する。
- 理由: 月次の確定操作の入口が他にあるかを確かめずに消すと、確定待ちの一覧が失われる。

### 論点7: 実施順と API・frontend の互換
- 決定: ① `20261205-leave-resubmission-reason-and-lookup`(休暇3種の個別 GET)を先に行い、その後に本変更を行う(同じ3つの Controller・routes・テストを変えるため)。② 経費・振替・月次(と休暇3種)の `approve`/`return` を、非推奨期間を置かず一括で廃止する。frontend と backend は同じリリースで配置する(`docs/27` に追記)。
- 理由: 廃止する入口に対する frontend の呼び出しは経費の詳細と統合承認画面だけで、同時に置き換える。
- 未確定・要確認事項: 外部の呼び出し元(MCP・端末アプリ・外部連携)が廃止する入口を使っていないことを、実装の最初に `grep`(`mcp/`・端末アプリ向け API)で確かめる。使っていれば本変更で置き換える。

### 論点8: 承認後の画面の更新
- 決定: 共通の承認 API の応答(`WorkflowRequestResource`)に変わるので、経費の詳細画面は承認・差戻しの成功後に、経費の詳細(`/expense-claims/{id}`)を再取得(クエリの無効化)して最新の状態を表示する。承認ボタンは、経費の `status` が承認待ちで `workflow_request_id` があり、利用者が承認者のときだけ出す(既存の表示条件を維持)。

## 仕様確定事項(まとめ)
実装の順序(依存の少ない順):
1. 【backend: 対応表】経費・月次の対応表に `stored_event_id` と索引、振替の対応表に索引の migration。3つの Projector(`stored_event_id` の書き込み。`$event->storedEventId()`)。3つの Resource(論点4。一覧は一括引き)。OpenAPI 更新。テスト: 経費・月次で「提出→差戻し→再申請」を**同一秒に**行い(時刻を固定して)最新の申請IDが返ること、承認待ちのときの最新の申請が `SUBMITTED` であること(差戻し→再申請→承認のシナリオ)、振替は新しい対象の1:1。
2. 【backend: 廃止】論点1・7の対象エンドポイントとルート・Controller メソッド・OpenAPI の削除、3つの検索の削除、`loadMorph`・`exists:workflow_requests` の削除。廃止したエンドポイントを呼ぶ既存テスト(経費 `ExpenseClaimFlowTest`・`ExpenseClaimReturnAndCancelTest`・`ExpenseClaimLockAndShareTest`、振替 `ShiftSwapRequestTest`・`ShiftSwapAttendanceReactorTest`・`AttendanceShiftSwapRequestRebuildTest`・`MonthSubmitGuardScenarioTest`、月次(approve 11ファイル・return 4ファイル)、休暇(paid 21・special 8・compensatory 7ファイル)。件数は実装時に `grep` で数え直す)は、共通ヘルパー `tests/Support/ApprovesWorkflowRequests.php`(`approveRequest($subjectType, $subjectId)` が対応表から `workflow_request_id` を引いて `/api/workflow-requests/{id}/approve` を呼ぶ。対応表は読み取りに限る)を経由する呼び出しへ書き換える。`to-approve` を呼ぶテストは共通の `/api/workflow-requests/to-approve` へ。
3. 【frontend】`api/expenseClaims.ts`・`api/shiftSwap.ts`・`api/attendance.ts` から廃止分の関数を削除、`hooks/useApprovals.ts` の振り分けを削除して全て共通 API に、`hooks/useExpenseClaims.ts`・`hooks/useShiftSwap.ts`・`hooks/useAttendance.ts` の廃止分の hooks を削除、`ExpenseClaimDetailPage.tsx` は共通の承認 hook と `workflow_request_id` を使う、`api/types.ts` に `workflow_request_id`。Vitest・stories(`ApprovalsPage.stories.tsx`・`HomeDashboardPage.stories.tsx`)の直し。
4. 【E2E】`e2e/support/api.ts:183,507` を共通の承認 API に変える。経費の承認・月次の承認を通る spec(`grep` で特定し、その spec だけ流す)。
5. 【アーキテクチャテスト・docs】論点5④。`docs/03-architecture.md`(3.10「原則15の残りの候補」の B2 の記述を是正済みに)、`docs/10-usecases-workflow.md`・`docs/07`・`docs/09`・`docs/12`(承認の入口)、`docs/16-database-schema.md`(対応表の列・索引)、`docs/testing/scenario-tests.md`、`docs/27-release-runbook.md`(frontend と同時配置・リリース順序への参照)、`docs/changesets/20261128-remaining-entrypoints/spec.md`(置き換えの追記)、`docs/changesets/candidates-20261204.md`(B2 を完了)。

## 受け入れ条件
- 経費・振替・月次・休暇3種の承認・差戻しのドメイン別エンドポイント、および経費・振替・休暇3種の承認待ち一覧のドメイン別エンドポイントが存在せず、全ての承認が `POST /workflow-requests/{id}/approve|return` で行われる。
- Controller(`app/Http`)と Console が(許可リストを除き)`workflow_requests` を読まない(アーキテクチャテストが `app/Http/Controllers/Api` と `app/Console` を走査して PASS)。
- 経費・月次・振替の詳細・一覧の応答に `workflow_request_id` が含まれ、同一秒の差戻し→再申請の後も最新の申請を指す(テスト)。
- 経費の詳細画面から承認・差戻しができ、成功後に最新の状態が表示される(Vitest。承認を通る E2E spec が PASS)。
- backend の全テスト(CIと同じ条件)、frontend の全 Vitest・型チェック・lint が PASS する。
- 廃止した関数・hooks・OpenAPI の operationId が `grep` で0件。

## 対象外
- 承認要否の判定の Controller からの移動・承認者 null の許容・プレースホルダの廃止(`20261205-approval-requirement-in-handlers`)。
- 代休の付与取消の承認の workflow 化、月次の確定取消、経費の取消、`/attendance/months/to-approve`、`CompensatoryLeaveController::requestGrantCancellation` の応答の分岐。
- 承認種類ごとの承認者の設定(E1)、`system_settings` の業務設定のドメインへの移行(E6)。`RepairCancelledAttendanceMonthsCommand`(D5 で削除)。

## ドキュメントへの影響
仕様確定事項5のとおり。

## モック・アセット
なし

## 実装対象
backend(対応表の migration・Projector・Resource・Controller・routes・OpenAPI・テスト・アーキテクチャテスト)、frontend(api・hooks・`ExpenseClaimDetailPage`・`useApprovals`・型・test・story)、E2E ヘルパー、docs。

## 検証方法
`cd backend && DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress`(全件。CIと同じ条件も)、`cd frontend && npx vitest run --project unit`・`npx tsc -p tsconfig.app.json --noEmit`・`npx oxlint src`、経費の承認・月次の承認を通る E2E spec のみ。

## レビュー履歴
- 初版(2026-12-05)
- 設計レビュー(独立, 2026-12-05)の指摘と対応: 重大(承認者 null の許容が連鎖全体に及ぶ→B1 を別の変更セットに分離、`StoredEventCorrector` は過去への挿入ができない→末尾追記に変更、migration での ID 置換は旧整数と code の対応が消える→型変更のみにして運用コマンドで書き換え、`drafted_at` は同一秒で順序が決まらない→`stored_event_id`、再生成の順序の矛盾→`release-order-20261205.md` で固定)と要修正(確認事項の丸投げの解消・E5 の所有者チェックの先例の誤り・E4 の builder の署名・CI の検証手順・規約の原則1の改訂など)を反映した。

## 実装結果
- 対応表: migration `2026_12_05_000040`(経費・月次の対応表に `stored_event_id`〔bigint nullable〕と `(対象ID, stored_event_id)` 複合索引、振替の対応表に `shift_swap_request_id` の索引)。3つの Projector が `stored_event_id` を書き、`ExpenseClaimResource`・`AttendanceMonthResource`・`ShiftSwapRequestResource` が `workflow_request_id` を返す(`app/Support/SubjectWorkflowRequestIds`。対応表だけを読み、一覧は対象ID一括の1クエリ)。同一秒の差戻し→再申請でも最新の申請を指す(テスト)。月次の `GET /attendance/months/{yearMonth}` だけ `month.workflow_request_id` にネストされる。
- 廃止: 経費・振替・月次・休暇3種の `approve`/`return`、経費・振替・休暇3種の `to-approve`(ルート・Controller メソッド・OpenAPI)。承認は `POST /workflow-requests/{id}/approve|return`、承認待ちは `GET /workflow-requests/to-approve` に一本化。残したもの: `/attendance/months/to-approve`、代休の付与取消の承認、月次の `revert-confirmation`、経費の `cancel`。3つの `submittedWorkflowRequest*` 検索・`BackOfficeTaskController` の `loadMorph`・6か所の `resubmission_of` と確定取消の `exists:workflow_requests` を削除。確定取消で存在しない `workflow_request_id` は Handler が対応表で検証し 422(`findOrFail` の 404 になる退行を修正)。外部呼び出し元(`mcp/`)に廃止した入口の使用は無い(grep で確認)。
- アーキテクチャテスト: `WorkflowTablesNotReadByOtherContextsTest` に `test_entrypoints_do_not_read_workflow_tables`(`app/Http/Controllers/Api`・`app/Console` を走査。許可リストは Workflow 文脈自身の `WorkflowRequestController`・`RequestTypeController`・`AttachmentController`)。`MigrateRequestTypesCommand` は集計キー名を `request_type_rows` に改名して是正。
- テスト: `tests/Support/ApprovesWorkflowRequests.php`(subjectType→対応表の表を冒頭に記載)で、約50ファイルの承認呼び出しを書き換え。「対応表の無い申請の承認は422」は共通APIでは意味が無くなったため、存在しないワークフローIDで404かつ状態不変に置き換え。新規: 経費・月次・振替の `*WorkflowRequestIdTest`、`WorkflowLinkStoredEventIdRebuildTest`、ヘルパーのテスト。
- frontend/E2E: `ExpenseClaimDetailPage` は共通の承認 hook と `workflow_request_id` を使い、承認・差戻しの成功後に経費を再取得。承認・差戻しのボタンは、承認者かつ承認待ちかつ `workflow_request_id` がある場合だけ表示。`useApprovals` の振り分け・廃止した api/hooks を削除。E2E ヘルパー(`e2e/support/api.ts`)は有給の応答の `workflow_request_id`、月次の `/attendance/months/mine` の `month.workflow_request_id` を使って共通APIで承認。
- 検証(メインで再実行): backend 全件をCI相当で実行(最後の4件の失敗〔`transition()` の cancel 分岐の欠落〕を修正し該当8件 PASS)、frontend vitest 2030件・tsc・oxlint PASS、E2E(scenario-02・03・04・08・09・16・17・99)30件 PASS。
- 未実施・残り: OpenAPI のレスポンス property(リポジトリの注釈は `Successful response` のみで足す先の schema が無いため)。配備から `read-models:rebuild`(リリース B の1回)までの間は、経費・月次の `workflow_request_id` が null(統合承認画面から承認できる。docs/27 3.18)。
