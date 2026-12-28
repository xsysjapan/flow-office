# 27. 本番(XSERVER)リリース手順

`backend/` `frontend/` `mcp/` の3アプリを、単一ドメインの `/flow-office` 配下にまとめて公開する
場合の手順。Docker上にXSERVER相当の環境(Apache + PHP + MySQL + SSH、常駐ワーカーなし)を構築し、
実際にSSH経由でこの手順を通してリハーサル済み(2026-07-19)。

## 1. 配置構成

同一ドメインの `/flow-office` 配下に3アプリをパス分けして配置する。

| パス | アプリ | 備考 |
|---|---|---|
| `/flow-office/` | `frontend/` | SPA。ドキュメントルート |
| `/flow-office/api` | `backend/` | Laravel API。マウントパス自体が`api`セグメントを兼ねる |
| `/flow-office/mcp` | `mcp/` | MCPサーバー。JSON-RPCエンドポイントはマウントパス直下(`/flow-office/mcp`) |

frontend・backend・mcpは同一オリジン(同一ドメイン)になるため、CORS設定は基本的に不要。

## 2. Apache設定

XSERVERの`public_html/flow-office/`配下にドキュメントルートを置き、`backend/public`・
`mcp/public`をAliasでマウントする(いずれも`public/`配下だけをWebから見せ、それ以外は
Web非公開のディレクトリに置く)。

```apache
# Aliasは宣言順にマッチする(最長一致ではない)。
# 限定的なパス(api, mcp)を、frontend用の一般的な/flow-officeより先に書くこと。
# 後に書くと、frontendのAliasが先にマッチしてapi/mcpへのリクエストを奪ってしまう。

Alias /flow-office/api /path/to/backend/public
<Directory /path/to/backend/public>
    Options -Indexes +FollowSymLinks
    AllowOverride All
    Require all granted
</Directory>

Alias /flow-office/mcp /path/to/mcp/public
<Directory /path/to/mcp/public>
    Options -Indexes +FollowSymLinks
    AllowOverride All
    Require all granted
</Directory>

# frontend(SPA)。上記2つより後に書く。
Alias /flow-office /path/to/frontend/dist
<Directory /path/to/frontend/dist>
    Options -Indexes +FollowSymLinks
    AllowOverride All
    Require all granted
    FallbackResource /flow-office/index.html
</Directory>
```

XSERVERの共有ホスティングでは`.htaccess`(`AllowOverride All`相当)経由でのApache設定変更が
基本のため、上記のAlias自体はサーバーパネル側のドキュメントルート設定機能、または契約プランに
応じた設定方法に読み替えること。

### ディレクトリ権限

デプロイ用ユーザーと実行時のWebサーバーユーザーが異なる場合、`storage/`・
`bootstrap/cache/`はどちらからも書き込めるようグループ共有にする。ただし
mcpの`storage/oauth-*.key`(Passportの鍵。`php artisan passport:keys`で生成)は**このディレクトリ単位の権限とは別に
600で厳格に保つ**こと(league/oauth2-serverが600/660以外だと明示的にエラーにする。775等に緩めると本番でMCPエンドポイントが500になる)。

## 3. backend/ のデプロイ手順

```
cd backend
composer install --no-dev --optimize-autoloader --no-interaction
cp .env.example .env   # 値は下記「.env設定」参照
php artisan key:generate
php artisan migrate --force
php artisan access-control:sync-catalog   # AccessControlCatalogに定義したFeature・Permissionを反映
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan storage:link
php artisan l5-swagger:generate
```

本番は`db:seed`を実行しないため、`AccessControlCatalog`
(`app/Domain/AccessControl/AccessControlCatalog.php`)にFeature・Permissionを追加しただけでは
本番DBへは反映されない。`access-control:sync-catalog`は追加専用(`updateOrInsert`のみ、既存の
Role・Feature割当は変更しない)で毎デプロイ実行しても安全なため、`activate-release.sh`から
`migrate --force`の直後に自動実行し、コードに追加するだけで管理画面(アクセス管理)の
一覧に反映されるようにしている。

### .env設定(抜粋、本番差分のみ)

```
APP_ENV=production
APP_DEBUG=false
APP_URL=https://example.com/flow-office/api
FRONTEND_URL=https://example.com/flow-office

# マウントパス自体が'api'セグメントを兼ねるため空にする(既定値'api'はローカル開発用)
APP_API_PREFIX=

DB_CONNECTION=mysql
DB_HOST=...
DB_DATABASE=...
DB_USERNAME=...
DB_PASSWORD=...

L5_SWAGGER_GENERATE_ALWAYS=false
MICROSOFT_MOCK_ENABLED=false   # 本番では設定しない(Entra ID資格情報はsystem_settingsで管理)
```

`config:cache`/`route:cache`/`view:cache`は、**.envを含む全設定を確定させた後に**実行すること。
.env変更後に再実行し忘れると古いキャッシュのまま動き、原因が分かりにくい不具合になる
(疑わしい挙動が出たら`config:clear && route:clear && view:clear`で一旦切り分ける)。

### 3.1 休暇まわりの連携変更(変更セット `20261009-keep-leave-work-type-on-edit`)のリリース手順

**本番で実施済み(コマンドは削除済み)**(変更セット`remove-finished-migration-commands`、ユーザーの回答、2026-11-24)。休暇の申請・残数・勤怠を
文脈間のイベント連携に切り替えたリリースで、既存データは`stored_events`の作り直し(`leave:rebuild-event-store`)で新しいイベント構成に変換して引き継いだ。
作り直しのコマンドと、移行前のバックアップから作り直す手順は廃止した(変換規則は`docs/changesets/20261009-keep-leave-work-type-on-edit/assets/event-rebuild-mapping.md`に残る)。
再実行は不要で、手順は残さない。

### 3.2 有給口座・付与予定のAggregateId分離(変更セット `20261021-paid-leave-aggregate-stream-id`)のリリース手順

**本番で実施済み(コマンドは削除済み)**(変更セット`remove-finished-migration-commands`、ユーザーの回答、2026-11-24)。有給口座・付与予定のイベントを、
社員IDとは別のストリームIDに分けるリリースで、過去のイベントは`leave:rekey-paid-leave-streams`で付け替えた。コマンドと手順は廃止した
(変換規則・検証の記録は変更セット`20261021-paid-leave-aggregate-stream-id`に残る)。

### 3.3 有給の年度はじめ一斉付与・付与日数の表の区分(変更セット `20261021-paid-leave-fiscal-mass-grant-and-auto-assessment` 段階1)のリリース手順

付与方式の初期値を「年度はじめに一斉付与」にし、付与日数の表を区分(通常/比例の週4〜1日)ごとに持たせ、一斉付与日を既定の
会社カレンダーの年度開始日に連動させるリリース。migrationはマスタの変更だけを行い、付与予定の作り直し(Job)は発行しない。
デプロイの後に、運用コマンドで作り直す。

1. `php artisan migrate --force`を実行する。次を行う。
   - `paid_leave_grant_rules.grant_cycle_type`の既定値を`mass_grant_month`にし、`mass_grant_month`列を削除する。
     既定のカレンダーの年度開始月と違う`mass_grant_month`を持つルールがあれば、ルール名と月を出力(コンソールと`storage/logs`)に出す。
     付与日が年度開始日に変わるので、出力の内容を確認する。
   - `paid_leave_grant_rule_steps.grant_category`を追加し、uniqueを(rule_id, grant_category, continuous_service_months)へ付け替える。
   - 勤務形態が比例に分類されるルールの表を`proportional_{N}`へ移し、表が空の全社ルールに法定の写しを入れ、初期の全社ルールの名前を
     「全社共通(年度はじめ一斉付与)」にする。
   - `paid_leave_fiscal_year_settings`を作り、今の既定の会社カレンダーから初期値を入れる。
1a. 影響を数える(個人を特定できる値は出さない)。手順1の直後、手順2の前に、SQLで件数だけを数える。
   - migrationの出力のルール名と月を控える(ルールの名前は個人情報ではない)。
   - 在籍中(`employment_status='active'`)・自動付与が有効(`paid_leave_auto_grant_enabled=1`)・入社日がある社員の数。
   - 付与予定の、状態ごとの件数。
   - 一斉付与の月が年度開始の月と違うルールに当たる社員の数は、SQLでは数えない(ルールの選び方が複雑なため)。付与予定画面の絞り込みと、手順2の出力の件数で確かめる。
   - 手順2の出力の件数(作り直した社員の数・付与予定日・日数が変わった行の数)と合わせて、ユーザーに報告する。社員への影響は、付与予定の作り直しを通じてしか出ない(手動の付与には影響しない)。
   - 詳しいSQLは、リハーサル手順書(`docs/changesets/20261024-paid-leave-release-rehearsal/assets/rehearsal-checklist.md`)の「4」「8」を参照する。
2. `php artisan paid-leave:schedule:reapply-policy`を実行する(運用コマンド画面からも実行できる)。全アクティブ社員の未確定の
   付与予定を、新しいルール・年度開始日で作り直す(個別修正の行も作り直す。付与済み・取消済みは変えない)。
   出力の「作り直した社員の数」と「付与予定日・日数が変わった行の数」を確かめる。付与済みの社員は、最後の付与済みの行を起点に
   次回が並ぶ。
3. 付与予定画面で、一斉付与日・日数(通常は法定の通常表、比例の社員は週日数に応じた比例表)を確認する。
   既存の比例のルールが要確認に後退していないこと。
- 戻し方: 付与予定は、ルール・年度開始日を戻して`paid-leave:schedule:reapply-policy`をもう一度実行すれば作り直せる。
  migrationの`down`は、列の既定値・区分・uniqueを戻すが、削除した`mass_grant_month`の値は戻らない(出力した内容を控えておく)。

### 3.4 運用コマンドの実行経路の切替(変更セット `20261025-read-model-rebuild-admin-command`)のデプロイ手順

運用コマンドの実行を、DBキュー(`RunAdminCommandJob`。`queue:work`の60秒で強制終了される)から、毎分起動する実行役
`admin-commands:run-pending`(`routes/console.php`)へ移した。`App\Jobs\RunAdminCommandJob`は削除されている。

1. 新しいコードを配備する(`php artisan migrate --force`。この変更でmigrationは増えない)。
2. `jobs`テーブルに残った`RunAdminCommandJob`の行を削除する(クラスが無いため、残ると`queue:work`で失敗し続ける)。
   `DELETE FROM jobs WHERE payload LIKE '%RunAdminCommandJob%';`(先に`SELECT COUNT(*)`で件数を確かめる)。
3. `admin_command_runs`に`queued`のまま残っている記録は、新しい実行役が次の起動で拾って実行する(`running`のまま残っているものは、
   実行役の起動時に「応答がないため失敗とみなしました」で失敗になる)。

### 3.5 所定労働時間の見直し(変更セット `20261114-prescribed-minutes-no-leave-reduction`)のリリース手順

日次の所定労働時間を休暇(半休)で減らさないようにし、フレックス・管理監督者の5区分を全て所定内にした。migrationは増えない。
デプロイ後、既存の日次計算を新しい計算にそろえる(運用コマンドは管理画面「運用コマンド」から実行できる)。

1. 新しいコードを配備する(`php artisan migrate --force`。この変更でmigrationは増えない)。
2. 「日次勤怠の一括再計算」(`attendance:recalculate-days`)を、対象期間・「週40時間の手動振分け(所定内からの振分け)がある日を対象外にする」に
   チェックを付け、「実際に記録する」は付けずに実行し、変わる日・除外される日の一覧を確かめる。
3. 問題なければ「実際に記録する」も付けて再実行する。週40時間の自動の振分けは再計算後に自動でやり直される。
4. 提出・承認・締め済みの月の汎用CSV/TSV・Excelに新しい値(勤務予定ベースの所定労働時間・所定労働日数)を出す場合のみ、
   「月次勤怠スナップショット再計算」(`attendance:recalculate-month-snapshots`)を実行する(freee連携は実行しなくても新しい値になる)。

### 3.6 バックオフィスタスクの割当イベントの分離(変更セット `20261122-backoffice-task-reassign`・`20261122-backoffice-assignment-migration-admin`)のリリース手順

**本番で実施済み(コマンドは削除済み)**(変更セット`remove-finished-migration-commands`、ユーザーの回答、2026-11-24)。`backoffice_task.assigned`を
「担当者の設定のみ」に改め、割当と同時の確認中への変化を`backoffice_task.status_changed`として分けて記録し直す`stored_events`の作り直しは、
運用コマンド「バックオフィス割当イベントの移行」(`backoffice:migrate-assignment-events`)で行った。コマンドと旧形式の検出器(作り直しの拒否)は削除した。
手順の記録は変更セット`20261122-backoffice-task-reassign`・`20261122-backoffice-assignment-migration-admin`に残る。

### 3.7 ReadModelの作り直しのずれの修正・中間版(変更セット `20261123-rebuild-drift-fixes`)のリリース手順

> **このリリースでは個別のコマンドを実行しない。** `events:migrate-release` 1本で実行する(3.15 の手順)。個別のコマンドは削除済み(履歴として残す。変更セット `20261204-test-speed-and-migration-cleanup` 論点B)。以下の個別コマンドの記述は履歴。

**このリリースでは、中間版を単独で配備しない**(`origin/main` から HEAD を1回で配備する。3.15)。下の中間版の配備と `events:migrate-release` の手順は、
中間版を先に配備する旧来の手順として残す。このリリースでは、3.15 の `events:migrate-release` の段2が同じ補正(一括操作の対象行IDと利用者の設定値)を行う。

ReadModelの作り直しが、ライブの内容と一致しない不具合(削除した行の子行の残り・カレンダー一括操作の対象行IDが作り直しのたびに変わる・自動採番IDを参照する列の比較)を直すリリース。
命名統一(3.8)より**先に**、改名前のコード(`cd1d40ce`)に本変更セットのコードを載せた「中間版」として配備する(必須)。
理由: 3.8の改名はずれがあると検証に失敗して戻る。一方、改名後のコードで補正コマンドを実行しても、旧項目名のイベントが残っている間は作り直しが拒否される。
過去の`calendar_bulk_operation.reverted`のID(`revertedTargetIds`・`excludedTargetIds`)と、利用者の作成系イベントのタイムゾーン・テナントID
(再生の時点の設定値を使わないためのキー。変更セット`20261124-user-projection-settings-at-replay`)は、運用コマンド`events:migrate-release`で
**まとめて1回**書き換える(`data-correction`)。2つの補正は別々に順に実行すると互いを止めるため、単独の`events:migrate-release`・
`events:migrate-release`は、相手の補正も必要な環境ではまとめのコマンドを案内して止まる。

実行は**管理画面の運用コマンドから**行う(管理者でログインする。補正の前でも、ログインと管理画面は動く)。実行中は`ReadModelRebuildRunService`のメンテナンスで
他の操作が止まるので、同時の書き込みは起きない。**`php artisan down`とSSHでの実行は不要**(配備そのものの短い停止は除く)。

実行の順:

1. 中間版を配備する(`php artisan migrate --force`)。
2. 管理画面の運用コマンドで「再生の決定性の補正」(`events:migrate-release`)を試し実行する(`--execute`を付けない。何も変更しない)。
   2つの補正の結果(書き換える件数・一括操作の対応表(旧ID→新ID)・タイムゾーン・テナントIDの補完とテナントIDの上書きの一覧・補えない値)を確かめる。
   対応が付かないID・補えない値があれば止めて人が確認する。
3. 結果をユーザーに示し、本実行の許可を得る。
4. 管理画面で「実行」する(`--execute`)。バックアップ表の作成 → 書き換え → 補正ログ → ReadModelの作り直し(1回)→ 検証を1つのトランザクションで行い、
   検証に失敗すれば戻る。この手順は作り直しを含むので、別に`read-models:rebuild`は実行しない。
5. 管理画面で「データの作り直し(ReadModel)」(`read-models:rebuild`)を試し実行し、変更のあるテーブルが0件(差分0)であることを確かめる。0件でなければ、ずれの表から原因を調べる。

- 本番の実行には、試し実行の結果を示したうえでユーザーの明示的な許可が要る。許可の日時と内容は、変更セット`20261123-rebuild-drift-fixes`・`20261124-user-projection-settings-at-replay`の「レビュー履歴」に記録する。
- 未補正のイベント(一括操作の取消イベントのIDがUUIDv5の再計算と一致しないもの、利用者の作成系イベントでタイムゾーン・テナントIDのキーが無いもの)が残っている間は、
  `read-models:rebuild`・`projections:rebuild`・管理画面の作り直しは拒否される(補正の前に作り直すと旧IDの行が消える、または未補正のイベントで例外になるため)。
  拒否の文言は、両方の補正が必要なら`events:migrate-release`、利用者の設定値だけなら`events:migrate-release`、一括操作だけなら`events:migrate-release`を案内する。
- 冪等: 補正済みなら2回目の試し実行は「対象なし」になる。
- **開発・ステージング・e2eのDBも、新しいコードにしたら`events:migrate-release`を実行する**(または`migrate:fresh --seed`で作り直す)。
  補正の前でも、集約の取り出し(ログイン等)は動く。止まるのは作り直しだけ。

### 3.8 真偽値の命名統一(変更セット `20261123-boolean-column-naming`)のリリース手順

> **このリリースでは個別のコマンドを実行しない。** `events:migrate-release` 1本で実行する(3.15 の手順)。個別のコマンドは削除済み(履歴として残す。変更セット `20261204-test-speed-and-migration-cleanup` 論点B)。以下の個別コマンドの記述は履歴。

**このリリースでは 3.15 の `events:migrate-release` 1本で実行する(個別のコマンドは管理画面から実行できない)。** 下の番号つきの手順のうち、
試し実行・本実行・作り直しの確認(手順4・5・7)と戻し方は 3.15 に従う。列の改名(migration)・基準値・配備・補正待ちは、3.15 の (c) の S0〜S5 と対応する。

列・イベント項目の真偽値の名前を命名ルール(`api-design`スキルの「命名」)に合わせ、`paid_leave_usages.confirmed` を削除するリリース。
列の改名(migration)と、`stored_events` の旧項目名の書き換え(運用コマンド`events:migrate-release`)を1回のメンテナンス窓で行う。
移行イベントは作らず、`stored_events`の行の`id`・集約ID・順序は変えない。書き換えの後に全ReadModelを作り直して検証する。
本番の実行の前に、リハーサルと試し実行の結果をユーザーに示して許可を得る(`data-correction`)。

止めるもの: 配備の後は、旧項目名のイベントが残る間、システムが「補正待ち」のメンテナンスに自動で入る
(変更セット`20261124-correction-pending-maintenance`。`php artisan down`・SSH・cron/キューの手動停止は使わない)。

- API: ログイン・認証(`auth/*`)、`auth/me`・`access/me`・`maintenance-status`・`onboarding/status`、運用コマンドの一覧・実行記録のGETと実行の依頼のPOSTだけが通り、
  他は503(`code=correction_pending`)になる。端末の打刻(`POST /device-punches`)も503になる(docs/23「補正待ちの間の端末」)。
- cron: `admin-commands:run-pending`(運用コマンドの実行役)だけが動き、他の定期処理は飛ばす(飛ばされた日次バッチは後から追い付かない。日次バッチの時刻(00:00〜03:00 と毎月1日03:00。3.15(f))を避けて配備・実行する)。
- 補正待ちの判定は、検出器(`LegacyBooleanPropertyDetector`・`LegacyUserSettingsDetector`・`LegacyCalendarBulkOperationTargetIdDetector`)のどれかが陽性か。
  結果は60秒キャッシュし、補正のコマンドが終わる(成功・失敗とも)とキャッシュを消す。補正の実行中は、従来の作り直しのメンテナンス(全API 503、GETの一部のみ)になる。
- MCPサーバーの受付は、`mcp/`が`backend/`のAPIを使う操作が503になるだけで足りる(別に止めない)。

事前条件: 旧項目名のイベントを読む過去の移行(休暇の作り直し等。3.1・3.2・3.6)は本番で実施済みで、コマンドは削除済みのため、事前の実行は要らない(開発・ステージングの古いDBは`migrate:fresh --seed`で作り直す)。

実行の順:

0. リハーサル(本番の複製DBで、この手順をすべて行う): 所要時間・ピークメモリを測る(本番は `log_bin` = `OFF` のため binlog の容量は対象外)。MySQL 5.7・セッションのタイムゾーン JST で行う(3.15 (b) 3)。試し実行で「補えない行」が出ないことを確かめる。
1. 中間版で基準値を取る(配備の前。新しいコードは旧項目名のイベントを読めないため、中間版で行う)。
   - 本番のDB全体と全ReadModelのテーブルのバックアップを取る(戻し方に使う)。
   - `php artisan read-models:rebuild --dry-run`で、変更のあるテーブルが0件であることを確かめる(既存のずれが0であること)。
     0件でなければ、ずれの表(テーブルごとの差分)を確認し、原因を特定するまで手順2以降に進まない(ずれたまま改名の`--execute`を実行すると検証に失敗して戻る)。
   - 下の「基準値のSQL」(旧列名)を実行し、結果を控える(基準値)。
