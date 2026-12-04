# release-migration-rehearsal-fixes(本番ダンプでのリハーサルで見つかった、リリース移行の検証失敗の修正)

ステータス: 実装中

## 変更要望と決定
- ユーザーが本番ダンプ(参考DB)で `events:migrate-release` の試し実行をしたところ、検証が `attendance_breaks`・`attendance_daily_calculations`・`company_calendar_day_sources`・`devices` の差分で失敗した(2026-12-04)。修正する(不具合修正。原因・方針・影響範囲・テストを書く)。
- 設計判断(委譲元の決定。ユーザーに確認が要る点は末尾):

## リハーサルの事実(ユーザーの報告)
1. ダンプの通常復元は、親の勤怠日が無い休憩データで外部キー制約エラー。外部キー検査を無効にして復元すると、`attendance_breaks` 8件・`attendance_daily_calculations` 19件が存在しない `attendance_days` を参照していた(外部キー158制約のうち該当はこの2種類)。本番DB自体の不整合か、ダンプ取得時(整合の取れない取得)の不整合かは未確認。作り直し後の行数は休憩 321→313、日次計算 358→339(欠落数は孤児件数と一致)。
2. `devices` の `last_seen_at`・`app_version` は端末の疎通確認(heartbeat。`DeviceController::heartbeat`)がイベントを経由せず `devices` に直接書く列で、作り直しで消えて差分になる。
3. `company_calendar_day_sources` の検証(`id_only`)は、`id` 以外を生値で比較している。親の自動採番IDと `created_at` の分布が作り直しで変わり、意味の無い差分で失敗する。
4. MySQL セッションのタイムゾーンが UTC だと、多数の `timestamp` 列で作り直し後に一律 +9時間の差が出た(JST にすると消える)。`config/app.php` の `timezone` は `UTC`、`config/database.php` に接続の `timezone` 指定は無い(セッションはサーバーの既定)。

## 原因と修正方針

### 1. 孤児行(親の無い子の行)
- 原因: 作り直しはイベントから ReadModel を再生するので、親(`attendance_days`)が再生で存在しない子の行(休憩・日次計算)は再生成されない。孤児はイベントから導出できない行であり、作り直しで消えるのは原則2として正しい。しかし `ReleaseMigrator` の検証は「期待する表以外が変わったら失敗」なので、既存の孤児の削除を失敗にしてしまう(基準の既存のずれ)。
- 方針: 検証に**孤児の除外**を足す。作り直しの前に、全ての ReadModel 表について外部キーの定義から孤児行(参照先が無い行)を数え、**作り直し前の比較値は孤児行を除いた行で取る**(`ReadModelFingerprinter` が既に外部キーの参照先を見て孤児を `ORPHAN` として扱う仕組みがあるので再利用する)。作り直し後の比較値と一致し、かつ行数の減少が孤児数と一致すれば合格にする。孤児が1行でもある表は、出力に「孤児 N 行(イベントから導出できないため作り直しで消えます)」と表ごとに出す(試し実行・本実行とも)。孤児以外の行が変わった・欠けた場合は従来どおり失敗。
- 補足(調査項目): 孤児が本番で生まれた原因を調べる(`AttendanceDayProjector:80` ほか、勤怠日を削除する処理が子の休憩・日次計算を消していない経路があるか)。見つかれば別の修正として報告する(本変更では孤児の許容だけ)。

### 2. 端末の疎通確認(heartbeat)の列
- 原因: `devices` は Projector が書く ReadModel なのに、`last_seen_at`・`app_version` だけが heartbeat から直接書かれている(原則2・1に反する)。作り直しでこの2列が消え、`WarnStaleDevicesHandler` が `last_seen_at` を見て「通信が途絶えた端末」を警告するため、作り直しの後に全端末が一斉に警告対象になる実害もある。
- 方針: **疎通確認の状態を ReadModel から分離する**。新しい表 `device_heartbeats`(`device_id` 主キー・`last_seen_at`・`app_version`・timestamps)を作る。heartbeat・`WarnStaleDevicesHandler`・`DeviceHealthCheckCommand`・`DeviceResource`・`DeviceController`・モデルを新しい表に読み書きさせる。これは端末の稼働状況の観測値で、業務の状態ではないので、イベント化せず直接書いてよい表として docs/03・docs/16 に明記する(作り直しの対象外=Projector が書かないので `ReadModelTableLister` に入らない)。`devices` の `last_seen_at`・`app_version` 列は、新しい表へ値を写したうえで削除する(マイグレーション内で `insert … select` による写しだけ行う。データの補正ではなく列の移動。writer が1つに決まる)。この列を作り直しの比較から除く特例は不要になる。
- テスト: heartbeat が `device_heartbeats` に書き、`devices` の作り直しで消えない。stale 判定が新しい表を見る。マイグレーションで既存の値が写る(SQLite)。`ReadModelTableLister` に `device_heartbeats` が含まれない。

