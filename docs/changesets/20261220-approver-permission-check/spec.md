# 承認権限のない他者を承認者に指定した提出をbackendで拒否する

ステータス: 完了

## 変更要望(原文)
- MCPの契約テストで、「承認権限のない他者を承認者に指定しても提出が通る」ことが判明。過去の要件(`20261205-self-approval-requires-permission`)で「権限のない他者を承認者に指定する場合のAPI拒否」は対象外(候補の表示で絞るだけ)とされていた。質問への回答: 「backendで拒否するルールを追加(推奨)」(2026-12-20)。
- 経緯: `20261220-mcp-scenario-tests-approver`の台本S3(権限なしの指定→422→選び直し)の前提。

## 原因・現状
`SubmitWorkflowRequestHandler`は自己承認(承認者=提出者)の承認権限だけを検査し、他者を承認者に指定した場合は`approval.execute`を持たない社員でも提出が通る。承認操作は`approval.execute`を持つ人にしか許されないため、承認者に承認できない申請が残る(誰も承認できず止まる)。承認者候補の表示は権限保有者だけに絞る(`users/search?permission=approval.execute&matches_any_scope=1`)ので、UIからは起きにくいが、API・MCPなど他の入口では起こり得る(原則9: ルールは共通のHandlerに置く)。

## 仕様確定事項
1. 判定の置き場所: `backend/app/Domain/Workflow/Handlers/SubmitWorkflowRequestHandler.php`。既存の自己承認の検査の直後。承認者(`$command->approverUserId ?? $workflowRequest->approver_user_id`。再提出で保持している承認者を含む)について、次を**全て満たすときだけ**検査する: 承認者が決まっている(null以外)/自己承認でない(自己承認は既存の検査が担当)/業務側が承認不要と判定した提出(`viaReactor`かつ`autoApproval`)ではない。
2. 検査内容: 承認者のUserが存在し、`approval.execute`を**承認ルートと同じ範囲(globalまたはapproval_taskスコープ)**で持つこと(候補検索`matches_any_scope=1`と同じ範囲。自己承認の検査と同じ判定メソッド(`access->hasPermissionInAnyScope`)を使う。候補検索の`EffectiveAccessResolver::userIdsWithPermissionInAnyScope`と同じ結果になることをテストで確認する)。満たさなければ`ValidationException::withMessages(['approver_user_id' => ['指定した承認者には承認を実行する権限がありません。承認者を選び直してください。']])`(422。何も記録されず、Reactor経由の提出でも連鎖全体が巻き戻る)。
3. 対象経路: 提出共通Handlerを通る全て(月次勤怠・有給・特別休暇・代休・振替・経費・汎用申請・備品等)。経路ごとの個別実装・Controllerでの判定は作らない(原則9・17)。
4. 既存テストの扱い: 承認者に任意の社員を指定している既存テストは、承認者にテスト用の承認権限(既存の`revokeApprovalBaseline`の逆、または承認権限を付与する既存ヘルパ)を付けて直す。テストの削除・期待値を弱める変更はしない。まず`DB_DATABASE=:memory: php artisan test`の全件を実装後に実行し、失敗した箇所を全て直す。
5. 新テスト: `backend/tests/Feature/Workflow/ApproverPermissionTest.php`(提出共通Handlerの経路を、月次勤怠・有給・汎用申請の代表3経路で): 権限のある他者を承認者→提出成功、権限のない他者→422(`approver_user_id`)で`stored_events`・申請の状態が変わらない、approval_taskスコープだけで権限を持つ承認者→成功(候補検索と同じ範囲)、無効・存在しない承認者のID→422、再提出(承認者保持)で承認者の権限が失われていた→422、承認不要の自動承認(viaReactor+autoApproval)は検査されない、自己承認の既存挙動は不変。
6. 契約フィクスチャ: 上記の変更後、`backend/tests/Feature/McpContract/McpContractTest.php`に`months_submit__approver_lacks_permission`(422)を追加し`UPDATE_CONTRACTS=1`で生成(既存フィクスチャが変わらないこと=差分なしも確認)。

## 対象外
承認者の無効・休職の候補除外(別候補)、承認種類ごとの承認者設定(E1)、frontendの変更(候補は既に絞られている)、承認権限の剥奪後の提出済み申請の扱い。

## テスト
上記5・6と、backend全件が通ること。

## ドキュメントへの影響
docs/10-usecases-workflow.md(承認者の決まり方に「承認者は承認権限を持つ人に限る。提出時に検査し422」)、docs/05-user-roles.md、docs/07・09・34のうち「承認者の指定」の記述、`20261205-self-approval-requires-permission/spec.md`の「対象外」は履歴のため変更しない(本変更セットで補完した旨を本書に記す)。

## 実装結果
- backend: `SubmitWorkflowRequestHandler` に承認者の権限検査を追加(自己承認の検査の直後。承認者が決まっており、自己承認でなく、`viaReactor && autoApproval` でないとき、`hasPermissionInAnyScope(承認者, 'approval.execute')` が偽・承認者が存在しなければ `approver_user_id` の422)。判定は既存の `EffectiveAccessResolver` を使い、経路ごとの判定は作っていない。
- テスト: 全件の初回実行で385件が失敗(承認者が権限を持たないまま提出していた既存テスト)。`GrantsApprovalPermission` に承認者用の `createApprover()`(承認権限付きで社員を作る)を追加し、承認者を作る箇所を置き換えた(約80ファイル。`User::factory()` のまま承認者に指定する箇所だけ)。権限の有無を検証するテスト(`SelfApprovalPermissionTest`・`ApprovalPermissionInAnyScopeTest`・`ApprovalNotRequiredWithoutPermissionTest`)は期待値を変えず、対象外にした。期待値・削除は変えていない。
- 新テスト `tests/Feature/Workflow/ApproverPermissionTest.php`(15ケース): 月次勤怠・有給・汎用申請の3経路で、承認権限(global・approval_task)のある承認者→提出成功、権限の無い承認者→422で何も記録されない(イベント件数・申請の状態)、差戻し後の再申請で権限を失った承認者→422、下書きに保持された承認者の権限喪失→422、存在しない承認者ID→422(下書き作成の入力検証)、承認不要の自動承認(権限の無い申請者)は検査されない、権限ありの自己承認は従来どおり承認、候補検索(`userIdsWithPermissionInAnyScope`)と提出時の検査が同じ結果になること(global・approval_task・group・self・none)。
- 契約フィクスチャ: `McpContractTest::test_months_submit__approver_lacks_permission`(422)を追加し `UPDATE_CONTRACTS=1` で生成。既存9件はmd5で変化なし(追加された1件のみ)。
- 全件: `DB_DATABASE=:memory: php artisan test --parallel` で 2740件すべてPASS。
- 注意: 「存在しない承認者」は下書き作成のHTTP検証(`exists`)と外部キーで先に422/拒否されるため、提出時の `User::find` が null の分岐は通常の経路では到達しない(仕様どおり防御として残した)。
- 対象外(別候補として残す): 承認種類ごとの承認者設定(E1)、無効・休職ユーザーの候補除外。
- 20261205-self-approval-requires-permission の「対象外」(権限の無い他者を承認者に指定した場合のAPI拒否)は、本変更セットで補完した。当該仕様書は履歴として変更していない。
