# 受け入れ条件: MCPで承認待ちの確認・承認・差戻し・却下をする

AIアプリ(MCP)から、承認者本人が承認待ちの申請を確認し、承認・差戻し・却下できるようにする変更です。承認は取り消せないため、できない操作の判定はすべてbackendで行います。
仕様の決定は [spec.md](./spec.md)。このファイルは、決定を「合格・不合格を判断できる条件」に分解して全件並べたものです。

結果の凡例: 合格=自動テストの通過または2026-12-24の実機確認で確かめ済み / 未確認=根拠がまだ無い / 不合格=確認したが満たしていない。
テスト略称: BE=`backend/tests/`、MCP=`mcp/tests/`、FE=`frontend/src/pages/integrations/`。実機=2026-12-24の実backend+MCPでの確認(テスト実績: backend 3264・mcp 447・frontend 2264 通過)。

## 受け入れ条件

| ID | 区分 | 条件 | 検証方法 | 結果 |
|---|---|---|---|---|
| A1 | MCP | `list_pending_approvals`は、自分が承認者の申請を一覧し、ページ情報を返す | MCP `Feature/Mcp/ApprovalToolsTest::test_list_returns_the_pending_requests_with_page_information` | 合格 |
| A2 | MCP | `list_pending_approvals`の`status`の既定は`submitted`である | 同 `test_list_passes_the_status_year_month_and_page_when_given`(指定なしの既定も確認) | 合格 |
| A3 | MCP | `list_pending_approvals`は`status`・`year_month`・`per_page`・`page`を指定でき、backendへ渡す | 同 `test_list_passes_the_status_year_month_and_page_when_given` | 合格 |
| A4 | エラー | `list_pending_approvals`の`per_page`が範囲外(0以下・101以上)のとき、backendを呼ばずに入力エラーにする | 同 `test_list_rejects_out_of_range_input_before_calling_backend` | 合格 |
| A5 | MCP | `get_approval_request`は、指定した申請の詳細を返す | 同 `test_get_fetches_the_request_detail` | 合格 |
| A6 | MCP | `approve_request`は、承認者本人が呼ぶと本文なしで承認を実行する | 同 `test_approve_is_direct_destructive_and_posts_without_a_body`・`DecideApprovalRequestTest::test_approve_posts_to_the_approve_route_with_an_empty_body`・実機 | 合格 |
| A7 | データ | 承認すると、承認後の連鎖(休暇の付与消化等)が画面から承認したときと同じ結果になる(実機: 有給残10日→9日) | 実機(実backend+MCP) | 合格 |
| A8 | MCP | `return_request`は、`comment`を付けて差戻しを実行する | 同 `test_return_requires_a_comment_and_posts_it`・`DecideApprovalRequestTest::test_return_and_reject_post_their_comment_or_reason` | 合格 |
| A9 | エラー | `return_request`は、`comment`が無いと拒否される | 同 `test_return_requires_a_comment_and_posts_it`・実機 | 合格 |
| A10 | MCP | `reject_request`は、`reason`を付けて却下を実行する | 同 `test_reject_requires_a_reason_and_posts_it`・`DecideApprovalRequestTest::test_return_and_reject_post_their_comment_or_reason` | 合格 |
| A11 | エラー | `reject_request`は、`reason`が無いと拒否される | 同 `test_reject_requires_a_reason_and_posts_it` | 合格 |
| A12 | エラー | 休暇など業務と連携した申請の`reject_request`は422になり、「差戻しを使う」案内が出る | 同 `test_rejecting_a_business_linked_request_is_refused_with_the_guidance_to_return_it`・実機(休暇に422) | 合格 |
| A13 | エラー | 既に承認済みの申請を2回目に承認すると422になり、backendのメッセージをそのまま返す | 同 `test_a_second_approval_is_refused_with_the_backend_message`・実機(2回目422) | 合格 |
| A14 | エラー | 提出済み以外の状態の申請は、承認・差戻し・却下できない(backendが拒否する) | 実機(承認済みへの再承認が422)。差戻し・却下の状態違いは個別に未確認 | 未確認 |
| A15 | 権限 | 指定された承認者でない人は、承認できない(422) | 実機(指定承認者でない人の承認が422)・MCP `test_a_refusal_for_a_non_approver_is_explained_as_a_permission_matter`・`DecideApprovalRequestTest::test_a_403_becomes_guidance_that_only_the_approver_can_decide` | 合格 |
| A16 | 権限 | 自己承認(申請者本人が承認者)の可否は、既存の判定(20261205-self-approval-requires-permission)のままである | 本変更では検証していない(既存Handlerの規則) | 未確認 |
| A17 | エラー | 承認・差戻し・却下の拒否のメッセージは、MCPがそのまま利用者へ返す | MCP `DecideApprovalRequestTest::test_a_422_is_rethrown_with_the_backend_message` | 合格 |
| A18 | MCP | 一括承認(`bulk-approve`)のツールは存在しない | `ToolRouteRequirementsTest::test_every_registered_tool_is_in_the_route_table`(登録5ツールのみ)・MCP/README | 合格 |
| A19 | 権限 | スコープ`approvals:self:read`(自分が承認者の申請を閲覧する)が追加され、読み取り扱いである | BE `Feature/Integration/McpNewScopesVerificationTest::test_the_three_new_scopes_are_in_the_catalog`・`test_the_punch_correction_and_the_decision_scopes_are_write_scopes_and_the_read_scope_is_not`・FE `integrationScopes.test.ts` | 合格 |
| A20 | 権限 | スコープ`approvals:self:decide`(自分が承認者の申請を承認・差戻し・却下する)が追加され、書き込み扱いである | 同上 | 合格 |
| A21 | 権限 | 2つのスコープの表示名は、決めた文言で許可画面に出る | BE `McpNewScopesVerificationTest::test_the_labels_are_described_for_the_consent_screen`・FE `integrationScopes.test.ts`(registers the punch-correct and approval scopes with the agreed labels) | 合格 |
| A22 | 権限 | スコープの登録箇所(mcp/config・IntegrationScopeType・McpLinkScopePolicy・integrationScopes.ts・types.ts)が一致している | BE `Unit/Integration/McpScopeCatalogMatchesTest`・MCP `Unit/McpScopeConfigTest`・`ToolScopeCoverageTest::test_required_scopes_cover_the_backend_abilities_each_tool_calls` | 合格 |
| A23 | 権限 | `approvals:self:decide`だけの限定トークンで、承認が403にならない | MCP `ApprovalToolsTest::test_a_token_with_only_the_decide_scope_is_not_refused_with_403_on_approve`・BE `ApprovalAbilityTest::test_approve_return_and_reject_need_the_approvals_decide_ability`・実機 | 合格 |
| A24 | 権限 | `approvals:self:read`だけの限定トークンでは、一覧・詳細は使えるが、承認・差戻し・却下は403になる | BE `ApprovalAbilityTest::test_approve_return_and_reject_need_the_approvals_decide_ability`・MCP `test_a_token_with_only_the_read_scope_can_list_but_not_decide`・実機(readのみでapproveは見えない) | 合格 |
| A25 | 権限 | `approvals:self:read`の無いトークンは、承認待ち一覧(`to-approve`)を403で拒否される | BE `ApprovalAbilityTest::test_to_approve_list_needs_the_approvals_read_ability` | 合格 |
| A26 | 権限 | 承認系・休暇の書き込み系のルートに`ability`が宣言されている(限定トークンのデフォルト拒否) | BE `ApprovalAbilityTest::test_the_ability_middleware_is_declared_on_the_approval_and_leave_routes`・`McpContract/McpContractTest` | 合格 |
| A27 | 権限 | 権限`approval.execute`が無い利用者には、承認系ツールが登録されず、呼び出してもbackendを呼ばない | MCP `ApprovalToolsTest::test_a_user_without_the_approval_permission_gets_no_approval_tool_and_no_call`・`ToolRouteRequirementsTest::test_declared_permissions_are_the_union_of_the_routes_permission_heads` | 合格 |
| A28 | 権限 | Feature`workflow.requests`が無い会社には、承認系ツールが出ない | MCP `ApprovalToolsTest::test_a_company_without_the_workflow_feature_shows_no_approval_tool`・`ToolRouteRequirementsTest::test_declared_features_are_the_union_of_the_routes_features` | 合格 |
| A29 | 権限 | 承認者でない申請の詳細は、限定トークンでは見られない(403) | BE `ApprovalAbilityTest::test_show_for_a_limited_token_is_allowed_only_for_the_applicant_and_the_approver`・`Unit/Workflow/WorkflowRequestViewPolicyTest::test_authorize_view_throws_403_for_a_limited_token_stranger`・実機(限定トークンで他人の申請の詳細は403) | 合格 |
| A30 | 権限 | 限定トークンでも、申請者本人・承認者本人は申請の詳細を見られる | BE `ApprovalAbilityTest::test_show_for_a_limited_token_is_allowed_only_for_the_applicant_and_the_approver`・`WorkflowRequestViewPolicyTest::test_a_request_without_a_subject_is_visible_only_to_the_applicant_and_approver_for_a_limited_token` | 合格 |
| A31 | 権限 | 共有先の人は、限定トークンでも申請の詳細を見られる(`subject_type`ありの申請) | BE `WorkflowRequestViewPolicyTest::test_a_request_with_a_subject_is_visible_to_a_stranger_only_when_shared` | 合格 |
| A32 | 権限 | Web(フルアクセス)からの申請の詳細の閲覧は、従来どおり変わらない | BE `ApprovalAbilityTest::test_show_for_the_web_session_still_returns_any_request_without_a_subject`・`WorkflowRequestViewPolicyTest::test_a_request_without_a_subject_is_visible_to_anyone_with_full_access` | 合格 |
| A33 | 権限 | MCPクライアントの認定の依頼(`subject_type=mcp_client`)は、連携(限定トークン)から承認・差戻し・却下すると422になり、状態は変わらない | BE `McpClientTrustRequestTest::test_an_integration_token_cannot_approve_return_or_reject_a_certification_request`・実機(連携から422) | 合格 |
| A34 | 権限 | MCPクライアントの認定の依頼は、Web(画面)からは従来どおり承認できる | BE `McpClientTrustRequestTest::test_the_certification_request_can_still_be_approved_from_the_web`・実機(Webは200) | 合格 |
| A35 | 権限 | 月次勤怠(`subject_type=attendance_month`)の申請は、承認者本人の連携からも承認できる | 実機(月次勤怠申請も連携から承認できた)。自動テストは未作成 | 合格(実機のみ) |
| A36 | 権限 | 未検証クライアント(DCR)は、決裁スコープ`approvals:self:decide`を選べない | BE `McpNewScopesVerificationTest::test_an_unverified_client_cannot_select_the_decision_or_punch_correction_scope`・FE `IntegrationScopeDialog.test.tsx`(disables the decide scope for an unverified client...)・実機 | 合格 |
| A37 | 権限 | 未検証クライアントでも、参照スコープ`approvals:self:read`は選べる | BE `McpNewScopesVerificationTest::test_an_unverified_client_can_select_the_read_scope_for_approvals`・FE 同上 | 合格 |
| A38 | 権限 | 検証済みクライアントで`approval.execute`を持つ人は、決裁スコープを選べる | BE `McpNewScopesVerificationTest::test_a_verified_client_with_the_approval_permission_can_select_the_decision_scope` | 合格 |
| A39 | 権限 | `approval.execute`を持たない人は、決裁スコープを選べない | BE `McpNewScopesVerificationTest::test_the_decision_scope_is_refused_for_a_user_without_the_approval_permission` | 合格 |
| A40 | 権限 | 個人トークンの発行で、権限の無いスコープ(承認権限の無い人の`approvals:self:*`)を指定すると拒否される | BE `Feature/Integration/PersonalIntegrationAccessTest::test_an_employee_without_approval_permission_cannot_issue_a_token_with_the_approval_scope`・`test_an_out_of_permission_scope_is_rejected_even_when_mixed_with_allowed_scopes`・実機(修正前は発行できた不具合を修正) | 合格 |
| A41 | 権限 | 承認者は、個人トークンに承認スコープを付けて発行できる | BE `PersonalIntegrationAccessTest::test_an_approver_can_issue_a_token_with_the_approval_scope` | 合格 |
| A42 | 権限 | 個人トークンのスコープを、権限の無いスコープへ広げる変更は拒否され、承認者が承認スコープへ広げる変更は通る | BE `PersonalIntegrationAccessTest::test_widening_the_scopes_to_an_out_of_permission_scope_is_rejected`・`test_widening_the_scopes_to_the_approval_scope_is_allowed_for_an_approver` | 合格 |
| A43 | 権限 | 個人トークンのスコープを減らす変更は、常に許可される | BE `PersonalIntegrationAccessTest::test_narrowing_the_scopes_is_always_allowed` | 合格 |
| A44 | 権限 | 管理者であっても承認権限が無ければ、他人の個人トークンを承認スコープへ広げられない | BE `PersonalIntegrationAccessTest::test_an_admin_is_not_allowed_to_widen_a_personal_token_to_the_approval_scope` | 合格 |
| A45 | 画面 | 連携の許可画面で、決裁スコープの直下に「承認は取り消せません」の警告が出る | FE `McpLinkPage.test.tsx`(shows the irreversible-approval warning under the decide scope only)・実機 | 合格 |
| A46 | 画面 | 警告は決裁スコープの直下だけに出て、参照スコープには出ない | FE `McpLinkPage.test.tsx` 同上(1件だけ)・実機 | 合格 |
| A47 | 画面 | 連携のウィザードのスコープ選択でも、決裁スコープの直下に警告が出る | 実機(自動テストは未確認) | 合格(実機のみ) |
| A48 | 画面 | 連携の権限の変更ダイアログでも、決裁スコープの直下に警告が出る | FE `IntegrationScopeDialog.test.tsx`(shows the irreversible-approval warning under the decide scope only)・実機 | 合格 |
| A49 | 画面 | 個人トークンの発行画面で、権限の無いスコープを選んで送信するとエラー(422)が画面に出る | 画面確認(現状は選択肢から外さず、送信時に422)。表示の確認は未実施 | 未確認 |
| A50 | MCP | ツールの説明に「承認は取り消せません。内容を利用者に確認してから実行する」と書かれている | MCP `ApprovalToolsTest::test_approve_states_that_it_cannot_be_undone` | 合格 |
| A51 | MCP | `approve_request`だけが破壊的注釈(`IsDestructive`)付きで、`tools/list`に直接公開される | MCP `ApprovalToolsTest::test_approve_is_direct_destructive_and_posts_without_a_body`・`LazyLoadingTest::test_destructive_tools_are_exposed_directly_and_never_deferred`・`test_every_tool_has_annotations_and_the_destructive_ones_are_marked` | 合格 |
| A52 | MCP | `list_pending_approvals`・`get_approval_request`は読み取り専用かつ冪等で、`return_request`・`reject_request`は遅延ロード(直接公開しない)である | MCP `ApprovalToolsTest::test_the_read_tools_are_read_only_and_idempotent_and_return_and_reject_are_deferred` | 合格 |
| A53 | MCP | `tools/list`の上限(5500B以下・全ツール定義の40%以下)を守る | MCP `LazyLoadingTest::test_tools_list_json_is_at_most_40_percent_of_the_full_list`・`test_tools_list_stays_under_the_absolute_byte_limit` | 合格 |
| A54 | MCP | 付与されたスコープの無いツールは、`tools/list`・検索・実行のいずれにも出ない | MCP `LazyLoadingTest::test_tools_list_hides_direct_tools_outside_granted_scopes`・`test_search_tools_does_not_return_tools_outside_granted_scopes`・`test_execute_tools_rejects_tools_outside_granted_scopes_without_calling_backend` | 合格 |
| A55 | MCP | 全ツールが、スコープ・backendのability・feature・権限の対応表に載っている | MCP `ToolScopeCoverageTest::test_every_tool_is_listed_in_the_audit_table`・`test_no_call_has_a_null_ability`・`ToolRouteRequirementsTest::test_every_route_in_the_table_exists_in_the_contract_fixture` | 合格 |
| A56 | 監査 | 承認・差戻し・却下のMCP呼び出しが、監査ログに実際のツール名で残る | 実機(監査ログに実ツール名) | 合格 |
| A57 | 監査 | 承認のイベント(`stored_events`)のメタに`operation_route=integration`が入り、MCP経由と分かる | 実機 | 合格 |
| A58 | データ | `approve_request`の応答は、backendが返す結果(状態・次の承認者等)をそのまま返す | MCP `ApprovalToolsTest::test_approve_is_direct_destructive_and_posts_without_a_body`(応答の確認を含む) | 合格 |
| A59 | 文書 | docs/25の「個人連携で禁止」節が改定され、承認者本人の個人連携で承認できる方針とスコープ表・ツール一覧が書かれている | docs/25 UC-I002・「承認者本人の個人連携による承認」節の目視 | 合格 |
| A60 | 文書 | docs/10・mcp/README の記述が、実際の挙動(月次勤怠の申請も連携から承認できる)と一致している | docs/10 の「月次勤怠の承認は別ルートのため、MCPからは対象外」の記述が実機の結果と食い違う(docs/25 は月次を承認可と記載) | 不合格 |