### 3. `company_calendar_day_sources` の検証
- 原因: `ReleaseReadModelChanges` の `id_only` が `id` 以外を生値で比較する。この表の列のうち、親(祝日ソースの設定など自動採番の主キー)を指す列と `created_at` は、作り直しで採番・時刻が変わるが意味は同じ。
- 方針: `id_only` の比較を `ReadModelFingerprinter` の正規化(時刻列の除外・自動採番の外部キーを参照先の内容のハッシュに置換)に揃え、**`id` 列だけ**を追加で除外する(UUID の主キーは通常は比較に含まれるので、この表だけ `id` を除く引数を足す)。これで意味的に同じ行は一致し、意味が変わった行だけ失敗する。テスト: 親の自動採番IDと `created_at` を変えて再生しても `id_only` が合格する/意味(日付・出典など)が変わると失敗する。

### 4. タイムゾーン
- 原因(推定。リハーサルの事実から): 作り直しは `stored_events.created_at`(DATETIME)の値を Carbon(アプリの `UTC`)で読み、`timestamp` 列へ文字列で書く。`timestamp` 列は MySQL のセッションのタイムゾーンで解釈・保存されるので、本番の運用時のセッション(本番の MySQL の既定。JST の見込み)と作り直し時のセッションが異なると、一律にずれる。同じセッションのタイムゾーンで運用と作り直しを行えば一致する(JST にすると消えたという報告と整合)。
- 方針: コードは変えない。docs/27 3.15 のリハーサル・本番手順に **リリース移行は運用と同じセッションのタイムゾーンで実行する**ことと、実行前の確認(`SELECT @@global.time_zone, @@session.time_zone, NOW(), UTC_TIMESTAMP();` を本番とリハーサル環境の両方で取り、一致させる)を足す。さらに `ReleaseMigrator` の事前検査に、セッションのタイムゾーンと `config('database.connections.mysql.timezone')`・`app.timezone` を出力し、MySQL のとき `@@session.time_zone` と `@@global.time_zone` が異なれば警告を出す(止めない)。ユーザーに本番の値の確認を依頼する(末尾)。

### 5. binlog・実行時間・メモリ
- 今回の隔離 MySQL は binlog 無効のため、binlog の容量のリハーサルにはなっていない。本番の `log_bin`・`max_binlog_cache_size` の確認と、binlog 有効の環境でのリハーサルは、ユーザーの確認事項として docs/27 3.15 に残す(コードは変えない)。

## 受け入れ条件
- 孤児行(親の無い休憩・日次計算)を含む本番相当の状態で、`events:migrate-release` の試し実行・本実行が合格し、孤児の件数が出力に出る。
- heartbeat の状態が作り直しで消えず、`devices` の検証に heartbeat の列が出てこない。
- `company_calendar_day_sources` の検証が意味の差分だけで失敗する。
- backend 全件 failed 0。

## 対象外
- 孤児が生まれた原因の修正(調査して報告するまで)
- 本番のタイムゾーン・binlog の確認(ユーザーが行う)

## ドキュメントへの影響
- docs/03(直接書いてよい観測値の表の例外)、docs/16(`device_heartbeats`・`devices` の列の削除)、docs/27 3.15(孤児の出力・タイムゾーンの確認・binlog)

## 検証方法
- backend: `DB_DATABASE=:memory: php vendor/bin/phpunit --no-progress` 全件(JSON の failed 0)。`ReleaseCompositeScenarioTest` に、孤児行(`attendance_breaks`・`attendance_daily_calculations` に親の無い行)・heartbeat つきの端末・親の自動採番IDと時刻が変わる祝日出典の行を含めて再実行する。

## 実装結果
未着手
