# 自己承認は承認者の権限(approval.execute)があるときだけにする(候補 A2)

ステータス: 完了

## 変更要望(原文)
「A2:対応案の通りですが、フロントエンドで承認者の一覧を出すときも考慮をお願いします」(対応案 = 自己承認は承認者が `approval.execute` を持つときだけにする)。追加の回答(2026-12-05): 備品の貸出の承認者は「approval.executeに統一してください。ただし、今後何を承認できるかはメンテできるようにしたいです」、権限の範囲は「今後は承認種類ごとに誰が承認できるかのワークフロー作成もしたいです。ただし、現状はルートと同じに揃えるで良いです」。

## 背景・目的
申請者が自分を承認者にすると提出と同時に承認され、権限のない利用者でも「承認が必要」の設定(休暇・休暇の取消・月次勤怠など)を自己承認で通せる。承認の権限(承認ルートが実際に通す人)を持つ人だけが自己承認でき、承認者の選択肢にもその人だけを出す。「承認種類ごとに誰が承認できるかを設定できる仕組み」は将来の別の変更とし、今回はそこへ差し替えやすい形(判定を1か所に集める)にしておく。

## 現状(As-Is)
- `backend/app/Domain/Workflow/Handlers/SubmitWorkflowRequestHandler.php`: L58-61 承認者未指定は `ValidationException`、L69 `$isSelfApproval`、L71-78 自己承認なら権限確認なしで同じ集約に `approve`。L35-37 `viaReactor` のときは `initiatedByUserId` を提出者にする。Reactor 経由の提出は `Workflow/Reactors/SubmitWorkflowRequestOn*Reactor.php`(10本)で、休暇・月次勤怠・経費・振替休日がここを通る。
- 承認ルートの権限: `routes/api.php:181` の `permission:approval.execute` は既定の `resource` モード(`EnsureEffectivePermission.php:29-33`)で、`EffectiveAccessResolver.php:197` により `global` スコープに加えて `approval_task` スコープの割当も通す。`BACKOFFICE_STAFF` は `approval_task` スコープに割り当てられている(`2026_08_10_000000_remove_legacy_user_roles.php:22`、`ScenarioSeeder.php:324`)。一方 `hasGlobalPermission`(:229-232)と `userIdsWithGlobalPermission`(:264-282)は `global` のみを見る。
- 承認者候補: `GET /api/users/search`(`UserController::search`:224-250)は `permission` パラメータで絞れるが `global` のみ。承認の画面は未指定で全ユーザーが出る。無効・休職ユーザーの絞り込みは無い。
- frontend: `components/UserPicker/UserPicker.tsx`(`permission?` 対応済み)。承認者を選ぶ画面が10箇所(いずれも権限の絞り込みなし): `WorkflowRequestNewPage:165`、`MyPaidLeavePage:238`、`MySpecialLeavePage:265`、`MyCompensatoryLeavePage:242`、`AttendanceDayPage:1258`、`AttendanceMonthDetailPage:150`、`ExpenseClaimNewPage:1119`、`ExpenseClaimDetailPage:213`、`LeaveCancelDialog:100`、`AssetDetailPage:244-248`(備品の貸出。`asset.manage` で絞る設計。`UserPicker.tsx:15-18` の説明にもある)。
  - 承認者以外の用途(置換しない): `AttendanceExportPage:162`、`AttendanceReferencePage:717`、`ShiftsPage`、`WorkStylesPage`、`BackOfficeTask*`、`*AdminPage`、`CalendarBulkOperationsPage`、`AssetDetailPage:142`(貸出先)、`BackofficeBulkLendPage`。
  - `approver_user_id` のエラー表示: `FormField` の `error` に出している画面 = `MyPaidLeavePage:108,237`(`approvalRequired` のときだけ)、`MySpecialLeavePage:116,264`(同)、`WorkflowRequestNewPage:96,164`、`AttendanceMonthDetailPage:123,149`、`ExpenseClaimNewPage:956,1118`、`ExpenseClaimDetailPage:103,226`、`AttendanceDayPage:1188,1257`、`AssetDetailPage:205`。`LeaveCancelDialog` は `fieldErrors` を使わず Dialog 全体のエラー(:94)にだけ出す。`MyCompensatoryLeavePage` は実装時に確認。