2. 配備の前に、端末アプリの利用者(共有端末の利用者)へ、「配備から補正の完了まで(数分〜数十分の想定)は打刻できない。完了後に勤怠の編集で入力する」と案内する
   (端末アプリがこの間の503を、オフラインの打刻としてためるかは未確認。docs/23「補正待ちの間の端末」)。
3. frontendとbackendを同じ窓で配備する(管理画面の旧画面が旧名で送ると、新しいbackendは422を返す。論点10)。
   `php artisan migrate --force`を実行する。migrationは列の改名と`paid_leave_usages.confirmed`の削除を行う。削除の前に
   `is_confirmed <> confirmed`の件数をログ(`storage/logs`)に出すので控える(0件の想定。0件でなくても、ReadModelの作り直しで新しいProjectorの値に揃う)。
   配備が済むと、旧項目名のイベントが残っているため、補正待ちのメンテナンスに自動で入る。
4. 試し実行(管理画面): 管理者がログインし、運用コマンド画面で『真偽値のイベント項目名の書き換え』(`events:migrate-release`)を、`execute`を付けずに実行する(何も変更しない)。
   event_classごとの対象件数・補う件数(旧キーが無く既定値を補う行)・旧→新の例を確かめる。「補えない行」の表示があれば止めて人が確認する。
   件数と例をユーザーに示し、本実行の許可を得る。
5. 本実行(管理画面): 同じコマンドを`execute`を付けて実行する。
   待ち時間(`READ_MODEL_REBUILD_CLAIM_WAIT_SECONDS`、既定60秒)の後、トランザクションの前にバックアップ表
   (`stored_events_backup_YYYYMMDDHHMMSS`。出力に出る表名を控える)を作り、1つのトランザクションで「書き換え → ReadModelの作り直し → 検証」を行う。
   検証(変更のあったテーブルが0件)に失敗すれば全て戻る(バックアップ表は残る)。
   実行中は全利用者がメンテナンス中になる。
6. 検出器が0になると、補正待ちのメンテナンスが自動で解ける(補正のコマンドが終わるとキャッシュを消す。残っていれば最大60秒)。cron・キューも自動で再開する。
7. 検証(次の3つが揃うこと)。
   - 旧項目名のイベントが残っていない: 管理画面の運用コマンドで『ReadModelの作り直し』(`read-models:rebuild`)を試し実行(dry-run)し、「旧項目名の真偽値のイベント」で拒否されず、変更のあるテーブルが0件(差分0)であること。
   - 基準値と一致: 「基準値のSQL」を新しいコードで、列名を下の対応表で読み替えて実行し、手順1の基準値と件数が一致する。
     `paid_leave_usages`は旧`is_confirmed`が新`is_confirmed`、旧`cancelled`が新`is_cancelled`と一致すること。
   - 画面: 有給の指定・承認・取消、年5日取得義務の警告、勤怠Excelの有給残日数を1件ずつ確かめる(従来と同じ値になる)。
     端末アプリが使う打刻の応答に`is_offline`と`offline`の両方が返ることを、1件のテスト打刻で確かめる。

- 戻し方: **このリリースでは 3.15 の(d)に統一する。** 下の `RENAME TABLE`・`migrate:rollback --step=1` による戻し方は使わない。
  理由: `stored_events` の番号を振り直した後にバックアップ表を戻すと、それ以降に書かれたイベントを失う。`migrate:rollback --step=1` は最後の1本しか戻さず、
  18本を1バッチで流したこのリリースでは改名が戻らない。主キーの型の down は UUID の値があると失敗しうる。
  (番号つきの戻し方は、中間版を単独で配備する旧来の手順の記録として残す。)
- 本番で実行する前に、リハーサルの結果と試し実行(手順4)の件数・例をユーザーに示して許可を取る(`data-correction`スキル)。
  許可の日時と内容は、変更セット`20261123-boolean-column-naming`の「レビュー履歴」に残す。

列名の対応(基準値のSQLで使う。旧列名 → 新列名):

| 表 | 旧列名 | 新列名 |
|---|---|---|
| `paid_leave_usages` | `is_confirmed` | `is_confirmed`(変えない。`confirmed`は削除) |
| `paid_leave_usages` | `cancelled` | `is_cancelled` |
| `devices` | `allow_offline` | `allows_offline` |
| `devices` | `require_location` | `requires_location` |
| `devices` | `auto_detect_punch_type` | `punch_type_auto_detection_enabled` |
| `attendance_punches` | `offline` | `is_offline` |
| `company_calendars` | `allow_daily_holiday_override` | `allows_daily_holiday_override` |
| `work_styles` | `system_generated` | `is_system_generated` |
| `attendance_daily_calculations` | `core_time_violation` | `has_core_time_violation` |
| `group_types` | `primary_membership_required` | `requires_primary_membership` |
| `role_assignments` | `include_descendants` | `includes_descendants` |
| `leave_attendance_rate_days` | `attended` | `has_attended` |
| `special_leave_attendance_rate_days` | `attended` | `has_attended` |
| `leave_attendance_rate_attendance_days` | `clocked_out` | `has_clocked_out` |
| `special_leave_attendance_rate_attendance_days` | `clocked_out` | `has_clocked_out` |
| `authentication_key_device_rules` | `allow` | `allows_use` |
| `external_integration_connections` | `enabled` | `publishing_enabled` |
| `asset_number_rules` | `enabled` | `is_active` |
| `system_settings` | `prohibit_self_privileged_role_assignment` | `prohibits_self_privileged_role_assignment` |

基準値のSQL(旧列名。手順1で中間版の配備前のDBに対して実行する。結果は`列 / 値 / 件数`の行の一覧になる):

```sql
SELECT 'paid_leave_usages.is_confirmed' AS c, is_confirmed AS v, COUNT(*) AS n FROM paid_leave_usages GROUP BY is_confirmed
UNION ALL SELECT 'paid_leave_usages.cancelled', cancelled, COUNT(*) FROM paid_leave_usages GROUP BY cancelled
UNION ALL SELECT 'devices.allow_offline', allow_offline, COUNT(*) FROM devices GROUP BY allow_offline
UNION ALL SELECT 'devices.require_location', require_location, COUNT(*) FROM devices GROUP BY require_location
UNION ALL SELECT 'devices.auto_detect_punch_type', auto_detect_punch_type, COUNT(*) FROM devices GROUP BY auto_detect_punch_type
UNION ALL SELECT 'attendance_punches.offline', offline, COUNT(*) FROM attendance_punches GROUP BY offline
UNION ALL SELECT 'company_calendars.allow_daily_holiday_override', allow_daily_holiday_override, COUNT(*) FROM company_calendars GROUP BY allow_daily_holiday_override
UNION ALL SELECT 'work_styles.system_generated', system_generated, COUNT(*) FROM work_styles GROUP BY system_generated
UNION ALL SELECT 'attendance_daily_calculations.core_time_violation', core_time_violation, COUNT(*) FROM attendance_daily_calculations GROUP BY core_time_violation
UNION ALL SELECT 'group_types.primary_membership_required', primary_membership_required, COUNT(*) FROM group_types GROUP BY primary_membership_required
UNION ALL SELECT 'role_assignments.include_descendants', include_descendants, COUNT(*) FROM role_assignments GROUP BY include_descendants
UNION ALL SELECT 'leave_attendance_rate_days.attended', attended, COUNT(*) FROM leave_attendance_rate_days GROUP BY attended
UNION ALL SELECT 'special_leave_attendance_rate_days.attended', attended, COUNT(*) FROM special_leave_attendance_rate_days GROUP BY attended
UNION ALL SELECT 'leave_attendance_rate_attendance_days.clocked_out', clocked_out, COUNT(*) FROM leave_attendance_rate_attendance_days GROUP BY clocked_out
UNION ALL SELECT 'special_leave_attendance_rate_attendance_days.clocked_out', clocked_out, COUNT(*) FROM special_leave_attendance_rate_attendance_days GROUP BY clocked_out
UNION ALL SELECT 'authentication_key_device_rules.allow', allow, COUNT(*) FROM authentication_key_device_rules GROUP BY allow
UNION ALL SELECT 'external_integration_connections.enabled', enabled, COUNT(*) FROM external_integration_connections GROUP BY enabled
UNION ALL SELECT 'asset_number_rules.enabled', enabled, COUNT(*) FROM asset_number_rules GROUP BY enabled
UNION ALL SELECT 'system_settings.prohibit_self_privileged_role_assignment', prohibit_self_privileged_role_assignment, COUNT(*) FROM system_settings GROUP BY prohibit_self_privileged_role_assignment;

SELECT COUNT(*) AS paid_leave_usages_is_confirmed_mismatch FROM paid_leave_usages WHERE is_confirmed <> confirmed;
```

検証(手順7)では、同じSQLを新しいコード・新しい列名で実行する(左の列を対応表の新列名に置き換える。`paid_leave_usages`の`confirmed`の行は無い)。

### 3.9 月次勤怠の承認・差戻しをワークフローだけにする(変更セット `20261128-remaining-entrypoints` 論点8)のリリース手順

> **このリリースでは個別のコマンドを実行しない。** `events:migrate-release` 1本で実行する(3.15 の手順)。個別のコマンドは削除済み(履歴として残す。変更セット `20261204-test-speed-and-migration-cleanup` 論点B)。以下の個別コマンドの記述は履歴。

承認・差戻しの入口(`POST /attendance-months/{id}/approve`・`/return`)から、ワークフローの申請を持たない月を直接承認する分岐を外す。
ワークフローの申請が無い月は422「この月の申請が見つかりません。」になる(データ移行はしない)。リリースの前に、本番で
「提出済みでワークフローの申請が無い月」が0件であることを確かめる。

```sql
SELECT COUNT(*) AS submitted_without_workflow
FROM attendance_months m
WHERE m.status = 'submitted'
  AND NOT EXISTS (
    SELECT 1 FROM workflow_requests w
    WHERE w.subject_type = 'attendance_month' AND w.subject_id = m.id AND w.status = 'submitted'
  );
```

0でなければ、先にその月を(旧コードのまま)承認してもらってからリリースする。

### 3.10 差戻しを申請の最終の結果にする(変更セット `20261128-returned-is-final`)のリリース手順

> **このリリースでは個別のコマンドを実行しない。** `events:migrate-release` 1本で実行する(3.15 の手順)。個別のコマンドは削除済み(履歴として残す。変更セット `20261204-test-speed-and-migration-cleanup` 論点B)。以下の個別コマンドの記述は履歴。

差戻しは申請(ワークフロー)の最終の結果になり、提出も取消もできなくなる。再申請は新しいワークフロー(`workflow_requests.resubmission_of`が元を指す)。
`migrate`が`workflow_requests.resubmission_of`(nullable)を足す。データ移行はしない(今差戻し中のワークフローは、差戻しで終わった申請として扱う。
備品の貸出の既存の差戻しの行も補正しない)。リリースの前に、本番で次を確かめる。

(a) 「差戻しの後に同じワークフローが提出された」件数(種類ごと。0でなくても、旧コードが許していた並びで、作り直しで同じ状態になる)。

```sql
SELECT COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(d.event_properties, '$.subjectType')), 'null'),
                CONCAT('generic:', COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(d.event_properties, '$.requestTypeCode')), 'null'), '-'))) AS kind,
       COUNT(DISTINCT r.aggregate_uuid) AS returned_then_submitted
FROM stored_events r
JOIN stored_events s ON s.aggregate_uuid = r.aggregate_uuid AND s.event_class = 'workflow_request.submitted' AND s.id > r.id
JOIN stored_events d ON d.aggregate_uuid = r.aggregate_uuid AND d.event_class = 'workflow_request.drafted'
WHERE r.event_class = 'workflow_request.returned'
GROUP BY kind;
```

(b) 月次勤怠・経費・振替休日で、ワークフローだけが申請中に戻った不整合(上の並びのうち、ワークフローが申請中なのに業務側が申請中でないもの)が0件であること。
0でなければ、リリースを止めて相談する。

```sql
SELECT 'attendance_month' AS kind, COUNT(*) AS inconsistent
FROM workflow_requests w JOIN attendance_months m ON m.id = w.subject_id
WHERE w.subject_type = 'attendance_month' AND w.status = 'submitted' AND m.status <> 'submitted'
  AND EXISTS (SELECT 1 FROM stored_events r WHERE r.aggregate_uuid = w.id AND r.event_class = 'workflow_request.returned')
UNION ALL
SELECT 'expense_claim', COUNT(*)
FROM workflow_requests w JOIN expense_claims c ON c.id = w.subject_id
WHERE w.subject_type = 'expense_claim' AND w.status = 'submitted' AND c.status <> 'in_review'
  AND EXISTS (SELECT 1 FROM stored_events r WHERE r.aggregate_uuid = w.id AND r.event_class = 'workflow_request.returned')
UNION ALL
SELECT 'shift_swap_request', COUNT(*)
FROM workflow_requests w JOIN shift_swap_requests s ON s.id = w.subject_id
WHERE w.subject_type = 'shift_swap_request' AND w.status = 'submitted' AND s.status <> 'submitted'
  AND EXISTS (SELECT 1 FROM stored_events r WHERE r.aggregate_uuid = w.id AND r.event_class = 'workflow_request.returned');
```

開発のDB(`migrate:fresh --seed`)と既存のテストのデータでは、該当の並びは0件だった(2026-11-28)。

### 3.11 期間の休暇を1つの申請にする(変更セット `20261128-period-leave-request`)のリリース手順

> **このリリースでは個別のコマンドを実行しない。** `events:migrate-release` 1本で実行する(3.15 の手順)。個別のコマンドは削除済み(履歴として残す。変更セット `20261204-test-speed-and-migration-cleanup` 論点B)。以下の個別コマンドの記述は履歴。

**このリリースでは 3.15 の `events:migrate-release` 1本で実行する(個別のコマンドは管理画面から実行できない)。** 日の子テーブルと休暇ビュー・出勤率の表の作り直しは、
3.15 の `events:migrate-release` の作り直し(1回)で行われる。下の手順2(直後の `read-models:rebuild`)は、このリリースでは行わない。

`migrate`が、休暇の申請の日の子テーブル(`paid_leave_request_days`・`special_leave_request_days`・`compensatory_leave_request_days`)を作り、
休暇ビュー・出勤率のテーブルの一意のキーに `work_date` を足す。**データ移行はmigrationでは行わない**(データ補正の規則)。
既存の申請の日の行は、ReadModelの作り直しで、既存のイベント(旧イベントは `targetDate` 1つを日が1つの申請として読む)から作られる。

1. 新しいコードを配備する(`php artisan migrate --force`)。
2. (旧来の手順)配備の直後に「データの作り直し(ReadModel)」を実行する。このリリースでは、この作り直しは 3.15 の `events:migrate-release` に含まれる。
   その試し実行(3.15 の S6)で、変更のあるテーブルが日の子テーブル・休暇ビュー・出勤率のテーブル(と許可された表)だけであることを確かめる。
   作り直しまでの間は、既存の申請の `dates` が空で、休暇の一覧の日付での絞り込みと取得日数の集計に既存の申請が含まれない。このため、作り直しは配備と続けて行う。
3. 配備後の確認: 既存の休暇の申請(1日の申請・まとめて申請された兄弟)の一覧に日が出ること、取得日数(過去1年)が配備前と同じであること。

### 3.12 付与ルール・付与表のイベント化(変更セット `20261128-grant-rules-events` 論点3b)のリリース手順

> 本番の移行は 3.15(統合手順)で行う。この節は個別の手順の旧来の記録。

> **このリリースでは個別のコマンドを実行しない。** `events:migrate-release` 1本で実行する(3.15 の手順)。個別のコマンドは削除済み(履歴として残す。変更セット `20261204-test-speed-and-migration-cleanup` 論点B)。以下の個別コマンドの記述は履歴。

**このリリースでは 3.15 の `events:migrate-release` 1本で実行する(個別のコマンドは管理画面から実行できない)。** 下の番号つきの手順1〜6は、
個別の運用コマンド「付与ルール・付与表のイベント化」(`events:migrate-release`)で移行した旧来の手順。このリリースでは 3.15 の(c)に従う(段4の付与ルール)。

有給・特別休暇の付与ルール、有給の法定の付与表(通常・比例)を、Command → イベント → Projector の形にする。既存の行は、
管理画面の運用コマンド「付与ルール・付与表のイベント化」(`events:migrate-release`)で、作成・版の公開のイベントにする(`data-correction`)。
マイグレーションは主キーの型(整数 → 文字列)を変えるだけで、データは補正しない。

**補正待ちの間の挙動**: 親のイベントが無い付与ルール・付与表の行が残っている間は、`CorrectionPendingService`が補正待ちとして、
ログイン・認証・管理画面の運用コマンドの一覧と実行の依頼以外のAPIを503にする。定期処理は`admin-commands:run-pending`以外が止まる。
作り直し(`read-models:rebuild`と、`ReadModelRebuilder::rebuild`を呼ぶ他の補正のコマンド)は、旧形式の行が残る間は`ReadModelRebuilder::rebuild`が拒否する
(行が消えて戻らないため)。拒否の文言は、リリース移行(`events:migrate-release`)を案内する。

1. 新しいコードを配備する(`php artisan migrate --force`)。配備の直後は補正待ちになる(管理者はログインして管理画面を使える)。
2. 管理画面の運用コマンド「付与ルール・付与表のイベント化」を**試し実行**する(`--execute`を付けない。何も変更しない)。
   出力の対応表(旧ID → 新しいID)・対象の件数・「検証に失敗」が無いことを確かめる。試し実行は本実行と同じ処理を通してからロールバックするため、合格すれば本実行も通る。
3. 試し実行の結果を**ユーザーに示し、本番での本実行の許可を得る**。日次バッチの時刻(00:00〜03:00・毎月1日03:00。3.15(f))を避ける(全利用者がメンテナンス中になる)。
4. 許可を得たら、管理画面で本実行する(`--execute`)。バックアップ表(`stored_events_backup_grantrules_*`)が作られる。
   合格すれば、作り直しを含めて1トランザクションでコミットされ、補正待ちが解ける。失敗すれば全て戻り、バックアップ表は残る(何も変わらない)。
5. 本実行の後の確認: 管理画面で「データの作り直し(ReadModel)」の試し実行を行い、付与ルール・付与表の表に変更が無い(差分0)ことを確かめる。
   同じ運用コマンドを2回目に実行すると「対象なし」になる(冪等)。
6. 変更セットの「実装結果」に、試し実行の差分と本実行の結果(日時・件数・バックアップ表の名前)を書く。

- 作成の時刻は行の作成時刻、更新の履歴は残っていないため、今の内容を作成時点の内容として記録する(過去の事実が決められない部分)。
  特別休暇のルールの作成者は空になる(旧い行には記録が無い)。
- 補正の後は、全環境で済んだら運用コマンドと専用の部品を削除する変更セットを作る(前例: `20261124-remove-finished-migration-commands`)。

### 3.13 ワークフローの対応表と申請時点の設定(変更セット `20261129-workflow-link-tables`)のリリース手順

> 本番の移行は 3.15(統合手順)で行う。この節は個別の手順の旧来の記録。

> **このリリースでは個別のコマンドを実行しない。** `events:migrate-release` 1本で実行する(3.15 の手順)。個別のコマンドは削除済み(履歴として残す。変更セット `20261204-test-speed-and-migration-cleanup` 論点B)。以下の個別コマンドの記述は履歴。

**このリリースでは 3.15 の `events:migrate-release` 1本で実行する(個別のコマンドは管理画面から実行できない)。** 下の番号つきの手順は、
個別の運用コマンド「申請時点のバックオフィス設定のイベント化」(`events:migrate-release`)で移行した旧来の手順。
このリリースでは 3.15 の(c)に従う(段3の申請時点のバックオフィス設定。基準A・基準B・V2・V3 の確認は 3.15 の S0・S9 に含まれる)。

他の文脈(備品・バックオフィス)が`workflow_requests`・`request_types`を直接読むのをやめ、業務ごとの対応表(イベントから作る派生データ)で引くようにする。
併せて、起票イベント(`workflow_request.drafted`)に申請時点のバックオフィスの設定(`backofficeTaskSettings`)を入れる。既存の起票イベントには無いため、
管理画面の運用コマンド「申請時点のバックオフィス設定のイベント化」(`events:migrate-release`)で、移行の時点の申請種別マスタの値を足す(`data-correction`)。
追加するのは表の新設(マイグレーション `2026_11_29_000060`・`000061`)だけで、マイグレーションはデータを補正しない。

