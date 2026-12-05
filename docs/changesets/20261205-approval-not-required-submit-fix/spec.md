# 承認不要設定のとき、承認権限のない社員が月次勤怠・経費精算を提出できない不具合の修正

ステータス: 完了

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
  - A. 各ドメインの提出 Handler(`SubmitAttendanceMonthHandler`・`SubmitExpenseClaimHandler`)が既に決めている「承認不要による自動承認か」を、提出イベント(`AttendanceMonthShared`・`ExpenseClaimShared`)に任意の項目 `autoApproved`(既定 false)として記録し、Workflow 側の Reactor が `SubmitWorkflowRequest` の任意項目 `autoApproval` に写す。`SubmitWorkflowRequestHandler` は `autoApproval=true` かつ `viaReactor` のとき自己承認の権限チェックを行わない。
  - B. `SubmitWorkflowRequestHandler` が設定値・経費の明細を読んで判定する(Workflow が他文脈の設定・明細を読むことになり原則15に反する)。
  - C. 自己承認の権限チェックを撤回する(A2 の決定を覆す)。
- 決定: A。
- 理由: 「承認不要か」の判断は各ドメインの Handler が既に行っている(`$autoApprove`。月次は `attendance_requires_approval`、経費は `expense_claim_requires_approval` と `approval_skip_threshold`)。その結果をイベントに載せて連鎖(コレオグラフィー、原則15)で渡せば、Workflow は他文脈を読まず、閾値自動承認も同じ修正で直る。判定を複製しない。任意項目で既定 false のため、過去のイベントの再生・作り直しは影響を受けない(Reactor は再生されない)。B は原則15違反、C は A2 のユーザー決定に反する。
- 未確定・要確認事項: なし(閾値自動承認の経路は `$autoApprove` に含まれるため同時に直る)。

### 論点2: 承認不要の判定と、自己承認(承認者に申請者本人を指定した場合)の区別
- 決定: 承認不要設定による自動承認は、権限を問わず通す(「業務ルールとして承認が要らない」ため)。承認要の設定で承認者に申請者本人を指定した自己承認は、従来どおり承認権限を要求する(A2)。同じプレースホルダ(申請者本人)でも、設定が承認不要なら前者、承認要なら後者として扱う。
- 理由: プレースホルダだけでは区別できないため、設定値で判定する。

## 仕様確定事項(まとめ)
1. `AttendanceMonthShared`・`ExpenseClaimShared` に、任意項目 `bool $autoApproved = false` を足す(既存のコンストラクタ引数の後ろ。過去イベントは項目が無くても読める)。`AttendanceMonthAggregate`・`ExpenseClaimAggregate` の `submit(...)` に任意引数 `autoApproved`(既定 false)を足して記録する。`SubmitAttendanceMonthHandler`(承認不要の判定は :68-70 付近)・`SubmitExpenseClaimHandler`(`$autoApprove`、:53-58)は、判定結果をこの引数で渡す(既に `approve(null)` を呼ぶ条件と同じ値)。判定は複製せず Handler の既存の値を使う。
2. `SubmitWorkflowRequest` に任意項目 `bool $autoApproval = false` を足す。`SubmitWorkflowRequestOnAttendanceMonthSharedReactor`・`...OnExpenseClaimSharedReactor` は `$event->autoApproved` を `autoApproval` に渡す。
3. `SubmitWorkflowRequestHandler` の自己承認の権限チェックは、`$command->viaReactor && $command->autoApproval` のとき行わない。それ以外(承認要設定で承認者に自分自身を指定した場合を含む)は従来どおり承認権限を要求する(A2)。`viaReactor` が無い API 経由の呼び出しは `autoApproval` を指定できない(Controller・FormRequest は `autoApproval` を受け取らない)。
4. テスト: `assets/ApprovalNotRequiredWithoutPermissionTest.php.txt` を `backend/tests/Feature/Workflow/ApprovalNotRequiredWithoutPermissionTest.php` へ戻し、4ケース全て PASS させる。加えて、(a) 承認要設定で承認者に申請者本人を指定し承認権限が無い場合は、月次勤怠・経費精算とも従来どおり422になる(A2 の回帰)、(b) 経費精算で承認要設定のまま全明細が `approval_skip_threshold` 以下の場合、承認権限のない一般社員が提出でき承認済みになる(閾値自動承認)、(c) `autoApproved` が無い過去形式のイベントを再生しても `ExpenseClaim`・`AttendanceMonth` の Projector が壊れない(既定 false)、を足す。既存の `AttendanceMonthApprovalNotRequiredTest`・`ExpenseClaimFlowTest` などは変更せず PASS を維持する。
5. docs: `docs/17-events.md` の `attendance_month.shared`・`expense_claim.shared` の payload に `autoApproved` を足す。`20261205-self-approval-requires-permission/spec.md:18` に訂正の追記(実際は同じ経路を通っていた)。

