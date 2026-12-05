# MySQL 5.7 の CI ジョブで見つかった不具合の修正と、SQLite 前提のテストの扱い

ステータス: 完了

## 変更要望(原文)
「CIでバックエンドテストがエラーになっています。」(2026-12-05。PR #135 の CI)。`tests` ジョブは、並列実行のワーカーで素の PHPUnit の `TestCase` が Eloquent モデルを生成し、先行テストが破棄したコンテナのディスパッチャに依存して失敗していた(修正済み: `e5ff3c2`)。`migrate-mysql57`(`20261205-ci-mysql57-and-orphan-investigation` で追加)は初回の実行で 15 件(エラー13・失敗2)が出た。

## 背景・目的
本番の MySQL 5.7 で動かすと初めて分かる問題を、CI の新しいジョブが検出した。①本番でも起きうる不具合と、②SQLite 前提(`sqlite_master`・`PRAGMA`・ドライバ名の断定)・MySQL の DDL の暗黙コミットがテストのトランザクションを壊すなどテスト側の前提の問題を切り分け、①は直し、②はジョブの対象から理由つきで外す(`20261205-ci-mysql57-and-orphan-investigation` 論点1の方針)。

## 現状(As-Is)
CI の実行結果(2026-12-05。`migrate`→`migrate:rollback`→`migrate` は成功。続くテストは 127 件中エラー13・失敗2):
- **本番でも起きうる不具合(要修正)**: `ReadModelRebuildAfterDeletionScenarioTest`(資産の返却)。`AssetProjector::onAssetReturned`(約155行)が `$asset->loans()->whereKey(...)->update(['returned_at' => $event->returnedAt, ...])` で、`ReturnAssetHandler` が `Carbon::now()->toIso8601String()` で作った `'2026-12-05T21:20:17+00:00'` をそのままクエリビルダで書く(モデルのキャストを通らない)。MySQL 5.7 は `+00:00` の付いた日時を受け付けず(1292 Incorrect datetime value)、`strict => true` の本番では資産の返却が失敗する恐れがある。
- **テスト側の前提(ジョブの対象から外す候補)**: `MigrateRequestTypesCommandTest`(4件。テストの補助が `sqlite_master` を直接読む=130・235行)、`ReadModelRebuilderTest`(4件。`PRAGMA foreign_keys` 等)、`ReadModelFingerprinterTest`(4件。`sqlite_master`/`PRAGMA`)、`StoredEventCorrectorTest::test_deleting_a_middle_version_leaves_a_gap_and_is_rolled_back`(Corrector のバックアップ表の DDL が MySQL では暗黙コミットし、テストを包むトランザクションのセーブポイントが消える=`SAVEPOINT trans2 does not exist`)、`EventTimestampMigrationTest::test_on_sqlite_the_migration_changes_nothing_in_either_direction`(SQLite を前提にした名前・アサーション)。各テストの失敗の行がテストの中か `app/` の中かは実装時に確かめる(`app/` の中なら本番でも起きうる不具合として扱う)。

## 設計前提の検証
- 正データ/派生: `asset_loans` は資産文脈の ReadModel。イベントの `returnedAt`(ISO 8601 文字列)は正。Projector が DB の日時にして書く。
- 原因の分類: 設計の誤り(イベントの時刻の文字列を、型変換せずにクエリビルダで DB に書いた)。横展開として、イベントの ISO 文字列の時刻を `update`/`insert`/`upsert`(クエリビルダ)でそのまま書く Projector が他にもないか調べる。
- 時刻の保存の規約: 他の Projector が `occurredAt`・イベントの発生時刻をどう DB に書いているか(`Carbon::parse` の後の保存形式・タイムゾーン)を確かめ、それに揃える。DB の時刻の意味(UTC か JST か)を変えない。既に保存されている行は変えない(今回は書き込み時の形だけを直す)。
- 補正・移行: 既に保存された値の補正は不要(失敗していたなら行が更新されていない。本番で資産の返却が失敗していた場合の影響は、運用側の確認事項として実装結果に記録する)。

## 仕様確定事項(まとめ)
1. 【backend】`AssetProjector::onAssetReturned` の `returned_at` を、他の Projector と同じ規約で DB の日時にして書く(`Carbon::parse($event->returnedAt)` の後の保存形式。`->format('Y-m-d H:i:s')` かモデル経由か、既存の流儀に揃える)。横展開: `app/Domain/**/Projectors` で、イベントの文字列の時刻(`...At` が string のもの)をクエリビルダの `update`/`insert`/`upsert` にそのまま渡している箇所を洗い出し、同じ型変換を入れる(洗い出した一覧と、変更しなかった箇所の理由を報告する)。
2. 【テスト】資産の返却で `returned_at` が DB の日時として保存される単体テスト(MySQL 前提でなく SQLite でも通る形。期待値は、返却時刻の ISO 文字列の壁時計の値が保存形式と一致すること)。横展開で直した箇所があれば同様にテストを足す。
3. 【CI の対象】SQLite 前提のテストに、理由を書いたグループ(例: `#[Group('sqlite-only')]`)を付け、`backend/phpunit.mysql.xml` の `<exclude>`(または `<groups><exclude>`)で外す。外したテストの一覧と、それぞれの理由を spec の実装結果と `docs/27-release-runbook.md` の CI の記述に残す(失敗の行が `app/` の中にあるものは外さず、不具合として直す)。
4. docs: `docs/27`(CI の除外の理由)、`docs/changesets/20261205-ci-mysql57-and-orphan-investigation/spec.md`(実装結果の「未確認」の結果の反映)、`docs/changesets/candidates-20261204.md`(D3 の結果)。

## 受け入れ条件
- `migrate-mysql57` ジョブが PASS する(外したテストは理由つきで記録)。
- `AssetProjector` の `returned_at` が MySQL 5.7 で保存できる(CI で確認)。
- `tests` ジョブ(並列)が PASS する。

## 対象外
- 既に保存された日時の補正。MySQL 8.0 のテスト実行。

## ドキュメントへの影響
仕様確定事項4のとおり。

## モック・アセット
なし

## 実装対象
backend(AssetProjector ほか洗い出した Projector・テスト・`phpunit.mysql.xml`)、docs。

## 検証方法
`cd backend && DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress`(関連)、PR の CI(`tests`・`migrate-mysql57`)。

## レビュー履歴
- 初版(2026-12-05)

## 実装結果
- 不具合の修正: `AssetProjector::onAssetReturned` の `returned_at` を `CarbonImmutable::parse($event->returnedAt)->utc()->format('Y-m-d H:i:s')` にした(アプリのタイムゾーンは UTC。`AccessControlProjector::databaseDate` と同じ書き方。モデル経由の保存も UTC の壁時計で、DB の時刻の意味は変わらない)。横展開で洗い出した Projector の時刻の書き込み(Device・DeviceAdminSession・Notification・AuthenticationKey・CompensatoryLeaveAccount・AccessControl・UserManagement ほか)は、いずれも Handler/Reactor が `format('Y-m-d H:i:s')` か `CarbonImmutable` で作るため修正不要で、同種の不具合は Asset の `returned_at` の1件のみだった。テスト: `AssetLendingTest` に2件(DB の生値が '2026-12-05 21:20:17'・`+09:00` のイベントを Projector に直接適用して UTC になる)。
- 失敗15件の分類: `app/` 側の失敗は Asset の1件のみ(直した)。`app/` に `PRAGMA`・`sqlite_master` を使う箇所は無い。残り14件はテスト側の前提で、`#[Group('sqlite-only')]`(理由の日本語コメント付き)を付けて `phpunit.mysql.xml` の `<groups><exclude>` で外した(通常の `phpunit.xml` では従来どおり実行される): `MigrateRequestTypesCommandTest` 4件(補助 `backupTables()` が `sqlite_master` を読む)、`ReadModelRebuilderTest` 4件(補助 `foreignKeysEnabled()` が `PRAGMA foreign_keys`)、`ReadModelFingerprinterTest` 4件(補助 `fillParentChild()` が `PRAGMA defer_foreign_keys`)、`StoredEventCorrectorTest::test_deleting_a_middle_version_leaves_a_gap_and_is_rolled_back`(Corrector のバックアップ表の DDL が MySQL で暗黙コミットし、テストを包むトランザクションのセーブポイントが消える。`createBackup()` は本番では `DB::transaction` の外で実行されるため本番の挙動は問題なし)、`EventTimestampMigrationTest::test_on_sqlite_...`(ドライバ名の断定)。docs/27 に一覧と理由を記録。
- 検証(メインで再実行): backend 全件を並列(`php artisan test --parallel --processes=4`)で 2669件 PASS。MySQL 5.7 の結果は CI(PR #135)で確認する(修正後の `migrate-mysql57` が PASS すること。Asset の1件が通る想定は MySQL では未確認)。
- 未確認(運用側): 本番で資産の返却が失敗していなかったか(失敗していれば `asset_loans` の該当行は更新されていない。返却の履歴を確認してもらう)。
- CI 結果(2026-12-05。PR #135 の 8e514cb): `migrate-mysql57` ほか全ジョブ success。Asset の `returned_at` の修正が MySQL 5.7 で通ることを確認した。
