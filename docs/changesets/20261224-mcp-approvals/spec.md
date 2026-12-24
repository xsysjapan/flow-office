# MCPで承認待ちの確認・承認・差戻し・却下をする

ステータス: ユーザー確認待ち

## 変更要望(原文)
「承認もできるようにしてください」(2026-12-24。休暇申請のMCP化の検討中)

## 現状(調査 2026-12-24)
- backend: 承認待ち一覧`GET /workflow-requests/to-approve`(`approval.execute`)、詳細`GET /workflow-requests/{id}`、承認`POST .../approve`、差戻し`.../return`(comment必須)、却下`.../reject`(reason必須)、一括承認`bulk-approve`(最大100)。承認者本人のみ(指定された承認者。代理承認は無い)。2回目の承認は422(冪等でない)。承認は同期Reactorで業務(休暇付与消化・月次確定・経費・MCP連携の信頼化等)へ連鎖し、**承認の取消は無い**(原則13)。
- 承認系ルートに`ability:`が無く、限定トークンは403(デフォルト拒否)。MCPに承認系ツール・スコープは無い(`list_approver_candidates`と`get_my_overview`の件数のみ)。
- `AccessControlCatalog`の`approval.execute`(global/approval_task)が必要。

## 決定
| # | 論点 | 決定 | 理由 |
|---|---|---|---|
| 1 | ツール | `list_pending_approvals`(承認待ち一覧。種別・申請者・対象日・概要)、`get_approval_request`(詳細)、`approve_request`、`return_request`(comment必須)、`reject_request`(reason必須)。**一括承認はMCPに出さない** | 誤操作の拡大を避ける |
| 2 | スコープ | 新スコープ2つ: `approvals:self:read`(「自分が承認者の申請を閲覧する」)、`approvals:self:decide`(「自分が承認者の申請を承認・差戻し・却下する」)。決裁は書き込みスコープとして警告表示(連携の許可画面で「承認は取り消せません」と説明)。4か所(mcp config・IntegrationScopeType・McpLinkScopePolicy(要権限`approval.execute`・要Feature`workflow.requests`)・integrationScopes.ts)に登録 | 読み取りと決裁を分ける |
| 3 | backend | 承認系5ルートに`ability:approvals:self:read`/`approvals:self:decide`を追加。判定(承認者本人・自己承認の規則=`20261205-self-approval-requires-permission`・状態)はbackendの既存Handlerのまま。MCPは判定しない(原則11) | 原則9・11 |
| 4 | 取消不可(原則13) | 承認は取消せず、戻すのは差戻し・却下。ツール説明に「承認は取り消せません。内容を利用者に確認してから実行してください」と明記し、`approve_request`は`IsDestructive`(MCPクライアントが確認を出す)。サーバー側の確認ステップ(確認トークン等)は作らない(原則11「AI経由も即時反映してよい」に合わせる) | 原則11・13 |
| 5 | 入力元の記録 | 承認・差戻し・却下のイベントに入力元(`integration_id`・`source`)を記録する(既存のイベントメタ`OperationContextMeta`で足りるか確認。足りなければ項目追加)。MCP監査ログに実ツール名 | 原則11 |
| 6 | 冪等・競合 | 2回目の承認はbackendが422。MCPはメッセージをそのまま返す。再実行前に`get_approval_request`で状態を確認するよう説明に書く | 既存仕様 |
| 7 | 副作用の表示 | `approve_request`の応答にbackendが返す結果(状態・次の承認者等)をそのまま返す。連鎖(休暇付与消化等)の結果は返さない(必要なら`get_my_overview`・各種照会) | 範囲 |
| 8 | features | `workflow.requests`が無い会社は案内を返す。`approval.execute`が無い利用者は`list_pending_approvals`を登録しない(`requiredPermissions`) | 既存の流儀 |

## 対象外
一括承認、代理承認、承認の取消(存在しない)、承認ルートの設定、管理者による代理決裁。

## ドキュメントへの影響
docs/25(スコープ表・ツール一覧)・10(UC-W003〜W004にMCP経路)・mcp/README・`integrationScopes.ts`・連携の許可の説明文。

## 受け入れ条件
- [ ] 承認者本人が、一覧→詳細→承認/差戻し/却下をMCPで行え、承認者でない申請は拒否される。承認後の連鎖(休暇の付与消化等)が画面と同じ結果になる(実backend+MCPのシナリオテスト)。
- [ ] 限定トークン(`approvals:self:decide`のみ)で403にならない。スコープ4か所一致・ToolRouteRequirements・LazyLoadingの上限が通る。
- [ ] 連携の許可画面で、決裁スコープに「承認は取り消せません」の警告が出る(実画面で確認)。
