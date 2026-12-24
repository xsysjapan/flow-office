# 受け入れ条件: MCPで休暇(有給・特別休暇・代休・振替休日)を申請・取消する

AIアプリ(MCP)から、有給・特別休暇・代休・振替休日の申請と取消ができるようにする変更です。仕様は [spec.md](./spec.md)。
このファイルは、その受け入れ条件を省略せずに全て列挙した表です(確認日: 2026-12-24。backend 3264件・mcp 447件のテストは通過)。

表の読み方
- 検証方法の `RT::` は `mcp/tests/Feature/Mcp/RequestLeaveToolTest.php`、`UC::` は `mcp/tests/UseCases/RequestLeaveTest.php` を指す。それ以外はファイルパス(`backend/tests/Feature/` 以下など)を書く。
- 結果の「合格」は、自動テストの通過、または 2026-12-24 の実機確認で確かめたものだけ。根拠が無いものは「未確認」。

## 受け入れ条件

### 1. 申請の成功(種別ごと)

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| A1 | MCP | 承認不要の会社で、有給を `kind=paid`・`dates`・`leave_type=full` で申請すると、直接申請(`POST /paid-leave/requests`)だけが呼ばれて申請が成功する | `RT::test_a_paid_full_day_is_requested_directly_when_no_approval_is_required`。実機確認(承認不要の会社はapproved) | 合格 |
| A2 | MCP | 特別休暇を `kind=special`・`special_leave_type_id`・`dates`・`leave_type` で申請すると、その項目がそのままbackendへ送られる | `RT::test_a_special_leave_sends_the_special_leave_type`。実機確認(特別休暇の申請) | 合格 |
| A3 | MCP | 代休を `kind=compensatory`・`target_date`・`leave_type` で申請すると、申請が成功する | `RT::test_a_compensatory_request_returns_its_warnings`(MCPのテスト)。実機は会社設定・制約で到達せず | 未確認(実機) |
| A4 | MCP | 振替休日を `kind=shift_swap`・`target_date`・`substitute_date` で申請すると、その2項目だけがbackendへ送られる | `RT::test_a_shift_swap_sends_the_target_and_the_substitute_date`。実機は会社設定・制約で到達せず | 未確認(実機) |
| A5 | MCP | 有給を半休(`am_half`・`pm_half`)で申請できる | 実機確認(半休の取消まで)。MCPのテストは全日・時間単位のみ | 合格 |
| A6 | MCP | 有給を複数日の全日(`leave_type=full`・`dates`が2日以上)で申請できる | `RT::test_a_multi_day_request_is_only_allowed_for_full_days`(全日以外の拒否のみ。複数日全日の成功のテストは無い) | 未確認 |
| A7 | MCP | `reason` を指定すると、申請の項目としてbackendへ送られる | テスト・実機とも未実施 | 未確認 |

### 2. 入力の検証(種別×項目の表。表に反する入力は、backendを呼ばずに検証エラー)