**補正待ちの間の挙動**: 申請種別マスタを持つ起票イベントで、申請時点の設定が無いものが残る間は、`CorrectionPendingService`が補正待ちとして、
ログイン・認証・管理画面の運用コマンドの一覧と実行の依頼以外のAPIを503にする(定期処理は`admin-commands:run-pending`以外が止まる)。
作り直し(`read-models:rebuild`と`ReadModelRebuilder::rebuild`を呼ぶ他の補正)は、旧い起票イベントが残る間は拒否する(承認でバックオフィスのタスクが
作られなくなるため)。移行コマンドだけが拒否を外せる。
**メンテナンス対象(`MAINTENANCE_COMMANDS`)に載せる理由**: 移行は`stored_events`の本体を書き換えて作り直すため、実行の間に承認・差戻し・取消が走ると、
作り直しの結果と検証が合わなくなる。メンテナンス表示で他の操作を止め、実行中の書き込みが済むのを待つ(`claim_wait_seconds`)。

**順序(必ずこの順で行う)**:
1. **基準値を旧いコードで取る**(配備の前。旧いコードの`workflow_requests`を基準にする。新しいコードは旧い起票イベントを読めても、基準は旧い状態で取る):
   ```sql
   -- 基準A: 備品の貸出申請(資産IDがあるもの)
   SELECT COUNT(*) FROM workflow_requests w JOIN request_types t ON t.id = w.request_type_id
    WHERE t.code = 'asset_loan' AND JSON_UNQUOTE(JSON_EXTRACT(w.form_data, '$.asset_id')) IS NOT NULL
      AND JSON_UNQUOTE(JSON_EXTRACT(w.form_data, '$.asset_id')) <> 'null';
   -- 基準B: バックオフィスのタスクを作る申請(承認済み・下書きを含む)
   SELECT COUNT(*) FROM workflow_requests w JOIN request_types t ON t.id = w.request_type_id WHERE t.requires_backoffice_task = 1;
   ```
2. **新しいコードを配備する**(メンテナンスを開始する。配備の直後は補正待ちになる)。マイグレーションが配備で自動に走り、2つの表を空で作る。
   移行コマンドは新しいコードに含まれるため、新しいコードで動かす。
3. 管理画面の運用コマンド「申請時点のバックオフィス設定のイベント化」を**試し実行**する(`--execute`を付けない。何も変更しない。
   作り直しと検証まで行ってロールバックするため、合格すれば本実行も通る)。出力の件数・対応の一覧・「検証に失敗」が無いことを確かめる。
4. 試し実行の結果を**ユーザーに示し、本番での本実行の許可を得る**。本番DBのバックアップ(ダンプ)を取る。日次バッチの時刻(00:00〜03:00・毎月1日03:00。3.15(f))を避ける。
5. 許可を得たら、管理画面で本実行する(`--execute`)。`stored_events_backup_wfdrafted_*`(起票イベントのバックアップ表)が作られる。
   合格すれば、起票イベントの書き換え・作り直し・検証を1トランザクションでコミットし、補正待ちが解ける。失敗すれば全て戻り、バックアップ表は残る(何も変わらない)。
   同じ運用コマンドを2回目に実行すると「対象なし」になる(冪等)。
6. 管理画面の「データの作り直し(ReadModel)」を試し実行し、差分0を確かめる(`read-models:rebuild --dry-run` と同じ)。
7. 対応表と`workflow_requests`の突き合わせ(下のSELECT。いずれも0件であること)。基準A・Bと比べる(表の件数: `asset_loan_workflow_links` = 基準A、
   `backoffice_workflow_task_settings` = 基準Bのうちマスタが「タスクあり」の申請の数):
   ```sql
   SELECT COUNT(*) FROM asset_loan_workflow_links l LEFT JOIN workflow_requests w ON w.id = l.workflow_request_id
    WHERE w.id IS NULL OR w.request_type_id IS NULL;                               -- 0
   SELECT COUNT(*) FROM backoffice_workflow_task_settings s LEFT JOIN workflow_requests w ON w.id = s.workflow_request_id
    WHERE w.id IS NULL OR BINARY w.title <> BINARY s.title;                        -- 0
   SELECT COUNT(*) FROM workflow_requests w JOIN request_types t ON t.id = w.request_type_id
    LEFT JOIN backoffice_workflow_task_settings s ON s.workflow_request_id = w.id
    WHERE t.requires_backoffice_task = 1 AND s.workflow_request_id IS NULL;        -- 0(移行のあとにマスタを変えた申請は差が出るため、その申請を確かめる)
   ```
8. 確認が済んだら、メンテナンスを解除する。承認・差戻し・取消は、移行の間(メンテナンス中)には行わない。

- 申請時点の値の限界: 移行は、過去の起票時点のマスタの値を知らない(マスタの履歴が無い)ため、移行の時点の値を入れる。
  移行の前に申請種別マスタを変えていた場合、旧い申請のタスクの処理区分・遷移は移行の時点の値になる(承認済みの既存のタスクは、作成のイベントのとおり変わらない)。
- 変更セットの「実装結果」に、基準値・試し実行の差分・本実行の日時・件数・バックアップ表の名前・突き合わせの結果を書く。

### 3.14 特別休暇の種別のイベント化(変更セット `20261129-special-leave-type-events`)のリリース手順

> 本番の移行は 3.15(統合手順)で行う。この節は個別の手順の旧来の記録。

> **このリリースでは個別のコマンドを実行しない。** `events:migrate-release` 1本で実行する(3.15 の手順)。個別のコマンドは削除済み(履歴として残す。変更セット `20261204-test-speed-and-migration-cleanup` 論点B)。以下の個別コマンドの記述は履歴。

**このリリースでは 3.15 の `events:migrate-release` 1本で実行する(個別のコマンドは管理画面から実行できない)。** 下の番号つきの手順は、
個別の運用コマンド「特別休暇の種別のイベント化」(`events:migrate-release`)で移行した旧来の手順。このリリースでは 3.15 の(c)に従う(段4の特別休暇の種別)。

特別休暇の種別(`special_leave_types`)を、1種別=1集約のイベント(`special_leave_type.created`・`.updated`)にし、種別IDを文字列(UUID)にする。
既存の種別の行と、種別IDを参照するイベント(付与ルールの作成・申請・付与・消化)の数字の参照は、管理画面の運用コマンド
「特別休暇の種別のイベント化」(`events:migrate-release`)で移行する(`data-correction`)。マイグレーション
`2026_11_29_000070`は型の変更だけを行い、データは補正しない(値は '1','2' のまま)。

**個別に実行した場合の移行の関係(旧来の手順)**: 付与ルール・付与表(`events:migrate-release`)・申請時点のバックオフィス設定
(`events:migrate-release`)・特別休暇の種別(`events:migrate-release`)は、それぞれが
処理する旧い行だけを作り直し、他の移行が処理する旧い表は作り直さずに**保持する**(`ReadModelRebuilder::rebuild()`の許可の集合。
保持する表を書くProjectorは再生しない)。保持の対象になるのは破壊的な旧い表(付与ルール・付与表、特別休暇の種別)だけ。
**申請時点の設定(Drafted)の移行は、付与ルール・種別の移行より先に行う**: Drafted は非破壊の保留のため、その移行が未了の間は付与ルール・種別の移行が拒否される
(「順序は問わない」は誤り。`LegacyWorkflowDraftedDetector`・`RebuildBlockers::preservedTables`)。付与ルールと種別の間は、順序を問わない。
このリリースでは、3つの移行は `events:migrate-release` の中で定まった順に行われる(3.15)。

**補正待ちの間の挙動**: 旧い種別の行、または数字の種別IDを持つイベントが残る間は、`CorrectionPendingService`が補正待ちとして、
ログイン・認証・管理画面の運用コマンドの一覧と実行の依頼以外のAPIを503にする。作り直し(`read-models:rebuild`と、`ReadModelRebuilder::rebuild`を呼ぶ補正)は、
旧い種別が残る間は拒否する(種別の表が消えて戻らないため。移行の作り直しだけが、自分の検出器を処理対象にして拒否を外す)。

**順序(個別に実行する旧来の手順)**: 申請時点の設定(3.13)を最初に行い、その後に付与ルール→特別休暇の種別の順で行う(付与ルールと種別の順は逆でも同じ最終状態になる)。以下は付与ルールを先に行う場合の手順。

1. 新しいコードを配備する(`php artisan migrate --force`)。配備の直後は補正待ちになる(管理者はログインして管理画面を使える)。
2. 管理画面の運用コマンド「付与ルール・付与表のイベント化」(`events:migrate-release`)を試し実行し、本実行する(3.12の手順)。
3. 管理画面の運用コマンド「特別休暇の種別のイベント化」(`events:migrate-release`)を**試し実行**する(`--execute`を付けない。何も変更しない)。
   出力の対応表(旧ID → 新しいUUID)・対象の件数・保持する表・「検証に失敗」「対応表に無い種別IDを参照するイベント」が無いことを確かめる。
4. 試し実行の結果を**ユーザーに示し、本番での本実行の許可を得る**。本番DBのバックアップ(ダンプ)を取る。日次バッチの時刻(00:00〜03:00・毎月1日03:00。3.15(f))を避ける。
5. 許可を得たら、管理画面で本実行する(`--execute`)。`stored_events_backup_sltypes_*`(バックアップ表)が作られる。
   合格すれば、作成のイベントの追加・番号の振り直し・参照の読み替え・作り直し・検証を1トランザクションでコミットし、補正待ちが解ける。
   失敗すれば全て戻り、バックアップ表は残る(何も変わらない)。同じ運用コマンドを2回目に実行すると「対象なし」になる(冪等)。
6. 管理画面の「データの作り直し(ReadModel)」を試し実行し、差分0(特別休暇の種別の表を含む)を確かめる。

- 作成のイベントの発生時刻は、行の作成日時と、その種別を参照する最古のイベントの時刻の早い方(参照より前に置く)。
  種別の更新の履歴は無いため、今の内容を作成時点の内容として記録する(過去の事実が決められない部分)。
- 移行の間(配備から本実行まで)の表示: 付与ルールの移行を後にした場合、特別休暇の付与ルールの表は、種別の移行の後も旧い種別IDのまま保持される
  (付与ルールの移行で作り直す)。補正待ちの間は全利用者の操作が止まるため、利用者には見えない。
- 補正の後は、全環境で済んだら運用コマンドと専用の部品を削除する変更セットを作る(前例: `20261124-remove-finished-migration-commands`)。

### 3.15 このリリースのデータ移行(統合手順)

> **移行は完了済み。実装は削除済み(コミット `7a1fbea` から参照)**。以下の手順・用語(`events:migrate-release`・補正待ち・検出器・`RebuildBlockers`・`CorrectionPendingService` 等)は履歴として残す。
> 旧形式のDB(古い開発・ステージング・e2e)は `php artisan migrate:fresh --seed` で作り直す。`read-models:rebuild` は旧形式の検出による拒否をしない。
> 削除した旧実装の参照: `git show 7a1fbea:backend/app/Domain/EventSourcing/Rebuild/ReleaseMigrator.php` など。
> `ReadModelOrphans`(孤児行の除外)を削除したため、本番の孤児行(下の (g) 12。27件)は、最初の `read-models:rebuild` の `changed_tables` に出る。想定の差分である(ただし 2026-12-05 に本番で実行した調査 SQL〔B11〕の結果は 0 件で、本番に孤児は無いため、孤児による差分は出ない想定。差分が出た場合は、調査後に孤児が生まれた可能性があるので原因を調べる)。孤児の調査SQL(B11)はその前に実行する(`docs/changesets/release-order-20261205.md`)。
> 変更セット: `docs/changesets/20261205-release-migration-removal/spec.md`。

このリリースは、`origin/main` から HEAD を**1回の配備**で入れ、旧形式のデータを**運用コマンド `events:migrate-release` 1本**で補正する。
3.7〜3.14 の個別の手順は、この統合手順に置き換わる(個別の手順は、個別のコマンドで移行した旧来の記録として残す)。
統合の設計: 変更セット `20261129-migration-review-fixes`(1本のリリース移行・1トランザクション・作り直し1回・全段の検証の和)。
実行は、この節の (c) の順に行う。

**配置**: frontend を同じリリースで配置する(先に backend だけを上げない)。backend の配備と frontend の配置は同じ作業として同時に行い、§4 の frontend の配置も含める。

#### (a) 概要

このリリースで移行されるもの。`events:migrate-release` は、次の段を**1つのトランザクションの中で**この順に行う。

| 段 | 対象(節) | 内容 | 結果の表示 |
|---|---|---|---|
| 1 | 真偽値の旧項目名(3.8) | `stored_events` の旧項目名のキーを新しい名前へ改名する。旧キーの無い行には既定値を補う(`BooleanPropertyConverter::RULES`) | 書き換え・補う |
| 2 | 一括操作の対象行ID(3.7) | `calendar_bulk_operation.reverted` の対象行ID(`revertedTargetIds`・`excludedTargetIds`)を新しい体系へ読み替える | 書き換え |
| 2 | 利用者の設定値(3.7) | 利用者の作成系イベントにタイムゾーン・テナントIDを記録する。値が決められない行があれば止める | 書き換え・補えない(0であること) |
| 3 | 申請時点のバックオフィス設定(3.13) | 起票イベント(`workflow_request.drafted`)に、移行の時点の申請種別マスタのバックオフィス設定を足す | 書き換え |
| 4 | 付与ルール・付与表(3.12) | 作成・版の公開のイベントを過去の時刻で追加し、行のIDを文字列(UUID)にする | 作るイベント |
| 4 | 特別休暇の種別(3.14) | 種別の作成イベントを追加し、種別IDを数字からUUIDへ。種別IDを参照するイベント(付与ルールの作成・申請・付与・消化)と、起票イベントの `formData` を読み替える | 作るイベント・参照 |

段4の2つは、`stored_events` の番号の振り直しを1回にまとめて書く。全段の後に、ReadModelを**1回だけ**作り直し、検証する。

- **破壊的か**: 破壊的。`stored_events` の本体を書き換える(`event_properties` の改名・行の追加・`id` の振り直し)。補正ログ(`stored_event_corrections`)も付け替える。
  削除の補正ログが1件でもあれば、移行は何も変えずに止まる。
- **本番での許可**: 必要。試し実行の結果(段ごとの件数・補えない件数・変わる表の一覧)をユーザーに示し、本実行の許可を得てから行う(`data-correction`)。
- **戻し方**: 配備前のDBダンプの復元と `current` の切り替え((d))。本実行の前に作るバックアップ表は、この戻しには使わない。
- **新設の派生テーブル**: このリリースで新設した派生テーブル10つ(休暇の申請の日の子テーブル3・ワークフローの対応表5・申請時点のバックオフィス設定1・勤怠の振替休日ビュー`attendance_shift_swap_requests`1。既存の申請中・承認済みの振替休日から作られる)は、作り直しで初めて埋まる。
  配備の直後は空で、作り直しの前に0行であることを検証が確かめる。
- **行IDの変化**: `company_calendar_day_sources` の行IDは、作り方を番号に依存しない鍵へ変えたため、この作り直しで一度だけ置き換わる(行IDの列以外は一致すること。親の自動採番IDと `created_at` も作り直しで変わりうるため比べない)。
- **作り直しの検証**: 作り直しで変わってよい表は、段が許可する表の和(`ReleaseReadModelChanges`)に限る。休暇ビュー・出勤率の表(3.11)は件数の突き合わせだけを行う。
  それ以外の表が変われば、全て戻して失敗する。
- **孤児行(作り直しで消える行)**: 親の無い子の行(休憩・日次計算。(g) 12)は、イベントから導出できないため作り直しで消える。移行は作り直しの前に表ごとに孤児の数を数えて出力し(`孤児 N 行(表): イベントから導出できないため作り直しで消えます。`。孤児の無い表は出さず、全て無ければ `孤児行: なし`)、比較は孤児を除いて行う。
  孤児を除いた内容が一致し、行数の減少が孤児の数と一致すれば合格とする。孤児以外の行が変わった・欠けた場合は、従来どおり失敗する。
- **マイグレーション(18本)**: このリリースの migration は18本(`2026_11_23_000001`・`2026_11_28_000010`〜`000040`(5本)・`2026_11_29_000010`〜`000070`(10本)・`2026_12_04_000010`・`000020`(2本))。`migrate --force`(S4)で、`current` の切り替えの前に流れる。
  - `2026_12_04_000010`(端末の疎通確認の表): `devices.last_seen_at`・`app_version` を新しい表 `device_heartbeats` へ写してから、`devices` の2列を削除する(列の移動のみ。値の補正はしない)。疎通確認(`POST /devices/heartbeat`)はこの表へ直接書く。Projector が書かないので作り直しの対象外で、作り直しで値は消えない(docs/16・docs/03 3.2)。
  - `2026_12_04_000020`(時刻列の ON UPDATE。MySQL のみ): `stored_events.created_at`・`stored_event_corrections.applied_at` から `ON UPDATE CURRENT_TIMESTAMP` を外す(型・NULL可否・既定値・既存の値は変えない)。移行より前に流す。ON UPDATE が残っていると移行は何も変えずに中止する((g) 11)。
- **冪等**: 本実行の後は全ての検出器が0になり、2回目は「対象なし」を返して何も変えない。

#### (b) リリース前の確認

1. **旧コードでの作り直しの試し実行(既存のずれの基準)**: 配備の前に、本番(`origin/main` のコード)で `php artisan read-models:rebuild --dry-run` を実行し、変わるテーブルを記録する。
   0件でなければ、そのテーブルが HEAD の作り直しのずれの修正(変更セット `20261123-rebuild-drift-fixes`)で直るものかを確かめる。
   直らない表が許可の外にあると、(c) の S6 の検証で失敗して戻るので、配備の前に止めて相談する。
2. **配備前のSQL(本番DB・旧コード。読むだけ)**: 次を取って控える。
   - 3.9 の SQL(提出済みでワークフローの申請が無い月。0件であること)
   - 3.10 の (a)(b) の SQL((b) は0件であること。(a) の件数は控える)
   - 3.8 の「基準値のSQL」(旧列名)。3.15 の V1 の比べる相手
   - 3.13 の基準A・基準B(`asset_loan_workflow_links`・`backoffice_workflow_task_settings` の件数の比べる相手)
   - `snapshots` の件数(0であること)と、`admin_command_runs` の `queued`・`running` の件数(0であること)。有給付与予定の判定(`paid-leave:assess-schedules`)も `queued`・`running` でないこと
3. **本番の複製DB(MySQL)でのリハーサル(必須。未実施)**: (c) の手順を、本番の複製で最後まで通す。次を記録する。
   - 各段の所要時間: `migrate --force`・ダンプ・`events:migrate-release` の試し実行と本実行(上限は `READ_MODEL_REBUILD_TIME_LIMIT_MINUTES`、既定180分。超えると全て戻る)
   - ピークメモリ(OSの計測。例: `/usr/bin/time -v php artisan events:migrate-release`)
   - **本番の MySQL の実測値(2026-12-04、ユーザー確認)**: バージョン 5.7.27、`@@global.time_zone` = `@@session.time_zone` = `SYSTEM`(OS は JST。`NOW()` が JST、`UTC_TIMESTAMP()` が UTC)、`log_bin` = `OFF`(`max_binlog_cache_size` は既定値で、binlog が無効なので1トランザクションの binlog の容量の問題は起きない)。`explicit_defaults_for_timestamp` = `0`。`SHOW CREATE TABLE` の結果、`stored_events.created_at`・`stored_event_corrections.applied_at` は `timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` で作られている(移行 `2026_12_04_000020` で ON UPDATE を外す。(g) 11)。
   - **リハーサル環境は本番に合わせる**: MySQL **5.7**(CTE・ウィンドウ関数・`ADD COLUMN IF NOT EXISTS` など 8.0 の構文が 5.7 で使えないため、バージョンが違うと本番で初めて失敗する)、セッションのタイムゾーンは **JST**(`SYSTEM` で OS が JST、または `--default-time-zone='+09:00'`)。タイムゾーンが UTC だと、作り直し後の `timestamp` 列が一律に +9時間ずれて検証が失敗する(運用のセッションと同じタイムゾーンで実行する)。実行前に `SELECT VERSION(), @@global.time_zone, @@session.time_zone, NOW(), UTC_TIMESTAMP();` を本番とリハーサル環境で取って一致を確かめる。`events:migrate-release` は実行の最初(作り直しの前)にもこの値を「タイムゾーンの確認(事前検査)」として出力し、`@@session.time_zone` と `@@global.time_zone` が異なれば警告する(止めない)。文字コードは utf8mb4 とし、照合順序も本番と同じものにする(`SELECT @@character_set_database, @@collation_database;` を本番とリハーサルで取って一致を確かめる)。
   - binlog が有効な環境で実行する場合に限り `max_binlog_cache_size`・`binlog_format` を確認する(本番は `log_bin` = `OFF` なので対象外)。
   - 試し実行で変わった表(S6)が、許可の外の表を含まないこと。本実行のバックアップ表の件数が元の表と一致すること
   - **リハーサルの確認(本番ダンプでの件数・事実)**:
     - 孤児: 試し実行と本実行の出力の「孤児 N 行」が、`attendance_breaks` 8・`attendance_daily_calculations` 19 と一致すること(本番ダンプの件数)。作り直し後の行数は休憩 321→313、日次計算 358→339(差は孤児の数と一致する)。
     - 端末の疎通確認: 作り直しの後も `device_heartbeats` の値が残ること。`devices` の検証に `last_seen_at`・`app_version` が出ないこと。
     - タイムゾーン: 出力の「タイムゾーンの確認(事前検査)」で `@@session.time_zone` と `@@global.time_zone` が一致し、警告が出ないこと。作り直し後の `timestamp` 列が一律に +9時間ずれないこと。
     - AUTO_INCREMENT: 本実行の直後(利用者の操作の前)に `SHOW TABLE STATUS LIKE 'stored_events';` の `Auto_increment` が `SELECT MAX(id) FROM stored_events;` の値 + 1 と一致すること(出力の「AUTO_INCREMENT の同期」の文と同じ値)。
     - 復元: 複製DBは S3 と同じ `--default-character-set=utf8mb4` のダンプを、`mysql --default-character-set=utf8mb4 <リハーサルのDB名> < <ダンプのファイル>` で復元する。
   - **1トランザクションが通らない場合の予備案**: 2段に分ける。T1 は段1〜3を書き換えて作り直す(付与ルール・特別休暇の種別の表は保持する)。T2 は段4を1回の番号の振り直しで行い作り直す。
     **この予備案はコードが未実装**(この変更の対象外)。リハーサルで通らなかった場合は、開発に連絡し、切り替えを決めてからこの節を直す。