## 依頼にない追加

ユーザーの依頼は「承認もできるようにしてください」です。次は、その実現のためにこちらの判断で加えたものです。

| 項目 | なぜ入れたか | なくした場合の影響 | ユーザー承認 |
|---|---|---|---|
| 連携からの`mcp_client`(AIアプリの認定の依頼)承認・差戻し・却下の拒否(A33) | ユーザーの「出来ない操作はバックエンドでチェック」を受け、AIが別のAIクライアントを信頼化する経路を塞ぐため | AIが承認者権限で別のAIクライアントを認定できる | 未承認(拒否権あり) |
| `GET /workflow-requests/{id}`の限定トークン閲覧制限(申請者・承認者・共有先のみ。A29〜A32) | MCPの経路で他人の申請を読めないようにするため(従来は`subject_type`の無い申請を誰にでも返していた) | 承認のスコープを持つ連携から、他人の申請の内容が読める | 未承認 |
| 個人トークン発行時の権限検査(A40〜A44。実機で権限外スコープを発行できた不具合の修正) | 承認権限の無い人が承認スコープ付きトークンを作れてしまったため | 権限の無い人が承認スコープ付きのトークンを持てる(承認自体はbackendが拒否する) | 未承認 |
| `list_pending_approvals`の`page`追加(A3) | 21件目以降の承認待ちを辿れるようにするため | 承認待ちが多い人は、先頭の`per_page`件しか見えない | 未承認 |
| 承認ツールの公開方針(`approve_request`のみ直接公開+破壊的注釈、`return`・`reject`は遅延ロード。A51〜A53) | 取消不可の承認でクライアントの確認表示を出しつつ、ツール一覧の上限(5500B・直接公開40%以下)を守るため | 確認表示が出ない、または一覧の上限を超える | 承認済み(2026-12-24「ユーザー確認」。spec決定4) |
| docs/25の方針改定(個人連携では承認不可→承認者本人の連携は可) | 既存の方針のままでは承認ツールを作れないため | 文書と実装が食い違う | 承認済み(「既存の方針を変更してください」) |