凡例: 必須=●、任意=○、指定不可=×。`leave_type`は実装では3種別で必須(決めてほしいこと1)。

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| B1 | エラー | paid で `dates` が無いとき、検証エラーになりbackendを呼ばない | テスト無し | 未確認 |
| B2 | エラー | paid で `leave_type` が無いとき、検証エラーになりbackendを呼ばない | `RT::test_a_combination_outside_the_table_is_rejected_before_calling_backend`(paid に leave_type が無い) | 合格 |
| B3 | エラー | paid で `target_date` を指定すると、検証エラーになりbackendを呼ばない | 同上(paid に target_date) | 合格 |
| B4 | エラー | paid で `special_leave_type_id` を指定すると、検証エラーになる | テスト無し | 未確認 |
| B5 | エラー | paid で `substitute_date` を指定すると、検証エラーになる | テスト無し | 未確認 |
| B6 | エラー | special で `special_leave_type_id` が無いとき、検証エラーになりbackendを呼ばない | 同上(special に special_leave_type_id が無い) | 合格 |
| B7 | エラー | special で `dates` が無いとき、検証エラーになる | テスト無し | 未確認 |
| B8 | エラー | special で `leave_type` が無いとき、検証エラーになる | テスト無し | 未確認 |
| B9 | エラー | special で `target_date` を指定すると、検証エラーになる | テスト無し | 未確認 |
| B10 | エラー | special で `substitute_date` を指定すると、検証エラーになる | テスト無し | 未確認 |
| B11 | エラー | compensatory で `target_date` が無いとき、検証エラーになりbackendを呼ばない | 同上(compensatory に target_date が無い) | 合格 |
| B12 | エラー | compensatory で `leave_type` が無いとき、検証エラーになる | テスト無し | 未確認 |
| B13 | エラー | compensatory で `dates` を指定すると、検証エラーになりbackendを呼ばない | 同上(compensatory に dates) | 合格 |
| B14 | エラー | compensatory で `special_leave_type_id` を指定すると、検証エラーになる | テスト無し | 未確認 |
| B15 | エラー | compensatory で `substitute_date` を指定すると、検証エラーになる | テスト無し | 未確認 |
| B16 | エラー | shift_swap で `target_date` が無いとき、検証エラーになる | テスト無し | 未確認 |
| B17 | エラー | shift_swap で `substitute_date` が無いとき、検証エラーになりbackendを呼ばない | 同上(shift_swap に substitute_date が無い) | 合格 |
| B18 | エラー | shift_swap で `dates` を指定すると、検証エラーになりbackendを呼ばない | 同上(shift_swap に dates) | 合格 |
| B19 | エラー | shift_swap で `leave_type` を指定すると、検証エラーになりbackendを呼ばない | 同上(shift_swap に leave_type) | 合格 |
| B20 | エラー | shift_swap で `hours` を指定すると、検証エラーになる | テスト無し | 未確認 |
| B21 | エラー | shift_swap で `special_leave_type_id` を指定すると、検証エラーになる | テスト無し | 未確認 |
| B22 | エラー | paid で `leave_type=hourly` なのに `hours` が無いと、検証エラーになりbackendを呼ばない | `RT::test_hourly_needs_hours_and_hours_need_hourly` | 合格 |
| B23 | エラー | paid で `leave_type=full` なのに `hours` を指定すると、検証エラーになりbackendを呼ばない | 同上 | 合格 |
| B24 | エラー | paid で `hours` が 0.5 未満(0.25)だと、検証エラーになりbackendを呼ばない | 同上 | 合格 |
| B25 | MCP | paid で `leave_type=hourly`・`hours=2` なら、`hours` がbackendへ送られる | 同上 | 合格 |
| B26 | エラー | special で hourly の `hours` 欠落・hourly以外の `hours` 指定を、検証エラーにする | テスト無し(paidのみ) | 未確認 |
| B27 | エラー | compensatory で hourly の `hours` 欠落・hourly以外の `hours` 指定を、検証エラーにする | テスト無し(paidのみ) | 未確認 |
| B28 | エラー | paid で複数日を半休(`am_half`)で指定すると、「全日だけ」と検証エラーになりbackendを呼ばない | `RT::test_a_multi_day_request_is_only_allowed_for_full_days` | 合格 |
| B29 | エラー | special で複数日を全日以外で指定すると、検証エラーになる | テスト無し(paidのみ) | 未確認 |
| B30 | エラー | 未知の `kind`(unpaid等)は、検証エラーになりbackendを呼ばない | `RT::test_a_combination_outside_the_table_is_rejected_before_calling_backend`(未知の kind) | 合格 |
| B31 | エラー | 日付が `Y-m-d` でない(2026/12/28)と、検証エラーになりbackendを呼ばない | 同上(日付の形式が不正)。実機確認(入力表に反する組み合わせはbackendを呼ばない) | 合格 |
| B32 | エラー | `approver_user_id` がUUIDでないと、検証エラーになりbackendを呼ばない | 同上(承認者がUUIDでない) | 合格 |
| B33 | MCP | 空文字・空配列の項目は「未指定」として扱う(例: `leave_type=""` は未指定) | テスト無し(`normalizeInput`の実装のみ) | 未確認 |

