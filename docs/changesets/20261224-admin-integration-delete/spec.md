# 管理者が全ての連携を削除できるようにする

- 日付: 2026-12-24
- ステータス: 完了(ユーザー指示 2026-12-24「管理者で全ての連携を削除できるようにしてください」)
- 基準: `.claude/skills/ui-interaction-patterns/SKILL.md` §2.30。前提: `20261224-integration-disable-enable-delete`(無効化・有効化・削除)。

## 1. 事実
- 連携の削除(`POST /users/me/integrations/{id}/revoke`)は、本人に加えて管理者(`abortUnlessOwnerOrAdmin`=`administration` Featureかつ通常ログインのトークン)も他の社員の連携に対して実行でき、理由は`admin`で記録される。しかし**管理者が他の社員の連携を一覧から選ぶ画面・APIは無い**(`docs/25`「管理画面の連携一覧は実装していない」)。
- 端末の管理者向け一覧(`GET /devices`・`permission:device.manage,any`、`DeviceListPage`、`/admin/devices`)が同種の先例。

## 2. 決定
| # | 論点 | 決定 | 理由 |
|---|---|---|---|
| 1 | 操作の範囲 | 管理者ができるのは**削除**のみ(ユーザー指示。無効化・有効化・再発行・許可範囲の変更は管理者の画面に出さない)。対象は全ての社員・全ての種別(API・MCP・自作アプリ)の、`active`と`disabled`の連携 | 指示の範囲 |
| 2 | 権限 | 新しいPermission`integration.manage`(名称「連携管理」、scope`global`)を`AccessControlCatalog`に追加し、`device.manage`と同じ既定ロール(管理者)に付与する(`device.manage`の全参照箇所を確認して同じ扱いにする。権限一覧・ロール定義画面・seed・docs/Featureの対応)。`administration` Feature配下の画面として扱う | 端末と同じ流儀。権限を細かく付け外しできるように |
| 3 | 一覧API | `GET /integrations`(`permission:integration.manage,any`)。**他の社員の分も含む全ての`active`・`disabled`の連携**を返す(`revoked`は返さない)。項目: 既存の連携の項目+所有者(`owner`: id・氏名・社員番号。所有者が社員でない種別があれば`null`)。クエリ: `q`(所有者の氏名・社員番号・連携名の部分一致)・`client_type`・`status`(`active`/`disabled`)・ページング(`DeviceController::index`・既存の管理者一覧の流儀とui-interaction-patterns 2.20に合わせる)。並びは最終利用の新しい順(同順は接続日の新しい順) | 全連携を探して削除できるように |
| 4 | 削除API | 既存の`POST /users/me/integrations/{id}/revoke`を流用せず、管理者用に`DELETE /integrations/{integration}`(`permission:integration.manage,any`。1回の呼び出し=1つの`RevokeIntegration`。理由は本人なら`user`、他人なら`admin`ではなく**常に`admin`**。有効・無効のどちらからも可。削除済みは冪等で200/204のまま)。既存の本人用`revoke`の管理者許可(`abortUnlessOwnerOrAdmin`)は**`integration.manage`の判定に置き換える**(旧仕様を残さない。`administration` Featureだけで他人の連携を削除できる経路をなくす) | 権限の一本化 |
| 5 | 画面 | 管理メニューに「連携管理」(`/admin/integrations`、`integration.manage`で表示)を追加。表: 所有者(氏名・社員番号)・名称・種別・許可された操作(`MyIntegrationsPage`と同じ表示。折り返し)・状態(有効/無効)・接続日・最終利用・操作(「削除」)。検索(所有者・連携名)・種別・状態の絞り込み・ページング・URLに状態を持つ(2.20)。削除は確認ダイアログ(見出し「連携を削除しますか?」、本文に所有者名と連携名、「削除すると利用者のAPI・AIアプリの接続が切れ、元に戻せません。利用者は新しく連携し直す必要があります。」)。成功メッセージ「〇〇(所有者)の連携を削除しました」。削除した行は一覧から消える(再取得) | 端末管理(`DeviceListPage`)の流儀 |
| 6 | 所有者への影響 | 削除された連携は、所有者の「API・MCP連携」一覧から消える(既存)。通知(メール・画面)は作らない(対象外)。AIアプリ側は、トークンが削除済みで401になり、mcpは既存の方針どおり失効する | 既存の流れ。通知は別件 |
| 7 | 監査 | `application_integration.revoked`の`revokedByUserId`・`reason=admin`で追える(既存のイベント)。画面からの履歴表示は対象外 | 原則1 |
| 8 | 既存データ | 移行不要 | |

### 2.1 実装での確定事項(2026-12-24)
- 管理用の2ルートに`feature:administration`を併用。能力を限定したトークンは管理操作・他人の連携の削除を403。`status`・`client_type`の不正値は422。
- 画面は「システム」グループ(`administration.settings`)。1280pxの管理画面(本文702px)で全列が収まるよう、許可された操作は要約(「先頭の表示名 ほかN件」、全件はtitleと読み上げ)、接続日と最終利用は1列。既知の見た目の弱点: 種別・名称の列が狭く折り返す(許容)。
- 導入済みの環境の管理者ロールには`integration.manage`が自動では付かない。付与の運用コマンドは`20261224-admin-oauth-client-management`の実装でまとめて追加する(`access-control:grant-admin-permissions`。`20261224-admin-oauth-client-management`で追加済み)。

## 3. 対象外
管理者による他人の連携の無効化・有効化・再発行・許可範囲変更の画面操作、所有者への通知、履歴画面、組織(社員でない所有者)の連携を新しく作る機能(所有者が社員でない行があれば`owner=null`として表示・削除できるのみ)。

## 4. ドキュメントへの影響
docs/25(管理者の連携一覧・削除の追記。「管理画面の連携一覧は実装していない」の記述を直す)、docs/21等の権限一覧(`integration.manage`。`device.manage`が記載されている全箇所を確認)、docs/17(変更なし)、`.claude/skills/ui-interaction-patterns` §2.30の適用状況は変更なし。

## 5. 受け入れ条件・テスト
- [ ] `integration.manage`を持つ管理者は`GET /integrations`で全社員の`active`・`disabled`の連携を所有者つきで見られる(`revoked`は出ない)。権限の無い利用者は403。絞り込み・検索・ページング。
- [ ] 管理者は`DELETE /integrations/{id}`で他の社員の連携を(有効・無効どちらからも)削除でき、理由は`admin`、トークンは削除され、本人の一覧から消える。冪等。
- [ ] 権限の無い利用者は、他人の連携を削除できない(本人用`revoke`でも。`administration` Featureだけでは不可)。本人は自分の連携を従来どおり削除できる。
- [ ] 権限カタログ・ロール定義画面・seedの整合(`integration.manage`が管理者ロールに付く)。既存の権限関連テストの更新。
- [ ] frontend: 一覧(所有者・絞り込み・ページング)、削除の確認ダイアログと再取得、権限が無いときにメニューが出ない。全テスト・tsc・oxlint。実画面で確認(管理者・一般社員)。
