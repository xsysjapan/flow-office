# 自己承認は承認者の権限(approval.execute)があるときだけにする(候補 A2)

ステータス: 検討中

## 変更要望(原文)
「A2:対応案の通りですが、フロントエンドで承認者の一覧を出すときも考慮をお願いします」(対応案 = 自己承認は承認者が `approval.execute` を持つときだけにする。2026-12-05)

## 背景・目的
申請者が自分を承認者にすると提出と同時に承認され、権限のない利用者でも「承認が必要」の設定(休暇・休暇の取消・月次勤怠など)を自己承認で通せる。権限を持つ人だけが自己承認できるようにし、承認者の選択肢にも権限のある人だけを出す。

## 現状(As-Is)
- `backend/app/Domain/Workflow/Handlers/SubmitWorkflowRequestHandler.php`: L58-61 承認者未指定は `ValidationException`、L69 `$isSelfApproval`、L71-78 自己承認なら権限確認なしで同じ集約に `approve`。L35-37 `viaReactor` のときは `initiatedByUserId` を提出者にする。Reactor 経由の提出は `Workflow/Reactors/SubmitWorkflowRequestOn*Reactor.php`(10本)で、休暇・月次勤怠・経費・振替休日がここを通る。
- 権限判定の先例: `EffectiveAccessResolver::hasGlobalPermission(User, 'approval.execute')`(global スコープのみ)、`DraftWorkflowRequestHandler` が Handler にコンストラクタ注入して `DomainRuleException`。承認の経路自体は `routes/api.php:181` で `permission:approval.execute`。
- 承認者候補: `GET /api/users/search`(`UserController::search`)は `permission` パラメータで絞れるが、承認の画面は未指定で全ユーザーが出る。`userIdsWithGlobalPermission` も global スコープのみ。
- frontend: `components/UserPicker/UserPicker.tsx`(`permission?` 対応済み、`useUserSearch` が受ける)を承認者選択に使う画面が9箇所(いずれも未指定): `WorkflowRequestNewPage:165`、`MyPaidLeavePage:238`、`MySpecialLeavePage:265`、`MyCompensatoryLeavePage:242`、`AttendanceDayPage:1258`、`AttendanceMonthDetailPage:150`、`ExpenseClaimNewPage:1119`、`ExpenseClaimDetailPage:213`、`LeaveCancelDialog:100`。承認者の一覧取得は共通化されていない。
- 自己承認を前提にした既存テスト(権限なしの利用者で自己承認が成功する): `Workflow/WorkflowRequestFlowTest:97-125`、`Attendance/AttendanceFlowTest:408-420`、`Attendance/AttendanceConfirmationRevertRequestFlowTest:244-275`、`Leave/LeaveCancellationRequestScenarioTest:289-299`、E2E `scenario-99-additional.spec.ts` §5-19。
- docs: `docs/09:379`、`docs/05:85`、`docs/07:224`、`docs/09:250`(承認者は `approval.execute` を持つ社員から選ぶ)。過去の変更セットの「自己承認を許可」の決定(`20261025-attendance-month-direct-revert`、`20261128-leave-cancellation-request`)は履歴として残し、本変更で上書きする旨を docs/09 に書く。

## 設計前提の検証
- 正データ/派生: 権限は AccessControl 文脈の判定(`EffectiveAccessResolver`)が正。Workflow の Handler は判定を呼ぶだけで権限の写しを持たない。
- 定義と実態: 「承認者は approval.execute を持つ社員」は docs の記述だが、バックエンド・画面とも強制していなかった(ずれ)。承認者本人が承認する経路は権限必須(ルート)なので、権限のない人を承認者に指定すると誰にも承認できない詰みも生む(本変更の対象は自己承認のみ。論点4)。
- イベントの意味: 変更なし。拒否は提出の前(イベントを記録する前)に行う。
- 原因の分類: 実装の抜け(権限確認の欠落)。設計の誤りではない。
- 横展開: 自己承認は `SubmitWorkflowRequestHandler` に集約されており、全ドメイン(休暇3種・取消・月次・経費・振替・一般申請)に同じ判定が効く。UIの承認者選択は9箇所すべて揃える(`ui-interaction-patterns` §2.25 の趣旨。休暇3種と取消ダイアログも同じ部品を使う)。
- 廃止・統合: なし。補正・移行: なし。一覧のページング: 既存の `users/search`(per_page 最大100)の利用のまま、変更なし。
- 項目名の論理名: 新しい項目なし。422のメッセージは日本語。

## 仕様検討

### 論点1: 拒否の判定の置き場所
- 選択肢: A. `SubmitWorkflowRequestHandler` で判定。B. Controller・各 Reactor で判定。
- 決定: A。
- 理由: 原則9・17。全入口(Web・MCP・Reactor)が通る唯一の場所。
- 未確定・要確認事項: なし

### 論点2: 拒否の形式
- 選択肢: A. `ValidationException::withMessages(['approver_user_id' => [...]])`(項目キー付き422)。B. `DomainRuleException`(messageのみの422)。
- 決定: A。
- 理由: 同 Handler L60 の承認者未指定と同じ項目のエラーで、画面が承認者欄の近くに表示できる(`field-errors-near-fields`)。
- 未確定・要確認事項: なし