### 3. 承認が必要かどうかの経路(決定3)

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| C1 | MCP | 最初は必ず直接申請(`POST /{kind}/requests`)を呼び、承認不要の会社では `/workflow` を呼ばない | `UC::test_a_direct_request_that_succeeds_is_not_sent_through_the_workflow` | 合格 |
| C2 | MCP | 承認必須の会社で承認者を指定して申請すると、直接申請が `approval_required` で拒否され、同じ内容で `/workflow` に申請し直す | `UC::test_approval_required_with_an_approver_is_requested_through_the_workflow_with_the_same_body`、`RT::test_an_approval_required_refusal_is_retried_through_the_workflow_when_an_approver_is_given`。実機確認(承認者あり→/workflow経由でsubmitted) | 合格 |
| C3 | MCP | 承認必須の会社で承認者を指定しないと、「承認者が必要」の案内(`list_approver_candidates` で候補を探して再実行)を返し、`/workflow` は呼ばない | `UC::test_approval_required_without_an_approver_asks_to_search_candidates_and_makes_no_workflow_call`、`RT::test_an_approval_required_refusal_without_an_approver_asks_for_the_candidates_and_does_not_retry`。実機確認(承認者なし→案内) | 合格 |
| C4 | MCP | 承認不要の会社で承認者を指定しても、直接申請が成功し、承認者がその申請に記録される(`/workflow` は呼ばない) | `RT::test_an_approver_given_to_an_approval_free_company_is_simply_recorded_on_the_direct_request` | 合格 |
| C5 | MCP | `approval_required` 以外の422(残数不足など)は、`/workflow` で再試行せず、backendのメッセージをそのまま返す | `UC::test_other_422s_are_rethrown_and_never_retried_through_the_workflow`、`RT::test_a_422_without_the_approval_required_code_is_not_retried_through_the_workflow` | 合格 |
| C6 | MCP | 4種別それぞれで、承認経路は `/paid-leave/requests/workflow`・`/special-leave/requests/workflow`・`/compensatory-leave/requests/workflow`・`/shift-swap/requests/workflow` になる | `UC::test_the_approval_route_is_per_kind` | 合格 |
| C7 | MCP | `GET /system-settings` は呼ばず、MCPは承認の要否を自分では判定しない | `RT::test_a_paid_full_day_is_requested_directly_when_no_approval_is_required`(呼び出し列がbackendへのPOSTだけ) | 合格 |
| C8 | API | 承認必須の会社への有給の直接申請は422で拒否され、応答に `message` と `error_code=approval_required` が付き、何も残らない | `backend/tests/Feature/Leave/LeaveRequestEntrypointsTest::test_direct_request_when_approval_is_required_is_rejected_and_leaves_nothing` | 合格 |
| C9 | API | 特別休暇・代休・振替休日の直接申請も、承認必須の会社では `error_code=approval_required` で拒否される | `RequestSpecialLeaveHandler`・`RequestCompensatoryLeaveHandler`・`RequestShiftSwapHandler` が同じ例外を投げる実装。種別別のテストは無い | 未確認 |
| C10 | API | 承認不要の会社への `/workflow` 申請は「承認が必要ではありません」で422になる(だからMCPは最初から `/workflow` を呼ばない) | `LeaveRequestEntrypointsTest::test_workflow_entrypoint_without_approval_is_rejected_and_leaves_nothing` | 合格 |
| C11 | API | `/workflow` 申請は承認者が必須で、無ければ422 | `LeaveRequestEntrypointsTest::test_workflow_entrypoint_requires_the_approver` | 合格 |

