# 連携(API・MCP)を「無効化(有効化できる)」と「削除(一覧から消える)」に分ける

- 日付: 2026-12-24
- ステータス: 完了(ユーザー指示 2026-12-24「連携(API・MCP)も無効化、削除にしてください」)
- 基準: `.claude/skills/ui-interaction-patterns/SKILL.md` §2.30。前の変更セット `20261223-hide-revoked-integrations`(停止=一覧から消える)は、本変更セットで「停止」を「削除」と呼ぶ形に整理し、「無効化・有効化」を足す。

## 1. 事実
- 連携の状態は`active`・`revoked`。「停止」(`POST /users/me/integrations/{id}/revoke`)は、トークン(Sanctum)を削除して`revoked`にする=元に戻せない。一覧は`revoked`を返さない(直前の変更)。失効理由`revoked_reason`(user・admin・account_inactive・mcp_token_revoked・replaced・unlinked・revoke_all)を記録する。
- 連携のトークンはSanctumの`personal_access_tokens`。無効化を作るには、トークンを残したまま、連携の状態を見て拒否する仕組みが要る。
- mcpは、backendが401を返す・403で`account_inactive`を返す・`/access/me`の403のとき、連携を失効させる(`20261223-mcp-revocation-policy`)。**無効化はこれに該当させてはいけない**(無効化しただけで接続が恒久に失われるため)。

## 2. 決定
| # | 論点 | 決定 | 理由 |
|---|---|---|---|
| 1 | 状態と名称 | 状態は`active`・`disabled`・`revoked`。画面・文書では、`revoked`を「削除」、`disabled`を「無効」と呼ぶ。**内部名(イベント`application_integration.revoked`・状態`revoked`・`revoked_reason`・API`POST …/revoke`)は変えない**(連携の失効は他の文脈・mcpの通知・運用コマンドで使われており、名称変更の影響が大きいため。docs/25に「画面上の『削除』=内部の失効」と明記する) | 影響範囲と旧仕様の整理 |
| 2 | 操作 | 無効化(`active`→`disabled`)、有効化(`disabled`→`active`)、削除(`active`または`disabled`→`revoked`。既存の失効。`reason=user`)。権限は既存の停止と同じ(本人。管理者の停止`admin`の経路があればそれも) | 基準§2.30 |
| 3 | Command/イベント | `DisableIntegration`(`application_integration.disabled`: disabledByUserId・disabledAt)、`EnableIntegration`(`application_integration.enabled`: enabledByUserId・enabledAt)。集約は同状態なら記録しない(冪等)。`revoked`の行への無効化・有効化は`DomainRuleException`。**トークンは削除せず残す**(無効化中は下の拒否で止める) | 原則1・2・17 |
| 4 | API | `POST /users/me/integrations/{id}/disable`、`POST /users/me/integrations/{id}/enable`(新)。削除は既存の`POST …/revoke`のまま(画面の文言を「削除」にする) | 一貫性・最小変更 |
| 5 | 無効化中の拒否(backend) | 連携トークンで認証されたリクエストは、連携が`disabled`のとき、**HTTP 403・`{message:'この連携は無効化されています。', error_code:'integration_disabled'}`**で拒否する(ミドルウェア。`EnsureActiveAccount`と同じ位置の認証済みグループ全体)。`revoked`はトークンが削除済みのため従来どおり401。個人のAPI連携(トークンを使うアプリ)も同じ拒否になる | 無効化中は使えない。401にするとmcpが失効させる |
| 6 | mcp側 | 403で`error_code=integration_disabled`は**失効させない**(`BackendSession::needsRevocation`の判断点に追加。`/access/me`のプローブも同様)。ツール呼び出しは「この連携は無効化されています。flow-officeの『API・MCP連携』で有効化してください。」というツールエラーで返す(連携は保たれる)。プローブが`integration_disabled`のときは、ツールを一覧から外さず全て登録し、`tools/call`は専用文言のツールエラーで返す(「Tool not found」になると利用者に原因が伝わらないため。backendへは送らない。到達不能・5xxのときは従来どおり一覧から外す)。書き込み(下書きの適用)の途中で無効化の403が来たら、その日は`REJECTED`(専用文言)、以降の日は`NOT_ATTEMPTED`、下書きは`NEEDS_REVIEW`、結果はキャッシュしない(無効化の403は『実行されていない』が確定しているため`UNKNOWN_RESULT`にはしない)。失効の監査(`revoked`の行)は記録しない。mcpからbackendへの失効通知(`token_revoked`・`replaced`)は無効化の連携にも従来どおり使う(通知は`active`/`disabled`のどちらにも効く) | 無効化後に有効化すればそのまま再開できる |
| 7 | 無効化中のmcpトークン・再接続 | mcp側のトークン(Passport)は無効化中も保持する。有効化すれば、AIアプリは再接続なしで使える。無効化中に同じAIアプリで再接続(`replaced`)した場合は、既存の置換の流れのとおり旧連携が`replaced`で削除される | 既存の流れを変えない |
| 8 | 一覧 | `GET /users/me/integrations`は`revoked`を除外(現状のまま)。`disabled`は返す。APIの状態にも`disabled`が出る | 基準§2.30 |
| 9 | 画面 | 有効な行=「有効」バッジ+行メニュー「無効化」「削除」(+既存の再発行・許可範囲の変更)。無効な行=「無効」バッジ(neutral)+「有効化」「削除」(再発行・許可範囲の変更は出さない)。「停止」の文言は「削除」にする(確認ダイアログの見出し・本文・成功メッセージ。「削除すると元に戻せません。必要なら新しく連携し直してください。」の趣旨)。無効化=確認なし(元に戻せる)、成功「〇〇を無効化しました」、有効化「〇〇を有効化しました」。無効な行の許可された操作の表示は従来どおり | 基準§2.30-5 |
| 10 | 運用コマンド・Reactor | 退職の一括失効(`RevokeIntegrationsOnAccountDeactivatedReactor`・`integrations:revoke-for-inactive-accounts`)・全連携の一括失効(`mcp:revoke-all`系)は、`active`だけでなく`disabled`も対象にする(`status != 'revoked'`)。未交換の掃除(`PruneUnlinkedMcpIntegrations`)は従来どおり | 無効な連携が退職後も残らないように |
| 11 | 既存データ | 追加の移行は不要(既存は`active`か`revoked`) | |
| 12 | ドキュメントの運用手順 | docs/27「MCP連携が401になったとき」に、無効化中は403`integration_disabled`で、失効ではないことを追記 | 誤診の防止 |

