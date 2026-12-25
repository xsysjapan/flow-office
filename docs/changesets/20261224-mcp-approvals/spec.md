# MCPで承認待ちの確認・承認・差戻し・却下をする

ステータス: 完了

受け入れ条件: [acceptance.md](./acceptance.md)

## 変更要望(原文)
「承認もできるようにしてください」(2026-12-24。休暇申請のMCP化の検討中)

## 現状(調査 2026-12-24)
- backend: 承認待ち一覧`GET /workflow-requests/to-approve`(`approval.execute`)、詳細`GET /workflow-requests/{id}`、承認`POST .../approve`、差戻し`.../return`(comment必須)、却下`.../reject`(reason必須)、一括承認`bulk-approve`(最大100)。承認者本人のみ(指定された承認者。代理承認は無い)。2回目の承認は422(冪等でない)。承認は同期Reactorで業務(休暇付与消化・月次確定・経費・MCP連携の信頼化等)へ連鎖し、**承認の取消は無い**(原則13)。
- 承認系ルートに`ability:`が無く、限定トークンは403(デフォルト拒否)。MCPに承認系ツール・スコープは無い(`list_approver_candidates`と`get_my_overview`の件数のみ)。
- `AccessControlCatalog`の`approval.execute`(global/approval_task)が必要。

## 方針の改定(ユーザー確認 2026-12-24)
docs/25は「個人連携では勤怠承認・月次締めを禁止。承認者権限は個人連携に拡張しない」としていた。ユーザーの回答「既存の方針を変更してください。出来ない操作はバックエンド側でチェックしてください」により、**承認者本人の個人連携でも承認・差戻し・却下を許可する**(連携ごとのスコープ許可が明示的な委任)。できない操作の判定は全てbackend(承認者本人・状態・自己承認・対象別の規則)。docs/25の該当節を書き換える。

## 決定
| # | 論点 | 決定 | 理由 |
|---|---|---|---|
| 1 | ツール | `list_pending_approvals`(`status`既定=submitted・`year_month`・`per_page`既定20(最大100)・ページ情報を返す)、`get_approval_request`(詳細)、`approve_request`、`return_request`(comment必須)、`reject_request`(reason必須)。一括承認は出さない。`reject`は業務と連携した申請(休暇・勤怠等)ではbackendが422にする(ツール説明に「却下できない申請は差戻しを使う」) | 既存仕様 |
| 2 | スコープ | 新スコープ2つ: `approvals:self:read`(「自分が承認者の申請を閲覧する」)、`approvals:self:decide`(「自分が承認者の申請を承認・差戻し・却下する」)。決裁は書き込みスコープとして警告表示(連携の許可画面で「承認は取り消せません」と説明)。全登録箇所(mcp/config・IntegrationScopeType・McpLinkScopePolicyの4表(要権限`approval.execute`・要Feature`workflow.requests`)・integrationScopes.ts(+test)・types.ts・McpScopeCatalogMatchesTest・McpLinkScopePolicyCoverageTest)。**未検証クライアント(DCR)は参照系スコープしか選べない既存規則**のため、決裁スコープは検証済み・認定済みクライアントのみ。許可画面の警告「承認は取り消せません」は、スコープ一覧UIに項目別の注意書きの枠があるか確認し、無ければ追加 | 読み取りと決裁を分ける |
| 3 | backend | 承認系ルートに`ability`を追加し、**`GET /workflow-requests/{id}`(show)は、`subject_type`無しの申請を誰にでも返す現状を、限定トークンでは「本人が申請者・承認者・共有先のとき」に絞る**(MCPからの経路で他人の申請を読めないように。Web・フルアクセスは従来どおり)。判定(承認者本人・状態・自己承認=`20261205-self-approval-requires-permission`)は既存Handler。**AIが別のAIクライアントを信頼化する経路(`subject_type=mcp_client`の承認)は、限定トークン(連携)では`ApproveWorkflowRequest`が拒否する**(ユーザーの「出来ない操作はbackendでチェック」の方針。月次勤怠の申請(`subject_type=attendance_month`)も、承認者本人の連携から`approve_request`で承認できる。月次の確定そのものの判定は従来どおりbackend。連携から拒否するのは`mcp_client`の承認のみ)。`list_pending_approvals`・`get_approval_request`は`requiredPermissions=[approval.execute]` | 原則9・11・レビュー |
| 4 | 取消不可(原則13)・歯止め | ユーザー確認済み: ツールの注意書き+注釈。`approve_request`のみ`IsDestructive`(直接公開。クライアントの確認表示)、`return`・`reject`は注釈なしで遅延ロード(ツール一覧の上限5500B・直接公開40%以下を守る。ユーザー確認 2026-12-24)。ツール説明に「承認は取り消せません。内容を利用者に確認してから実行する」。サーバー側の確認ステップは作らない(原則11)。一括承認は出さないが、`approve_request`の連続呼び出しは止めない(既知の限界) | 原則11・13 |
| 5 | 入力元の記録 | 全イベントのメタに`operation_route`・`integration_client_type`が自動で入る(`OperationContextStoredEventRepository`)ため、承認・差戻し・却下は監査ログでMCP経由と分かる。`integration_id`はメタに無いが、クライアントの特定は`integration_client_type`と監査ログ(mcp_audit_logs)で足りる | 実装確認済み(レビュー) |
| 6 | 冪等・競合 | 2回目の承認はbackendが422。MCPはメッセージをそのまま返す。再実行前に`get_approval_request`で状態を確認するよう説明に書く | 既存仕様 |
| 7 | 副作用の表示 | `approve_request`の応答にbackendが返す結果(状態・次の承認者等)をそのまま返す。連鎖(休暇付与消化等)の結果は返さない(必要なら`get_my_overview`・各種照会) | 範囲 |
| 8 | features | `workflow.requests`が無い会社は案内を返す。`approval.execute`が無い利用者は`list_pending_approvals`を登録しない(`requiredPermissions`) | 既存の流儀 |

## 対象外
一括承認、代理承認、承認の取消(存在しない)、承認ルートの設定、管理者による代理決裁。

## ドキュメントへの影響
docs/25(**「個人連携で禁止」節の改定**・スコープ表・ツール一覧)・10(UC-W003〜W004にMCP経路)・mcp/README・`integrationScopes.ts`・連携の許可の説明文。

## 受け入れ条件
- [ ] 承認者本人が、一覧→詳細→承認/差戻し/却下をMCPで行え、承認者でない申請は拒否される。承認後の連鎖(休暇の付与消化等)が画面と同じ結果になる(実backend+MCPのシナリオテスト)。
- [ ] 限定トークン(`approvals:self:decide`のみ)で403にならない。スコープ4か所一致・ToolRouteRequirements・LazyLoadingの上限が通る。
- [ ] 連携の許可画面で、決裁スコープに「承認は取り消せません」の警告が出る(実画面で確認)。