### 4. 警告・Feature・権限・スコープ

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| D1 | MCP | 代休の申請結果に `warnings` が含まれ、エラーにならない(AIが利用者に伝える) | `RT::test_a_compensatory_request_returns_its_warnings` | 合格 |
| D2 | MCP | 有給・特別休暇・代休は、会社が Feature `paid_leave.requests` を持たなければ、backendを呼ばず「この会社では〜を利用できません」と案内する | `RT::test_a_company_without_the_leave_feature_gets_a_notice_and_nothing_is_requested`(有給のみ) | 合格 |
| D3 | MCP | 振替休日は、会社が Feature `workflow.requests` を持たなければ、backendを呼ばず「この会社では振替休日の申請を利用できません」と案内する | `RT::test_a_company_without_the_workflow_feature_cannot_request_a_shift_swap` | 合格 |
| D4 | MCP | 取消も、種別に応じたFeatureが無ければbackendを呼ばず案内する | `RT::test_cancel_checks_the_kinds_feature_and_the_request_id_format` | 合格 |
| D5 | MCP | `request_leave` は `requiredFeatures` を宣言しない(宣言すると `workflow.requests` の無い会社で有給も見えなくなるため) | `mcp/tests/Feature/Mcp/ToolRouteRequirementsTest::test_declared_features_are_the_union_of_the_routes_features`、`::test_every_registered_tool_is_in_the_route_table` | 合格 |
| D6 | 権限 | `leave:self:create` を持たないトークンでは `request_leave` が使えず、backendも呼ばれない | `RT::test_a_token_without_the_leave_create_scope_cannot_request` | 合格 |
| D7 | 権限 | `leave:self:create` を持たない連携では、ツール一覧に `request_leave` が出ない(不可視) | 実機確認(leave:self:create無しは不可視) | 合格 |
| D8 | 権限 | `leave:self:create` だけのトークンで申請しても403にならない | `RT::test_a_token_with_only_the_leave_create_scope_is_not_refused_with_403` | 合格 |
| D9 | API | 限定トークン(`leave:self:read` のみ)では、特別休暇・代休・振替休日の申請と `/workflow` が403になる | `backend/tests/Feature/Leave/LeaveSelfCreateAbilityTest::test_leave_creation_is_forbidden_with_only_leave_self_read` | 合格 |
| D10 | API | 限定トークン(`leave:self:create`)なら、特別休暇・代休・振替休日の申請と `/workflow` は認可を通る(403にならない) | `LeaveSelfCreateAbilityTest::test_leave_creation_passes_the_ability_with_leave_self_create` | 合格 |
| D11 | API | 有給・特別・代休・振替の `store`・`workflow`・`cancel` の約13ルートに `ability:leave:self:create` が宣言されている | `backend/tests/Feature/Workflow/ApprovalAbilityTest::test_the_ability_middleware_is_declared_on_the_approval_and_leave_routes` | 合格 |
| D12 | API | 有給・特別・代休・振替の取消ルートを、`leave:self:create` だけの限定トークンで呼んでも403にならない | D11は宣言の確認のみ。取消の実呼び出しのテストは無い(MCP経由の取消は実機で成功) | 未確認 |
| D13 | 権限 | MCPの各ツールが要求するスコープは、呼び出すbackendルートの `ability:` を包含する | `mcp/tests/Feature/Mcp/ToolScopeCoverageTest::test_required_scopes_cover_the_backend_abilities_each_tool_calls`、`::test_every_tool_is_listed_in_the_audit_table`、`::test_no_call_has_a_null_ability` | 合格 |
| D14 | MCP | 申請後の確認(`get_my_leave_requests`)には `leave:self:read` が要る、とツール説明に書かれている | `RT::test_the_tool_is_deferred_and_not_destructive_and_the_scope_is_leave_create`(説明に `get_my_leave_requests` を含む) | 合格 |