4. **XSERVER の MySQL での長時間の処理(未確認・ユーザー確認事項)**: 1トランザクションは数十分〜数時間になりうる。次を XSERVER の仕様で確かめる。
   (i) 数時間の CLI プロセス(SSH の実行、および管理画面の実行役が起動するプロセス)が途中で止められないか。(ii) 1トランザクションの undo ログ・ロックの保持時間(InnoDB の `innodb_lock_wait_timeout` は他の処理がこの表を待つ側の話で、移行は補正待ちで他の書き込みが止まっているので問題になりにくい)。(binlog は本番で `log_bin` = `OFF` のため、`max_binlog_cache_size` の変更は不要。)
   不可なら、予備案(2段)を最初から使う。
5. **窓の長さと補正待ちの許容時間(ユーザー確認事項)**: 窓は、ダンプ・配備・試し実行・本実行(バックアップ表を含む)・検証を含む。作り直しは試し実行と本実行で各1回。
   リハーサルの合計時間を窓の長さとする。補正待ちの間は全APIが503になり打刻もできないので、その許容時間をユーザーに確認する。
6. **`php artisan down` の使用(ユーザー確認事項)**: 旧コードと新しいスキーマが同時に動く区間(`migrate --force` から `current` の切り替えまで)では、旧コードが改名後の列を読めず失敗する。
   `deploy/scripts/activate-release.sh` は `current` を切り替える前に migrate を実行するため、この区間だけ `php artisan down --retry=60` を使う(下の (c) の S2・S5)。
   補正待ちは `current` の切り替えの後に始まるので、切り替えの後は `up` して補正待ちに任せる。`down` の間は、スケジューラーと管理画面の実行役も止まる。
   3.8 の「`down` を使わない」の例外になるため、ユーザーの承認が要る。
   - 方式A(既定): 配備の区間だけ `down`。本実行は管理画面から行い、補正待ちが解けると自動で開く。
   - 方式B(代案): 本実行まで `down` を続け、本実行は SSH の CLI で行う。利用者の操作は本実行の後まで止まる。
   - ユーザーがどちらにするかを決めてから、本番の手順を確定する。
7. **窓の時刻**: 日次バッチの時刻(f)を避ける。
8. **戻し先のリリースが残っていること**: `deploy.yml` の `KEEP_RELEASES`(既定5)で、`origin/main` のリリースのディレクトリが残っていることを確かめる(戻し方で `current` を戻すため)。

#### (c) 実行手順

凡例: 【画面】= 管理者でログインし、管理画面の「運用コマンド」から依頼する(実行役 `admin-commands:run-pending` が毎分拾う)。
【SSH】= サーバーで実行。【SQL】= 本番DBで読むだけのSQL。CLI の同等コマンドを併記する。
各コマンドの結果は運用コマンド画面の実行記録(`admin_command_runs` の `output`・`summary`(`changed_table_names` を含む)・`error_message`)で確かめる。

時刻: 窓は日次バッチの時刻((f))と重ならないようにする。

| # | 作業 | 確認する出力 | 失敗時 |
|---|---|---|---|
| S0 | 【SQL】窓の前に、(b)2 の SQL を旧コードの本番DBで実行して記録する | 3.9 と 3.10 の(b)が0件。`snapshots` が0件。`queued`・`running` が無い | 3.9 が0件でなければ、旧コードのまま承認してもらう。`snapshots`・`queued`・`running` があれば終わるまで待つ |
| S1 | 利用者・端末アプリの利用者へ、窓の時間と「この間は打刻・操作できない。後で勤怠の編集で入力する」を案内する(端末アプリが503をオフライン打刻としてためるかは未確認。docs/23) | ― | ― |
| S2 | 【SSH】`php artisan down --retry=60`(方式Aの配備の区間。(b)6)。以後、利用者の書き込みを止める | 503 になること | ― |
| S3 | 【SSH】DB全体のダンプ **D1** を取る: `mysqldump --single-transaction --routines --default-character-set=utf8mb4 <DB名> > <ファイル>`(`--default-character-set` を付ける。5.7 の既定は utf8 で、4バイト文字が壊れるおそれがある)。ファイル名と大きさを控える | 終了コード0。ファイルの大きさ | 取れなければ中止する(`up` で戻す) |
| S4 | 【SSH・デプロイ】frontend・backend・mcp を同じ窓で配備する(`deploy.yml`。main への push か `workflow_dispatch`)。`activate-release.sh` は `current` を切り替える**前に** `migrate --force` を実行する。このリリースの migration は18本: `2026_11_23_000001`・`2026_11_28_000010`〜`000040`(5本)・`2026_11_29_000010`〜`000070`(10本)・`2026_12_04_000010`・`000020`(2本。(a)。`device_heartbeats` の新設と `devices` の2列の移動、時刻列の ON UPDATE の除去) | 各 migration が DONE。`storage/logs` に出る `is_confirmed <> confirmed` の件数(3.8 の手順3。0件の想定)。最後に `== done: current -> <release>` | migrate が途中で失敗すると `current` は旧のまま、スキーマは途中まで変わっている(MySQL の DDL は戻らない)。D1 を復元して止める((d)) |
| S5 | 【SSH】`php artisan up`。`current` の切り替えの後、旧項目名のイベント等が残るので、補正待ち(API 503 `code=correction_pending`)に入る | 一般利用者の API が503(`code=correction_pending`)。管理者はログインでき、運用コマンドの画面が開く | 補正待ちにならない(API が通る)なら `down` に戻し、原因を調べる。判定は【SSH】`php artisan tinker` で `$s = app(\App\Services\EventSourcing\CorrectionPendingService::class); $s->forget(); var_dump($s->isPending());` でも確かめられる(完了記録を消して再判定する。データは書き換えない) |
| S6 | 【画面】「リリース移行(旧形式のデータの一括補正)」(`events:migrate-release`)を**試し実行**する(`--execute` を付けない)。CLI: `php artisan events:migrate-release` | タイムゾーンの確認(事前検査)の行(警告が出ないこと)。段ごとの要約(真偽値・一括操作・利用者・申請時点の設定・付与ルール・特別休暇の種別)。孤児の行(`孤児 N 行(表): …` の各行。無ければ `孤児行: なし`。件数は (b)3 の値と照らす)。利用者の設定値の「補えない」が**0**。「試し実行(データは変更していません…)」と「変更のあったテーブル: N 件」。表の名前は実行記録の `changed_table_names` で確かめ、許可の外の表が無いこと。「検証に失敗」が無いこと | 例外のメッセージを読む(「ロールバックしたため…」)。原因を直して S6 からやり直す。試し実行はバックアップ表を作らず、何も変えない |
| S7 | 試し実行の結果(S6 の件数・補えない件数・変わる表)をユーザーに示し、本実行の許可を得る。許可の日時と内容を、変更セット `20261129-migration-review-fixes` の実装結果に書く | ― | 許可が無ければ、補正待ちのまま止める(利用者の API は503のまま) |
| S8 | 【画面】同じコマンドを `--execute` 付きで実行する。CLI: `php artisan events:migrate-release --execute`。待ち時間(`READ_MODEL_REBUILD_CLAIM_WAIT_SECONDS`、既定60秒)の後、バックアップ表(`stored_events_backup_release_*`・`stored_event_corrections_backup_release_*`)を作り、1つのトランザクションで全段・作り直し・検証を行う | 「補正し、ReadModelを1回作り直して、検証に合格しました。」。バックアップ表の名前(控える)。AUTO_INCREMENT の同期の行(MySQL のみ。コミットの後に出る)。変更のあったテーブルの一覧。合格すると補正待ちが解ける(記録を消す)。以後、利用者の API が開く | 失敗は全て戻る(バックアップ表は残る。`stored_events`・ReadModel は変わらない)。原因を直して S6 から |
| S9 | 【SQL】S8 の直後に、検証SQL(下の V1〜V4)を実行する。利用者の操作が始まるので、なるべく早く行う | V1 が S0 の基準値と一致。V2 が0件。V3 が基準A・基準B・件数と一致。V4 が0件 | 一致しなければ、(d) の戻し方を含めて判断する。原因が分かるまで利用者への案内を止める |
| S10 | 【画面】「データの作り直し(ReadModel)」を試し実行する。CLI: `php artisan read-models:rebuild --dry-run` | 変更のあったテーブル **0件**(拒否されない) | 0件でなければ、変わった表を調べて、変更セットの実装結果に記録し、ユーザーに報告する |
| S11 | 【画面】V5 の画面の確認を1件ずつ行う(下) | 下のとおり | 下のとおり |
| S12 | 【SSH】同S5の tinker の手順(任意。完了記録を `forget()` で消して全件を走査し直す。データは書き換えない)。`true` なら補正待ち | `false`(補正待ちではない) | 「補正待ちです」なら、陽性の検出器を (e) の方法で調べ、S6 からやり直す |
| S13 | 変更セット `20261129-migration-review-fixes` の実装結果に、基準値・試し実行の差分・本実行の日時・件数・バックアップ表の名前・突き合わせの結果を書く | ― | ― |

- `read-models:rebuild` の**本実行**(`--dry-run` なし)は、この手順では使わない。作り直しは `events:migrate-release` の中で1回行われる。
- S8 の成功で補正待ちが解けると利用者が操作を始めるため、V1〜V4 は S8 の直後に行う。V3 は、利用者が期間の休暇の申請を作る前の件数で比べる。
  ずれた場合は、移行の時刻(S8 の時刻)より前に作られた申請だけで比べる。方式B(本実行まで `down` を続ける)を選ぶと、この問題は起きない。

##### 検証SQL(新しいコード・新しい列名)

```sql
-- V1(3.8): 3.8 の「基準値のSQL」の左の列を新しい列名(3.8 の列名の対応表)に置き換えて実行し、S0 の基準値と一致すること。

-- V2(3.13): 対応表とワークフロー。いずれも0件。
SELECT COUNT(*) FROM asset_loan_workflow_links l LEFT JOIN workflow_requests w ON w.id = l.workflow_request_id
 WHERE w.id IS NULL OR w.request_type_id IS NULL;
SELECT COUNT(*) FROM backoffice_workflow_task_settings s LEFT JOIN workflow_requests w ON w.id = s.workflow_request_id
 WHERE w.id IS NULL OR BINARY w.title <> BINARY s.title;
SELECT COUNT(*) FROM workflow_requests w JOIN request_types t ON t.id = w.request_type_id
 LEFT JOIN backoffice_workflow_task_settings s ON s.workflow_request_id = w.id
 WHERE t.requires_backoffice_task = 1 AND s.workflow_request_id IS NULL;

-- V3(新設の派生テーブル): 件数を基準A・基準B(S0)と比べる。
-- 旧イベントの休暇の申請は1日の申請なので、日の子テーブルの行数 = 申請の行数(利用者が移行の後に作った期間の申請が無いときに限る)。
SELECT 'paid' AS k, (SELECT COUNT(*) FROM paid_leave_requests) AS requests, (SELECT COUNT(*) FROM paid_leave_request_days) AS days
UNION ALL SELECT 'special', (SELECT COUNT(*) FROM special_leave_requests), (SELECT COUNT(*) FROM special_leave_request_days)
UNION ALL SELECT 'compensatory', (SELECT COUNT(*) FROM compensatory_leave_requests), (SELECT COUNT(*) FROM compensatory_leave_request_days);
SELECT 'expense' AS k, (SELECT COUNT(*) FROM expense_claim_workflow_links) AS links, (SELECT COUNT(*) FROM workflow_requests WHERE subject_type = 'expense_claim') AS workflows
UNION ALL SELECT 'shift_swap', (SELECT COUNT(*) FROM shift_swap_workflow_links), (SELECT COUNT(*) FROM workflow_requests WHERE subject_type = 'shift_swap_request')
UNION ALL SELECT 'attendance_month', (SELECT COUNT(*) FROM attendance_month_workflow_links), (SELECT COUNT(*) FROM workflow_requests WHERE subject_type = 'attendance_month')
UNION ALL SELECT 'confirmation_revert', (SELECT COUNT(*) FROM attendance_confirmation_revert_workflow_links),
  (SELECT COUNT(*) FROM workflow_requests w JOIN request_types t ON t.id = w.request_type_id WHERE t.code = 'attendance_confirmation_revert')
UNION ALL SELECT 'asset_loan', (SELECT COUNT(*) FROM asset_loan_workflow_links),
  (SELECT COUNT(*) FROM workflow_requests w JOIN request_types t ON t.id = w.request_type_id WHERE t.code = 'asset_loan');

-- V4(付与ルール・特別休暇の種別): IDが UUID(36文字)になっていること。数字の旧いIDが残っていないこと。いずれも0件。
-- 空の表では SUM が NULL になるため COALESCE で0にする。attendance_day_leaves.special_leave_type_id は種別ではない休暇で NULL のため、NULL の行は数えない。
SELECT 'paid_rules' AS t, COALESCE(SUM(CHAR_LENGTH(id) <> 36), 0) AS legacy FROM paid_leave_grant_rules
UNION ALL SELECT 'special_rules', COALESCE(SUM(CHAR_LENGTH(id) <> 36), 0) FROM special_leave_grant_rules
UNION ALL SELECT 'special_types', COALESCE(SUM(CHAR_LENGTH(id) <> 36), 0) FROM special_leave_types
UNION ALL SELECT 'special_rule_type_ref', COALESCE(SUM(CHAR_LENGTH(special_leave_type_id) <> 36), 0) FROM special_leave_grant_rules
UNION ALL SELECT 'special_request_type_ref', COALESCE(SUM(CHAR_LENGTH(special_leave_type_id) <> 36), 0) FROM special_leave_requests
UNION ALL SELECT 'special_grant_type_ref', COALESCE(SUM(CHAR_LENGTH(special_leave_type_id) <> 36), 0) FROM special_leave_grants
UNION ALL SELECT 'special_shortage_type_ref', COALESCE(SUM(CHAR_LENGTH(special_leave_type_id) <> 36), 0) FROM attendance_special_leave_shortages
UNION ALL SELECT 'attendance_day_leave_type_ref', COALESCE(SUM(CHAR_LENGTH(special_leave_type_id) <> 36), 0) FROM attendance_day_leaves;
```

V5(画面。1件ずつ): 有給の指定・承認・取消、年5日取得義務の警告、勤怠Excelの有給残日数、端末の1件のテスト打刻で応答に `is_offline` と `offline` の両方(3.8)。
既存の休暇の申請の一覧に日が出ること、取得日数(過去1年)が配備前と同じであること(3.11)。付与ルール・法定の付与表の画面が開き保存できること、付与予定画面の一斉付与日・日数(3.12)。
特別休暇の種別の一覧・申請・付与(3.14)。経費・振替休日・月次勤怠・備品の貸出の申請が承認できること、バックオフィスのタスクが作られること(3.13)。

#### (d) 戻し方

- **試し実行・本実行の失敗**: 1つのトランザクションで全て戻る。`stored_events`・ReadModel は変わらない。本実行のバックアップ表だけが残る(試し実行は作らない)。
  原因を直して S6 からやり直す。
- **配備(migrate)の失敗(S4)**: `current` は旧のまま。スキーマは途中まで変わっているので、D1 を復元して旧コードのまま `up` する。
- **本実行の成功(S8)の後に問題が見つかった場合**: 次の順に戻す。
  1. 【SSH】`php artisan down`
  2. D1 を復元する(DB全体): `mysql --default-character-set=utf8mb4 <DB名> < <D1のファイル>`。D1 の後の書き込み(S8 の後に利用者が行った操作を含む)は失われるため、失われる操作を確かめてから行う
  3. `current` を `origin/main` のリリース(前のリリースのディレクトリ)に戻す(`ln -sfn <前のリリースのディレクトリ> <base>/current`。frontend も `current` から配信されるので、同じ向きで戻る)
  4. 【SSH】`php artisan up`
- **バックアップ表だけで戻さない理由**: 段4は `stored_events` の番号を振り直し、補正ログも付け替えるため、バックアップ表を戻すと以後に書かれたイベントを失う。
  また、このリリースの18本の migration(列の改名・主キーの型の変更・表の削除・列の移動・ON UPDATE の除去)は、バックアップ表とは別に戻す必要がある。`migrate:rollback` は1バッチの18本を一度に戻せず、
  主キーの型を戻す down は UUID の値があると失敗しうる。3.8 の `RENAME TABLE` と `migrate:rollback --step=1` による戻し方は、このリリースでは使わない。

#### (e) 補正待ち中に使えるもの・使ってはいけないもの

- **通るAPI**(`BlockDuringReadModelRebuild`): `auth/*`(ログイン・認証。メソッド問わず)、GET `maintenance-status`・`auth/me`・`access/me`・`onboarding/status`・`admin/commands`・`admin/command-runs`、
  POST `admin/commands/{command}/runs`(運用コマンドの依頼)。他は503(`code=correction_pending`)。端末の打刻 `POST /device-punches` も503になる(docs/23)。
- **画面**: 管理者のログイン、運用コマンド画面(一覧・実行の依頼・実行記録の出力)。全画面の上部に補正待ちの案内、管理者には運用コマンドへのリンク。
- **使うもの**: 運用コマンド「リリース移行(旧形式のデータの一括補正)」(`events:migrate-release`)の試し実行と本実行。【SSH】`php artisan tinker` での `CorrectionPendingService::forget()`(完了記録を消す。管理画面には出ない。CLIだけ)。
- **補正待ちの間は実行しないもの**(運用コマンドの実行役は、補正待ちでも任意の運用コマンドを実行する。`AdminCommandRunner` は種類を制限しない):
  - 作り直し(`read-models:rebuild`。試し実行を含む)と `projections:rebuild`: 検出器の拒否で止まるが、使わない(移行の後に使う)。
  - 「勤怠計算Projection再構築」(`attendance:rebuild-calculation-projections`): 真偽値の検査だけで拒否する。他の検出器の検査は無い。
  - `event-sourcing:replay`(vendor のCLI。ガードが無い): 実行しない。
  - 業務の運用コマンド「日次勤怠の一括再計算」「月次勤怠スナップショット再計算」「有給付与予定のルール再適用」「有給休暇付与予定の再作成」「グループFeature割当の再同期」:
    業務のイベントを書く。移行の途中の状態に書くと、移行の計画・検証とずれる。
  - 個別の移行コマンド(7つ)は削除済み(履歴として残す)。このリリースでは `events:migrate-release` 1本で実行する。`ReadModelRebuildRunService::MAINTENANCE_COMMANDS` から削除した個別コマンド名の `admin_command_runs` の `running` 記録が本番に残っていると、メンテナンス中として検出されない。配備の前に `queued`・`running` が 0 件であることを確認する(S0)。
- **完了の記録(永続化)**: 全検出器が0だった判定を、検出器の一覧の版とともに永続化する(`correction-pending:complete`。版が変わると、自動で再判定される)。
  以後は全件の走査を行わない。記録は次のときに消え、次の判定で全件を1回走査し直す: `events:migrate-release --execute` の成功時、管理画面の運用コマンドが終わったとき(成功・失敗とも)、【SSH】tinker での `forget()` の呼び出し(ロールバック後・`stored_events` の復元後は、この手順で消して再判定する)。
