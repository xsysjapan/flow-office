# MCPで休暇(有給・特別休暇・代休・振替休日)を申請・取消する

ステータス: 完了

受け入れ条件: [acceptance.md](./acceptance.md)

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
| 1 | ツール | 新ツール `request_leave`(1つ。`kind`=paid/special/compensatory/shift_swap)と `cancel_leave_request`(`kind`・`request_id`)。`get_my_leave_requests`と同じく`kind`で種別を選ぶ(ツール数を増やさない。tools/listの上限テストのため) | 既存の流儀 |
| 2 | 入力 | 種別×項目の表(必須=●・不可=×・任意=○)。`dates`(Y-m-d配列・複数日は全日のみ): paid●/special●/compensatory×/shift_swap×。`target_date`: paid×/special×/compensatory●/shift_swap●。`leave_type`(full/am_half/pm_half/hourly): paid●/special●/compensatory●/shift_swap×(2026-12-24 backendのFormRequestに合わせて必須に修正。AIが全日と半休を取り違えないよう明示させる)。`hours`(hourlyのみ●・min0.5): paid/special/compensatory。`special_leave_type_id`: specialのみ●。`substitute_date`: shift_swapのみ●。`approver_user_id`・`reason`: 全て○。表に反する入力はMCPで検証エラー(backendは呼ばない)。実装時にbackendのFormRequestと突合し、違えば表を直す。日数・残数・可否の判定はbackend(原則11) | 実装者の解釈差をなくす |
| 3 | 承認要否の経路 | **直接申請(`POST /{kind}/requests`)を先に呼び、承認必須の会社でbackendが「承認者の指定が必要」と拒否したら、`approver_user_id`が指定されていれば`/workflow`で申請し直す**。`approver_user_id`が無ければそのメッセージを返し、AIが`list_approver_candidates`で候補を探して再実行する。承認不要の会社で承認者を指定しても直接申請が成功する(`/workflow`は「承認が不要です」で422になるため、最初から`/workflow`は呼ばない)。拒否理由の判別は`LeaveApprovalRequirement::directRequestRejection`のメッセージではなく、backendに**専用の`error_code`(`approval_required`)を付けて返す**(MCPが文言に依存しない)。`GET /system-settings`は限定トークンで403のため使わない | 判定をbackendに置く(原則9・11)・レビュー |
| 4 | 警告 | 代休の`warnings`は結果に含めて返す(AIが利用者に伝える)。エラーにしない | 既存仕様 |
| 5 | スコープ | `leave:self:create`を4種別・取消に共通で使う(新スコープなし)。backendの`ability:leave:self:create`を、**有給の取消を含む**特別・代休・振替の`store`・`workflow`・`cancel`(約13ルート。`routes/api.php:451,487-489,511-513,531-535`)に追加。許可の表示名を「自分の休暇(有給・特別休暇・代休・振替休日)を申請・取消する」に直す(`config/mcp.php`・`McpLinkScopePolicy::LABELS`・`integrationScopes.ts`・`McpScopeCatalogMatchesTest`・`integrationScopes.test.ts`は一字一句連動)。申請後の確認(`get_my_leave_requests`)には`leave:self:read`が要るとツール説明に書く。契約フィクスチャ再生成 | 限定トークンのデフォルト拒否 |
| 6 | 取消 | `cancel_leave_request`を含める。承認必須の承認済みはbackendが直接取消を拒否するため、そのメッセージを返す(取消申請のMCP化は対象外)。**注釈は付けず(`IsDestructive`なし)遅延ロード**し、ツール説明で「取り消す前に利用者に確認する」と案内する(ツール数の上限。ユーザー確認 2026-12-24)。backendの取消ルートには理由の入力項目が無いため理由は受けない(`reason`は入力から外す) | 範囲・上限 |
| 7 | 重複・締め後(前提の調査) | **実装の最初に**、有給の重複申請・締め後の申請をbackendのテストで確認する(特別・代休・振替の重複拒否は確認済み)。拒否されない場合は、MCP化の前に別の変更セットで直す(前提条件) | 調査で不明だった点 |
| 8 | 冪等 | MCPのクライアントの再試行で二重申請にならないよう、重複はbackendの拒否で止める(決定7が前提)。ツール説明に「申請前に`get_my_leave_requests`で確認」と書く。サーバー側の冪等キーは作らない | 範囲 |
| 9 | features | `request_leave`の`requiredFeatures`は**宣言せず**(空)、`kind`に応じて`/access/me`のfeaturesを呼ぶ前に判定する(`paid`・`special`・`compensatory`=`paid_leave.requests`、`shift_swap`=`workflow.requests`。無ければ案内。`get_my_leave_requests`の先例)。宣言すると`workflow.requests`が無い会社で有給も見えなくなる | レビュー |

## 対象外
取消申請(`/cancellation-requests`)、承認(=`20261224-mcp-approvals`)、時間単位の所定時間の取得API、直接申請の承認要否の取得。

## ドキュメントへの影響
docs/25(ツール一覧・スコープ表の説明)・09(UC-P003に経路)・mcp/README・`integrationScopes.ts`の表示名。

## 受け入れ条件
- [ ] 4種別の申請・取消がMCPからでき、承認者指定あり/なし・承認必須会社のエラー・代休の警告・features無しの案内が動く。
- [ ] 限定トークン(`leave:self:create`のみ)で403にならない(backendのability追加)。スコープ4か所一致・ToolRouteRequirements・LazyLoadingの上限が通る。
- [ ] 実backend+MCPのシナリオテスト(申請→`get_my_leave_requests`に出る→取消)。