### 5. 取消(`cancel_leave_request`)

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| E1 | MCP | `kind`・`request_id` を指定すると、`POST /{kind}/requests/{id}/cancel` が呼ばれ、結果が返る | `RT::test_cancel_posts_to_the_kinds_cancel_route_and_returns_the_result` | 合格 |
| E2 | MCP | 4種別それぞれで、取消の経路が種別の経路になる | `RT::test_cancel_uses_the_route_of_each_kind` | 合格 |
| E3 | MCP | 入力に `reason` が無く、本文は空で送られる | `RT::test_the_cancel_schema_has_no_reason_and_the_body_is_empty` | 合格 |
| E4 | MCP | `request_id` がUUIDでないと検証エラーになる | `RT::test_cancel_checks_the_kinds_feature_and_the_request_id_format` | 合格 |
| E5 | MCP | 承認必須の会社で承認済みの休暇の取消は、backendの拒否メッセージがそのまま返る(取消申請はMCPでは行えない) | `RT::test_a_backend_refusal_of_a_cancel_is_returned_with_its_message`、`backend/tests/Feature/Leave/LeaveCancellationRequestScenarioTest::test_with_approval_required_an_approved_leave_cannot_be_cancelled_directly_but_a_submitted_one_can_be_withdrawn` | 合格 |
| E6 | MCP | 有給の承認待ちの申請を取り消せる | 実機確認(有給・承認待ちの取消が成功) | 合格 |
| E7 | MCP | 有給の承認済みの申請(承認不要の会社)を取り消せる | 実機確認(有給・承認済みの取消が成功) | 合格 |
| E8 | MCP | 半休の有給を取り消せる | 実機確認(半休の取消が成功) | 合格 |
| E9 | MCP | 特別休暇を取り消せる | 実機確認(特別休暇の取消が成功) | 合格 |
| E10 | MCP | 代休を取り消せる | 実機は代休の申請に到達せず | 未確認 |
| E11 | MCP | 振替休日を取り消せる | 実機は振替の申請に到達せず | 未確認 |
| E12 | エラー | 取消済みの申請を再度取り消すと422で拒否される | 実機確認(再取消422) | 合格 |
| E13 | エラー | 他人の申請は取り消せない(自分の申請のみ) | `backend/tests/Feature/PaidLeaveAccount/PaidLeaveAdminCancelRequestTest::test_self_service_cancel_route_still_works_for_owner_and_rejects_non_owner`、`backend/tests/Feature/SpecialLeave/SpecialLeaveAdminCancelRequestTest::test_self_service_cancel_route_still_works_for_owner_and_rejects_non_owner`(代休・振替は未確認) | 合格(有給・特別) |
| E14 | エラー | 締め後(月を提出済み)の申請は取り消せない | `backend/tests/Feature/SpecialLeave/SpecialLeaveRequestTest::test_cannot_cancel_an_approved_request_once_the_month_is_submitted`、`SpecialLeaveScenarioTest::test_closed_month_rejects_a_new_request_and_a_cancellation`(有給・代休・振替は未確認) | 合格(特別) |
| E15 | MCP | 取消ツールは注釈なし(`IsDestructive`なし)で遅延ロードされ、説明に「取り消す前に利用者に確認する」と書かれている | `RT::test_the_tool_is_deferred_and_not_destructive_and_the_scope_is_leave_create`(遅延・注釈)。説明文の確認は `CancelLeaveRequestTool` のコード | 合格 |