- 承認不要・自動承認の別経路(本変更の対象外): `RequestShiftSwapHandler:136,150`(承認不要設定の直接申請。承認者未指定なら申請者本人)、`attendance_requires_approval=false`(`SubmitAttendanceMonthHandler:65-68`)、経費の `approval_skip_threshold`・`expense_claim_requires_approval=false`。いずれも `approvedByUserId=null` 等で `SubmitWorkflowRequestHandler` を通らず、設定により承認を要さないと決めた経路であり、権限の無い申請者でも通るのが意図どおり。
  - **訂正(2026-12-05)**: 上の「`SubmitWorkflowRequestHandler` を通らない」は誤り。月次勤怠・経費精算は承認不要設定でも承認者=申請者本人のプレースホルダで Reactor が `SubmitWorkflowRequest` を発行し、自己承認の権限チェックを通っていたため、権限の無い一般社員が422になっていた。承認不要設定の自動承認のみ権限の判定を免除し(変更セット `20261205-approval-not-required-submit-fix`)、承認要設定の自己承認は本変更の決定どおり権限を要求する。
- 自己承認を前提にした既存テスト(権限なしの利用者で自己承認が成功する): `Workflow/WorkflowRequestFlowTest:97-125`、`Attendance/AttendanceFlowTest:408-420`、`Attendance/AttendanceConfirmationRevertRequestFlowTest:244-275`、`Leave/LeaveCancellationRequestScenarioTest:289-299`、E2E `scenario-99-additional.spec.ts` §5-19。
- docs: `docs/09:379`、`docs/05:85`、`docs/07:224`、`docs/09:250`。過去の変更セットの「自己承認を許可」の決定(`20261025-attendance-month-direct-revert`、`20261128-leave-cancellation-request`)は履歴として残し、本変更で上書きする旨を docs/09 に書く。MCP(`mcp/`)に承認者・自己承認の記述は無く、`application_integrations` の入口も `SubmitWorkflowRequestHandler` に集約される。

## 設計前提の検証
- 正データ/派生: 権限は AccessControl 文脈の判定(`EffectiveAccessResolver`)が正。Workflow の Handler は判定を呼ぶだけで権限の写しを持たない。
- 定義と実態: 「承認者は approval.execute を持つ社員」は docs の記述だが、バックエンドも画面も強制していなかった(ずれ)。判定の範囲は承認ルートが通す人(global + approval_task)に揃える。global のみにすると、承認ルートを通れる承認タスク担当が候補から消え、自己承認も拒否される。
- イベントの意味: 変更なし。拒否は提出の前(イベントを記録する前)に行う。
- 原因の分類: 実装の抜け(権限確認の欠落)と、判定の定義が2つ(ルートと候補)ある不整合。判定を `EffectiveAccessResolver` の1つの問い合わせに集め、将来の「承認種類ごとの承認者の設定」へ差し替えられるようにする。
- 横展開: 自己承認は `SubmitWorkflowRequestHandler` に集約され、休暇3種・取消・月次・経費・振替休日・一般申請・備品の貸出に同じ判定が効く(承認必須設定のとき)。UI は承認者選択10箇所すべてをそろえる(`ui-interaction-patterns` §2.25)。備品の貸出も承認の操作は `approval.execute` が要るため同じ扱い(ユーザー決定)。
- 廃止・統合: `UserPicker` の `asset.manage` 絞り込みの承認者用途を廃止(他用途は残す)。補正・移行: なし。ただし保存済みの下書きに自己承認が残っていると提出時に422になる(論点6)。一覧のページング: `users/search`(per_page 最大100)のまま変更なし。項目名の論理名: 新しい項目なし、422のメッセージは日本語。

## 仕様検討

