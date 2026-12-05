# 承認不要設定のとき、承認権限のない社員が月次勤怠・経費精算を提出できない不具合の修正

ステータス: 検討中

## 変更要望(原文)
「代休・産休以外の残タスクを全て対応してください。」(2026-12-05)の調査(B1)で発見した不具合。ユーザーへ報告し、修正は B1・B2 の変更セットとは切り離して先に行う。

## 背景・目的
`20261205-self-approval-requires-permission`(A2)で、自己承認(承認者=提出者)を承認権限(`approval.execute`)のある提出者だけに限った。一方、承認不要設定(`attendance_requires_approval=false`・`expense_claim_requires_approval=false`)の月次勤怠・経費精算は、Controller が承認者に申請者本人を入れ、Reactor がその承認者で `SubmitWorkflowRequest` を発行するため、同じ自己承認の経路を通る。結果、承認権限のない一般社員が承認不要設定の提出で422になる(デグレ)。本番の標準ロールで `approval.execute` を持つのは BACKOFFICE・ACCOUNTING・GENERAL_AFFAIRS・HR だけで、一般社員は持たない。

## 現状(As-Is)
- 再現(2026-12-05。失敗するテスト。`assets/ApprovalNotRequiredWithoutPermissionTest.php.txt` に保存、実装時に `tests/Feature/Workflow/` へ戻す): 承認権限を外した一般社員が、承認不要設定で月次勤怠の提出 → 422「自分自身を承認者にするには、承認を実行する権限が必要です。」。経費精算の提出も同じ。承認権限のある社員は成功(対照)。
- 経路: `AttendanceController::submitMonth`(:814-824)・`ExpenseClaimController::submit`(:327-337)が承認不要のとき承認者に申請者本人を入れる → `Workflow/Reactors/SubmitWorkflowRequestOnAttendanceMonthSharedReactor.php`・`...OnExpenseClaimSharedReactor.php` が `approver_user_id`(=申請者)で `SubmitWorkflowRequest` を発行 → `SubmitWorkflowRequestHandler.php` の `$isSelfApproval` ブロックが `hasPermissionInAnyScope('approval.execute')` を要求して `ValidationException`。
- 既存テストが見逃した理由: `tests/TestCase.php` の `actingAs()` が全テスト利用者に `approval.execute`(approval_task)を自動付与する。`AttendanceMonthApprovalNotRequiredTest`・`ExpenseClaimFlowTest` の承認不要のケースはこの前提で動く。
- 前の変更セットの記述(`20261205-self-approval-requires-permission/spec.md:18`)は「承認不要設定の自動承認は別経路で、権限が無くても通る」としていたが、実際は同じ経路を通っていた(記述の誤り)。

## 設計前提の検証
- 正データ/派生: 承認の状態は Workflow の集約(`workflow_requests`)。イベントの意味は変えない。
- 定義と実態: 承認不要設定の自動承認は、設計上は「対向ドメインが自動承認し、Workflow は `approvedByUserId=null` のセンチネルで承認済みにする」(`Workflow/Reactors/ApproveWorkflowRequestOnAttendanceMonthApprovedReactor.php`・`...OnExpenseClaimAutoApprovedReactor.php`)。実装は、承認者=申請者のプレースホルダを `SubmitWorkflowRequestHandler` が自己承認として扱い `approvedByUserId=提出者` で承認する経路も通っており、2つの自動承認が混在している。
- イベントの意味: 変更なし。
- 原因の分類: 設計の誤り(承認不要と自己承認の2つの概念が、同じプレースホルダ=申請者本人で表現されている)。根本の是正(プレースホルダの廃止)は `20261205-approval-api-unification`(B1)で行う。この変更セットは、権限チェックが誤って働く範囲を狭める最小の修正にとどめる。
- 横展開: 承認不要設定を持つのは月次勤怠(`attendance_requires_approval`)・経費精算(`expense_claim_requires_approval`、および `approval_skip_threshold` による閾値自動承認)・代休(`compensatory_leave_requires_approval`。休暇は入口を分けているためプレースホルダを使わない)。閾値自動承認(承認要設定だが全明細が閾値以下)も、承認者に申請者本人を入れる経路があれば同じ不具合になるため確かめる。
- 補正・移行・ページング・項目名の論理名: なし。

## 仕様検討