## 受け入れ条件
- 承認権限のない一般社員が、承認不要設定の月次勤怠・経費精算を提出でき、提出と同時に承認済みになる(`ApprovalNotRequiredWithoutPermissionTest` の4ケースが PASS)。
- 承認要設定で、承認権限のない社員が承認者に自分自身を指定すると、従来どおり422になる(回帰テストが PASS)。
- 既存の backend の全テストが PASS する(`DB_DATABASE=:memory: php vendor/bin/phpunit`、およびCIと同じ条件の全件)。

## 対象外
- プレースホルダ(申請者本人)の廃止と、承認要否の判定の Controller からの移動(`20261205-approval-api-unification`)。
- 代休・休暇の承認不要の経路(入口を分けておりプレースホルダを使わない)。

## ドキュメントへの影響
`docs/changesets/20261205-self-approval-requires-permission/spec.md`(記述の訂正の追記)、`docs/17-events.md`(`autoApproved`)、`docs/10-usecases-workflow.md`(自己承認と承認不要の違いが書かれていれば追記。無ければ変更なし)。

## モック・アセット
- [assets/ApprovalNotRequiredWithoutPermissionTest.php.txt](./assets/ApprovalNotRequiredWithoutPermissionTest.php.txt): 不具合を再現する失敗するテスト(4ケース中2件が現状で失敗)。CIを落とさないため `tests/` には置かず `.txt` で保存した。実装時に `backend/tests/Feature/Workflow/ApprovalNotRequiredWithoutPermissionTest.php` へ戻す。

## 実装対象
`SubmitWorkflowRequestHandler`・提出イベント(`AttendanceMonthShared`・`ExpenseClaimShared`)・各 Aggregate/Handler/Reactor(backend のみ)。

## 検証方法
`cd backend && DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress`(全件。CIと同じ条件の全件も流す)。

## レビュー履歴
- 初版(2026-12-05)
- 設計レビュー(独立, 2026-12-05)の指摘と対応: 重大(承認者 null の許容が連鎖全体に及ぶ→B1 を別の変更セットに分離、`StoredEventCorrector` は過去への挿入ができない→末尾追記に変更、migration での ID 置換は旧整数と code の対応が消える→型変更のみにして運用コマンドで書き換え、`drafted_at` は同一秒で順序が決まらない→`stored_event_id`、再生成の順序の矛盾→`release-order-20261205.md` で固定)と要修正(確認事項の丸投げの解消・E5 の所有者チェックの先例の誤り・E4 の builder の署名・CI の検証手順・規約の原則1の改訂など)を反映した。

## 実装結果
- `AttendanceMonthShared`・`ExpenseClaimShared` に任意項目 `autoApproved`(既定 false。過去形式のイベントはそのまま再生できる)、`SubmitWorkflowRequest` に `autoApproval` を追加。月次・経費の Submit Handler は既存の承認不要判定を一度だけ行い、Aggregate の submit と自動承認の両方に使う。
- 2本の Reactor は `viaReactor: true` と `autoApproval: $event->autoApproved` を渡す(条件 `viaReactor && autoApproval` を満たすため。Reactor は DRAFT のみ対象で提出者=申請者のため他の振る舞いは変わらない)。
- `SubmitWorkflowRequestHandler` は `viaReactor && autoApproval` のときだけ自己承認の権限チェックを省く。承認要設定の自己承認・API直接の `autoApproval` 指定は従来どおり権限が要る。
- テスト `tests/Feature/Workflow/ApprovalNotRequiredWithoutPermissionTest.php`(9件)を追加。docs/17・docs/10 を更新(コミット 8a2b237 に含まれる)。
- 全件: 2721件中2720件PASS。残り1件(SsoTenantIdReplayTest が削除済みの `events:migrate-release` を呼ぶ)はD5の作業中の影響で、D5で解消する。