- **再判定**: 移行の外で新しい保留が生まれた疑いがあるときは、【SSH】`php artisan tinker` で `$s = app(\App\Services\EventSourcing\CorrectionPendingService::class); $s->forget(); var_dump($s->isPending());` を実行する(記録を消して全件を走査し、結果を表示する。データは書き換えない)。旧コードへのロールバック後・`stored_events` の復元後((d)・(e))も、完了記録が残るため同じ手順で再判定する。
- **検出の例外**: 走査が例外を投げたときは「補正待ちでない」として扱い、APIを止めない。理由: 補正待ちは全APIを503にするため、検出器の障害(DB・キャッシュの一時的な障害を含む)で全体を止めない。
  旧形式の作り直しは `RebuildBlockers` で別に拒否されるので、誤った作り直しは起きない。
  留意: 例外の間は、旧形式のデータが残ったまま業務のAPIが動く。S5 で補正待ちに入ったことを確かめてから、利用者の操作を開く。
  補正待ちの検出が例外になったときは補正待ちでないとして API を開ける(全 API を503にしないための現状維持。安全側に止める変更は運用で判断)。

#### (f) 日次バッチの時刻(避ける時間帯)

`routes/console.php` の定期処理(`Schedule::`)のうち、日次・月次の処理。補正待ちと作り直しの間は、`skip` で飛ばされ、後から追い付かない(実行の時刻を避ける)。

| 時刻 | 処理 |
|---|---|
| 00:00(毎日) | `holiday-calendar:sync`・`calendar:generate-years` |
| 01:00 | `users:sync-ms365` |
| 02:00 | `paid-leave:roll-schedules` |
| 02:05 | `special-leave:grant-scheduled` |
| 02:10 | `paid-leave:warn-expiring` |
| 02:20 | `paid-leave:warn-five-day-obligation` |
| 02:30 | `attendance:warn-unsubmitted` |
| 02:40 | `attendance:warn-month-close-deadline` |
| 03:00 | `devices:health-check` |
| 毎月1日 03:00 | `paid-leave:assess-schedules --trigger=schedule`(`ScheduleAssessmentRunService::SCHEDULE_CRON` = `0 3 1 * *`) |

窓は、00:00〜03:00 の全体と毎月1日 03:00 を避ける(1:00 と 2:00〜2:40 の処理もあるため、既存の「1:00〜2:20」より広く取る)。
毎分の処理(`admin-commands:run-pending` など)は、この表には含めない。

#### (g) 既知の注意・未確認

1. **MySQL での予行演習が未実施**: (b)3 のリハーサルで確かめる。特に、主キーの型の変更(`2026_11_29_000010`・`000020`・`000070`)、
   `2026_11_28_000031` の一意制約の付け替え、`stored_events` の番号の振り直しが MySQL で通ること。
2. **検出器の負荷**: 補正待ちの判定は全API・スケジューラーから呼ばれ、判定の記録が消えたあとの最初の判定は全件を走査する(移行の後は完了の記録で走査を止める)。
   本番の件数で `detect()` の時間をリハーサルで測る。
3. **MySQL 5.7 の AUTO_INCREMENT**: InnoDB(5.7)は、UPDATE で `id` を最大より大きくしても採番値を進めない。番号の振り直し(段4)の後に利用者の書き込み(イベントの INSERT)が `Duplicate entry ... for key 'PRIMARY'` で失敗しうるため、移行はコミットの後に `ALTER TABLE stored_events AUTO_INCREMENT = MAX(id)+1` で採番値を合わせ、その文を出力する(MySQL のみ。`StoredEventAutoIncrement`)。
   試し実行でもこの文は実行される(ロールバックの後の値で合わせる。データは変わらない)。試し実行(ロールバック)で消費した採番値は戻らない(INSERT の分。番号に欠けが出るのは想定どおり)。
4. **`company_calendar_day_sources` の行ID**: この作り直しで一度だけ置き換わる(作り方を番号に依存しない鍵へ変えたため)。以後は変わらない。
5. **新設の派生テーブルの扱い**: 作り直しで埋まる。作り直しの前に0行でなかった新設の表は、検証で失敗する。
6. **付与ルール・特別休暇の種別の作成イベント**: 行の作成時刻(種別は参照する最古のイベントとの早い方)で記録し、今の内容を作成時点の内容とする(3.12・3.14)。
   特別休暇のルールの作成者は空になる。
7. **申請時点のバックオフィス設定**: 移行の時点の申請種別マスタの値になる(過去の値は決められない。3.13)。移行の前にマスタを変えない。
8. **migration `2026_09_14_000001_seed_global_mass_grant_paid_leave_rule`**: このブランチで中身が空になった(一斉付与ルールのシードを書かない)。本番では実行済みのため再実行されず、影響は無い。
9. **テストの範囲**: 本番相当の複合状態の移行は、`backend` のPHPUnit(SQLite)で確かめる。MySQL での確認は (b)3 のリハーサルによる。
10. **旧来の個別の手順**: 3.7〜3.14 の番号つきの手順は、個別のコマンドで移行した旧来の記録。このリリースの移行では、この節の (c) の手順を使う。
11. **時刻列の ON UPDATE CURRENT_TIMESTAMP(本番で確認済み)**: 本番の MySQL 5.7 の `stored_events.created_at`・`stored_event_corrections.applied_at` は `ON UPDATE CURRENT_TIMESTAMP` 付きのため、列を指定しない UPDATE(番号の振り直し・補正)で実行時刻に上書きされる。対策は次の3つ。
    (i) migration `2026_12_04_000020` で ON UPDATE を外す(MySQL のみ。型・NULL可否・既定値・既存の値は変えない)。
    (ii) 移行と補正の `stored_events`・`stored_event_corrections` の UPDATE の SET に、列を自分自身で代入する(`StoredEventTimestampColumns::keepCurrent`。明示的な代入があれば自動更新は働かない)。これは防御であり、(i) の代わりではない。
    (iii) 移行の事前検査(`ReleaseMigrator::assertPreconditions`)で ON UPDATE が残っていれば、何も変えずに中止する。
    マイグレーションを先に流す理由: (iii) の検査は (i) が済んでいるときだけ通る。(i) は S4 の `migrate --force` で `current` の切り替えの前に流れ、移行(S8)はその後に行う。S4 で外れていないと、S8 が中止して補正待ちが解けない。
12. **孤児行(親の無い子の行)**: 本番(2026-12-04 のダンプで確認。件数も一致)では、`attendance_breaks` 8 行・`attendance_daily_calculations` 19 行が、親の `attendance_days` が無い状態で残っていた(作り直し後の行数は (b)3)。作り直しはイベントから再生するため、これらは再生成されず消える(移行の出力に表ごとに件数が出る。(a))。
    原因: 現行コードに孤児を作る経路は見つからない(勤怠日の削除は `AttendanceDayProjector::onAttendanceDayDeleted` が子行を明示的に消す)。コミット `5a7d2154`(子行の明示的な削除を入れた。作者日付 2026-11-24)より前の、子行を cascade に頼っていた時期の処理の残骸と推定する。推定であり、本番で生まれた時期は未確認。孤児を生む経路の修正は本変更の対象外(調査して報告するまで)。

#### (h) 実行の記録

本番実行済み(日時は運用記録を参照)。実装は上の注記のとおり削除済み(コミット `7a1fbea` から参照)。

### 3.16 勤怠の特別休暇の種別の読み取りビュー(変更セット `20261205-attendance-special-leave-type-view`)のリリース手順

- 新しい表`attendance_special_leave_types`を作るマイグレーションを流す(`php artisan migrate --force`)。
- **デプロイ後に`php artisan read-models:rebuild`を実行する**(管理画面の運用コマンドの「データの作り直し(ReadModel)」を試し実行してから実行してもよい)。
  ビューは特別休暇の種別のイベントから作るため、作り直しで埋まる。作り直しまでの短い間は、残数警告は対象外(種別が見つからないため)、
  月次の特別休暇の内訳・Exportの種別名は空欄になる(IDは出さない)。
- 作り直しの後、`read-models:rebuild --dry-run` で変更のあるテーブルが0件(差分0)であることを確かめる。
- frontendは変更しない(APIの応答の形は変わらない)。

### 3.17 申請種別のイベント化とIDのUUID化(変更セット `20261205-request-type-events`)のリリース手順

申請種別(`request_types`)を、1種別=1集約のイベント(`request_type.created`・`.updated`)にし、IDを`uuid5(code)`のUUIDにする。
スキーマ(マイグレーション)とデータ(運用コマンド)を分ける。**backendとfrontendは同じリリースで配置する**(APIの`id`が文字列になる)。

1. **デプロイ前の確認(記録のため。0でも止まらない)**: 起票イベントのうち、`requestTypeId`が非nullで`requestTypeCode`がnullの件数。
   `SELECT COUNT(*) FROM stored_events WHERE event_class='workflow_request.drafted' AND JSON_EXTRACT(event_properties,'$.requestTypeId') IS NOT NULL AND JSON_EXTRACT(event_properties,'$.requestTypeCode') IS NULL;`
   (0でなくても、運用コマンドが`request_types`の「旧ID→code」で書き換えるので止まらない。)
2. **マイグレーション**(`php artisan migrate --force`。`2026_12_05_000020_change_request_type_ids_to_uuid`): `request_types.id`・`workflow_requests.request_type_id`を
   char(36)にし(外部キーは外して付け直す)、`export_amount_field`列を削除する。**行の値は変えない**(`request_types.id`は '1','2'… のまま。運用コマンドが対応に使う)。
   `down()`は、UUIDの値が入った行があると失敗してよい(データが無い状態の往復はCI(`migrate-mysql`・`migrate-mysql57`)で通る)。
3. **作り直しの保護**: 作成イベントの無い`request_types`の行がある間は、`read-models:rebuild`(試し実行を含む)が拒否される
   (`ReadModelRebuilder::REQUEST_TYPES_GUARD_MESSAGE`。`request_types`を書くProjectorが配備された状態で作り直すと行が消えるため)。
   ステップ4の実行の記録の後に、この検査・`MIGRATE_REQUEST_TYPES_COMMAND_NAME`・移行の実装(`RequestTypeEventMigrator`・`MigrateRequestTypesCommand`)を削除する。
4. **運用コマンド`events:migrate-request-types`(管理画面の運用コマンド「申請種別のイベント化(移行)」)**:
   - 本番の実行は**ユーザーの明示的な許可を得てから**行う。先に**試し実行**(既定。何も書き換えない)の結果(対象件数・旧ID→code→新しいIDの対応・問題)をユーザーに示す。
   - 問題(`code`の欠落・重複、`request_types`に無い整数の`requestTypeId`、起票イベントの`requestTypeCode`と現在の`code`の食い違い)があれば、何も書かずに止まる(推測で補わない。原因を確認する)。
   - 実行(`--execute`。実行中は全API 503のメンテナンス。日次バッチの時刻(1:00〜2:20)を避ける): (a) 過去の`workflow_request.drafted`の`requestTypeId`(整数)を、
     `StoredEventCorrector`のREWRITEでUUIDに書き換える(バックアップ表`stored_events_backup_reqtypes_*`を作る)。(b) 1トランザクションで、作成イベントの無い行に
     `request_type.created`を`RequestTypeAggregate`経由で末尾に追記し、ReadModelを作り直し、移行前後の`request_types`の内容(`id`・日時以外)と
     `workflow_requests.request_type_id`の対応(旧整数→UUID)を検証する(合わなければ(b)を全て戻す)。(a)は(b)より前に確定するが、再実行しても同じ結果になる(2回目は「対象なし」)。
     注意: 作成イベントの発生時刻は追記時刻になるため、`request_types.created_at`・`updated_at`は移行時刻になる(過去には挿入できない)。
   - 実行の後に`read-models:rebuild --dry-run`で変更のあるテーブルが0件(差分0)であることを確かめる。
5. **本番SQL(過去の手順)の注記**: 旧手順の`t.id = w.request_type_id`の結合は、この変更の前の形(整数のID)の履歴として残す。移行後は`request_types.id`・`workflow_requests.request_type_id`はともにUUID。

#### 実行記録(本番)

| 項目 | 記録 |
|---|---|
| 実行日時 | (未実施。ユーザーの明示的な許可の後に記入) |
| 許可を得た日時・方法 | |
| 試し実行の結果(対象件数・対応・問題) | |
| 起票イベントの`requestTypeCode`がnullの件数(確認SQL) | |
| 本実行の結果(書き換え件数・追記件数・バックアップ表の名前) | |
| 実行後の`read-models:rebuild --dry-run`(変更のあるテーブル数) | |
| 保護の検査・移行の実装を削除した日・コミット | |

### 3.18 承認・差戻しを共通の承認APIに統一する(変更セット `20261205-approval-api-unification`)のリリース手順

承認・差戻しの入口を共通の `POST /workflow-requests/{id}/approve|return` だけにし、ドメイン別の入口を廃止する。
廃止するもの: 経費精算・振替休日・月次勤怠・休暇3種(有給・特別休暇・代休)の `approve`/`return`、経費・振替休日・休暇3種の `to-approve`。
残すもの: `GET /attendance/months/to-approve`(確定待ちを含む)、`POST /compensatory-leave/grant-cancellations/{id}/approve`、月次の確定取消(`revert-confirmation`)、経費の取消(`cancel`)。

- **backendとfrontendは同じリリースで配置する**(非推奨期間は置かない)。frontendだけ・backendだけを先に配置すると、廃止した入口を呼んで承認・差戻しが失敗する。
- **配置の前に、外部の呼び出し元を確かめる**: MCP(`mcp/`)・端末アプリ・外部連携が上記の廃止した入口を使っていないことを確かめ、使っていればその呼び出し元を先に共通APIへ替える。確認の結果は本節の下の記録に書く。
- **順序**: 変更セット `docs/changesets/release-order-20261205.md` のリリース B の一部。migration `2026_12_05_000040`(対応表の `stored_event_id` と索引)を流してデプロイし、**続けて `php artisan read-models:rebuild` を実行する**。作り直しで `expense_claim_workflow_links`・`attendance_month_workflow_links` の `stored_event_id` が埋まる(migration ではデータを補正しない)。
- **作り直しまでの間の挙動**: 経費・月次勤怠の応答の `workflow_request_id` は null になり、詳細画面に承認ボタンは出ない。承認・差戻しは統合承認画面(`/workflow-requests/to-approve`)から行う。振替休日・休暇3種は作り直しを待たずに `workflow_request_id` を使える。
- 作り直しの後、次のSQLの件数が0であることを確かめる(経費は承認待ちの `in_review`、月次は提出済みの `submitted`。最新の申請IDが引けない対象)。

```sql
SELECT COUNT(*) AS expense_without_link_event
FROM expense_claims c
WHERE c.status = 'in_review'
  AND NOT EXISTS (
    SELECT 1 FROM expense_claim_workflow_links l
    WHERE l.claim_id = c.id AND l.stored_event_id IS NOT NULL
  );

SELECT COUNT(*) AS month_without_link_event
FROM attendance_months m
WHERE m.status = 'submitted'
  AND NOT EXISTS (
    SELECT 1 FROM attendance_month_workflow_links l
    WHERE l.attendance_month_id = m.id AND l.stored_event_id IS NOT NULL
  );
```

- `read-models:rebuild --dry-run` の差分: `stored_event_id` は `ReadModelFingerprinter` の比較から除かれるため、この変更だけでは差分は出ない(同じリリースの他の変更による差分は、それぞれの節で確かめる)。
- 3.9 の承認・差戻しの入口(`POST /attendance-months/{id}/approve`・`/return`)は、本節で廃止した。3.9 の記述は履歴として残す。

#### 実行記録(本番)

| 項目 | 記録 |
|---|---|
| 外部の呼び出し元の確認(MCP・端末アプリ・外部連携)の結果 | (未実施。配置の前に記入) |
| 配置の日時(backend・frontend の同時配置) | |
| 作り直しの実行日時・`--dry-run` の結果 | |
| 作り直し後の2つのSQLの件数(経費・月次) | |

### 3.19 打刻の時刻指定の区別(変更セット `20261224-punch-time-specified`)のリリース手順

- 手順: マイグレーション(`attendance_punches.is_time_specified` の列追加。データは補正しない)→ 配備 →
  管理画面の運用コマンド「打刻の時刻指定の区別(過去データの作り直し)」(`attendance:backfill-punch-time-specified`)で
  試し実行 → 結果の確認と本番実行の許可 → 管理画面で実行 → 2回目の試し実行で「対象なし」。
- 試し実行の出力: 訂正=true・web の記録(秒0なら true、秒ありなら false)・端末/system/integration=false・判別できない旧値
  (`ic_card`・`mobile`等)は変更しない、の件数と、入力元(source)別の一覧、`web` で秒0の件数。判別できない旧値の一覧を確認してから本実行する。
- 本実行: バックアップ表(`stored_events_backup_punch_time_<日時>`)を作り、`stored_events` の対象イベントに `isTimeSpecified` を書き込み、
  ReadModel を作り直して検証する(打刻以外のテーブルが変わらないこと、打刻の行の内容が変わらないことを確かめる)。
  実行中は全利用者がメンテナンス中(全API 503)になる。日次バッチの時刻(1:00〜2:20)を避けること。
- 本番の実行はユーザーの明示的な許可を得てから。実行の記録は管理画面の `admin_command_runs` に残る。
- 検査で止まったとき: 出力の診断(変わったテーブル・行ID・違った列の名前。値は出ない)を確認する。`stored_events` は書き換え済み
  (バックアップ表あり)のままで、再実行すると書き換えは行わず、作り直しと検証だけが行われる。
- 重複して記録された打刻のイベントの取り除き(変更セット `20261226-punch-duplicate-recorded-event`): 訂正(`attendance_punch.corrected`)が
  作る打刻に、同じ利用者・打刻種別・打刻日時の記録(版1・その打刻のイベントがこの1件だけ)が後から付いている場合は、その記録を
  `stored_events` から取り除く(バックアップ表と補正ログ `stored_event_corrections` に残る。訂正と元の記録は残す)。条件の一部だけ
  合うものは取り除かず、イベントidと打刻IDを示して止める。取り除くのはこの補正だけ。
- 試し実行の出力: 「重複して記録された打刻のイベント(取り除く): N件」と、対象のイベントidと打刻ID・訂正のイベントid。
  0件のときも出る。試し実行は補正後の構成を仮定して作り直してからロールバックするため、データは変わらない。
  「本実行すると、操作した利用者が想定と違う打刻があるため止まります。」が出たら、打刻ID・期待値(訂正した利用者)・実際の値を確認する。
  本実行は、作り直し後に行が無ければ「打刻 {id} が作り直し後に見つかりません」、行はあるが利用者が違えば
  「…actor_user_id が想定と違います(期待: …、実際: …)」で止まる(作り直しは戻る)。

## 4. frontend/ のデプロイ手順

```
cd frontend
npm ci
VITE_BASE_PATH=/flow-office/ VITE_API_BASE_URL=https://example.com/flow-office/api npm run build
# dist/ の中身を /flow-office/ のドキュメントルートへ配置
```

`VITE_API_BASE_URL`は相対パスではなく**フルURL(スキーム+ホスト込み)を指定すること**
(`src/api/client.ts`の`new URL(path, base)`がbaseに絶対URLを要求するため)。

## 5. mcp/ のデプロイ手順

```
cd mcp
composer install --no-dev --optimize-autoloader --no-interaction
cp .env.example .env   # 値は下記参照
php artisan key:generate
php artisan passport:keys   # OAuth2署名鍵を「本番環境で」新規生成すること(devの鍵を使い回さない)
php artisan migrate --force   # Passportのテーブルへ置き換える(旧自前のoauth_*テーブルはdropされ、発行済みトークンは全て失効する)
php artisan config:cache
# route:cacheは実行しない(下記「8. リハーサルで発見した注意点」参照)
php artisan view:cache
chmod 600 storage/oauth-private.key storage/oauth-public.key
chown <webサーバー実行ユーザー> storage/oauth-private.key storage/oauth-public.key
```

### .env設定(抜粋)

```
APP_ENV=production
APP_DEBUG=false
APP_URL=https://example.com/flow-office/mcp

DB_CONNECTION=mysql   # backend/とは別のDB(スキーマ・接続情報を分ける)
DB_DATABASE=...

MCP_BACKEND_API_BASE_URL=https://example.com/flow-office/api/

MCP_ENABLED=true                       # falseでMCP・OAuthの全エンドポイントが503(全体OFF)
MCP_FRONTEND_LINK_URL=https://example.com/flow-office/mcp-link   # フロントの許可画面
MCP_LINK_REQUEST_KEY=...               # 署名付きrequest(JWT HS256)の鍵。32バイト以上。backendと同じ値
MCP_LINK_SHARED_SECRET=...             # ワンタイムコード交換のシークレット。上の鍵とは別の値。backendと同じ値
# DCR(動的クライアント登録)は常に有効で、許可オリジンも設けない(設定キーは無い)。旧の MCP_DCR_ENABLED・MCP_REDIRECT_DOMAINS が既存の本番の .env に残っていても無害(読まれない。消さなくてよい)
```