## 決めてほしいこと

| # | 論点 | 選択肢 | 推奨 |
|---|---|---|---|
| 1 | 月次勤怠の申請(`attendance_month`)も、承認者本人の連携から承認できる現状でよいか(実機で承認できた。docs/10は「対象外」と書いており食い違う。A60) | (a)現状のまま許可し、docs/10を直す / (b)`mcp_client`と同様に連携からの承認を拒否し、画面からのみにする | (a)。月次の確定の判定はbackendが従来どおり行い、取消不可という性質は他の承認と同じため。ただし月次確定は影響が大きいため、(b)も妥当 |
| 2 | 個人トークンの発行画面で、権限の無いスコープを選択肢から外すか(現状は選べて、送信時に422。A49) | (a)外す(許可画面と同じ見た目) / (b)現状のまま422を表示 | (a)。無駄な操作を減らせる。ただし画面の変更が増えるため、別変更セットでも可 |
| 3 | 自己承認(申請者本人が承認者)の可否を、連携でも既存どおりでよいか(A16。本変更では検証していない) | (a)既存どおり、テストだけ追加 / (b)連携からは自己承認を禁止 | (a)。既存の権限モデルに従う |
| 4 | 差戻し・却下の「状態違い」(提出済み以外)の拒否を自動テストで確認するか(A14) | (a)確認を追加 / (b)今回は承認の再実行のみ | (a)。取消不可の操作なので、拒否の網羅を優先 |