### 論点3: Reactor 経由の提出で、申請者が自己承認かつ権限なしの場合
- 選択肢: A. 422で連鎖全体を取り消す(元の休暇申請・月次提出も失敗)。B. 通常の承認待ちにする(承認者=申請者の詰み)。C. 自己承認とみなさず別の承認者へ振る(仕様外)。
- 決定: A。
- 理由: B は誰も承認できない申請を作る。A は同期連鎖の1トランザクション(原則15)のとおり何も残らず、画面側の絞り込み(論点5)で通常は到達しない。
- 未確定・要確認事項: なし

### 論点4: 自己承認以外で、権限のない人を承認者に指定した場合
- 選択肢: A. 本変更では拒否しない(自己承認のみ)。B. 全ての承認者で権限を確認。
- 決定: A。画面では全ての承認者選択を権限者に絞る(論点5)。
- 理由: ユーザーの対応案は自己承認の確認。API の厳格化は別の判断(権限が group スコープのみの承認者を弾く恐れもある)。
- 未確定・要確認事項: なし

### 論点5: 承認者一覧の絞り込み(frontend)
- 選択肢: A. 9箇所の `UserPicker` に `permission="approval.execute"` を個別に付ける。B. 承認者専用の部品 `ApproverPicker`(`UserPicker` を包み権限を固定)を作り9箇所を置き換える。
- 決定: B。
- 理由: 付け忘れの再発を防ぎ、絞り込みを1か所で変えられる(今後の group スコープ対応も1か所)。申請者自身は、権限があれば候補に出て(自己承認可)、無ければ出ない(バックエンドの判定と一致)。
- 未確定・要確認事項: なし(group スコープのみの承認権限者は候補に出ない制約が残る。`userIdsWithGlobalPermission` と `hasGlobalPermission` が揃っており一貫。docs/09 に制約として明記し、対象外とする)

## 仕様確定事項(まとめ)
1. `SubmitWorkflowRequestHandler`: `EffectiveAccessResolver` を注入。`$isSelfApproval` かつ `!hasGlobalPermission($submitter, 'approval.execute')` のとき、`submit()` の前に `ValidationException::withMessages(['approver_user_id' => ['自分自身を承認者にするには、承認を実行する権限が必要です。']])`。`viaReactor` でも同じ(提出者は `initiatedByUserId`)。
2. frontend `components/ApproverPicker/ApproverPicker.tsx`(+ story + test。`add-frontend-component` スキル)。9箇所を置き換え、承認者欄に422の `approver_user_id` を `FormField` の `error` で出す。
3. 既存テストの是正: 自己承認が成功する5テストは申請者に `approval.execute`(global ロール)を付与して成功を確かめ、権限なしの拒否ケースを各ドメインに足す。
4. E2E `scenario-99` §5-19 の申請者の権限を確認し、必要なら権限を付与する(流れは変えない)。
5. docs の更新(下記)。

### テストケース(`domain-test`)
- Handler: 権限あり自己承認→提出と同時に承認/権限なし自己承認→422(`approver_user_id`)でイベントなし/他者承認者→従来どおり承認待ち。
- シナリオ(PHPUnit): 休暇の取消・有給の申請・月次提出を権限なしで自己承認指定→422で全文脈(勤怠・休暇ビュー・ワークフロー)が変わらない/権限ありで自己承認→従来どおり即時承認。
- frontend(Vitest): `ApproverPicker` が `permission=approval.execute` を渡す。

## 受け入れ条件
- 権限のない利用者が自分を承認者にして提出すると422(`approver_user_id`)になり、何も記録されない。権限のある利用者は従来どおり自己承認できる。
- 9箇所の承認者選択に approval.execute を持たない利用者が候補に出ない。
- 関連するバックエンドの全テストと frontend の Vitest、変えた画面を通る E2E spec がPASSする。

## 対象外
権限のない他者を承認者に指定する場合のAPI拒否(論点4)、group スコープのみの承認者への対応、承認者の固定ルートの設定画面。

## ドキュメントへの影響
`docs/05-user-roles.md`、`docs/07-usecases-attendance.md`、`docs/09-usecases-paid-leave.md`(自己承認の記述・過去決定の変更)、`docs/10-usecases-workflow.md`(自己承認の条件)、`docs/18-ui-guidelines.md`(承認者の選択部品)。過去の変更セットは履歴として残す。`candidates-20261204.md` の A2 に対応済みを追記。

## モック・アセット
なし

## 実装対象
`backend/app/Domain/Workflow/Handlers/SubmitWorkflowRequestHandler.php`、`backend/tests/Feature/{Workflow,Attendance,Leave}`、`frontend/src/components/ApproverPicker/`、上記9ファイル、`frontend/e2e/scenario-99-additional.spec.ts`。

## 検証方法
`cd backend && php artisan test --filter='Workflow|Attendance|Leave|Expense|ShiftSwap'`、`cd frontend && npx vitest run`、`npx playwright test e2e/scenario-99-additional.spec.ts`(自己承認を含む箇所のみ)。

## レビュー履歴
初版(2026-12-05)

## 実装結果
未着手