backend/の`.env`にも`MCP_LINK_REQUEST_KEY`・`MCP_LINK_SHARED_SECRET`(mcp/と同じ値)と`MCP_LINK_CALLBACK_ALLOWED`
(mcp/の`/oauth/link/callback`の完全なURL。例 `https://example.com/flow-office/mcp/oauth/link/callback`)を設定する。

### MCP連携(laravel/mcp+Passport。変更セット `20261220-ai-connector-mcp`)のリリース手順

1. **発行済みトークンは全て失効する**: 認可サーバーが自前実装からPassportへ変わるため、既存のOAuthトークン・クライアントは使えなくなる。
   全社員がAIサービスで再接続する。事前に周知する(本機能は未展開のため影響は限定的)
2. **管理者は、接続用URLをコネクターのMCP URLに入力するだけ**: Claude・ChatGPT・MuseはDCRで自動登録されるため、事前登録・Client IDの入力は不要。
   DCRを使えないアプリ向けの補助として、`php artisan mcp:register-client "<名前>" "<redirect URI>"`(または管理画面「OAuth2クライアント」の「登録」)で事前登録できる。
   redirect URIは各サービスの画面に表示される値と完全一致させ、発行されたClient IDだけを管理者がそのアプリに入力する(Secretは扱わない。公開クライアント+PKCE)
3. **DCRは常に有効で、許可オリジンを設けない**(変更セット `20261227-oauth-client-trust` の追補。2026-12-28): `MCP_DCR_ENABLED`・`MCP_REDIRECT_DOMAINS`・`mcp.redirect_domains`・`setup-mcp-env`の`dcr_enabled`・`redirect_domains`入力は廃止した。
   `registration_endpoint`は常に広告する。DCRで受け付けるのは公開クライアントだけで、リダイレクトURLは形式の検証(https・loopbackのhttp・フラグメント不可など)だけを行う。`POST /oauth/register`は`throttle:10,1`で、成功・拒否は`mcp_audit_logs`(`dcr_register`)に記録される(下記「DCRの登録要求の確認」)。
   **既存の本番の`.env`に`MCP_DCR_ENABLED`・`MCP_REDIRECT_DOMAINS`が残っていても無害**(どちらも読まれない)。消さなくてよい。
   **リスク**(ユーザーが承知の上で選んだ。2026-12-28): 任意のhttps URLでクライアントを登録でき、悪意あるアプリが許可画面を出せる。防御は、許可画面のリダイレクトURLの主表示と「心当たりがなければキャンセル」の案内・未信頼は参照のみ・利用者ごとの同意・管理者のブロックと自動信頼ルールの削除・throttle・監査ログ(docs/25 MCP認可)。
4. **well-knownの転送**: OAuthのメタデータ(RFC 9728のパス付き形式)は、ホストルート直下の
   `https://example.com/.well-known/oauth-protected-resource/flow-office/mcp`と`.../oauth-authorization-server/flow-office/mcp`に置く必要がある。
   これらを`mcp/`のwell-knownへ転送する設定を、Apache(ドキュメントルート直下の`.htaccess`等)・リバースプロキシに入れる
   (ローカルのngrok構成は`scripts/tunnel/Caddyfile`)。転送後に下記の疎通確認で`resource`がMCP URL(`.../flow-office/mcp`)と一致することを確認する
5. **共有シークレット・署名鍵**: `MCP_LINK_SHARED_SECRET`と`MCP_LINK_REQUEST_KEY`は別の値にし、本番はHTTPSのみで使う。
   ローテーションは、backend・mcp両方の`.env`を同時に更新し(承認の途中のリクエストは10分で失効するため、更新直後の接続を再試行すればよい)、`config:cache`し直す。初回の値の設定・ローテーションはGitHub Actionsの`setup-mcp-env.yml`(手動実行。`overwrite=true`で再生成)でも行える(docs/28 2.3.1節)
6. **cron**: `schedule:run`が`mcp:prune-audit-logs`・`mcp:prune-clients`・`mcp:retry-revocation-notices`(mcp。失効通知の再送は5分ごと)と`integrations:prune-unlinked-mcp`(backend。1分ごと)を動かす。mcpのcronは§6の1行(毎分の`schedule:run`)で足りる
7. **全体OFFと一括停止**: `MCP_ENABLED=false`(mcp)で全エンドポイントが503。連携を全て停止する場合は管理画面の運用コマンド`integrations:revoke-all-mcp`(試し実行あり)
8. **ルートのマウントパス**: 既定は`MCP_PATH=/`で、これまでどおり`route:cache`を使わない。`route:cache`を使う運用にする場合は`MCP_PATH=/mcp`に
   する必要がある(その場合の外部URLは`.../flow-office/mcp/mcp`になる)
9. **resourceの検査(`MCP_RESOURCE_ENFORCEMENT`)**: 既定は`log`(拒否せず記録のみ)。`enforce`にする前に、Claude・ChatGPT・Muse の実際の送信値を確認する。
   `enforce`にする前に下の確認SQLで実値を見る。`log`のままでは既存の接続は拒否されない。
   確認SQL(mcp の DB):
   ```sql
   -- 送られた resource の値と一致・不一致(client_id は oauth_clients.id)
   SELECT created_at, client_id, result, detail FROM mcp_audit_logs
    WHERE tool_name = 'oauth/resource' ORDER BY created_at DESC LIMIT 100;
   -- 区分ごとの件数
   SELECT result, COUNT(*) AS n FROM mcp_audit_logs WHERE tool_name = 'oauth/resource' GROUP BY result;
   ```
   `mismatch`が無く、`match`の値が正規リソースURI(`.../flow-office/mcp`)と一致することを確認してから`MCP_RESOURCE_ENFORCEMENT=enforce`にし、`config:cache`し直す。
   `enforce`は認可と`authorization_code`を拒否し、`refresh_token`は拒否しない。送らないサービスは記録されないため、接続後に記録が無いことも確認する。
10. **連携の失効の同期(changesets `20261223-integration-revocation-sync`・`20261223-mcp-resource-indicator`)**:
    - **デプロイ順序は backend を先**にする。mcpの失効通知(`POST /integrations/mcp-link/revoke`)は、backendが未デプロイだと404になるが、
      mcp側は404を再送対象として`pending_integration_revocations`に残すため失効自体は止まらない。ただし通知が届くまで連携一覧は「有効」のままになる。
      backendのデプロイ後にmcpをデプロイし、§7の疎通確認で通知が届くことを確かめる。
    - **backendの運用コマンド(初回のみ・管理画面の運用コマンドから実行)**: `integrations:revoke-for-inactive-accounts`。既定は試し実行(何も変えない)。
      内容を確認してから`--execute`で実行する。退職・無効化済みで連携が`active`のまま残るものだけを停止する。再実行しても変化しない(冪等)。
    - **mcpの再送コマンド**: `mcp:retry-revocation-notices`(5分ごとにスケジュール)。送れなかった通知は12回まで再送し、上限で破棄してログに残す。
    - **既知の限界**: (a) 通知の欠落(mcpのDBの消失・破棄後)、(b) リフレッシュトークンの自然失効(失効の判定をしないまま期限が切れた連携は通知されない)、
      (c) `PruneClients`・`cascadeOnDelete`で`mcp_user_backend_tokens`の行が消えた場合は、backendの連携が`active`のまま残りうる。
      いずれも連携一覧で「停止」し、利用者に再接続を案内する(恒久対応は別件)。
    - 通知の確認(mcp DB): 下記「連携の失効通知の再送待ち」の確認SQL。行が増え続けるときはbackendの`mcp-link/revoke`の応答(404・429・5xx)を確認する。

mcp/はbackend/とは別データベースを使う(独立したLaravelアプリ)。DB作成・ユーザー作成を
別途行うこと。

### OAuthアプリの管理(管理画面からの登録・変更・削除。変更セット `20261224-admin-oauth-client-management`)のリリース手順

1. **環境変数**: backendとmcpに、同じ値の`MCP_ADMIN_SHARED_SECRET`(内部管理APIの共有シークレット。`MCP_LINK_SHARED_SECRET`とは別の値)を設定する。
   - backend: `MCP_ADMIN_BASE_URL`(mcpのベースURL。例 `https://example.com/flow-office/mcp`。未設定なら`$APP_URL/mcp`と同じ導出に揃える)と`MCP_ADMIN_SHARED_SECRET`。
   - mcp: `MCP_ADMIN_SHARED_SECRET`(backendと一致させる)。`MCP_ENABLED=false`のときは内部APIも503になる。
   - 本番では`setup-mcp-env`ワークフローの`set_shared_secret`が`MCP_ADMIN_SHARED_SECRET`を生成・両方へ配り、一致を検査する。
     **デプロイ前に`setup-mcp-env`を1回実行する**(実行しないと管理画面からのOAuthアプリの操作は「MCPが設定されていません」になる)。
2. **未設定・未到達のときの挙動**: backendは「MCPが設定されていません」(未設定)または「OAuthアプリの管理サーバー(MCP)に接続できませんでした。」(到達不能・非2xx)を422で返し、
   何も記録しない。mcpの内部APIは未設定なら404・無効なら503・シークレットの誤りは401。既存の信頼・連携の機能には影響しない。
3. **権限の付与(既存環境)**: 既存環境では、デプロイ後に管理画面のロール権限設定で管理者ロール(admin)へ`integration.manage`(連携管理)と`oauth_client.manage`(OAuth2クライアントの管理)を付与する(新規環境はシーダーが付与)。
4. **既存のCLIクライアント**: `php artisan mcp:register-client`で作ったクライアントは、そのまま一覧に出る(`registration_type`=`pre_registered`)。
   管理画面からの変更・削除の対象になる。CLIは補助として残る。
5. **確認**: 管理者で「OAuthアプリ」を開き、一覧が出ること(未設定ならMCP未設定の案内)、試しに公開クライアントを登録して削除できること。

#### 既知の限界(運用で知っておくこと)
- 登録の記録が失敗すると、mcpの登録を取り消す補償を試みる。補償も失敗すると、mcpの一覧にクライアントが残る(ログに`client_id`が出る)。一覧で確認して削除する。
- 削除の記録が失敗すると、mcpには無いがbackendに連携・OAuth2クライアントの状態が残る(孤児)。一覧に「孤児」として出るので、削除で掃除する。
- 既存の連携の`client_name`は登録時点の値で、名前を変えても追随しない。mcpの監査ログ(`mcp_audit_logs`)には操作者が残らない(backendの`stored_events`が正)。

### Museを機密クライアントとして接続する(変更セット `20261227-confidential-client-refresh`)のリリース手順

前提: Museの接続設定に、`client_id` と `client_secret` を入力する欄があること。この欄の有無は未確認。無い場合は、この手順は使えず、Museの対応が必要になる。

1. 管理画面「OAuthアプリ」で機密のクライアントを作成する(種別=機密。redirect URIはMuseのコールバック `https://agent.meta.ai/api/hatch/oauth/callback`)。
   `client_secret` は作成時の1回だけ表示されるので、控える。
2. Museの接続設定に `client_id` と `client_secret` を入力する。
3. 旧Museの(公開)クライアントの連携を失効させ、Museで接続し直す。
4. 切り分け: 接続後の更新が続くことを確認する。機密クライアントの更新は固定なので、`oauth_refresh_attempts` の `presented_state` が `active`(`new_token_ref` は NULL・`token_ref` は同じ値が続く)になる。
   ```sql
   SELECT received_at, client_id, outcome, presented_state, new_token_ref, token_ref
   FROM oauth_refresh_attempts ORDER BY id DESC LIMIT 20;
   ```
   `presented_state` が `rotated` のまま出るなら、旧(公開)クライアントのトークンがまだ使われている。
5. シークレットの再発行(ローテーション)は管理画面で行う。漏れの疑いがあるときは、連携の失効と、シークレットの再発行を行う。

### MCP連携が401になったとき(失効の調査手順。変更セット `20261223-mcp-revocation-policy`・`20261225-mcp-refresh-diagnostics`)

AIサービス(Claude・Muse等)のツール呼び出しやリフレッシュが`HTTP 401`になったら、次の順で確認する。
ログが無い場合でも、下記のDBの記録だけで原因の候補を絞れる。リフレッシュの結果は`mcp_audit_logs`の`tool_name='oauth/refresh'`に残る(②)。

**① 401の`WWW-Authenticate`と本文の意味を区別する**

- `WWW-Authenticate`に`error="invalid_token"`が無い401(`Bearer realm="mcp", resource_metadata="..."`だけ): AIサービスがトークンを送っていない。接続(認可)が完了していない、または設定の不備。
- `error="invalid_token"`が付く401: トークンを送ったが拒否された。本文で区別する。
  - 本文が`{"message":"Unauthenticated."}`: mcpのauth:apiが、Passportのアクセストークンを拒否した。**失効とは限らない**。アクセストークンは15分で切れ、期限切れでも同じ401になる。リフレッシュで古くなったトークン、失効、クライアントの削除でも同じ本文になる。この場合は`mcp_audit_logs`に`revoked`の行は残らない。
  - 本文が`{"error":"invalid_token", ...}`: そのリクエストの中で、backendの拒否によりmcpがトークンを失効した(`EnsureTokenNotRevoked`)。このときだけ`mcp_audit_logs`に`result='revoked'`の行が残る。

期限切れが疑われるときは、AIサービスがリフレッシュ(`/oauth/token`の`grant_type=refresh_token`)を呼んでいるかを先に見る。
mcpのアクセスログで、401の前に`/oauth/token`の呼び出しが無ければ、リフレッシュしていない(AIサービス側の問題)。呼ばれていれば、結果を②の`oauth/refresh`の記録で見る。

**② 確認するテーブルと SQL**(mcp と backend は別のDB。それぞれで実行する)

mcp(`mcp_audit_logs`・`oauth_*`・`mcp_user_backend_tokens`・`oauth_clients`):

```sql
-- リフレッシュの結果(新しい順)。result='success' は成功、'failed' は失敗(detail に理由コード・HTTPステータス・error)。
-- 利用者で絞るときは AND mcp_user_id = ? を足す。理由コードの意味は下の表
SELECT created_at, result, detail, backend_status
FROM mcp_audit_logs
WHERE tool_name = 'oauth/refresh'
ORDER BY created_at DESC
LIMIT 50;

-- 失効の記録(新しい順)。backend_status・backend_path が拒否したbackend呼び出し。tool_name は契機
-- (tools/list・search_tools は一覧の判定、oauth/refresh はリフレッシュ時の確認、それ以外は実ツール名)
SELECT created_at, tool_name, backend_status, backend_path, mcp_user_id, client_id, request_id
FROM mcp_audit_logs
WHERE result = 'revoked'
ORDER BY created_at DESC
LIMIT 50;

-- 該当利用者(mcp_users.id)のPassportトークン。リフレッシュのたびに古い行が revoked=1 になるので、
-- revoked=1 の行が複数あるのは正常。有効なのは revoked=0 かつ expires_at が未来の行
SELECT id, client_id, revoked, expires_at, created_at
FROM oauth_access_tokens
WHERE user_id = ?
ORDER BY created_at DESC
LIMIT 20;

-- そのトークンのリフレッシュトークン
SELECT r.id, r.access_token_id, r.revoked, r.expires_at
FROM oauth_refresh_tokens r
JOIN oauth_access_tokens t ON t.id = r.access_token_id
WHERE t.user_id = ?;

-- backend連携トークンの行。失効時に削除されるため、行が無ければ再接続(承認)が必要
SELECT id, passport_client_id, integration_id, last_used_at, updated_at
FROM mcp_user_backend_tokens
WHERE mcp_user_id = ?;

-- クライアント(事前登録・DCR)。行が無ければ削除済み(ClientDeleter は行をハード削除する。revoked=1 の行は通常は出ない)
SELECT id, name, revoked, dynamically_registered, created_at
FROM oauth_clients
WHERE id = ?;
```

backend(`application_integrations`・`personal_access_tokens`・`users.account_status`・`user_feature_suspensions`・`role_assignments`):

```sql
-- 連携(利用者ID=backendの users.id)。status が revoked(削除)なら401、disabled(無効化中)なら403 integration_disabled で拒否される(失効ではない。下の③)。personal_access_token_id が無いと拒否される
SELECT id, owner_user_id, status, client_name, personal_access_token_id, last_used_at, expires_at, updated_at
FROM application_integrations
WHERE owner_user_id = ?
ORDER BY updated_at DESC;
-- 停止した連携は連携一覧には出ないが、application_integrations には status='revoked' で残る(revoked_reason に理由。20261223-hide-revoked-integrations)。
-- 一覧に無い連携を確かめるときは、この SQL で status と revoked_reason を見る。

-- 連携が使うbackendのトークン。行が無い・expires_at が過去なら401(personal_access_tokens に失効フラグは無く、削除で失効する)
SELECT id, tokenable_id, name, abilities, last_used_at, expires_at, created_at
FROM personal_access_tokens
WHERE id = ?;   -- application_integrations.personal_access_token_id の値

-- アカウント状態(退職・停止・無効化は account_status が active 以外。403 + error_code=account_inactive になる)
SELECT id, email, account_status, updated_at FROM users WHERE id = ?;

-- 機能の一時停止(終了していないもの)。該当機能のルートが403になる(連携は失効しない)
SELECT user_id, feature_id, reason, starts_at, ends_at
FROM user_feature_suspensions
WHERE user_id = ? AND (ends_at IS NULL OR ends_at > NOW());

-- ロールの割当(ability・権限の判断の元)
SELECT id, role_id, scope_type, status, starts_at, ends_at, updated_at
FROM role_assignments
WHERE subject_id = ?;
```

**リフレッシュの理由コード**(`mcp_audit_logs.detail`。`reason=…; http=…; error=…`の形。成功は`http=200`)

| reason | HTTP | error | 意味 | 次にすること |
|---|---|---|---|---|
| (成功) | 200 | - | リフレッシュ成功 | 成功しているなら、401の原因はアクセストークンの期限切れ・古さ・失効など(①) |
| `invalid_client_not_found` | 401 | invalid_client | クライアントが無い(削除済み・無効化)。`oauth_clients`に行が無い | 再接続が必要。クライアントを登録し直してから、AIサービスで接続し直す |
| `invalid_client_auth_failed` | 401 | invalid_client | クライアントは有効だが、秘密が合わない | AIサービスのクライアントID・秘密の設定を確認する(再接続は不要) |
| `client_id_missing` | 400 | invalid_request | リクエストに`client_id`が無い | AIサービスの設定を確認する(再接続は不要) |
| `invalid_request` | 400 | invalid_request | その他の形式の誤り(`refresh_token`が無い等) | AIサービスのリクエストを確認する(再接続は不要) |
| `invalid_target` | 400 | invalid_target | `resource`(RFC 8707)が接続先と一致しない | 接続先のURLの設定を確認する(再接続は不要) |
| `refresh_token_reuse_detected` | 400 | invalid_grant | 使用済みのリフレッシュトークン(毎回更新で替わった旧トークン)を再送した(再利用の検知)。同じ系列の全てのリフレッシュトークンと、紐づくアクセストークンを失効した。監査は`result='revoked'`・`detail`に`revoked_rows=N`(失効した行数) | 再接続(利用者がAIサービスで承認し直す)。猶予は設けない(直後の再送・並行更新の後続も同じ)。繰り返すなら、AIサービスがリフレッシュ後に古いトークンを使っていないかを確認する(下のローテーション) |
| `refresh_token_expired` | 400 | invalid_grant | リフレッシュトークンの有効期限切れ | 再接続 |
| `refresh_token_revoked` | 400 | invalid_grant | 失効済み(backendの失効・再利用の検知による系列の失効・クライアントの削除など。`revoked_reason`で区別できる) | 再接続。直前に`refresh_token_reuse_detected`・`backend_check_failed`があれば、その原因を先に見る |
| `refresh_token_client_mismatch` | 400 | invalid_grant | 別のクライアントのリフレッシュトークンで更新した | AIサービスが`client_id`を取り違えていないか確認する(再接続は不要) |
| `refresh_token_malformed` | 400 | invalid_grant | リフレッシュトークンを復号できない・形式が不正(AIサービス側で値が壊れている等) | AIサービスの保存・送信を確認し、続かなければ再接続 |
| `refresh_token_invalid` | 400 | invalid_grant | 上のどれにも当たらない(リフレッシュトークンの行が無い等。判別できない) | 最初の失敗(`backend_check_failed`・`backend_link_missing`など)を時刻順に見る。続かなければ再接続 |
| `backend_link_missing` | 400 | invalid_grant | mcpに連携の行が無い(失効・削除済み) | 再接続(承認ページで承認し直す) |
| `backend_check_failed` | 400 | invalid_grant | backendの`/access/me`が失効条件(401・403)を返した。`backend_status`・`backend_path`に入る。同じ時刻に`revoked`の行も残る | 再接続。原因が`/access/me`の403・`account_inactive`なら、backend側の状態(能力・アカウント)を直してから再接続させる(④) |
| `invalid_scope` | 400 | invalid_scope | 要求したスコープが許可されていない | AIサービスのスコープの指定を確認する(再接続は不要) |
| (その他) | 他 | error の値 | 想定外の応答。`reason`に`error`の値が入る(本文が無いときは`unknown`) | mcpのログを確認する |