### 論点1: 判定の置き場所
- 選択肢: A. `SubmitWorkflowRequestHandler` で判定。B. Controller・各 Reactor で判定。
- 決定: A。
- 理由: 原則9・17。全入口(Web・MCP・Reactor)が通る唯一の場所。
- 未確定・要確認事項: なし

### 論点2: 拒否の形式
- 選択肢: A. `ValidationException::withMessages(['approver_user_id' => [...]])`。B. `DomainRuleException`。
- 決定: A。
- 理由: 同 Handler L60 の承認者未指定と同じ項目のエラーで、承認者欄の近くに出せる(`field-errors-near-fields`)。
- 未確定・要確認事項: なし

### 論点3: Reactor 経由で申請者が自己承認かつ権限なしの場合
- 選択肢: A. 422で連鎖全体を取り消す。B. 通常の承認待ちにする(誰も承認できない詰み)。
- 決定: A。`CommandBus::dispatch` は `DB::transaction` で包み Reactor は同期なので、元の休暇申請・月次提出も巻き戻り何も残らない。
- 理由: B は承認不能の申請を作る。画面の絞り込み(論点5)で通常は到達しない。
- 未確定・要確認事項: なし

### 論点4: 権限の定義(スコープ)
- 選択肢: A. 承認ルートと同じ(global と approval_task のどちらでも承認権限あり)。B. global のみ。
- 決定: A(ユーザー決定「現状はルートと同じに揃える」)。判定は `EffectiveAccessResolver` に「スコープを問わず権限を持つか」(`hasPermissionInAnyScope(User, permission)`)と「その利用者の一覧」(`userIdsWithPermissionInAnyScope(permission)`)を足す(既存の `hasGlobalPermission` 系は他用途のため変えない)。承認ルートの `EnsureEffectivePermission` の判定と同じ結果になることをテストで確かめる。承認種類ごとの設定は対象外(将来の別の変更)。
- 理由: ユーザー決定。ルートが通す人と候補・自己承認の人を一致させる。
- 未確定・要確認事項: なし

### 論点5: 承認者一覧の絞り込み(frontend)と備品
- 選択肢: A. 10箇所の `UserPicker` に個別に権限を付ける。B. 承認者専用の部品 `ApproverPicker`(`UserPicker` を包み権限を固定)を作り10箇所を置き換える。
- 決定: B。備品の貸出も `ApproverPicker`(ユーザー決定: approval.execute に統一)。`users/search` に「スコープを問わず権限を持つ人に絞る」指定(例: `permission_any_scope`。名前・真偽値の表現は `api-design` スキルに従う)を足し、`ApproverPicker` が `permission=approval.execute` とこの指定を渡す。申請者自身は権限があれば候補に出て(自己承認可)、無ければ出ない。
- 理由: 付け忘れの再発を防ぎ、将来の「承認種類ごとの承認者」へ1か所で差し替えられる。
- 未確定・要確認事項: なし

### 論点6: 保存済みの下書き・再申請・無効なユーザー
- 決定: 提出時に1回だけ判定する。提出済みの自己承認は影響を受けない。自己承認が保存された下書きや、過去の自己承認の再申請(`resubmission_of` の引き継ぎ)は、権限が無ければ提出時に422(補正・移行は不要。承認者を選び直す)。権限が付与期間で切れた場合も同じ。無効・休職ユーザーを候補から外す改善と、権限の無い他者を承認者に指定した場合のAPI拒否は対象外。
- 理由: 候補の絞り込みで通常は到達せず、エラーは承認者欄に出るため利用者が自力で直せる。
- 未確定・要確認事項: なし

### 論点7: 422の表示(frontend)
- 決定: 10箇所すべてで、`approver_user_id` のエラーを承認者欄の `FormField` の `error` に出す。`MyPaidLeavePage:108`・`MySpecialLeavePage:116` の `approvalRequired` 条件、`LeaveCancelDialog`(Dialog 全体のエラーのみ → 承認者欄へ)、`MyCompensatoryLeavePage` を確認して直す。create と submit が別 mutation の画面は、両方のエラーを `fieldErrors` に渡す。
- 理由: `field-errors-near-fields`。`ApproverPicker` の置換だけでは出ない。
- 未確定・要確認事項: なし

