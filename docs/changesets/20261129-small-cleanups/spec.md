# small-cleanups(期限の表の削除・付与予定の「今日の行」の仕様の明記)

ステータス: 完了

## 変更要望と決定(ユーザーの回答 2026-11-29)
- 期限の表 `paid_leave_grant_expiry_policy`: 削除する(読み手も書き手も無い)。
- ルール編集時の「今日の付与予定」: 今のまま作り直す(ID が変わる)。挙動は変えず、仕様として docs に明記する。

## 現状(As-Is)
- 期限の表は、モデル `PaidLeaveGrantExpiryPolicy`・`PaidLeaveGrantPolicySeeder`・`LegacySchemaMigrationReconciliationTest`・docs/16 にしか出てこない。作成のマイグレーションは `2026_09_09_100002` と `2026_09_13_000002`(後者は旧スキーマの整理)。
- 付与ルール・付与表の保存は `ReapplyPaidLeaveSchedulePolicyJob` を積み、全利用者の未確定の付与予定を今日から1年先まで作り直す。今日の行も含まれ、ID が変わる(docs/09 に今日の行の扱いの記述が無い)。

## 仕様
- 新しいマイグレーションで表を削除する(データ補正はしない。本番に行があってもこの表を読む処理は無い)。過去の作成のマイグレーションは削除しない。
- モデル・シーダーの書き込み・テストの参照・docs/16 の記述を消す。`LegacySchemaMigrationReconciliationTest` が旧スキーマの検証でこの表を使っている場合は、検証の趣旨を保ったまま表への依存だけを外す(旧マイグレーションの `up()` を流す部分は残す)。
- docs/09 に「付与ルール・付与表の保存で、未確定の付与予定は今日の分を含めて作り直される(ID は変わる。確定済みの付与・消化には影響しない)」と明記する。

## 受け入れ条件
- 表が無くても全件のテストが通る。`migrate:fresh` が通る。
- docs/09・docs/16 が上の内容になっている。

## 対象外
- 付与予定の作り直しの挙動の変更

## ドキュメントへの影響
- docs/09-usecases-paid-leave.md、docs/16-database-schema.md

## 検証方法
- backend 全件(`DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress`、JSON の failed 0)。E2E は不要(画面・API の変更なし)。

## 実装結果
期限の表を削除(マイグレーション `2026_11_29_000030`・モデル・シーダー・docs/16)、docs/09 に今日の分を含めた作り直しを明記(従来の矛盾した記述も修正)。backend 全件 2541件成功。
