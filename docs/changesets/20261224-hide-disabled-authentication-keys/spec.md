# 無効化した認証キーを一覧から消す

> **置き換え済み**: `20261224-auth-key-disable-enable-delete`(無効化=有効化できる・削除=一覧から消える)で改めた。以下は経緯。

- 日付: 2026-12-24
- ステータス: 完了(ユーザー指示 2026-12-24「お願いします」。20261223-hide-revoked-integrations で挙げた不整合の是正)

## 1. 事実
- `GET /users/me/authentication-keys`・`GET /users/{user}/authentication-keys`(`AuthenticationKeyController::indexForUser`)は`status`で絞らず全件を返す。画面は`AuthenticationKeysPanel`(管理者の社員編集画面`UserManagementAccessPage`で使用)で、`disabled`は「無効化済み」バッジで残り、`disabled`以外に無効化ボタンを出す。
- `disabled`は恒久(再開の操作・Commandは無い)。`suspended`は再開の操作が無いが、状態として存在する。
- 同じキー値の再登録は「他ユーザーの有効な行」だけを拒否するため、無効化済みの行は登録を妨げない。履歴の正は`stored_events`。

## 2. 決定(基準: ui-interaction-patterns §2.30)
| # | 論点 | 決定 | 理由 |
|---|---|---|---|
| 1 | 一覧 | 両エンドポイントとも`status='disabled'`の行を返さない(クエリで除外。Projectorは削除しない。行・`disabled_at`・イベントは残る)。端末管理者モードの一覧(UC-D006、`GET /devices/me/admin/users/{user}/authentication-keys`)も同様 | 基準2: (a)再開しない (b)行を参照する必要がない (c)無効化は操作の結果表示で分かる |
| 2 | `suspended` | 従来どおり表示する | 基準2(a)を満たすか未確定(一時停止=再開しうる) |
| 3 | 管理者向けの「含める」トグル | 作らない | 基準4。必要になったら足す。`stored_events`で追える |
| 4 | 画面 | `AuthenticationKeysPanel`の`disabled`分岐(バッジ・ボタンのガード)は不要になるので外す。無効化後は一覧を再取得して行が消える(成功メッセージは既存) | 旧仕様を残さない |
| 5 | 既存データ | 移行不要 | クエリでの除外 |

## 3. 対象外
`suspended`の再開操作、トグル、履歴画面への追加、他の一覧。

## 4. ドキュメントへの影響
docs/24「認証キー管理画面」に、無効化したキーは一覧から消える旨を追記。

## 5. 受け入れ条件・テスト
- [ ] 両一覧が`disabled`を返さず、`active`・`suspended`は返る。他ユーザーの行は返らない。
- [ ] 無効化後も行・`status='disabled'`・`disabled_at`・イベントが残る。
- [ ] 同じキー値を無効化後に再登録できる(既存テストにあれば流用)。
- [ ] frontend: 無効化成功後に一覧を再取得し行が消える。全テスト・tsc・oxlint。
