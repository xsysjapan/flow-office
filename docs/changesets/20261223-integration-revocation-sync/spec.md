# 連携の失効をbackendと同期する(退職・無効化時の失効、mcp失効のbackendへの通知、再接続時の旧連携停止、利用者への表示)

- 日付: 2026-12-23
- ステータス: 実装中(ユーザー指示 2026-12-23「全て対応をお願いします」。`20261223-mcp-revocation-policy`の対象外B・E・Fの具体化)

## 1. 事実(調査担当による実コード確認)
1. `account_status`の変更経路は、`UserProfileUpdated`(`UserAggregate::updateProfile`→`UserProjector`)と外部HR取込`ExternalHrImportApplied`(`UserManagementProjector`)。`termination_date`の到来で自動退職する処理は無い(推測を含む)。
2. `RevokeIntegration`(Command・Handler)は、Sanctumトークンを削除し`application_integration.revoked`を記録する。連携の全列挙は`ApplicationIntegration`(自文脈のテーブル)で完結する。他文脈のイベントを購読してIntegrationのCommandを発行するReactorの先例がある(`TrustMcpClientOnWorkflowRequestApprovedReactor`、`user.*`購読は`RecalculateScheduleOnUserConditionChangedReactor`)。
3. 退職者の連携は、backendの`EnsureActiveAccount`が403を返し続けるだけで`status='active'`のまま残る。mcpが`account_inactive`を観測して失効するまで、mcp側のトークンも残る。
4. mcpが失効(`TokenRevoker`)しても、backendの連携は`active`のまま。利用者の連携一覧(`MyIntegrationsPage`)は`status`と`last_used_at`しか見られず、失効を知る手段が無い。
5. mcpは`replace_integration_id`を送っておらず(backendは受理する実装とテストがある)、再接続のたびに旧連携が`active`のまま積み上がる。さらに`TokenRevoker`が`mcp_user_backend_tokens`行を削除すると、旧連携のIDをmcpが失う。連携一覧に同名の「有効」行が複数並ぶ。

## 2. 決定
| # | 論点 | 決定 | 理由 |
|---|---|---|---|
| 1 | 退職・無効化時の失効(B) | Integrationドメインに同期Reactorを新設する。`UserProfileUpdated`(before→afterで`account_status`が`active`・`leave`のいずれかから、それ以外へ変わった遷移)と、`ExternalHrImportApplied`(行の変更でactive/leave以外になったユーザー)を購読し、そのユーザーの`status='active'`の**全ての連携**(client_typeを問わない)に`RevokeIntegration`を発行する(冪等。既に失効済みはスキップ)。他文脈のテーブルは読まない(自文脈の`application_integrations`のみ。原則15) | 退職者のAPI・MCPトークンを確実に止める。`account_inactive`のmcp側の判定への依存を、恒久対応に置き換える |
| 2 | 復帰 | active/leaveに戻っても連携は自動復活しない(再接続が必要) | 失効はトークンの削除であり、再発行は承認画面の既存導線でよい |
| 3 | 既存データ | 既に退職・無効化済みで連携が`active`のまま残るものを失効する運用コマンド`integrations:revoke-for-inactive-accounts`を追加(`AdminExecutable`、dry-run既定、`--execute`、冪等。他の運用コマンドの流儀に合わせる。イベント追記のみで`MAINTENANCE_COMMANDS`には入れない)。管理画面の運用コマンドから実行できる | 原則2・data-correction(CLIだけにしない) |
| 4 | mcpの失効をbackendへ通知(F・E) | mcpが`TokenRevoker`で失効するとき、**失効する前に**`mcp_user_backend_tokens`の`integration_id`を取得し、失効後(トランザクションの外)にbackendへ署名付き通知`POST /integrations/mcp-link/revoke`(既存の`exchange`と同じ`X-Mcp-Link-Secret`認証。本文は`integration_id`と`reason`)を送る。backendは該当連携(`client_type='mcp_client'`・active)に`RevokeIntegration`を発行する(冪等。存在しない・失効済み・mcp_client以外は204で何もしない)。通知は接続3秒・全体5秒、失敗してもmcpの失効は成立させる(例外は握り`report`)。実装の対象は`TokenRevoker`を通る全経路(ツール呼び出し・tools/list・リフレッシュ時) | 連携一覧が実態(停止済み)を表示でき、旧連携が積み上がらない。mcp→backendは既存のexchangeと同じ共有シークレットで独立DBを保つ(原則1・17: 1回の呼び出し=1Command) |
| 5 | 再接続時の旧連携停止(E) | mcpの`LinkCallbackController`が、上書き前の`mcp_user_backend_tokens`行の`integration_id`を`replace_integration_id`として`exchange`に送る(backendは同一ownerの別IDだけを受理して`RevokeIntegration`する既存実装を使う)。決定4により、失効経路では旧連携は既にbackendで停止済みなので、これは「失効を経ずに再接続した」場合の補完 | 同一ユーザー×同一クライアントで、有効な連携は常に1つ |
| 6 | 失効の理由 | `RevokeIntegration`と`application_integration.revoked`イベントに**任意の`reason`**(string null)を追加する(旧イベントは未設定=null。履歴表示・Projector・リビルドは互換)。値: `user`(本人の停止)、`account_inactive`(決定1・3)、`mcp_token_revoked`(決定4。通知の`reason`が入る)、`replaced`(決定5)、`unlinked`(既存の期限切れ未交換)、`revoke_all`(既存の一括停止)。既存の呼び出し元は該当する値を渡す | 後から、なぜ停止したかを確定できる(runbook・利用者表示) |
| 7 | 利用者への表示(F) | 連携一覧の`status='revoked'`のMCP連携行に、`reason`に応じた案内を出す: `mcp_token_revoked`・`account_inactive`以外は「停止しました」、`mcp_token_revoked`は「接続が無効になりました。AIアプリから接続し直すと再び使えます。」。`ApplicationIntegrationResource`に`revoked_reason`(string null)を追加する。バッジ・ボタンの既存の流儀(`ui-interaction-patterns`)に合わせる(新しい画面・メールは作らない) | 失効に気づき、復旧方法が分かる |
| 8 | 対象外 | 失効の通知メール・画面通知。承認時のFeature検査の精緻化(対象外C)。`/access/me`の`permissions`のずれ(対象外D) | 範囲を絞る |

