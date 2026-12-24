# MCPで休暇(有給・特別休暇・代休・振替休日)を申請・取消する

ステータス: ユーザー確認待ち

## 変更要望(原文)
「Museに有給申請を依頼したらできませんでした。申請はできませんか?」→(確認の回答)MCPの範囲に「有給休暇の申請」「特別休暇・代休・振替休日の申請」を選択(2026-12-24)。

## 現状(調査 2026-12-24)
- backendに申請APIがある: 有給`POST /paid-leave/requests`(承認不要設定のみ)・`/workflow`(承認者必須)、特別休暇`/special-leave/requests`(+`/workflow`)、代休`/compensatory-leave/requests`(+`/workflow`。応答に`warnings`)、振替休日`/shift-swap/requests`(+`/workflow`)、取消`POST /{kind}/requests/{id}/cancel`(承認必須の承認済みは`/cancellation-requests`)。
- ability(スコープ)は有給にだけ`leave:self:create`が付き、特別・代休・振替には無い(限定トークンはデフォルト拒否で403)。
- MCPに休暇の書き込みツールは無い(`20261221-my-overview-and-leave-coverage`で対象外とした)。承認者候補は`list_approver_candidates`。承認必須の判定は`system_settings`(MCPから取るAPIは無い)。
- 冪等キーは無い(request_idはサーバー採番)。

## 決定
| # | 論点 | 決定 | 理由 |
|---|---|---|---|
| 1 | ツール | 新ツール `request_leave`(1つ。`kind`=paid/special/compensatory/shift_swap)と `cancel_leave_request`(`kind`・`request_id`・`reason`)。`get_my_leave_requests`と同じく`kind`で種別を選ぶ(ツール数を増やさない。tools/listの上限テストのため) | 既存の流儀 |
| 2 | 入力 | `dates`(Y-m-d配列。複数日は全日のみ)または`target_date`(代休・振替)、`leave_type`(full/am_half/pm_half/hourly)、`hours`(時間休のみ)、`special_leave_type_id`(特別休暇)、`substitute_date`(振替)、`approver_user_id`(任意)、`reason`。種別ごとの必須・不正な組み合わせはMCPで検証エラー(backendは呼ばない)。日数・残数の計算・可否の判定はbackend(原則11) | 原則11 |
| 3 | 承認要否の経路 | **`/workflow`(承認者必須)を既定**とする。`approver_user_id`が無く承認不要の設定の会社では、backendの直接申請を使う…ではなく、**MCPは常に`approver_user_id`の有無で経路を選ぶ**: 指定あり→`/workflow`、指定なし→直接申請(承認必須の会社ならbackendが422「承認者を指定してください」を返し、そのまま利用者に伝える。MCPは設定値を取りに行かない) | 判定をbackendに置く(原則9) |
| 4 | 警告 | 代休の`warnings`は結果に含めて返す(AIが利用者に伝える)。エラーにしない | 既存仕様 |
| 5 | スコープ | `leave:self:create`を4種別に共通で使う(新スコープは作らない。取消も同じ)。backendの特別休暇・代休・振替の申請・取消ルートに`ability:leave:self:create`を追加。許可の表示名「自分の有給・特別休暇を申請する」を「自分の休暇(有給・特別休暇・代休・振替休日)を申請・取消する」に直す(4か所のカタログと画面) | 限定トークンのデフォルト拒否を避ける |
| 6 | 取消 | `cancel_leave_request`を含める(`IsDestructive`)。承認必須の承認済みは直接取消できないため、backendが返すメッセージ(取消申請が必要)をそのまま返す。**取消申請(`/cancellation-requests`)のMCP化は今回含めない** | 範囲を絞る |
| 7 | 重複 | 同じ日の重複申請の拒否はbackend(種別ごとに異なる=有給の重複拒否は未確認)。**実装前に有給の重複・締め後の申請拒否をbackendのテストで確認し、無ければ別の変更セットで直す**(MCP化の前提) | 調査で不明 |
| 8 | 冪等 | 同じ申請を繰り返さないよう、MCPのツール説明で「申請前に`get_my_leave_requests`で確認」と案内する。サーバー側の冪等キーは作らない(重複はbackendの拒否で止まる) | 範囲 |
| 9 | features | `paid_leave.requests`(有給・特別・代休)、`workflow.requests`(振替)が無い会社は案内を返す(読み取りと同じ) | 既存の流儀 |

## 対象外
取消申請(`/cancellation-requests`)、承認(=`20261224-mcp-approvals`)、時間単位の所定時間の取得API、直接申請の承認要否の取得。

## ドキュメントへの影響
docs/25(ツール一覧・スコープ表の説明)・09(UC-P003に経路)・mcp/README・`integrationScopes.ts`の表示名。

## 受け入れ条件
- [ ] 4種別の申請・取消がMCPからでき、承認者指定あり/なし・承認必須会社のエラー・代休の警告・features無しの案内が動く。
- [ ] 限定トークン(`leave:self:create`のみ)で403にならない(backendのability追加)。スコープ4か所一致・ToolRouteRequirements・LazyLoadingの上限が通る。
- [ ] 実backend+MCPのシナリオテスト(申請→`get_my_leave_requests`に出る→取消)。