## 3. 対象外
管理者による他人の連携の無効化・有効化(管理者向け連携一覧は無い)、無効化の理由入力、無効化の通知、`revoked`系の内部名の変更、他の機能。

## 4. ドキュメントへの影響
docs/25(UC-I003: 無効化・有効化・削除、状態、拒否の仕様、内部名と画面名の対応)、docs/17(`application_integration.disabled`・`enabled`)、docs/16(`status`の値)、docs/27(上記)、mcp/README・mcp/CLAUDE.md(失効判定の表に`integration_disabled`)、ui-interaction-patterns §2.30の適用状況(連携を適合に)。`20261223-hide-revoked-integrations`に「`20261224-integration-disable-enable-delete`で『停止』を『削除』に整理」と注記。

## 5. 受け入れ条件・テスト
- [ ] 無効化→有効化で`active`に戻り、同じトークンでAPIが使える。無効化中のAPI呼び出しは403`integration_disabled`(トークンは削除されていない)。
- [ ] 削除は`active`・`disabled`のどちらからでもでき、一覧から消える。削除済みへの無効化・有効化は422。冪等。
- [ ] 権限(本人のみ。他人は404/403)。他のユーザーの連携は操作できない。
- [ ] 退職の一括失効・運用コマンドが`disabled`の連携も失効させる。
- [ ] mcp: 403`integration_disabled`は失効させない(トークン・連携の行・`mcp_user_backend_tokens`が残る。`/access/me`プローブも)。ツールエラーの文言。`tools/list`でツールが出て、呼び出しは専用文言で止まる。書き込み途中の無効化で以降の日が`NOT_ATTEMPTED`になる。有効化後に同じトークンで再び使える。契約フィクスチャ(`access_me__integration_disabled.json`)をbackendで作り、mcpの契約テストで使う。
- [ ] リビルドで同じ結果(`disabled`・`enabled`のProjector)。
- [ ] frontend: バッジ・メニューの出し分け、各操作後の再取得、削除の確認ダイアログ。全テスト・tsc・oxlint。実画面で確認。