### 6. 重複・締め後の拒否(申請。前提の調査 決定7・8)

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| F1 | エラー | 有給を、同じ日に承認済みの有給がある状態で直接申請すると422で拒否され、2件目は作られない | `backend/tests/Feature/PaidLeaveAccount/PaidLeaveRequestPrerequisiteTest::test_a_second_request_for_a_date_that_is_already_approved_is_refused`。実機確認(同日重複422) | 合格 |
| F2 | エラー | 同日の全日の有給申請を2回すると、2回目は拒否され何も変わらない | `backend/tests/Feature/Attendance/AttendanceLeaveScenarioTest::test_a_second_full_day_request_on_the_same_day_is_rejected_and_nothing_changes` | 合格 |
| F3 | エラー | 特別休暇の日に有給が既にある場合、特別休暇の申請が拒否される | `backend/tests/Feature/SpecialLeave/SpecialLeaveRequestTest::test_a_special_leave_request_is_rejected_when_a_paid_leave_request_already_exists_on_the_same_day` | 合格 |
| F4 | エラー | 有給の日に特別休暇が既にある場合、有給の申請が拒否される | `SpecialLeaveRequestTest::test_a_paid_leave_request_is_rejected_when_a_special_leave_request_already_exists_on_the_same_day` | 合格 |
| F5 | エラー | 代休の同日重複は拒否される | 変更セットで確認済みとされているが、該当テストを特定できず | 未確認 |
| F6 | エラー | 振替休日の同日重複は、週の予定時間が40時間に達する場合のみ拒否される(既知の制限。依頼にない追加 X5) | `backend/tests/Feature/ShiftSwap/ShiftSwapRequestTest::test_a_request_is_rejected_when_the_target_weeks_planned_hours_already_reach_forty`(同日の重複判定のテストは無い) | 未確認 |
| F7 | エラー | 有給を、提出済みの月の日付で申請すると、直接・`/workflow` のどちらの入口でも拒否される | `PaidLeaveRequestPrerequisiteTest::test_a_request_for_a_date_in_a_submitted_month_is_refused_on_the_workflow_and_direct_entrances` | 合格 |
| F8 | エラー | 特別休暇を、締め済みの月の日付で申請すると拒否される | `SpecialLeaveScenarioTest::test_closed_month_rejects_a_new_request_and_a_cancellation` | 合格 |
| F9 | エラー | 代休・振替休日を、締め済みの月の日付で申請すると拒否される | テスト無し | 未確認 |
| F10 | MCP | クライアントが再試行しても二重申請にならない(重複はbackendの拒否で止める。サーバー側の冪等キーは作らない) | F1〜F4が前提。MCPで同じ申請を2回送る通しのテストは無い | 未確認 |
| F11 | MCP | ツール説明に「申請前に `get_my_leave_requests` で重複を確認」と書かれている | `RT::test_the_tool_is_deferred_and_not_destructive_and_the_scope_is_leave_create`(説明に `get_my_leave_requests`) | 合格 |

### 7. ツールの公開(遅延ロード・注釈・上限)

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| G1 | MCP | `request_leave` と `cancel_leave_request` は直接公開されず、遅延ロードで検索から見つかる | `RT::test_the_tool_is_deferred_and_not_destructive_and_the_scope_is_leave_create` | 合格 |
| G2 | MCP | 両ツールは破壊的操作の注釈を付けない(`destructiveHint` が偽) | 同上(`request_leave`)。`cancel_leave_request` は `#[IsDestructive(false)]` をコードで確認 | 合格 |
| G3 | MCP | ツール一覧(tools/list)の件数・バイト数の上限を超えない | `mcp/tests/Feature/Mcp/LazyLoadingTest::test_tools_list_has_only_the_direct_tools`、`::test_tools_list_json_is_at_most_40_percent_of_the_full_list`、`::test_tools_list_stays_under_the_absolute_byte_limit` | 合格 |
| G4 | MCP | 登録された全ツールが、直接公開か遅延ロードのどちらかに入っている | `LazyLoadingTest::test_every_registered_tool_is_listed_directly_or_deferred` | 合格 |
| G5 | MCP | 全ツールにアノテーションがあり、破壊的なものだけが印を持つ | `LazyLoadingTest::test_every_tool_has_annotations_and_the_destructive_ones_are_marked` | 合格 |
| G6 | 権限 | 許可されていないスコープ・Featureのツールは、検索にも出ず、`execute_tools` でも実行できない | `LazyLoadingTest::test_search_tools_does_not_return_tools_outside_granted_scopes`、`::test_execute_tools_rejects_tools_outside_granted_scopes_without_calling_backend`、`::test_search_tools_does_not_return_tools_outside_the_backend_feature` | 合格 |
| G7 | MCP | `request_leave`・`cancel_leave_request` が契約フィクスチャのルート表に載り、宣言(Feature・権限)と整合する | `ToolRouteRequirementsTest::test_every_registered_tool_is_in_the_route_table`、`::test_every_route_in_the_table_exists_in_the_contract_fixture`、`::test_declared_permissions_are_the_union_of_the_routes_permission_heads` | 合格 |
| G8 | API | 契約フィクスチャ(`tool_route_requirements.json`)が、backendの実際のルートと一致する | `backend/tests/Feature/McpContract/McpContractTest::test_tool_route_requirements` | 合格 |