## 仕様確定事項(まとめ)
1. `EffectiveAccessResolver` に `hasPermissionInAnyScope`・`userIdsWithPermissionInAnyScope` を追加(承認ルートの判定と同じ結果。global・approval_task を含む)。
2. `SubmitWorkflowRequestHandler`: `$isSelfApproval` かつ `!hasPermissionInAnyScope($submitter, 'approval.execute')` のとき、`submit()` の前に `ValidationException::withMessages(['approver_user_id' => ['自分自身を承認者にするには、承認を実行する権限が必要です。']])`。`viaReactor` でも同じ(提出者は `initiatedByUserId`)。
3. `UserController::search` に権限の絞り込みの「スコープを問わない」指定を追加(OpenAPI・`api-design` に従う)。
4. frontend: `components/ApproverPicker/ApproverPicker.tsx`(+ story + test。`add-frontend-component`)。承認者選択の10箇所を置換し、`UserPicker` の `asset.manage` を承認者に使わない。承認者以外の `UserPicker` は変えない(現状欄の一覧)。論点7のエラー表示を10箇所で揃える。
5. テストの是正: 自己承認が成功する既存5テストは、申請者に `approval.execute`(global ロール)を付与して成功を確かめ、`approval_task` スコープのみの申請者のケース、権限なしの拒否ケースを足す。
6. E2E `scenario-99` §5-19 の申請者の権限を確認し、必要なら権限を付与(流れは変えない)。`ScenarioSeeder` の環境で承認者候補が空にならないことを確認する。
7. docs の更新(下記)。将来の「承認種類ごとに誰が承認できるか」を `candidates-20261204.md` に新しい候補(E1)として記録する。

### テストケース(`domain-test`)
- リゾルバ: 承認ルートの判定(`EnsureEffectivePermission`)と `hasPermissionInAnyScope` が、global・approval_task・権限なし・group のみで一致する。
- Handler: 権限あり(global/approval_task)自己承認→提出と同時に承認/権限なし→422(`approver_user_id`)でイベントなし/他者承認者→従来どおり承認待ち/承認不要設定では権限なしでも通る(別経路)。
- シナリオ(PHPUnit): 休暇の取消・有給の申請・月次提出・経費・振替休日の Reactor 経由で、権限なし自己承認→422で全文脈(勤怠・休暇ビュー・ワークフロー)が変わらない/権限ありで従来どおり即時承認。自己承認が保存された下書き・過去の自己承認の再申請→422。
- API: `users/search` が権限者(global・approval_task)だけを返す。
- frontend(Vitest): `ApproverPicker` が権限の絞り込みを渡す。承認者を選ぶ画面が `UserPicker` を直接使っていないことを、grep ベースのテスト(承認者の `id` を持つ `UserPicker` が残らない)で確かめる。各画面で `approver_user_id` の422が承認者欄に出る。

## 受け入れ条件
- 権限のない利用者が自分を承認者にして提出すると422(`approver_user_id`)になり、何も記録されない。承認ルートを通れる利用者(global・approval_task)は従来どおり自己承認できる。
- 承認者を選ぶ10箇所すべてで、承認を実行できない利用者が候補に出ず、422が承認者欄に出る。
- 関連するバックエンドの全テストと frontend の Vitest、変えた画面を通る E2E spec がPASSする。

## 対象外
承認種類ごとの承認者の設定(E1)、権限のない他者を承認者に指定する場合のAPI拒否、無効・休職ユーザーの候補除外、承認不要設定・自動承認の別経路、承認者の固定ルートの設定画面。

## ドキュメントへの影響
`docs/05-user-roles.md`、`docs/07-usecases-attendance.md`、`docs/09-usecases-paid-leave.md`(自己承認の記述・過去決定の変更)、`docs/10-usecases-workflow.md`(自己承認の条件)、`docs/34-usecases-asset-management.md`(備品の承認者)、`docs/18-ui-guidelines.md`(承認者の選択部品)、`candidates-20261204.md`(A2 対応済み・E1 追加)。過去の変更セットは履歴として残す。

