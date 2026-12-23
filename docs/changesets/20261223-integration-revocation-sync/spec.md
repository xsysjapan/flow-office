# 連携の失効をbackendと同期する(退職・無効化時の失効、mcp失効のbackendへの通知、再接続時の旧連携停止、利用者への表示)

- 日付: 2026-12-23
- ステータス: 完了(ユーザー指示 2026-12-23「全て対応をお願いします」。`20261223-mcp-revocation-policy`の対象外B・E・Fの具体化)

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
| 7 | 利用者への表示(F) | 連携一覧の`status='revoked'`のMCP連携行に、`reason`に応じた案内を出す: `mcp_token_revoked`・`account_inactive`以外は「停止しました」、`mcp_token_revoked`は「接続が無効になりました。AIアプリから接続し直すと再び使えます。」。`ApplicationIntegrationResource`に`revoked_reason`(string null)を追加する。バッジ・ボタンの既存の流儀(`ui-interaction-patterns`)に合わせる(新しい画面・メールは作らない)。**20261223-hide-revoked-integrations で廃止(一覧から消えるため)** | 失効に気づき、復旧方法が分かる |
| 8 | 対象外 | 失効の通知メール・画面通知。承認時のFeature検査の精緻化(対象外C)。`/access/me`の`permissions`のずれ(対象外D) | 範囲を絞る |

## 2.1 独立設計レビューの反映(§2を次のとおり修正・追加。矛盾する場合はこの節が優先)
| # | 修正 | 内容 |
|---|---|---|
| 1' | Reactorの判定(決定1) | `UserProfileUpdated.after`・`ExternalHrImportApplied.rows[].changes`は**変更キーのみ**を持つ。Reactorは遷移を見ず、「イベントが`account_status`を**許容外(active・leave以外)の値へ設定したか**」だけを見る(`array_key_exists('account_status', …)`かつ値が許容外)。`revokedByUserId`は`changedByUserId ?? actor ?? 連携のowner_user_id`の順。**Reactorは例外を投げない**(`catch_exceptions=false`のため、例外は利用者の無効化自体をロールバックする)。対象は自文脈の`application_integrations`で`status='active'`のものだけ |
| 1'' | 冪等性 | `ApplicationIntegrationAggregate::revoke`を「既に`revoked`なら何も記録しない」に改める(現状は2回呼ぶと`revoked`が2件記録される)。既存テストの期待値を確認し、二重失効が記録されない旨に直す |
| 6' | `reason` | `RevokeIntegration` Commandの`reason`は**必須引数**(既定なし。付与漏れをコンパイル時・テストで検出)、イベント`ApplicationIntegrationRevoked`は`?string $reason = null`(旧イベント互換)。許可値の定数: `user`(本人の停止)、`admin`(管理者の停止)、`account_inactive`、`mcp_token_revoked`、`replaced`、`unlinked`、`revoke_all`。既存の呼び出し元4箇所(`IntegrationController`、`McpLinkExchangeController`、`PruneUnlinkedMcpIntegrationsCommand`、`RevokeAllMcpIntegrationsCommand`)に該当する値を渡す。mcpからの通知の`reason`(`token_revoked`・`replaced`のみ受理、他は422)は、backendで`mcp_token_revoked`・`replaced`へ写像し、自由文字列を保存しない |
| 7' | 保持場所 | migration: `application_integrations.revoked_reason`(string null)。`IntegrationProjector`が`status`と同時に設定(リビルドで再生成。旧イベントはnull)。`ApplicationIntegrationResource`に`revoked_reason`、frontend型・OpenAPI・docs/16も更新。旧形状(`reason`なし)のイベントがデシリアライズでき、リビルド後のフィンガープリントが変わらないことをテストで確認 |
| 4' | 通知の安全性・配送(決定4) | 通知本文: `integration_id`・`reason`・`owner_email`(mcpの連携の持ち主のメール。連携のownerのメールと**大文字小文字を無視して一致**しなければ204で何もしない。`replaced`は追加で`replaced_by`(新ID)を受け、旧と新が同一ownerかつ両方`mcp_client`のときだけ停止。ログ・監査にメールを出さない)。`integration_id`が`null`の行は通知しない。専用の名前付きレートリミッタ(`mcp-link-revoke`、上限は引き上げ。`exchange`と別バケット)を使う。**配送**: レスポンス送出後(`app()->terminating`)に送って遅延を避ける(接続3秒・全体5秒)。失敗(タイムアウト・429・5xx)はmcp側DBの新規テーブル`pending_integration_revocations`(integration_id・owner_email・reason・replaced_by・attempts・next_attempt_at)に残し、新規コマンド`mcp:retry-revocation-notices`をスケジューラーで5分ごとに再送(最大12回で破棄しログ。cron設定はrunbookの6節を確認し、mcpのschedule:runが回っていなければrunbookに追記)。backendが未デプロイで404でも握る。通知の欠落・リフレッシュトークンの自然失効・`PruneClients`・`cascadeOnDelete`で行が消えた場合は完全には防げない(既知の限界。runbookに明記) |
| 5' | 再接続の旧連携停止(決定5の差し替え) | `exchange`は変更しない(`replace_integration_id`を送らない)。`LinkCallbackController`で、exchange成功後・`firstOrNew`で行を更新する前に旧`integration_id`を退避し、旧IDが新IDと異なる(かつnullでない)ときだけ、`reason='replaced'`・`replaced_by=新ID`の通知を決定4'と同じ経路で送る。backendの`replace_integration_id`の既存実装は触らない(使わなくなる。未使用のまま残るが削除しない) |
| 3' | 運用コマンド・管理画面(決定3) | `#[AdminExecutable(label, rules, ui)]`属性で自動検出される(`RevokeAll`・`AllocateUnallocated…`の先例)。`--execute`は既定が試し実行。`revokedByUserId`は`CurrentAdminCommandRun::get()?->requested_by_user_id ?? 連携のowner_user_id` |
| 7'' | 表示文言(決定7) | `revoked_reason`ごと: `mcp_token_revoked`=「接続が無効になりました。AIアプリから接続し直すと再び使えます。」、`account_inactive`=「アカウントが無効になったため停止しました。」、`replaced`=「新しい接続に置き換えられました。」、`user`=「停止しました。」、`admin`=「管理者が停止しました。」、`unlinked`=「接続が完了しなかったため停止しました。」、`revoke_all`=「一括停止されました。」、`null`(旧イベント)=案内なし。`status='revoked'`の行のBadgeは従来どおり「停止済み」。frontend型・story・テストを更新。**20261223-hide-revoked-integrations で廃止(一覧から消えるため)** |

追加の受け入れ条件: 許容外の`account_status`(pending・suspended・retired・disabled)で失効、leave・activeで失効しない、`account_status`を含まない更新では何も起きない、他ユーザー不変、複数連携の同時失効、既に失効済みは二重に記録されない、Reactorは例外を投げない。通知: 別ownerのメール・不一致の`replaced_by`・mcp_client以外・存在しないIDは204で変更なし、不正なシークレットは拒否、429・5xx・タイムアウトで再送テーブルに残り再送コマンドで送信される、`integration_id`がnullで通知しない、レスポンス後に送る(失効の応答が通知を待たない)。デプロイ順序(backend先。mcp先でも通知の404は握る)。runbookに運用コマンド・再送コマンド・既知の限界。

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