### 8. スコープの表示名(4か所の一致)

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| H1 | データ | `leave:self:create` の表示名が、4か所(backend・MCP設定・フロント・統一表)とも「自分の休暇(有給・特別休暇・代休・振替休日)を申請・取消する」で一字一句同じ | `backend/tests/Unit/Integration/McpScopeCatalogMatchesTest`(全6メソッド) | 合格 |
| H2 | データ | MCP側の設定に、合意した表示名で入っている | `mcp/tests/Unit/McpScopeConfigTest::test_the_punch_leave_and_approval_scopes_have_the_agreed_labels` | 合格 |
| H3 | 画面 | 連携の画面(許可範囲の選択・同意画面)が、新しい表示名で表示される | `frontend/src/pages/integrations/integrationScopes.test.ts`(表示名・書き込みスコープ扱い)。画面を開いての確認は未実施 | 未確認(画面) |
| H4 | API | 同意画面用のスコープの説明が、新しい表示名で返る | `backend/tests/Feature/Integration/McpNewScopesVerificationTest::test_the_labels_are_described_for_the_consent_screen` | 合格 |
| H5 | 権限 | `leave:self:create` は書き込み系スコープとして扱われる | `integrationScopes.test.ts`(isWriteScope)、`McpNewScopesVerificationTest::test_the_punch_correction_and_the_decision_scopes_are_write_scopes_and_the_read_scope_is_not`(休暇のスコープは対象外) | 合格 |

### 9. 通しの確認

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| I1 | MCP | 実backendとMCPをつないだ自動シナリオテスト(申請→`get_my_leave_requests` に出る→取消)がある | `mcp/tests/Scenario/` に休暇のシナリオテストが無い(実機で手動確認したのみ) | 不合格 |
| I2 | MCP | 実機で、申請→一覧に出る→取消ができる(有給・特別休暇) | 実機確認(2026-12-24) | 合格 |
| I3 | MCP | 実機で、代休・振替休日の申請が成功する | 実機確認は会社設定・制約で到達せず | 未確認 |
| I4 | 権限 | 承認必須の会社の承認の流れ(`/workflow` 経由で submitted→承認者が承認)がつながる | 実機確認(submittedまで)。承認は別の変更セット `20261224-mcp-approvals` | 合格(submittedまで) |

### 10. 文書

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| J1 | 文書 | `docs/25-usecases-integrations-mcp.md` に、`request_leave`・`cancel_leave_request`の仕様(経路・項目・Feature・取消)とスコープ表示名が書かれている | 該当節を確認(「休暇の申請・取消」節、スコープ表) | 合格 |
| J2 | 文書 | `docs/09-usecases-paid-leave.md` に、MCPからの申請の経路(直接→承認必須なら`/workflow`・`error_code`)・重複と締め後の拒否が書かれている | 該当節を確認 | 合格 |
| J3 | 文書 | `mcp/README.md` に、2ツールの説明と遅延ロードの方針が書かれている | 該当節を確認 | 合格 |
| J4 | 文書 | `integrationScopes.ts` の表示名が更新されている | `integrationScopes.ts:29` を確認 | 合格 |
| J5 | 文書 | `docs/16-database-schema.md`・`docs/17-events.md` に、この変更に関わる記述(error_codeなど)を足す必要が無いことを確認する | 未確認(要否の確認をしていない) | 未確認 |

## 依頼にない追加

ご依頼は「MCPで休暇を申請・取消できるように」でした。次は、その実現のために私が足したもの・影響が及ぶものです。いずれもユーザー承認はまだです。