**リフレッシュトークンの毎回更新**(正常な動作)

- リフレッシュのたびに新しいアクセストークン・リフレッシュトークンが発行され、使った側は使えなくなる(`revoked=1`)。古い行が増えるのは正常。
  (公開クライアントの場合。機密クライアントはリフレッシュトークンを固定のため、行は増えず、アクセストークンだけが新しくなる。変更セット `20261227-confidential-client-refresh`)
- 使用済みのリフレッシュトークンを再び使うと`refresh_token_reuse_detected`(400・invalid_grant)になり、**同じ系列(その接続)の全てのリフレッシュトークンとアクセストークンが失効する**。猶予期間は設けない(変更セット `20261226-refresh-token-reuse-detection`)。
  - AIサービスが並列にリフレッシュした場合、後続は再利用として扱われ、先行で発行された新しいトークンも失効する。成功した側の結果を続けて使うことはできないので、利用者の再接続が必要になる。
  - 更新の数秒後に古いトークンを再送するクライアント(Muse等)は、公開クライアントとして接続していると、再送のたびに系列が失効する。Museを機密クライアントとして接続すると、固定のため再送は成功する(「Museを機密クライアントとして接続する」の手順)。
- 失効の後の再試行は、失効済みのトークンのため`refresh_token_revoked`(失効の理由は`revoked_reason`)になる。最初の失敗(`refresh_token_reuse_detected`・`backend_check_failed`・`backend_link_missing`など)を時刻順に見て原因を特定する。
- 失効済みのリフレッシュトークンの行は、再利用の検知のため削除しない。`php artisan passport:purge`(失効・期限切れの行を削除する)はスケジュールしない。手動で実行すると、再利用の検知の対象を失うので実行しない。


**③ `revoked`行の見方**

| backend_status | backend_path | 意味 | 次に確認すること |
|---|---|---|---|
| 401 | (任意) | backendが連携トークンを拒否(連携の削除・停止、トークン期限切れ・削除)。または backend の設定ミスで一時的に401を返した | `application_integrations.status`・`personal_access_tokens`の行。同時刻に他の利用者も`revoked`か(⑦) |
| 403 | `/access/me` | 連携トークンのability欠落、またはアカウント状態(`account.active`・`ability:profile:self:read`) | `users.account_status`・連携の`personal_access_tokens.abilities` |
| 403 | 任意 + 本文 error_code=account_inactive | 退職・停止・無効化(`EnsureActiveAccount`) | `users.account_status`。退職処理(⑥) |

| 403 | 任意 + 本文 error_code=integration_disabled | 利用者が連携を**無効化**した(changeset 20261224-integration-disable-enable-delete)。**失効ではない**。トークン・連携の行は残っている。`EnsureIntegrationEnabled` | `application_integrations.status='disabled'`。利用者が「API・MCP連携」画面で有効化すれば、同じトークンで再び使える(再接続は不要) |

`/access/me`以外の403(機能停止・権限不足のルート)では失効しない(ツールのエラーになるだけ)。5xx・タイムアウトでも失効しない。
**無効化中の403(`integration_disabled`)は失効させない**(mcpは`mcp_audit_logs`に`revoked`の行を残さず、連携とトークンも残す)。
401の失効と取り違えて再接続させないため、まず下のSQLで`status`を確かめる。`disabled`なら利用者が無効化した状態で、有効化すれば戻る(作り直しは不要)。

```sql
-- backend: 無効化中の連携か(disabled なら、利用者が無効化した。有効化で戻せる。revoked なら削除済み)
SELECT id, owner_user_id, status, client_name, personal_access_token_id, updated_at
FROM application_integrations
WHERE owner_user_id = ? AND status IN ('disabled', 'revoked')
ORDER BY updated_at DESC;
```

**④ 再接続の案内**

失効した連携は、利用者がAIサービスで再接続(承認ページで承認し直す)しない限り使えない。`mcp_user_backend_tokens`の行は失効時に削除されているため、
再承認で新しい連携が作られる。原因が`/access/me`の403・`account_inactive`の場合は、backend側の状態(能力・アカウント)を直してから再接続させる。
直さずに再接続すると、同じ判定で再び失効する。

リフレッシュの理由コード(②)で判断する。再接続が必要なのは`invalid_client_not_found`・`backend_link_missing`・`backend_check_failed`・`refresh_token_reuse_detected`・`refresh_token_expired`・`refresh_token_revoked`、および`refresh_token_invalid`(判別できない不正)・`refresh_token_malformed`が続く場合。
`invalid_client_auth_failed`・`client_id_missing`・`invalid_request`・`invalid_target`・`invalid_scope`・`refresh_token_client_mismatch`は、AIサービス側の設定(クライアントID・秘密・接続先・スコープ)を直せば再接続は不要。

**⑤ デプロイの順序は backend を先にする**

退職者・無効化されたアカウントの判定(`account_inactive`の403)は、backendが`error_code`を返すようになってからmcpが失効を判断する。
mcpを先に上げると、backendがまだ`error_code`を返さず、退職者の連携が失効しない(安全側に働かない)。`backend/`のデプロイ後に`mcp/`をデプロイする。

**⑥ 退職処理後の手順(失効は backend が行う)**

退職・無効化(`account_status`が`active`・`leave`以外)は、backendのReactor(`RevokeIntegrationsOnAccountDeactivatedReactor`)が
その利用者の連携を`account_inactive`で停止する(同じトランザクション)。mcp側は`mcp_user_backend_tokens`を、失効時の通知と合わせて削除する。
以前の暫定手順(mcp側の`mcp_user_backend_tokens`とトークンを手で削除する)は、通常は不要になった。
backendの連携が残っている場合だけ、§10の`integrations:revoke-for-inactive-accounts`(試し実行→`--execute`)で整理する。
mcpのDBを手で直す必要がある場合は、トークンの失効だけを行う(連携の停止はbackendの画面・運用コマンドで行う)。

```sql
-- mcp DB。対象の利用者(mcp_users.id)。通常は不要(手動で行う場合のみ)
UPDATE oauth_access_tokens SET revoked = 1 WHERE user_id = ?;
UPDATE oauth_refresh_tokens SET revoked = 1
WHERE access_token_id IN (SELECT id FROM oauth_access_tokens WHERE user_id = ?);
```

削除後は連携が無いためツールは「連携が見つかりません」を返し、backendを呼ばない。

**⑦ 401の失効が全連携に広がるときの切り分け**

backendが一時的に401を返す設定ミス(認証ミドルウェア・APP_KEY・トークン検証の設定の変更など)でも、401を受けた連携は全て失効しうる(受容している。`docs/changesets/20261223-mcp-revocation-policy` 決定10)。
同じ時刻に複数の利用者の`revoked`行が並ぶ場合は、利用者側の問題ではなくbackendの応答の問題を疑う。
backendの設定(`.env`・キャッシュ・デプロイ直後の変更)を確認し、直した後は利用者に再接続を案内する。

**⑧ タイムアウト後の二重実行の確認**

ツールが「flow-officeの応答がタイムアウトしました。操作は実行済みの可能性があります」を返した場合、打刻・日次勤怠が実際に反映されたかを先に確認する。
再実行は、確認してから行う。

```sql
-- 打刻(出勤・退勤・休憩)。タイムアウトした時刻の前後を見る
SELECT punch_type, punched_at, source, created_at
FROM attendance_punches
WHERE user_id = ? AND created_at BETWEEN ? AND ?
ORDER BY punched_at;

-- 日次勤怠(月次下書きの一括反映・日次編集の結果)
SELECT work_date, actual_start_at, actual_end_at, updated_at
FROM attendance_days
WHERE user_id = ? AND work_date BETWEEN ? AND ?;
```

打刻が2件に増えている場合は、画面の打刻履歴から誤りの打刻を確認して修正する(打刻は削除・上書きしない原則。docs/03-architecture.md 3.6)。

**⑨ `/access/me`が到達不能・5xxのあいだは、ツールが一覧から消える**

mcpは、ツールを出す前にbackendの`/access/me`を確認する。この確認が到達不能・5xxのあいだは安全側に倒し、ツールを一覧から外す
(呼び出すと`Tool not found`になる)。これは仕様どおりで、連携は失効しない。backendの復旧後、次の一覧取得から戻る。

**⑩ 連携失効の通知の再送待ち(mcp)**

mcpがbackendへ失効・再接続の通知を送れなかった行は、`pending_integration_revocations`に残り、`mcp:retry-revocation-notices`が再送する。
送れた行は削除され、12回失敗した行は破棄されてログに残る。持ち主のメールは行にのみ入り、ログには出ない。

```sql
-- mcp DB。再送待ち(next_attempt_at が来ていれば次の再送で送られる)
SELECT id, integration_id, reason, replaced_by, attempts, last_status, next_attempt_at, created_at
FROM pending_integration_revocations
ORDER BY next_attempt_at;
```

`last_status`が404なら、backendが`/integrations/mcp-link/revoke`を未デプロイ。429なら`mcp-link-revoke`のレート制限、5xxはbackendのログを確認する。
`last_status`がnullならタイムアウト・接続失敗(ネットワーク)。

**⑪ リフレッシュ要求の詳細な記録(一時的な調査用テーブル。変更セット `20261227-refresh-attempt-log`)**

`oauth_refresh_attempts`(mcp のDBのみ・画面なし・外部キーなし)は、`/oauth/token` の `grant_type=refresh_token` の要求1回につき1行を残す。
`mcp_audit_logs`(②)の`oauth/refresh`の行と`request_id`で突き合わせられる。処理時間・受信と完了の時刻・トークンの世代・接続元を見るためのもので、
**自動削除はしない**。調査が終わったら手で削除する(下の「後片付け」)。トークン・リフレッシュトークン・`client_secret`・リクエスト本文は残さない。

| 列 | 型 | 意味 |
|---|---|---|
| request_id | char(36) | `mcp_audit_logs.request_id` と同じ値(突き合わせ用。索引あり) |
| received_at | datetime(3) | 受信時刻(`/oauth/token` のミドルウェアの先頭。索引あり) |
| finished_at | datetime(3) | 応答を作った時刻 |
| duration_ms | int | 処理全体の所要(ミリ秒) |
| backend_check_ms | int・null可 | backend の連携確認(`/access/me`)の所要。確認を呼ばなかった場合はnull |
| outcome | varchar(16) | `success`・`failed`・`revoked`(再利用の検知で系列を失効)。`mcp_audit_logs.result`と同じ |
| reason | varchar(64)・null可 | 理由コード(`mcp_audit_logs.detail`と同じ。成功はnull) |
| http_status | smallint | 応答のHTTPステータス |
| client_id | varchar(64)・null可 | OAuthクライアントのID(分かる場合) |
| mcp_user_id | bigint・null可 | 利用者(リフレッシュトークンから引けた場合) |
| family_id | char(80)・null可 | 提示されたトークンの系列のID(リフレッシュトークンのIDそのもの。`oauth_refresh_tokens.family_id`と同じ) |
| generation | smallint・null可 | 系列の初代からの世代(初代=0。系列のない旧行はnull) |
| token_ref | char(16)・null可 | 提示されたリフレッシュトークンのIDのSHA-256の先頭16桁(一方向の短い印。同じトークンの要求を突き合わせる。索引あり) |
| new_token_ref | char(16)・null可 | 成功時に発行した後継の印(次の要求の`token_ref`と一致する) |
| presented_state | varchar(16)・null可 | 提示された行の状態。`active`・`rotated`(使用済み)・`revoked`・`expired`(期限切れ。行は見ていない)・`unknown`(行が無い) |
| seconds_since_used | decimal(12,3)・null可 | `rotated`のとき、その行が毎回更新で替わってから経った秒。`used_at`は秒精度のため、小数部は目安 |
| inflight_same_token | smallint・null可 | 受信時に、同じ`token_ref`の処理中の要求の数(自分を除く。60秒のキャッシュで数える。取れなければnull) |
| remote_ip | varchar(45)・null可 | 接続元のアドレス(`REMOTE_ADDR`) |
| forwarded_for | varchar(255)・null可 | `X-Forwarded-For` の先頭1つ |
| user_agent | varchar(255)・null可 | `User-Agent`(255字まで) |
| http_protocol | varchar(16)・null可 | `HTTP/1.1` 等 |
| connection_header | varchar(64)・null可 | `Connection` ヘッダ |
| content_length | bigint・null可 | `Content-Length` ヘッダ |

**判別のしかた**(同じ`token_ref`の2行を`received_at`順に並べる)。`gap_ms`は「前の完了」から「後の受信」までの差(負なら並行)。

```sql
-- mcp DB。同じ token_ref の要求の組を受信順に並べ、前の完了と後の受信の差(gap_ms)を出す(MySQL)
SELECT a.token_ref,
       a.received_at AS first_received_at, a.finished_at AS first_finished_at,
       a.duration_ms AS first_duration_ms, a.outcome AS first_outcome,
       a.remote_ip AS first_remote_ip, a.user_agent AS first_user_agent,
       b.received_at AS next_received_at, b.outcome AS next_outcome, b.reason AS next_reason,
       b.seconds_since_used, b.inflight_same_token AS next_inflight,
       b.remote_ip AS next_remote_ip, b.user_agent AS next_user_agent,
       TIMESTAMPDIFF(MICROSECOND, a.finished_at, b.received_at) / 1000 AS gap_ms
FROM oauth_refresh_attempts AS a
JOIN oauth_refresh_attempts AS b
  ON b.token_ref = a.token_ref
 AND b.received_at > a.received_at
WHERE a.token_ref = ?            -- 調べたい token_ref(下の一覧で選ぶ)
ORDER BY a.received_at, b.received_at;

-- 同じ token_ref が2回以上提示された組の一覧(新しい順)
SELECT token_ref, COUNT(*) AS n, MIN(received_at) AS first_at, MAX(received_at) AS last_at
FROM oauth_refresh_attempts
WHERE token_ref IS NOT NULL
GROUP BY token_ref
HAVING COUNT(*) > 1
ORDER BY last_at DESC
LIMIT 50;
```

- **応答のタイムアウトからの再試行**: 初回の`duration_ms`が大きい(相手の待ち時間を超える)。再送の`received_at`が初回の`finished_at`の直前か、それ以降。再送の`seconds_since_used`が初回の`duration_ms`に近い。
- **並行する更新**: 同じ`token_ref`の2要求の`received_at`がほぼ同時(後の受信が前の完了より前=`gap_ms`が負)。`inflight_same_token`が1以上。
- **古い保存の再送**: 初回の完了後に十分な間をおいての再送(`seconds_since_used`が数十秒以上)。`user_agent`・`remote_ip`が初回と違えば、別の端末・ワーカーの可能性。

```sql
-- 同時の要求が取れた行(並行の候補)
SELECT received_at, finished_at, duration_ms, token_ref, outcome, reason, inflight_same_token, remote_ip
FROM oauth_refresh_attempts
WHERE inflight_same_token >= 1
ORDER BY received_at DESC;
```

**後片付け**: 調査が終わったら、テーブルを削除する(自動削除は実装していない)。`mcp:prune-audit-logs` の対象ではない。

```sql
-- mcp DB。調査後に実行する
DROP TABLE oauth_refresh_attempts;
```

マイグレーションの記録も消すなら、`php artisan migrate:rollback --path=database/migrations/2026_12_27_000001_create_oauth_refresh_attempts_table.php`(テーブルを作り直さない限り実行は不要)。

### DCRの登録要求の確認(Museなどの登録要求。変更セット `20261227-oauth-client-auth-method`)

DCR(`POST /oauth/register`)の成功(201)と拒否(400)は、`mcp_audit_logs` に `tool_name='dcr_register'` で1件ずつ残る(mcp のDBのみ)。
接続先が要求した `token_endpoint_auth_method`(認証方式)と `grant_types` は `detail` に残る。Museがどの認証方式を要求しているかは、この記録で分かる。

- `detail` の形式: `requested_auth=<要求値|なし>; granted_auth=none; requested_grants=<カンマ区切り|なし>; granted_grants=authorization_code,refresh_token`
- `requested_*` は要求された値(英字・数字・`_,:.-` 以外の文字は捨てる。`requested_auth` は40文字、`requested_grants` は80文字まで)。
  `granted_*` は応答で付与した値(DCRは公開クライアントだけを作るため、`granted_auth` は常に `none`)。拒否のときの `granted_*` は付与する予定の値で、クライアントは作られていない。
- シークレット・リクエスト本文・redirect URIの全体は残さない。`client_name`・`redirect_host`・成功のときの `client_id` は、既存の列に入る。
- リダイレクトURLが形式の検証に違反する要求は拒否される(許可オリジンの判定は無い)。
- 要求が `client_secret_basic`・`client_secret_post`・`private_key_jwt` でも登録は通る(RFC 7591 §3.2.1。応答は `none`)。要求と応答が違うのは正常。

```sql
-- 直近のDCRの登録要求(新しい順)。Museの要求は redirect_host で絞る(Museのコールバックは agent.meta.ai)
SELECT created_at, result, client_id, client_name, redirect_host, detail
FROM mcp_audit_logs
WHERE tool_name = 'dcr_register'
ORDER BY created_at DESC
LIMIT 50;

-- 登録されたクライアントの認証方式(secret の値は見ない。機密かどうかは has_secret で分かる)
SELECT id, name, token_endpoint_auth_method, (secret IS NOT NULL AND secret <> '') AS has_secret, dynamically_registered, created_at
FROM oauth_clients
ORDER BY created_at DESC
LIMIT 50;
```

## 6. cron設定

3アプリとも常駐ワーカーを前提にしない。各アプリのcrontabに**1行だけ**登録する
(具体的なジョブスケジュールは各アプリの`routes/console.php`側で定義済み)。

```cron
* * * * * cd /path/to/backend && /usr/bin/php8.x artisan schedule:run >> /dev/null 2>&1
* * * * * cd /path/to/mcp     && /usr/bin/php8.x artisan schedule:run >> /dev/null 2>&1
```

cronのPATHには`php`が含まれないことが多い。**必ずphpバイナリをフルパスで指定すること**
(XSERVERで実際に使われているPHPバージョンのパスを確認する)。frontendはSPAの静的配信のみで
cron不要。

## 7. デプロイ後の疎通確認

```
curl -I https://example.com/flow-office/                                  # 200 (frontend)
curl    https://example.com/flow-office/api/onboarding/status             # 200 JSON (backend)
curl -I https://example.com/flow-office/api/api-docs                      # 200 (Swagger UI)
curl    https://example.com/.well-known/oauth-protected-resource/flow-office/mcp   # 200 JSON(resourceがMCP URLと一致すること)
curl    https://example.com/.well-known/oauth-authorization-server/flow-office/mcp # 200 JSON(S256のみ。`registration_endpoint`がある。DCRは常に有効)
curl -I -X POST https://example.com/flow-office/mcp/                      # 401 + WWW-Authenticate(トークン無し。404/405/500ではないこと)
```

最後の`POST /flow-office/mcp/`(末尾スラッシュあり。理由は下記「8. リハーサルで
発見した注意点」参照)は、JSON-RPCエンドポイントがアプリのルート(`/`)に登録されて
いるため成立する。mcp/では`route:cache`を使わない運用にしているため、ここが
**404か405で返ってきた場合はmcp/の`bootstrap/cache/routes-v7.php`が古いデプロイの
`route:cache`実行によって残ってしまっている可能性が高い**ので、`route:clear`で
切り分けること。

cron設置後、`schedule:run`が実際に1分毎に発火しているか、DBキュー(`jobs`テーブル)に
積んだジョブが処理されるかを一度確認する(ログや`jobs`テーブルの行数で確認できる)。

## 8. リハーサルで発見した注意点

今後別のドメイン構成・別のPHPバージョンで再デプロイする際にも再発しうるため記録する。

- **`bootstrap/app.php`内の`env()`は`.env`を読めない**: Laravel標準の`.env`読み込み
  ブートストラッパーは`bootstrap/app.php`実行後に動くため、`withRouting()`の`apiPrefix`引数
  などここで`env()`を直接呼んでも常に既定値にフォールバックする(`config:cache`の有無に
  関わらず)。`backend/bootstrap/app.php`は先頭で`Dotenv::createImmutable(...)->safeLoad()`を
  明示的に呼んで回避している。同種の「起動の最速部分でしか使えない設定値」を追加する際は
  この先読みが必要になることに注意。