### 論点1: 修正の方針
- 選択肢:
  - A. `SubmitWorkflowRequestHandler` で、提出者の自己承認が「承認不要設定による自動承認」に当たるとき、権限チェックを免除する。判定は、subject が月次勤怠なら `attendance_requires_approval=false`、経費精算なら `expense_claim_requires_approval=false` または全明細が `approval_skip_threshold` 以下、のとき。判定の置き場所は Handler(原則9)で、設定の参照は専用のクラス(例: `Workflow/Support/ApprovalNotRequired`)にまとめる。
  - B. Controller・Reactor が、承認不要のときはプレースホルダを入れず承認者を null で下書きし、`SubmitWorkflowRequestHandler` が承認不要のとき null の承認者を許す(B1 の本体)。
  - C. 自己承認の権限チェックを撤回する(A2 の決定を覆す)。
- 決定: A。
- 理由: 不具合を最小の変更で止められる。B は B1・B2 の変更セット(入口の変更・プレースホルダ廃止)の一部として行う。C は A2 のユーザー決定(「自己承認は承認者が approval.execute を持つときだけ」)に反する。
- 未確定・要確認事項: 閾値自動承認の経路がプレースホルダを使っているかを実装時に確かめる(使っていれば同じ免除に含める。使っていなければ変更しない)。

### 論点2: 承認不要の判定と、自己承認(承認者に申請者本人を指定した場合)の区別
- 決定: 承認不要設定による自動承認は、権限を問わず通す(「業務ルールとして承認が要らない」ため)。承認要の設定で承認者に申請者本人を指定した自己承認は、従来どおり承認権限を要求する(A2)。同じプレースホルダ(申請者本人)でも、設定が承認不要なら前者、承認要なら後者として扱う。
- 理由: プレースホルダだけでは区別できないため、設定値で判定する。

## 仕様確定事項(まとめ)
1. `SubmitWorkflowRequestHandler` の `$isSelfApproval` の権限チェックの前に、「承認不要設定による自己承認か」を判定するクラス(`Workflow/Support/ApprovalNotRequired`。名前の衝突は `Glob` で確認)を呼ぶ。承認不要に当たる場合は権限チェックを行わない(それ以外の処理・`approvedByUserId` の扱いは変えない)。
2. 判定: subject_type が `attendance_month` かつ `SystemSetting::current()->attendance_requires_approval === false`、または subject_type が `expense_claim` かつ(`expense_claim_requires_approval === false` または閾値による自動承認の条件。閾値の判定は経費の既存の判定(`SubmitExpenseClaimHandler.php:53-58`)を共有できる形で参照する。複製しない)。設定の参照は Workflow 文脈から他文脈のテーブルを読むことになるため、`system_settings`(設定、他文脈共通の参照可能な設定)の読み取りとして原則15に反しないことを実装時に確かめる(経費の明細は読まず、閾値の判定は経費のイベントを購読した対応表・読み取りビューに頼る必要がある場合は、閾値の経路を対象外にして論点1の未確定事項として報告する)。
3. テスト: 既に追加済みの `tests/Feature/Workflow/ApprovalNotRequiredWithoutPermissionTest.php`(4ケース)が全て PASS する。加えて、承認要設定で承認者に申請者本人を指定し承認権限が無い場合は従来どおり422になること(A2 の回帰)を、月次勤怠・経費精算で1ケースずつ足す。
4. `20261205-self-approval-requires-permission/spec.md:18` の「別経路で権限が無くても通る」の記述に、実際は同じ経路であり本変更で承認不要設定のみ免除した旨の追記を行う。

## 受け入れ条件
- 承認権限のない一般社員が、承認不要設定の月次勤怠・経費精算を提出でき、提出と同時に承認済みになる(`ApprovalNotRequiredWithoutPermissionTest` の4ケースが PASS)。
- 承認要設定で、承認権限のない社員が承認者に自分自身を指定すると、従来どおり422になる(回帰テストが PASS)。
- 既存の backend の全テストが PASS する(`DB_DATABASE=:memory: php vendor/bin/phpunit`、およびCIと同じ条件の全件)。

## 対象外
- プレースホルダ(申請者本人)の廃止と、承認要否の判定の Controller からの移動(`20261205-approval-api-unification`)。
- 代休・休暇の承認不要の経路(入口を分けておりプレースホルダを使わない)。

## ドキュメントへの影響
`docs/changesets/20261205-self-approval-requires-permission/spec.md`(記述の訂正の追記)、`docs/10-usecases-workflow.md`(自己承認と承認不要の違いが書かれていれば追記。無ければ変更なし)。

## モック・アセット
- [assets/ApprovalNotRequiredWithoutPermissionTest.php.txt](./assets/ApprovalNotRequiredWithoutPermissionTest.php.txt): 不具合を再現する失敗するテスト(4ケース中2件が現状で失敗)。CIを落とさないため `tests/` には置かず `.txt` で保存した。実装時に `backend/tests/Feature/Workflow/ApprovalNotRequiredWithoutPermissionTest.php` へ戻す。