| 項目 | なぜ入れたか | なくした場合の影響 | ユーザー承認 |
|---|---|---|---|
| X1 休暇ツールの公開方針(遅延ロード・注釈なし) | ツール一覧(tools/list)の件数・バイト数の上限テストを守るため。破壊的注釈を付けると直接公開になり上限を超える | 注釈を付けて直接公開にすると上限テストが落ちる。取消はAIが確認なしに呼ぶ余地が増える(説明文の注意書きで補っている) | 未承認 |
| X2 スコープ表示名の変更(`leave:self:create`) | 限定トークンのスコープが特別休暇・代休・振替休日・取消まで及ぶため、同意画面の表示を実態に合わせる | 表示が「有給の申請」のままだと、利用者が許可する範囲を誤解する。4か所の一致テストも落ちる | 未承認 |
| X3 backendの`leave:self:create`をルート約13本へ追加 | 限定トークンはデフォルト拒否のため、追加しないと特別・代休・振替・有給取消が403になる | MCPから特別休暇・代休・振替休日・取消が使えない | 未承認 |
| X4 `approval_required` の`error_code`をbackendに新設 | 承認必須の拒否をMCPが文言でなく専用コードで判別するため(判定をbackendに置く原則) | MCPがメッセージ文言に依存し、文言変更で壊れる | 未承認 |
| X5 振替休日の同日重複を判定が弱いまま公開(既知の制限) | 振替の重複拒否は週40時間超の判定のみで、同日の二重申請を直接止めるテストが無い。MCPでは再試行で二重になる恐れがある | 修正せず公開すると、振替の二重申請がbackendで止まらない可能性がある | 未承認 |
| X6 既存ツールの説明の圧縮(打刻4種・下書き反映・日次勤怠削除・月次申請) | ツール一覧のバイト上限に収めるため、既存の説明文を短くした | 圧縮しないと上限を超える。説明が短くなったことでAIへの注意書きが減る恐れがある | 未承認 |
| X7 契約フィクスチャ(`tool_route_requirements.json`)の再生成 | ルート要件の宣言とbackendの実ルートを突き合わせる仕組みのため | MCPとbackendの整合を検出するテストが通らない | 未承認 |
| X8 休暇ツールの`requiredFeatures`を宣言せず、実行時に判定 | 宣言すると`workflow.requests`が無い会社で有給も見えなくなるため(既存の`get_my_leave_requests`と同じ流儀) | 振替休日のFeatureが無い会社で有給も使えなくなる | 未承認 |

## 決めてほしいこと

1. `leave_type` の扱い(仕様と実装が違う)
   - 仕様(決定2)の表では `leave_type` は有給・特別休暇・代休とも「任意(○)」だが、実装では3種別で必須にしている(無いと検証エラー。B2・B8・B12)。
   - 選択肢: (a) 実装に合わせ、仕様の表を「必須(●)」に直す。 (b) 仕様に合わせ、未指定なら全日(`full`)として扱う。
   - 推奨: (a)。AIが半休と全日を取り違えないよう、明示させるほうが安全です。
2. 「未確認」の条件の扱い
   - 種別×項目の検証(B1・B4・B5・B7〜B10・B12・B14〜B16・B20・B21・B26・B27・B29)に、実装済みでもテストが無いものがあります。
   - 選択肢: (a) 受け入れの前に、`RT::invalidCombinations` の行を足して合格にする。 (b) 未確認のまま受け入れる。
   - 推奨: (a)。数行のデータ追加で済みます。
3. 自動シナリオテスト(I1)
   - 元の受け入れ条件にある「実backend+MCPのシナリオテスト」が未作成です(実機の手動確認のみ)。
   - 選択肢: (a) 今回の変更に含めて作る。 (b) 実機確認で代替し、別の変更セットに分ける。
   - 推奨: (a)。再発防止になります。
4. 重複・締め後の拒否(F5・F6・F9)
   - 代休の同日重複、振替休日の同日重複(判定が弱い)、代休・振替の締め後の拒否は、テストで確認できていません。
   - 選択肢: (a) 先にbackendのテストで確かめ、足りなければ直す(決定7の前提どおり)。 (b) 既知の制限として受け入れる。
   - 推奨: (a)。MCPの再試行で二重申請になる恐れがあるためです。
5. 代休・振替休日の実機確認(A3・A4・E10・E11・I3)
   - 実機では会社設定・制約で到達できませんでした。
   - 選択肢: (a) 設定を整えて実機で確認する。 (b) MCPのテストだけで受け入れる。
   - 推奨: (a)。