- **`route:cache`とURLサブパス配置の組み合わせで、ルート`'/'`が誤って405になる**:
  Laravel/Symfonyの既知の問題として、アプリがサブディレクトリにマウントされ
  (basePathが空でない)、かつルートキャッシュが有効な場合、文字通りのルート`'/'`への
  リクエストが「このメソッドは許可されていない」405として扱われることがある(クロージャ・
  `Route::redirect()`・通常のコントローラアクションいずれでも再現し、GET/POSTいずれの
  登録でも再現する)。当初「GETでのみ再現する」と判断してmcp/のJSON-RPCエンドポイント
  (`POST /`、`mcp/routes/api.php`)を例外的に`'/'`へ登録したが、2026-07-20の本番デプロイ
  で`POST /flow-office/mcp`が405を返しパイプラインが失敗する事故が発生し、POSTでも
  再現することが判明した。
  mcp/のJSON-RPCエンドポイントはマウントパス直下(`/flow-office/mcp`)がそのままエンド
  ポイントになる設計を維持するため、ルート自体は`'/'`から動かさず、代わりに**mcp/では
  `route:cache`を実行しない**ことでこの問題を回避している(`deploy/scripts/activate-release.sh`
  参照。`config:cache`/`view:cache`は問題ないため引き続き実行する)。ルートキャッシュを
  使う前提でサブパス配置する他アプリ(backend/等)で新たに文字通りの`'/'`にルートを
  追加する場合も、同じ理由で**`route:cache`を使わない**か、**`'/'`にルートを登録しない**
  設計にすること(案内が必要な場合はWebサーバー側のリダイレクトで対応する)。
- **Apacheの`Alias`は宣言順マッチ**: 最長一致ではない。限定的なパスを先に書かないと、
  一般的なパスのAliasに奪われる。
- **シンボリックリンクで実ディレクトリとして見える`/api`・`/mcp`直下への末尾スラッシュ
  なしアクセスは、Apache本体(`mod_dir`)にディレクトリとして処理され、期待通りに
  動かないことがある**: `frontend/dist/api`・`frontend/dist/mcp`はそれぞれ
  `backend/public`・`mcp/public`へのシンボリックリンクであり、Apacheからは実
  ディレクトリに見える。末尾スラッシュなしで`/flow-office/mcp`のようにこのディレクトリ
  直下へアクセスすると、`mod_dir`が`frontend/dist/.htaccess`のRewriteRuleより先に
  ディレクトリとして処理してしまい、301リダイレクト(既定の`DirectorySlash On`時)や
  素の403(GET)/404(POST)になることがある。これはメソッドに関わらず起きるため、
  `POST /flow-office/mcp`のようなボディ付きリクエストが期待通りの401(mcp/側の
  レスポンス)を返さず、ヘルスチェックが失敗する事故が発生した。

  `.htaccess`側だけでの対処(`DirectorySlash Off`、RewriteRuleのsubstitutionを
  相対パス/絶対パスに変える、シンボリックリンク名をURLパスと違える等)を複数試したが、
  この本番環境では`mod_dir`が`mod_rewrite`より先に評価されるため確実には防げず、
  シンボリックリンク名を変える方式はLaravelの`SCRIPT_NAME`/`REQUEST_URI`の前提
  (物理パスとURLパスの接頭辞が一致すること)を壊してしまい、`api/onboarding/status`
  等の既存エンドポイントまで壊れる regressionを起こした。

  最終的に、**末尾スラッシュありの`/api/`・`/mcp/`は問題なく動く**ことを確認した上で、
  末尾スラッシュなしの直下アクセスは無理に修正せず、そちらを正としてヘルスチェック・
  MCPクライアント設定を統一する方針にした(`.github/workflows/deploy.yml`の
  ヘルスチェックは`POST $BASE_URL/mcp/`を叩く)。mcp/のOAuthディスカバリー
  (`/mcp/.well-known/oauth-protected-resource`)が広告するリソースURLも、この制約に
  合わせて末尾スラッシュ付きにすることを今後検討すること。
- **MySQLの識別子長制限(64文字)**: Laravelの自動命名する複合`unique`/`index`・外部キー
  (`foreign`)制約名は、テーブル名・カラム名が長いと64文字を超えてマイグレーションが
  失敗する。SQLite(ローカル開発・従来のCI)は無制限のため気づけない。長くなりそうな
  複合index・外部キーには明示的に短い名前を指定すること
  (`$table->foreignUuid('col')->constrained('table', 'id', '短い制約名')`、
  `$table->index([...], '短いindex名')`)。
  2026-08にこの理由で本番デプロイが失敗する事故が2度目に起きたため、
  `.github/workflows/tests.yml`の`migrate-mysql`ジョブでPR・デプロイ前に実際のMySQLへ
  `migrate`→`migrate:rollback`→`migrate`を通して検証するようにした(sqliteだけの
  `tests`ジョブでは検知できないため、必ずMySQLで確認する)。このジョブが失敗する場合、
  本番デプロイでも同じ理由で失敗する。
  本番の MySQL は 5.7.27 のため、同じ `tests.yml` の `migrate-mysql57` ジョブ(`mysql:5.7`)で `migrate`→`migrate:rollback`→`migrate` に加え、
  `tests/Feature/EventSourcing`・`tests/Unit/EventSourcing` を `backend/phpunit.mysql.xml` で実行する(並列なし。変更セット
  `20261205-ci-mysql57-and-orphan-investigation`)。`explicit_defaults_for_timestamp` は本番の実測値(0=OFF。3.15 (b) の確認)に合わせ、
  MySQL 5.7 の既定のまま変更しない。
  SQLite 前提のテストには `#[Group('sqlite-only')]`(理由は各テストの直前のコメント)を付け、`phpunit.mysql.xml` の
  `<groups><exclude>` で外す(通常の `phpunit.xml` は除外せず全て流す。変更セット `20261205-mysql57-ci-findings`)。外したテストと理由:
  - `MigrateRequestTypesCommandTest` の4件(dry_run_prints_the_plan / execution_migrates_the_legacy_data / running_it_again / unknown_integer_request_type_id): 補助が `sqlite_master` を直接読む。
  - `ReadModelRebuilderTest` の4件(rebuild_restores_a_broken_projection / dry_run_returns_the_same_summary / time_limit_of_zero / tables_with_foreign_keys): 補助が `PRAGMA foreign_keys` を直接読む。
  - `ReadModelFingerprinterTest` の4件(自動採番の主キーを参照する列2件・参照先が無い孤児・参照がnullの行): 補助が `PRAGMA defer_foreign_keys` を実行する。
  - `StoredEventCorrectorTest::test_deleting_a_middle_version_leaves_a_gap_and_is_rolled_back`: バックアップ表の DDL が MySQL では暗黙コミットされ、テストを包むトランザクションのセーブポイントが消える(`app` は DDL をトランザクションの外で実行するため本番の挙動の問題ではない)。
  - `EventTimestampMigrationTest::test_on_sqlite_the_migration_changes_nothing_in_either_direction`: ドライバ名が sqlite であることを断定する。
  このジョブの初回実行で見つかった本番でも起きうる不具合は修正した: `AssetProjector::onAssetReturned` が `returned_at` に ISO 8601 文字列(`+00:00` 付き)を
  クエリビルダで直接書き、MySQL 5.7 が 1292 で拒否していた(DB の日時 `Y-m-d H:i:s`(UTC)に変換して書く)。
- **マイグレーションの外部キー参照順序**: 参照先テーブルを作るマイグレーションより後に
  参照元を実行してしまうと、SQLiteでは無警告で通るがMySQLでは外部キーエラーになる。
- **composer.json(`^8.3`)とcomposer.lockの不一致**: 現状`composer.lock`はsymfony系が
  PHP 8.4.1以上を要求しており、PHP 8.3環境では`composer install`自体が失敗する
  (CI・devcontainerは既にPHP 8.4を使用)。本番のPHPバージョンをどちらに合わせるか要判断
  (`composer.json`を`^8.4`に上げるか、依存を8.3対応に戻すか)。backend/mcp両方に該当。
- **OAuth鍵ファイルの権限**: `storage/`配下を一括でグループ書き込み可能にすると、
  `passport:keys`が生成した鍵ファイルも一緒に緩んでしまい、league/oauth2-serverの
  権限チェックで500エラーになる。鍵ファイルは常に600を維持すること。

- **migrate失敗が`current`の切替をブロックし、以後のデプロイも同じ理由で失敗し続ける**:
  MySQLはDDL(`CREATE TABLE`/`ALTER TABLE`等)をトランザクション内でもロールバックせず
  即コミットする。そのため「テーブル作成自体はDB上で成功したが、直後の`migrations`
  テーブルへの記録処理でmigrateコマンド自体が中断した(SSHセッション切断等)」状態が
  起こり得る。`activate-release.sh`は`migrate --force`が失敗するとその場で停止し
  `current`の切替まで到達しないため、本番は古いリリースのままになる。この状態になると、
  次回以降のデプロイでも**同一のマイグレーションが「table already exists」等で
  同じ理由により失敗し続け**、誰かが手動で気づいて復旧しない限り`current`が永遠に
  進まない(2026-08-01に本番で実際に発生。約3日分のマージがデプロイされないまま
  気づかれなかった)。

  `activate-release.sh`はmigrate失敗時に`migrate:status`の全出力を診断情報として
  ログに残すようにしてある(`run_migrate`関数)。復旧手順:
  1. GitHub Actionsのデプロイログで、失敗したmigrate:statusの出力を確認し、
     どのマイグレーションが`Pending`のまま止まっているか特定する
     (手元で確認する場合は対象アプリのディレクトリで`php artisan migrate:status`)
  2. 該当テーブル/カラムが実際のDBに存在するか、マイグレーション定義と一致するかを
     `SHOW CREATE TABLE <table>;`等で確認する
  3. 一致していれば(=単なる記録漏れ)、`migrations`テーブルに手動で行を追加する:
     ```sql
     SELECT MAX(batch) FROM migrations;  -- 現在の最大batch番号を確認
     INSERT INTO migrations (migration, batch)
     VALUES ('<マイグレーションファイル名(.php抜き)>', <上記+1>);
     ```
  4. 一致していなければ(=作成が構造の途中で中断した可能性)、不足しているカラム/
     制約を`ALTER TABLE`で個別に補うか、テーブルを`DROP`してから再デプロイで
     作り直す(どちらが安全かはデータの有無で判断する)
  5. GitHub Actionsのデプロイを再実行する(`workflow_dispatch`または空コミットpush)

## 9. 未対応の既知課題

- mcp/にCIワークフローが存在しない(`.github/workflows/`にbackend用・frontend用のみ)。
  `phpunit.xml`の設定不備(存在しない`tests/Unit`参照)によりFeatureテストが一度も
  実行されていなかった問題は2026-07-19に修正済みだが、CI組み込みは別途対応が必要。

## 10. OAuth2クライアントの信頼(変更セット 20261227-oauth-client-trust)のデプロイと運用

信頼を、OAuth2クライアントの状態(`oauth_client_states`)と自動信頼ルール(`oauth_auto_trust_rules`)に一本化した(docs/25 UC-I005、docs/16、docs/17)。
旧「認定」「接続先の認定」(`20261227-trusted-destination`)は置き換わった。

backend の migration は3本: `oauth_client_states`の新設(`2026_12_28_000010`)・`oauth_auto_trust_rules`の新設(`2026_12_28_000020`)・`application_integrations`の`is_client_verified`・`redirect_uris`の列の削除(`2026_12_28_000030`)。
旧テーブル(`mcp_trusted_clients`・`mcp_trusted_destinations`・`mcp_trust_request_links`)は、移行の後に別のマイグレーションで削除する。

### 10.1 移行(過去のイベント履歴の作り直し)のデプロイ前に確かめるSELECT

本番の旧イベントの規模と、移行で注意が要るケースを、デプロイ前に確かめる(読み取りのみ)。

```sql
-- 旧イベントの件数(短名ごと)
SELECT event_class, COUNT(*) FROM stored_events
WHERE event_class LIKE 'mcp\_client.%' OR event_class LIKE 'mcp\_destination.%'
GROUP BY event_class;

-- 認定されたまま(最後が trusted)のクライアントと、解除されたクライアント
SELECT aggregate_uuid, MAX(id) AS last_id FROM stored_events
WHERE event_class IN ('mcp_client.trusted','mcp_client.untrusted') GROUP BY aggregate_uuid;

-- 未完了の認定依頼(移行コマンドが取り下げる)
SELECT COUNT(*) FROM stored_events WHERE event_class = 'mcp_client.trust_requested';

-- 旧い連携(clientId なし。移行では補完されず診断に件数が出る)
SELECT COUNT(*) FROM stored_events
WHERE event_class = 'application_integration.registered' AND event_properties NOT LIKE '%"clientId":"%';
```

```sql
-- 旧の権限キーの行(参照マスタ permissions。デプロイ後はmigrationで改名され0件になる)
SELECT code FROM permissions WHERE code LIKE 'mcp\\_client.%';
```

あわせて、デプロイ前(旧コード)に、管理画面の運用コマンド「データの作り直し」(`read-models:rebuild`)を試し実行し、差分が0であることを基準として記録しておく
(移行コマンドは、リビルド後に他の表が変わると停止するため、既存のドリフトがあると止まる)。

### 10.2 移行の使い方とデプロイの順

移行は、管理画面の運用コマンド「OAuth2クライアントの信頼への一本化(過去データの作り直し)」(CLI: `php artisan integrations:migrate-oauth-client-trust`)で行う。

- **試し実行**(既定): mcpの内部API(`GET /internal/clients`)の一覧をスナップショットとして保存し(`storage/app/private/oauth-client-trust-migration/mcp-clients-snapshot.json`。client_id・name・redirect_uris・registration_type・is_confidential だけ)、全てをトランザクション内で仮に当て、リビルドと検証をしてから戻す。件数と停止条件だけが診断に出る(値・秘密は出さない)。
- **本実行**(`--execute`): 試し実行のスナップショットを使い(mcpには接続しない)、実行前にバックアップ表 `stored_events_backup_oauth_trust_YYYYmmddHHMMSS` を作り、1トランザクションで旧イベントを新イベントへ作り直し、Projectorをリビルドする。成功後にスナップショットを消す。対象が無い(移行済み)場合は「対象なし」で何も変えない(冪等)。**本番の本実行は、ユーザーの許可を得てから行う**。
- 移行の方針は「現在の状態をそのまま引き継ぐ」: 旧で実効信頼済み(事前登録・クライアントの認定・全URLが認定済み接続先のどれか)なら新も信頼済み、そうでなければ未信頼。移行前後の判定は検証で突き合わされ、一致しなければ停止する。旧で解除されたが接続先の認定などで信頼済みのままだったクライアントは、解除の記録を移さない。
- 停止条件(何も変更しない): mcpに接続できない・スナップショットが無い(本実行)・スナップショット後に関係イベントが増えた・未知の旧イベントがある・新旧のイベントが混在している・リビルド後に`oauth_client_states`・`oauth_auto_trust_rules`以外の表が変わる・移行後の判定が旧の実効判定と一致しない。mcpに居ない孤児のクライアントは、件数を診断に出して続行する。
- 権限キーの改名(`mcp_client.manage`→`oauth_client.manage`・`mcp_client.trust`→`oauth_client.trust`)は、この移行コマンドでは行わない。権限キーの文字列はイベントに無く(`role.permissions_changed`などは権限の整数IDで記録する)、カタログの参照マスタ`permissions`の行だけが持つため、IDを保つmigration `2026_12_28_000060_rename_mcp_client_permissions_to_oauth_client`が、デプロイの`migrate`で自動的に改名する(`access-control:sync-catalog`はmigrateのあと)。付与イベントの作り直しは不要。デプロイ後は10.1の`SELECT code FROM permissions WHERE code LIKE 'mcp\\_client.%'`が0件になることを確かめる。
- 実行中は全APIがメンテナンス扱い(503)になる。

デプロイの順:

1. 配備する(新コードと migration `2026_12_28_000010`〜`000040`・`000060`(権限キーの改名)。`000040` が旧3表を削除するが、移行は旧イベントだけを読み旧表は読まない)。
2. 管理画面で試し実行し、件数と停止条件を確認する。
3. ユーザーの許可を得て本実行する。
4. 管理画面の「データの作り直し」(`read-models:rebuild`)を試し実行し、差分が0であることを確認する。
5. 10.4・10.5の確認(Museの信頼の設定・`oauth_refresh_attempts`)を行う。

注意: 配備から本実行の間は、旧イベントを持つクライアントを読む操作(既存クライアントの許可・全件リビルド)が、新コードが旧クラスを知らないため失敗する。配備と本実行の間は短くし、この間は新しいAIアプリの接続を行わない。

### 10.3 戻し方(バックアップの復元)

移行は`stored_events`の旧イベントを書き換えるため、戻すにはバックアップの復元が要る。本実行が途中で失敗した場合は、1トランザクションのため自動で全て戻る。

成功した後に戻す必要が生じた場合は、バックアップ表 `stored_events_backup_oauth_trust_*` から旧イベントの行を`stored_events`へ戻し、新イベント(`oauth_client.*`・`oauth_auto_trust_rule.*`、および`application_integration.registered`の作り直し)を削除してから、旧コードへ戻してリビルドする。
旧3表の削除(`2026_12_28_000040`)の`down()`は空のため、旧表は旧コードのリビルドで作り直す。バックアップ表は残る(削除は手動)。

### 10.4 運用: 信頼の確認

OAuth2クライアントの状態と自動信頼ルールは、管理画面「OAuth2クライアント」の2つのタブで確認する。SQLで確かめるときは次のとおり(読み取りのみ)。

```sql
-- OAuth2クライアントの信頼・ブロック・リフレッシュトークンの更新方式(信頼の根拠は trust_basis)
SELECT client_id, client_name, trusted, trust_basis, blocked, refresh_token_policy,
       trusted_changed_by_user_name, trusted_changed_at, recorded_at
FROM oauth_client_states
ORDER BY recorded_at DESC
LIMIT 50;

-- 自動信頼ルール(source: admin=管理者の登録 / auto=新しいリダイレクトURLの自動作成 / migrated=移行)
SELECT rule_id, redirect_url, label, initial_trusted, initial_refresh_token_policy, source, created_at
FROM oauth_auto_trust_rules
ORDER BY created_at;
```

- 新しいリダイレクトURLでOAuth2クライアントが初めて記録されると、そのURLの**未信頼のルール(`source=auto`)が自動で作られる**。管理者は、管理画面の「自動信頼ルール」で、この行を見つけて初期の信頼を決める(「信頼済み」にすると、以後そのURLで新しく登録されるOAuth2クライアントが信頼済みで作られる)。すでに記録されたOAuth2クライアントの信頼は変わらない。
- 管理者以外の利用者も、許可画面・「API・MCP連携」画面から、自分が関わるOAuth2クライアントを信頼・信頼解除できる。変更した人・日時は`oauth_client_states`と監査ログ(`stored_events`の`oauth_client.trusted`・`oauth_client.untrusted`)に残る。
- ブロックは管理者が管理画面から行う(`oauth_client.blocked`)。ブロックは`client_id`単位で、DCRは常に有効で、新しい`client_id`ができるAIアプリは止まらない。止めるには、自動信頼ルールを削除する(または初期の信頼を未信頼に戻す)・信頼済みで作られたOAuth2クライアントを信頼解除する・新しい`client_id`を個別にブロックする(docs/25 UC-I005)。

### 10.5 Museの設定の手順

Museは接続のたびに新しい`client_id`ができる(DCR)。次の順で設定する。

1. Museを接続する。初めての接続で、リダイレクトURL `https://agent.meta.ai/api/hatch/oauth/callback` の未信頼のルールが自動で作られる(最初に作られたOAuth2クライアントは未信頼)。
2. 管理画面「OAuth2クライアント」→「自動信頼ルール」で、そのルールの初期の信頼を「信頼済み」、初期のリフレッシュトークンの更新方式を「固定」に変える。
3. Museを再接続する。新しく登録されたOAuth2クライアントが、信頼済み・固定で作られる(最初のOAuth2クライアントは、利用者または管理者が個別に信頼する)。
4. 次の確認SQLで、同じ`token_ref`の更新が続くことを確かめる(mcpのDB)。

```sql
SELECT created_at, token_ref, presented_state, new_token_ref
FROM oauth_refresh_attempts
ORDER BY id DESC
LIMIT 10;
-- 期待: 同じ token_ref で presented_state=active・new_token_ref=NULL の行が続く(固定)
```

**戻し方**: 該当のOAuth2クライアントの「リフレッシュトークンの更新方式」を「毎回更新」に戻す(次の更新から毎回更新になる)。自動信頼ルールの初期のリフレッシュトークンの更新方式も「毎回更新」に戻すと、以後の新しいOAuth2クライアントも毎回更新になる。既存の連携は止まらない。