## モック・アセット
なし

## 実装対象
`backend/app/Domain/AccessControl/Services/EffectiveAccessResolver.php`、`backend/app/Domain/Workflow/Handlers/SubmitWorkflowRequestHandler.php`、`backend/app/Http/Controllers/Api/UserController.php`(+ OpenAPI)、`backend/tests/Feature/{Workflow,Attendance,Leave,AccessControl}`、`frontend/src/components/ApproverPicker/`、承認者選択の10画面、`frontend/e2e/scenario-99-additional.spec.ts`。

## 検証方法
`cd backend && php artisan test --filter='Workflow|Attendance|Leave|Expense|ShiftSwap|AccessControl|Asset|User'`、`cd frontend && npx vitest run`、変えた画面を通る E2E spec のみ(自己承認を含む箇所)。

## レビュー履歴
- 初版(2026-12-05)
- 設計レビュー(独立, 2026-12-05)の指摘と対応: ①判定が global のみで承認ルート(approval_task も通す)とずれる → 論点4を「ルートと同じ」に変更し、リゾルバに新メソッド。ユーザーに範囲を確認(ルートと同じで確定)。②承認者選択が10箇所(`AssetDetailPage` が漏れ) → 現状・確定事項を10箇所に修正し、備品はユーザー決定で `approval.execute` に統一。③`RequestShiftSwapHandler` 等の承認不要・自動承認の経路 → 現状に明記し対象外に。④Reactor 経由のエラー表示 → 論点7を追加。⑤無効ユーザー・保存済み下書き・再申請 → 論点6。⑥MCP・他入口 → 現状に明記。⑦テスト・grep ベースの置換漏れ検出・承認者以外の `UserPicker` の除外リストを追加。

## 実装結果

コミット: 2c31e99(backend)、ea1c5fd(frontend)。
変更: `EffectiveAccessResolver::hasPermissionInAnyScope`・`userIdsWithPermissionInAnyScope`、`SubmitWorkflowRequestHandler`(自己承認の権限判定。422 `approver_user_id`)、`GET /api/users/search` の `matches_any_scope`(`permission=approval.execute&matches_any_scope=1`。命名は api-design の述語規則に合わせ spec 例の `permission_any_scope` から変更)、frontend `ApproverPicker` と承認者選択10画面の置換・承認者欄のエラー表示(`LeaveCancelDialog`・`ExpenseClaimDetailPage` を含む)、置換漏れ検出の grep ベース Vitest、E2E `scenario-99` §5-19 の権限付与。docs: 05・07・09・10・18・34。
テスト: `ApprovalPermissionInAnyScopeTest`・`SelfApprovalPermissionTest`・既存4テストの是正・`ApproverPicker` ほか。backend 全件(CI条件: `.env`コピー+key:generate+ファイルsqlite+`php artisan test --parallel`)2712件すべてPASS、frontend `npx vitest run --project=unit` 209ファイル・2019件PASS、`npx tsc -b`・`npx oxlint` エラー0。
E2E: `scenario-99` の §5-1 と §5-19(3件)をローカルで実行(backend serve・mock-oidc・vite を起動、`E2E_CHROMIUM_EXECUTABLE_PATH=/opt/pw-browsers/chromium`)し4件PASS。
受け入れ条件: 権限なしの自己承認は422・何も記録されない=SelfApprovalPermissionTest、承認者10箇所の絞り込みと422表示=Vitest(approverPickerUsage ほか)。
spec と違えた点・注意: `tests/TestCase::actingAs()` が全ユーザーに approval_task 権限を自動付与するため、権限なしのテストは `revokeApprovalBaseline` で外す(`tests/Support/GrantsApprovalPermission.php`)。経費・振替休日の Reactor 経由の個別シナリオは未作成(Handler の viaReactor テストと有給・取消のシナリオで確認)。