## 3. 原則との整合
- 原則1・2: 失効は`RevokeIntegration`→`application_integration.revoked`(`stored_events`)。ReadModelだけを更新しない。`reason`はイベントの任意項目の追加(旧イベントはnull)。
- 原則15: ReactorはIntegration文脈のCommandだけを発行し、User文脈のテーブルを読まない(購読するイベントのペイロードだけを使う)。通知エンドポイントはmcpとbackendの境界の既存手段(共有シークレット)。
- 原則17: 通知エンドポイントの1回の呼び出し=`RevokeIntegration`1つ。Reactorの連鎖は同期1トランザクション(複数連携を失効する場合も、ReactorがCommandを連続で発行する。同一トリガーのReactor内であり、Controllerで複数Commandを並べる違反ではない)。

## 4. ドキュメントへの影響
- `docs/17-events.md`(`application_integration.revoked`の`reason`)、`docs/16-database-schema.md`(`application_integrations`の失効理由の保持があれば)、`docs/25-usecases-integrations-mcp.md`(失効の流れ・通知・再接続)、`docs/03-architecture.md`のReactor一覧があれば追記、`docs/27-release-runbook.md`(運用コマンドの実行手順・デプロイ順序: backendを先)、OpenAPI(通知エンドポイント・`revoked_reason`)、mcp/README.md。

## 5. 受け入れ条件・テスト
- [ ] 利用者を退職・無効化(`UserProfileUpdated`)すると、そのユーザーの全てのactive連携が同一トランザクションで失効し、`reason='account_inactive'`。外部HR取込でも同様。leave・activeでは失効しない。他ユーザーの連携は不変。
- [ ] 運用コマンド: dry-runは何もしない、`--execute`は退職者のactive連携だけを失効し、再実行は何もしない。管理画面の運用コマンド一覧に出る。
- [ ] 通知エンドポイント: 正しい共有シークレットでのみ受理(不正は401/403)、該当連携を失効(`reason='mcp_token_revoked'`)、冪等(存在しない・失効済み・他種別は204で変更なし)。
- [ ] mcp: `TokenRevoker`の全経路で通知が送られる(`Http::fake`)、通知が失敗(タイムアウト・5xx)しても失効は成立し例外が出ない、通知に`integration_id`と`reason`以外(トークン・個人情報)を含まない。
- [ ] 再接続: 同一ユーザー×クライアントの再接続で旧`integration_id`が`replace_integration_id`として送られ、旧連携が失効する。
- [ ] 連携一覧: 失効したMCP連携の行に理由に応じた案内が出る(画面を実際に開いて確認する)。
- [ ] リビルド: `reason`を持たない既存の失効イベントを含めてProjectorをリビルドしても結果が変わらない。
- [ ] backend・mcp・frontendの全テスト。
