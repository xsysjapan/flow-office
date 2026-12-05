# シナリオテスト計画

ローカル環境(docker compose / devcontainer + モックOIDC)が動く状態になったことを前提に、
実際の業務の流れに沿ってシステム全体を通しで確認するためのシナリオテスト計画。
`docs/06`〜`docs/15` の個別ユースケースを「一連の業務フロー」として繋げて検証する。

## 1. 目的・方針

- 個々のユースケース(UC-A001 等)は既に `backend/tests/Feature/*` の自動テストで検証されて
  いるが、それらは機能単体の正しさを保証するもので、**実際の運用フロー(マスタ設定→日々の
  利用→月締め→バックオフィス処理完了)を人がやる順番で通しても壊れないか**は別途確認が要る。
- このドキュメントは (1) シナリオの一覧と手順、(2) 各シナリオの実行方法、(3) 今後のツール
  導入・PHP実装作り直しを見据えた設計方針、をまとめる。
- シナリオは **すべてブラックボックス(HTTP API / 画面操作)で完結させる**。Laravel の内部
  クラスを直接呼び出したり、DBを手で書き換えて確認したりしない
  (`stored_events` が正、Projectionは再生成可能という設計原則にも合致する)。これにより、
  将来バックエンドをPHP以外で作り直した場合でも、同じシナリオ・同じツールでそのまま
  回帰テストとして使い続けられる。

## 2. 前提環境

- devcontainer または `docker compose up -d mock-oidc` でモックOIDC(`http://localhost:9000`)
  を起動しておく。
- backend: `cd backend && composer install && cp .env.example .env && php artisan key:generate
  && touch database/database.sqlite && php artisan migrate --seed && php artisan serve`
  - `migrate --seed` で `DatabaseSeeder`(ロール・申請種別マスタ・admin@example.com)が入る。
  - 追加で `php artisan db:seed --class=ScenarioSeeder` を実行すると、本ドキュメントの
    シナリオに必要な最小マスタデータ(カレンダー・勤務形態・有給付与ルール・登場人物の
    ユーザー・勤務予定・有給付与)が投入される(§4参照)。何度実行しても安全(冪等)。
- frontend: `cd frontend && npm install && cp .env.example .env && npm run dev`
- Playwright E2Eテスト(`cd frontend && npm run test:e2e`)を実行する場合、実行開始時に
  `globalSetup`(`frontend/e2e/global-setup.ts`)が`POST /dev/reset-database`
  (`backend/app/Http/Controllers/Api/DevDatabaseResetController.php`)を1回呼び、
  開発DBを`migrate:fresh --seed` + `ScenarioSeeder`の状態へ自動的にリセットする。
  永続的な開発DBに対して何度実行しても常に同じ初期状態から始まるため、上記の
  `db:seed --class=ScenarioSeeder`の手動実行は不要(詳細は`frontend/e2e/README.md`)。
  本エンドポイントは`MICROSOFT_MOCK_ENABLED=true`の時のみ有効(本番・検証環境では404)。
- ログインは実際のMicrosoft Entra IDではなく `mock-oidc/` のログイン画面でダミーユーザーを
  選択する(`docs/06-usecases-auth.md` UC-001、README.md参照)。
- **`backend/.env` の `APP_URL` は `php artisan serve` の待受ポート(既定8000)まで含めて
  設定すること**(例: `http://localhost:8000`)。`MICROSOFT_REDIRECT_URI` が `APP_URL` を
  元に組み立てられるため、ポート番号が抜けているとモックOIDCからのコールバックが
  `http://localhost/api/auth/microsoft/callback`(80番ポート)に飛んでしまい、SSOログインが
  失敗する。本ドキュメント作成時に判明したため `.env.example` は修正済みだが、既存の
  `.env` を使い回している場合は要確認。
- `admin@example.com`(`DatabaseSeeder`が作成する管理者)はMS365由来ではないため、そのままでは
  モックOIDCでログインできない。`ScenarioSeeder`実行時にMicrosoft EntraのTenant ID・Object IDを
  持つ`ExternalIdentity`を`mock-oidc/server.js`の`mock-entra-admin`エントリに合わせて作成するので、
  シナリオ実行時は必ず一度 `ScenarioSeeder` を実行してから管理者ログインを試すこと。

## 3. 登場人物

`ScenarioSeeder` が `mock-oidc/server.js` の追加ユーザー(mock-entra-user-004〜009)と
同じTenant ID・Object IDの`ExternalIdentity`を持つユーザーを事前に作成し、グループ所属・
RoleAssignment・入社日を設定する。モックOIDCの
ログイン画面で該当ユーザーを選ぶと、初回ログイン処理ではなくこの事前設定済みユーザーとして
ログインできる。

| 役割 | 氏名 | メール | Role | 用途 |
|---|---|---|---|---|
| 打刻ユーザー | 高橋 健太 | kenta.takahashi@example.com | employee | 日次打刻で勤怠をつける社員 |
| 月次入力ユーザー | 伊藤 舞 | mai.ito@example.com | employee | 打刻せず月次でまとめて日次実績を入力する社員 |
| 承認者 | 渡辺 直樹 | naoki.watanabe@example.com | employee + approval.execute | 勤怠・有給・申請の承認者(都度指定) |
| 経理担当者 | 小林 誠 | makoto.kobayashi@example.com | accounting_staff | 交通費等のバックオフィス処理 |
| 総務担当者 | 中村 恵 | megumi.nakamura@example.com | general_affairs_staff | 名刺申請のバックオフィス処理 |
| 人事担当者 | 加藤 由美 | yumi.kato@example.com | hr_staff | 入社日設定・有給付与・月次締め |
| 管理者 | Test Admin | admin@example.com | admin | マスタ設定全般・監査ログ |

既存の `mock-entra-user-001〜003`(山田太郎・佐藤花子・鈴木一郎)は上記シナリオに含めず、
差し戻し・エラー系など追加のアドホックなテストに自由に使える枠として空けておく。

## 4. シナリオ一覧

各シナリオは「前提」「手順」「確認ポイント」で構成する。手順は画面操作を主体に書くが、
括弧内に対応するAPIエンドポイントも併記するので、API直叩きでの実行にも使える。

### シナリオ0: 初期マスタ設定

管理者・人事担当者が行う、他の全シナリオの前提となる設定。`ScenarioSeeder` で自動投入
できるが、**初回は必ず一度、画面から手作業でも実施して管理画面が壊れていないか確認する**。

1. 管理者でログインし、システム設定(タイムゾーン)を確認する(`GET/PUT /system-settings`)。
2. 会社カレンダー本体を作成→年度を作成→休日を設定→公開する(UC-C001/UC-C009、
   `POST /company-calendars` → `POST /company-calendars/{id}/years` →
   `PATCH /company-calendar-days/{id}`(日ごと) → `POST /company-calendar-years/{id}/publish`)。
3. 勤務形態を2種類作成する: 「標準勤務(打刻)」「標準勤務(月次入力)」
   (UC-C002、`POST /work-styles`)。この2つは打刻するかどうかで**運用を分けるだけ**で、
   スキーマ上の`attendance_mode`のようなフラグはない(打刻APIを使うか、日次編集APIを
   使うかという操作の違いのみ)ことに注意。
4. 対象の社員に入社日を設定する(UC-P002、`PUT /users/{id}/hire-date`)。
5. 有給付与ルールを作成する(UC-P001、`POST /paid-leave/grant-rules`)。
6. 対象社員に有給を付与する(UC-P002、`POST /paid-leave/grants`)。
7. 申請種別マスタ(交通費精算・名刺申請 等)を確認する(UC-W001、`GET /request-types`)。
   `RequestTypeSeeder` で初期投入済みのため、ここでは中身の確認と、必要なら
   `RequestTypeListPage`/`RequestTypeEditPage` からの追加・修正ができることを確認する。
8. 社員のシフト(勤務予定)を対象月分まとめて生成する(UC-C003が統合された一括操作、
   `POST /api/calendar-bulk-operations`、`operation_type=calendar_apply`)。

**確認ポイント**: カレンダー未公開のまま勤務形態が参照できないか、勤務予定生成が
カレンダーの休日設定を正しく反映しているか。

### シナリオ1: 打刻ユーザーの1か月勤怠

打刻ユーザー(高橋健太)が実際に毎日打刻し、月末に月次提出→承認→締めまで通す。

1. 平日ごとに出勤〜退勤を打刻する(UC-A001〜A004):
   `POST /attendance/clock-in` → (任意で) `POST /attendance/break/start` →
   `POST /attendance/break/end` → `POST /attendance/clock-out`。休憩を挟む日、
   残業になる日、遅刻になる日など複数パターンを混ぜる。
2. 週次画面で1週間分の実績を確認する(UC-A006、`GET /attendance/week`)。
3. 打刻を忘れた日を想定し、日次編集で後から補正する(UC-A005、`PUT /attendance/days/{id}`)。
4. スマホ等の別打刻端末を想定し、`POST /attendance-punches` でも打刻ログを送り、
   `attendance_days` に矛盾なく反映される(または反映されず要確認扱いになる)ことを
   確認する(UC-A012)。
5. 月末に月次実績を提出する(`POST /attendance/months/{yearMonth}/submit`)。
6. 承認者(渡辺直樹)で承認する(`POST /workflow-requests/{id}/approve`。申請IDは承認待ち一覧 `GET /workflow-requests/to-approve` または月次勤怠の応答の`workflow_request_id`)。
7. 人事担当者(加藤由美)で月を締める(`POST /attendance-months/{id}/close`)。

**確認ポイント**: 日次の実績→週次表示→月次集計の数値が一致しているか、締め後は
編集できなくなるか。

### シナリオ2: 月次入力ユーザーの1か月勤怠

月次入力ユーザー(伊藤舞)は打刻APIを一切使わず、月末にまとめて日次実績を入力する。

1. 打刻は行わず、対象月の営業日ぶん `POST /attendance/days` で出勤日を新規作成し
   (UC-A016)、出勤時刻・退勤時刻・休憩時間を1日ずつ入力する。既に作成済みの日を
   修正する場合は `PUT /attendance/days/{id}` を使う(UC-A005)。
2. 週次画面(`GET /attendance/week`)で入力済みの日と未入力の日が分かることを確認する。
3. 月末に月次提出→承認者承認→人事締め、までシナリオ1と同じ流れで実施する。

**確認ポイント**: 打刻ユーザーと月次入力ユーザーが同じ `attendance_days`/月次集計の
仕組みに乗っており、UI上は入力方法が違うだけで結果整合していること
(`attendance_days.source` が `live`/`punch` ではなく `manual` になっていることも確認)。

**フロントエンド未対応事項**: 日次実績の新規作成画面がまだ無く、`WeekAttendancePage`は
既存の`attendance_days`行の編集にのみ対応している。そのため
`frontend/e2e/scenario-02-monthly-attendance.spec.ts`では手順1の入力自体はAPIを
直接叩き、その後の週次画面での表示確認・月次提出〜承認〜締めまでを実施している。

### シナリオ3: 勤怠管理中の有給消化

シナリオ1・2 実施中の月内で、有給を1日消化するケースと半日消化するケースを混ぜる。

1. 対象社員が有給残数を確認する(UC-A007、`GET /paid-leave/grants/mine`)。
2. 終日有給を申請する。承認者を指定する(UC-P003、`POST /paid-leave/requests`、
   `leave_type=full`)。
3. 承認者が承認する(UC-P004、`POST /workflow-requests/{id}/approve`。申請IDは有給申請の応答の`workflow_request_id`)。
4. 承認後、対象日の `attendance_days.work_type` が `paid_leave_full` になり
   `status` が `clocked_out` 扱いになっていることを日次・週次画面で確認する
   (打刻していないのに「未退勤」警告が出ないこと)。
5. 別の日に半休(`am_half`または`pm_half`)を申請〜承認し、同様に確認する。
6. 有給残数(`paid_leave_grants`)が消化ぶん減り、`paid_leave_usages` に消化履歴が
   残ることを確認する。
7. 月次提出時、有給消化日を含んだ状態で月次実績が正しく集計されることを確認する
   (既知の注意点: `attendance_daily_calculations` は現状、有給時間を実労働時間には
   加算しない仕様。集計結果を見て「想定通りの挙動か」をこのシナリオで再確認する)。
8. 差し戻しパターンとして、承認者が有給申請を差し戻し(`POST /workflow-requests/{id}/return`)、
   本人が再申請または取消(`POST .../cancel`)する流れも1回試す。

### シナリオ4: 経費精算(交通費)

**経費精算専用ドメイン (docs/30-usecases-expense.md) への移行後の手順。旧・汎用申請
(`request_types`: `commuting_expense`/`expense_reimbursement`)経由のテスト手順は廃止した
(この2つのrequest_typeはシード対象から除外済み)。**

打刻ユーザーが交通費の経費精算を作成〜申請する。

1. 経費精算(`/expenses/new`)で対象期間を指定して下書きを作成する(UC-X010、
   `POST /expense-claims`)。
2. 表形式入力(UC-X006)で日付・金額の明細を追加し、まとめて保存する
   (`POST /expense-claims/{id}/items/bulk`)。
3. 承認者を指定して提出する(UC-X010、`POST /expense-claims/{id}/submit`)。
4. 承認者が承認待ち一覧(`/expenses/to-approve`)から開いて承認する(UC-X011、
   `POST /workflow-requests/{id}/approve`。申請IDは経費精算の応答の`workflow_request_id`)。
5. 承認により自動生成される経理向けバックオフィスタスク(`task_type=expense_reimbursement`
   固定、経費区分によらない。`source_type=expense_claim`)を確認する(UC-B001、
   `GET /backoffice-tasks?assignee=unassigned&status=open`)。
6. 経理担当者(小林誠)がタスクを自分に割り当て(UC-B002、`POST .../assign`。割り当てと
   同時に自動的に`in_review`になる)、処理ステータスを進めて完了にする(UC-B003、
   `POST .../status`、`payment_scheduled`→`completed`。`in_review`から`processing`への
   遷移は許可されておらず、`payment_scheduled`に直接進む)。
7. 経理担当者が経費CSVを出力し、金額が含まれることを確認する(UC-E001、
   `GET /exports/expenses`)。**2026-07時点でこの出力用の画面はまだ実装されておらず、
   APIを直接呼ぶ以外に確認方法がない**。フロントエンドにCSV出力画面
   (`AttendanceExportPage`相当のもの)を追加するかどうかは別途検討する。
8. 申請者が経費精算の詳細・履歴でステータス変遷を確認する
   (`GET /expense-claims/{id}/history`)。

**確認ポイント**: `expense_claims.status` と `backoffice_tasks.status` が独立した
ステータス系列として管理され、どちらか一方だけを見て「完了」と誤認しないか。勤怠実績
(UC-X004/UC-X011)・定期区間控除の自己申告(UC-X009)・レシート添付必須のバリデーション
(UC-X005)は、このシナリオでは未検証(別シナリオまたは今後の拡張で確認する)。

### シナリオ5: 名刺の申請〜作成・発行

新入社員(想定として月次入力ユーザー・伊藤舞を使う)が名刺を申請し、総務が発注〜発送まで
処理する一連の流れ(UC-B005)。

1. 申請種別「名刺申請」(`business_card`)で枚数を指定し下書き作成〜提出する(UC-W002)。
2. 承認者が承認する(UC-W003)。承認により総務向けバックオフィスタスク
   (`task_type=business_card`)が自動生成されることを確認する(UC-B001)。
3. 総務担当者(中村恵)が未担当タスク一覧からタスクを確認し、氏名・部署・役職・メール・
   電話番号など名刺記載情報を確認する(UC-B005 手順1〜2)。
4. 割り当てと同時に自動的に `in_review`(担当) になる。そこから `ordered`(発注済み)
   → `shipped`(発送済み) → `completed`(完了)の順に進める(UC-B005 手順3〜6、
   `POST /backoffice-tasks/{id}/status`)。**2026-07時点で
   `request_types.allowed_status_transitions`が追加されたため、名刺申請
   (`business_card`)では`in_review`から`processing`への遷移は許可されておらず、
   `ordered`に直接進む。**
5. 各ステータス変更でTeams通知ジョブがキューに積まれることを確認する
   (UC-N001、`jobs`テーブルまたは`schedule:work`実行後のログ)。
6. 申請者が自分の申請一覧で「完了」になっていることを確認する。

**確認ポイント**: ステータス遷移が `BackOfficeTaskStatus::all()` の定義通りに1段階ずつ
進められること。**2026-07時点で `request_types.allowed_status_transitions`
(`backend/app/Domain/BackOffice/Handlers/ChangeBackOfficeTaskStatusHandler.php`)が
追加され、申請種別ごとに許可された遷移マップ外の変更(例: `not_started`から
`completed`へ一気に飛ばす、対象外の`processing`を経由する等)は`DomainRuleException`
で拒否されるようになった**(旧記述: 当時は値が有効なステータス文字列であることしか
チェックしておらず、遷移順はUI/運用でのみ担保していた)。

**⚠️ E2Eテスト実装時に判明した既知の欠落機能**: UC-B005手順1〜2(氏名・部署・役職・
メール・電話番号、および申請内容(枚数)の確認)は、この画面だけでは行えない。
`BackOfficeTaskResource`(`backend/app/Http/Resources/BackOfficeTaskResource.php`)は
`title`/`task_type`/`assigned_department`/`assignee`/`due_on`/`completed_at` しか
返しておらず、申請者本人の情報や元の`workflow_requests.form_data`(枚数)を含まない。
`BackOfficeTaskDetailPage`も「元データ: workflow_request #16」という文字列表示のみで、
その申請の詳細へ遷移するリンクすら無い。総務担当者が実際に名刺を発注するには、現状
`workflow_requests`側の申請詳細を都度探して照合する必要があり、UC-B005の運用にそのまま
使える状態ではない。対応案: (1) `BackOfficeTaskResource`に申請者情報・form_dataを含める、
または (2) `BackOfficeTaskDetailPage`から元の申請詳細ページへのリンクを追加する。

### シナリオ6: 通年運用シミュレーション(1年間)

年度カレンダー・月次締め・有給の年次付与サイクルなど、月内の検証だけでは見えない
**年度またぎ・複数月連続運用**での不具合を確認する。2026年度(2026-04-01〜2027-03-31)の
12か月分を通しで動かす。

**実装上の注意(対象社員・カレンダー)**: `ScenarioSeeder`が投入するカレンダー年度
(`company_calendar_years.fiscal_year`)は実行時点の実年(例: 実行日が2026-07なら
`fiscal_year=2026`)を使い、期間も実行月の前後1か月しかカバーしないため、本シナリオ専用の
`company_calendars`本体を`POST /company-calendars`で新規作成し、その配下に
2026-04-01〜2027-03-31を丸ごとカバーする年度を`POST /company-calendars/{id}/years`で作成
する必要がある。`company_calendar_years.fiscal_year`は`unsignedSmallInteger`(最大65535)の
ため、既存の`fiscal_year`(実行時点の実年)や他シナリオが使う年度レンジ(scenario-00/07:
3000〜8999年度(scenario-12は同プール内の8000〜8999年度を使用)、scenario-09: 9000年台)と
衝突しない範囲(例: 59000番台)のテスト専用値を
使う(`starts_on`/`ends_on`は`fiscal_year`の値と無関係な単なる日付フィールドのため、
実在の2026-04-01〜2027-03-31を設定して問題ない)。対象社員に打刻ユーザー(高橋健太)・
月次入力ユーザー(伊藤舞)を使うと、
2026-04〜2027-03という実在の期間の一部(特に実行時点に近い月)が他の多数のシナリオ
(シナリオ1〜5、その他§5-1〜16等)による月次提出・承認・締めと衝突し、
`AttendanceEditGuard`により日次実績が編集不能になる恐れがある。予備枠
(mock-entra-user-001〜003、山田太郎・佐藤花子・鈴木一郎)は§5-9(新入社員初回ログイン)
専用のため消費せず、代わりに総務担当者(中村恵)を対象社員として使う。中村恵は
`ScenarioSeeder`内で`generateShiftAssignments`の対象になっておらず、他のどのシナリオでも
打刻・日次実績作成の対象として使われていないため、出勤・シフト・勤務形態の対象者として
転用しても衝突しない(経理担当者の小林誠は§5-14で有給付与・消化の対象になっており、
`fetchPaidLeaveGrantsForUser`がユーザー単位で全付与を合算する都合上、本シナリオと
並行実行すると有給消化数の検証に他シナリオの付与・消化が混入するため使わない)。

**技術的な前提(重要)**: `paid-leave:warn-expiring`/
`paid-leave:warn-five-day-obligation`/`paid-leave:roll-schedules`/`paid-leave:assess-schedules` はいずれもサーバーの実時刻(`now()`)を基準に
cron実行される設計で、日付を偽装する手段が無い。Playwrightは実際に起動している
`php artisan serve` プロセスにHTTPでアクセスするだけなので、1年間の経過を実時間の
経過なしに外側から偽装することはできない。そのため本シナリオは **実時刻に依存しない
月次サイクル(勤務予定生成→日次実績→月次提出→承認→締め)を12回連続で回すこと」で
「1年間の運用」を検証し**、実時刻に依存する年次付与・失効警告・年5日警告の3バッチは
別途「境界条件の単発確認」として切り出す(下記手順4)。

1. **12か月連続の勤怠サイクル**: 各月について、(a) `POST /api/calendar-bulk-operations`
   (`operation_type=calendar_apply`)でその月の勤務予定を生成する、(b) 対象月の
   全営業日ぶん日次実績を入力する(通常勤務を主としつつ、月ごとに残業日・遅刻日・
   法定休日出勤日・有給消化日を最低1件ずつ混ぜる)、(c) 月次提出→承認→締めまで進める、
   を2026年4月から2027年3月まで順に繰り返す。`submitAndApproveMonth`/`closeMonth`
   (`frontend/e2e/support/api.ts`)は対象年月を明示的に指定して呼び出せるため、
   実行時の実際の日付とは無関係に過去・未来問わず任意の年月を検証できる。
2. **年度またぎの確認**: 3月分の締め処理の直後に4月分の勤務予定生成・日次入力が
   支障なく行えるか(前年度の締め済みデータが新年度の処理をブロックしないか)。
   ゴールデンウィーク・お盆・年末年始など休日が集中する月でも勤務予定生成
   (UC-C003)が正しく休日を除外するか。
3. **有給の年間消化**: 年度開始時に有給を付与(`POST /paid-leave/grants`、
   `granted_on=2026-04-01`)し、複数月に分散して全休・半休を申請〜承認する。
   月をまたいでも残数(`paid_leave_grants.remaining_days`)が正しく累積して減る
   ことを確認する(消化ロジック自体は各グラントの`expires_on`同士の比較のみで
   実時刻に依存しないため、通常のシナリオ3と同じ検証方法で年間分をカバーできる)。
4. **境界条件の単発確認(実時刻ベース)**: 3バッチについては年間シミュレーションの
   一部としてではなく、Playwrightのspecプロセスから`child_process`で
   `php artisan paid-leave:warn-expiring` 等を直接実行し、以下のように実時刻の
   境界に合わせて作成したデータで検証する。
   - 失効警告: `expires_on` = 実行時の実日付 + 90日 の付与を作成し、
     `warn-expiring` 実行後に `expiry_warned_at` が記録されることを確認する
     (+91日/+89日のデータでは記録されないことも確認する)。
   - 年5日警告: `granted_on` = 実行時の実日付 − 305日(期限まで60日)・
     使用日数4日以下の付与を作成し、`warn-five-day-obligation` 実行後に
     `five_day_obligation_warned_at` が記録されることを確認する。
   - 付与予定(継続勤務の記念日): `hire_date` を実行時の実日付から逆算して「今日がちょうど
     継続勤務6か月の記念日」になる社員を作成し、`paid-leave:roll-schedules` →
     `paid-leave:assess-schedules --trigger=manual` を実行して、どちらもエラー無く完走
     (終了コード0)し、出力の件数が出ることを確認する。自動付与は無く、付与は管理者の一括付与
     (画面操作)で行うため、本項目では付与しない(一括付与はscenario-15で確認する)。判定の結果
     (付与対象・要確認)は確かめない(判定の規則は`AssessPaidLeaveSchedulesCommandTest`でカバー)。
   - この3件は「送信結果を確認できるAPI」が無いため(§5-5の既知の欠落と同様)、
     DBの`paid_leave_grants`カラム(`expiry_warned_at`等)を直接検証するか、
     `backend/tests/Feature/PaidLeaveAccount/PaidLeaveWarningBatchTest.php`側の
     PHPUnitテストでカバーし、本シナリオでは「実際にartisanコマンドがエラー無く
     完走し対象件数が期待通りであること」の疎通確認にとどめる、のいずれかを
     実装時に選ぶ。

**確認ポイント**: 12回の月次締めを連続実行してもパフォーマンス劣化やデータ不整合が
起きないか、月次残業60時間超判定(月初リセット)が毎月正しくリセットされるか、
年度またぎでカレンダー・勤務予定生成が途切れないか。

## 5. その他、用意しておくべきシナリオ

上記4つに加えて、少なくとも以下は用意する(優先度高い順)。

1. **承認差し戻し→再申請**(月次勤怠・有給・汎用申請それぞれ): `return`後に本人が
   修正して再提出できるか。差し戻しコメントが履歴に残るか。
2. **申請取消**: 提出後・承認後それぞれのタイミングでの `cancel`。承認後キャンセルが
   バックオフィスタスク作成後にどう影響するか(現状は取消してもタスクは残るはずなので、
   総務・経理側の運用手順として問題ないか要確認)。
3. **月次締め後の扱い**: 締めた月の日次実績を編集しようとしたときにブロックされるか
   (UC-A011)。
4. **打刻ログと日次実績の不一致**: 複数打刻・打刻漏れなど `attendance_punches` と
   `attendance_days` が食い違うケースの確認(UC-A012)。
5. **有給の自動失効警告・年5日取得義務警告バッチ**: `schedule:run` 経由のバッチ
   (`WarnExpiringPaidLeave`/`WarnFiveDayObligation`)を手動実行し、対象者に警告が
   飛ぶことを確認する(常駐workerではなくcron前提であることの確認も兼ねる)。
6. **権限変更**: ユーザーまたは所属グループのRoleAssignmentを追加・解除した際、
   即座に権限反映される(古いSanctumトークンのままでも新しい権限で403/200が
   切り替わる)ことを確認する(UC-M001)。
7. **監査ログ**: 上記シナリオ全体を通した操作が `audit-log` 一覧・CSV出力に
   もれなく記録されているか(UC-M003)。
8. **勤怠CSV出力**: 締めた月の勤怠CSVが打刻ユーザー・月次入力ユーザー両方について
   正しく出力されるか(UC-E001)。
9. **Entra ID初回ログイン(新入社員のオンボーディング)**: モックOIDCの未使用ユーザーで
   初回ログインし、既定グループ経由のFeature・Roleが有効になること、その後管理者が入社日・
   所属・RoleAssignmentを設定する一連の流れ(UC-001〜UC-M001)。
10. **同一申請への複数バックオフィス担当部署の混在**: 交通費と名刺を同時期に多数
    申請し、経理・総務それぞれの未担当一覧が正しくフィルタされているか
    (シナリオ4・5を並行して回すことで自然にカバーできる)。
11. **打刻ログの訂正・削除**: 誤った打刻ログを訂正・削除した際、元の打刻ログが
    「訂正済み」「削除済み」として理由・実行者付きで参照でき、対象日の日次勤怠が
    正しく組み立て直されるか(UC-A013/UC-A014)。
12. **日次勤怠の削除**: 承認前は日次勤怠を削除できるが、月次が承認済みになった時点で
    (締めの有無によらず)削除・編集ともにできなくなるか(UC-A015)。
13. **追加の労働時間制度**(雇用区分×労働時間制の組み合わせで新たに対応した分):
    - 1か月単位変形労働時間制: あらかじめ8時間を超える所定労働時間を設定した日
      (UC-C006)は、その所定を超えた分のみが法定時間外になるか。既に実績がある日は
      事後に予定を変更できないか(時間外労働の通常勤務への振替防止)。
    - 裁量労働制: 雇用区分と組み合わせ、打刻せずに出勤日(UC-A016)を作成しても
      みなし時間(`deemed_daily_minutes`)が給与計算上の労働時間として計上されるか。
    - 管理監督者: 長時間勤務でも法定内・法定外残業として計上されないか。
    - 法定休日「決めない方式」(UC-C007): 週内で自動推定された休日への出勤が法定休日
      労働として計上されるか。管理者が別の日を指定し直すと、既存の実績の計算が
      再実行され判定が切り替わるか。

    対象社員には本ドキュメント§3で予備枠としているmock-entra-user-001〜003
    (山田太郎・佐藤花子・鈴木一郎)を使う。管理画面の勤務形態作成フォームに
    雇用区分・みなし時間・変形期間の起算日・法定休日「決めない方式」の入力欄がまだ
    無いため、これらの設定はAPIを直接叩いて行う
    (`frontend/e2e/scenario-07-new-work-time-systems.spec.ts`)。
14. **有給消化と月60時間超残業判定の同一月内共存**: 同じ月内に(a)全休・半休で
    複数日有給消化し、(b)別の日で法定外残業を積み上げて月60時間を超えさせる、を
    同時に行う。有給消化日は実労働時間に加算されない(既知の制約、
    `docs/09-usecases-paid-leave.md`実装上のポイント参照)ため、60時間超判定が
    有給消化日を挟んでも実働日だけで正しく積算されるかを確認する。
15. **複数の労働時間制度が混在する月の月次締め**: 固定時間制・変形労働時間制・
    裁量労働制・管理監督者の社員を同一月・同一部署内に混在させた状態で、月次提出→
    承認→締めのバッチ処理(月次一覧の絞り込み・一括承認画面)が制度によらず正しく
    動くか(シナリオ7の各制度が単体では検証済みなのに対し、混在時の一覧表示・
    絞り込みロジックを見る)。対象社員には固定時間制=小林誠(経理担当者)、
    1か月単位変形労働時間制=中村恵(総務担当者)、裁量労働制=加藤由美(人事担当者)、
    管理監督者=高橋健太(打刻ユーザー)を使う(§14も同様に小林誠を使う)。予備枠
    (mock-entra-user-001〜003、山田太郎・佐藤花子・鈴木一郎)は§5-9(新入社員初回
    ログイン)専用のため消費しない。
16. **承認とバックオフィス処理のステータス系列独立性**: 月次勤怠を締めた後(UC-A011)も、
    同月内に発生した交通費精算・名刺申請のバックオフィスタスク(シナリオ4・5)が
    通常どおり(交通費精算は`payment_scheduled`→`completed`、名刺申請は
    `ordered`→`shipped`→`completed`)完了まで進められることを確認する。月次締めが
    誤って他ドメインの処理をブロックしないか(CLAUDE.md「バックオフィス処理は承認とは
    別ステータス系列」の回帰確認)。
17. **会社カレンダー・従業員予定の運用一式**(UC-C009〜UC-C014): 標準カレンダー自動生成
    (定期バッチまたはオンボーディングでの即時実行、下書きのまま作成されること)→祝日
    iCalendarソース登録・同期(祝日が`is_public_holiday`として反映されること、既に手動
    設定済みの日は自動上書きされず競合一覧に積まれること)→会社カレンダー年度の公開→
    対象部署への一括適用(プレビューで暫定予定を確認してから確定、`skip_existing`既定で
    既存行がスキップされること、`fail_on_conflict`指定時に競合が1件でもあれば全体が
    実行されないこと)→従業員が公開済みの予定のみ閲覧できること、の一連を1シナリオとして
    通す。加えて、休日出勤・振替休日の個別登録、一括操作の取消(取消時点で実績が付いた日は
    除外されること)、締め済み月を含む年度の下書き差し戻し・廃止が拒否されることも確認する。
    既存UC-C003(カレンダー基準一括生成)・UC-C008(ローテーション一括生成)は、この一括操作の
    仕組み経由でも従来と同じ結果になることを回帰確認する(シナリオ0・シナリオ6と対象
    データが衝突しないよう、専用のカレンダー本体・対象社員を用意する)。

    `frontend/e2e/scenario-12-calendar-lifecycle.spec.ts`は本項目の一部として、会社カレンダー
    本体・年度の作成→デフォルトへの切替(`POST /company-calendars/{id}/set-default`、
    `WorkCalendarListPage`の「デフォルトに設定する」ボタン)→日別編集での祝日の手動設定→
    公開→対象社員への`calendar_apply`一括操作のプレビュー→確定適用→履歴からの取消→
    年度複製までを1本の画面操作で通しで確認する(祝日iCalendarソースの実際の外部URLへの
    同期には依存しない)。祝日iCalendarソース一覧の永続化取得(`GET /holiday-calendar-sources`)・
    直前同期の取消(`POST /holiday-calendar-sources/{id}/revert-last-sync`)・オンボーディング
    画面での標準カレンダー年度の即時生成(`POST /onboarding/calendar/generate-now`、
    `OnboardingCalendarPage`)は`frontend/src/pages/workCalendar/*.test.tsx`側の単体テストで
    カバーする。本シナリオはscenario-00(実行年+2年度)・scenario-07(7000年台)・
    scenario-09(9000年台)・scenario-06/08(59000年台)と衝突しない8000〜8999年度を使う。
18. **ユーザー・グループ・アクセス管理基盤**: 管理者が「システム」のグループ種別画面、
    「人事・組織」のユーザー詳細・所属管理を含むグループ詳細、所属変更画面、人事データ連携画面を利用して
    GroupType、Group、Membership、所属変更下書き、外部HR CSV取込を管理できることを確認する。
    所属変更画面は予約管理に限定し、人事データ連携画面は外部HR CSV取込に限定する。
    所属変更の作成フォームが「変更予約作成」ボタンからモーダルで開くこと、下書き・予約済み行の「変更」から
    現在値を引き継いだ編集モーダルが開き、変更内容を保存できることを確認する。
    グループコードを画面へ表示せず内部生成すること、ユーザー詳細の所属追加・解除・移動・主所属変更で
    即時反映と日時指定予約を選択できること、ユーザー詳細・グループ詳細の変更履歴で操作とグループ名を
    日時より一段目立たせ、状態を日本語名称で表示すること、予約を取り消せることも確認する。
    ユーザー一覧のグループ種別・状態も日本語名称で表示する。
    「システム」のID・管理元設定画面ではExternalIdentity、FieldAuthority、認証キーを管理する。
    さらに、独立したアクセス管理画面の各タブからGroupへ付与したFeatureとRole/Permissionが所属ユーザーの
    有効アクセスへ即時反映され、
    個別Feature停止で一時的に除外されること、操作イベントを`stored_events`から直接検索する
    監査画面で確認できることを検証する。人事担当者にはアクセス管理とID・管理元設定のメニューを
    表示せず、直URLと管理APIの直接呼出しも拒否されることを確認する。
19. **承認者=申請者本人のスキップ承認**: 汎用申請・有給・月次勤怠のそれぞれで、承認者に
    申請者本人を指定して提出すると、承認待ちを経由せず提出と同時に「承認済み」まで
    確定すること(承認ルート自体はあるが実質的な承認者がいないケースであり、
    「承認不要」システム設定とは別の仕組み。`frontend/e2e/scenario-99-additional.spec.ts`の
    §5-19)。なお「承認不要」システム設定時に申請フォームの承認者選択欄が表示されないこと
    自体は、`system_settings`がアプリ全体で1行だけのグローバル設定でありE2Eの共有DBを
    書き換えてしまうため、E2Eではなく各ドメインのフロントエンド単体テスト
    (`frontend/src/pages/{paidLeave,specialLeave,compensatoryLeave}/`・
    `expense/ExpenseClaimNewPage`・`attendance/{AttendanceMonthDetailPage,AttendanceDayPage}`の
    `*.test.tsx`)で確認する。

18. **付与Schedule/Assessmentから一括付与まで**: 人事担当者(加藤由美)が
    `paid-leave:roll-schedules`(UC-P011)によるScheduleのローリング生成から、出勤率
    Assessment(UC-P012)・付与予定一覧の確認(UC-P013)・判定結果のOverride(UC-P014)・
    一括付与(UC-P015)までを1本の画面操作で通す。対象社員には勤務条件が明確な社員を使う
    (通常付与区分想定=週5日勤務の高橋健太`SCENARIO_USERS.punchEmployee`、比例付与区分
    想定=週3日勤務の伊藤舞`SCENARIO_USERS.monthlyEmployee`。`WorkStyle.weekly_scheduled_days`
    が設定済みであることが前提)。

    1. 前提として対象社員のWorkStyleに所定労働日数(`weekly_scheduled_days`)が設定済み
       であることを確認する。
    2. `paid-leave:roll-schedules`を実行し、Schedule生成(今日から1年先までの再計算。
       `fromDate`は明日)を確認する。
    3. 「有給休暇」画面(`/admin/paid-leave`)の「付与ルール」カードにある「付与予定を
       確認」ボタンから`/admin/paid-leave/schedule`(付与予定一覧)を開き、対象社員の行を
       確認する。
    4. 状態・社員名・付与予定日の期間で絞り込めることを確認する。条件はURLに残り、再読込しても
       保たれること、0件のときは「検索条件をクリア」で戻せることを確認する。
    5. 付与予定日を過ぎて未付与の行がある場合(対象データを用意する)、「付与ルール」カードの
       ボタンに件数が出ること、付与予定画面の警告の「表示する」から`overdue`の一覧に移れることを
       確認する。
    6. 詳細パネルからAssessmentの勤怠データ内訳(算定期間・分母/分子・出勤率・判定
       Policyバージョン)を確認する。
    7. 「再判定」ボタンで自動判定が更新される(エラーにならない)ことを確認する。
    8. 詳細パネルの「4. 区分・日数を修正」で区分または付与候補日数を変更し、修正理由を入力して
       保存する。行に「変更あり」が付き、`changed`フィルタに出ることを確認する。付与予定日は
       変更できないこと、理由が空だと保存できないことも確認する。
    9. 要確認/対象外の行をOverrideで付与対象(Eligible)に変更し、理由を入力して確定する。
    10. 付与対象(`eligible`)フィルタで複数選択し、一括付与を実行する。確認ダイアログ(件数・
        合計日数・付与予定日の範囲)が出てから確定することを確認する。
    11. 付与後、一覧から`eligible`フィルタで対象行が消えることを確認する。
    12. 付与された社員本人の有給残数画面(`/paid-leave`)に反映されることを確認する。
    13. 一部失敗のケース(Eligible以外の行を含む一括付与)は、画面では対象外の行を選べないため
        APIを直接叩いて確認する。`POST /paid-leave/schedule-entries/bulk-grant`に対象外の行の
        IDを混ぜ、レスポンスの`success_count`/`failure_count`と行ごとの`message`に
        失敗理由が返ることを確認する。
    14. 自動判定(UC-P012): 付与予定日が今日以前の「予定」の行を用意し、付与予定画面の上部の「自動判定」カードで
        次回の自動判定(毎月1日03:00)と前回の結果を確認する。「今すぐ判定する」を押し、確認ダイアログ
        (「付与予定日を過ぎた『予定』の行を、今すぐ判定します。」)のあとで、記録が待機→実行中になり
        (`paid-leave:assess-schedules --pending`が毎分拾う。手動の確認では`php artisan paid-leave:assess-schedules --pending`を
        実行する)、終わると行が付与対象/対象外/要確認になり、カードに前回の結果(対象・付与対象・対象外・要確認・失敗の件数)が
        出ることを確認する。実行中は「今すぐ判定する」が押せないこと(APIは409)を確認する。判定内訳に
        みなし日数(前倒しの初回)が出ることも確認する。
    15. まとめて付与する2件(同じ付与予定日の名目6か月と18か月)は、片方を選ぶともう片方も選ばれ、APIで片方だけを
        指定すると422(「まとめて付与する2件は、同時に選んでください。」)になることを確認する。

    確認ポイント: 通常/比例/シフト区分判定がWorkStyleデータの有無で正しく分岐するか
    (`GrantCategoryClassifier`・`ScheduleCandidateGenerator`の候補日数算出)、Assessmentが
    `scheduled_on`到来前は実行されないこと、`Eligible`行のみ一括付与できること
    (`frontend/e2e/scenario-15-paid-leave-schedule.spec.ts`)。

## 6. 実行方法の検討

### 6.1 手動確認チェックリスト(必須・最初にやる)

自動化する前に、上記シナリオを**一度は人がブラウザで実施する**。理由は、自動テストは
「決めた通りに動くか」しか見ないが、シナリオ検証の初回は「そもそもこの手順で運用可能か
(画面の分かりやすさ・入力の手間・エラーメッセージの妥当性含む)」を見る必要があるため。
本ドキュメントの各シナリオの「手順」をそのままチェックリストとして使う。

### 6.2 自動化: Playwright によるE2Eテスト(推奨)

- frontend には既に `playwright`(ブラウザバイナリ)が依存関係として入っており
  (`@vitest/browser-playwright` 経由)、Storybookのブラウザテストで使われている。
  これとは別に **`@playwright/test` を追加し、`frontend/e2e/` 配下に独立したE2E
  テストスイートを置く**のがおすすめ。
  - Vitestのbrowser modeはコンポーネント単位のテスト用で、複数画面をまたぐ・複数
    ユーザーでログインし直す、といったシナリオテストには向かない。
  - Playwrightならモックログイン画面(`http://localhost:9000`)でのユーザー選択→
    フロントエンドへのリダイレクト→各画面操作、まで人の操作を忠実に再現できる。
  - 複数ロールでの検証(申請者→承認者→バックオフィス担当、で別人としてログインし
    直す)も `browser.newContext()` を人数分作ることで自然に書ける。
- 本PRで雛形を追加し、実際にローカルで起動して動作確認済み(`frontend/e2e/README.md`
  参照)。構成:
  - `frontend/e2e/playwright.config.ts`: baseURL(frontend dev server)。
  - `frontend/e2e/support/auth.ts`: モックOIDCでの疑似ログインを1関数にまとめる
    (「氏名を指定してログインする」ヘルパー`loginAs`)。
  - シナリオ0〜5・その他(§5)におおよそ対応する `frontend/e2e/*.spec.ts` を
    1シナリオ1ファイルで用意し、本ドキュメントの章番号をコメントで参照させる。
  - 実装・グリーン確認済み: シナリオ0(マスタ画面遷移、カレンダー作成〜公開〜勤務
    形態作成〜シフト生成〜有給付与ルール作成〜手動付与)、シナリオ1(打刻ユーザーの
    出勤〜退勤1日ぶん)、シナリオ2(月次入力ユーザーが打刻せず日次実績を新規作成し
    月次提出〜承認〜締めまで進める)、シナリオ3(有給残数画面表示、終日/半休の申請〜
    承認〜勤怠反映)、シナリオ4(交通費申請〜承認〜経理タスク処理〜経費CSV確認)、
    シナリオ5(名刺申請〜承認〜総務タスク処理)、その他(§5-1差戻し→再申請、§5-2
    申請取消、§5-3月次締め後の編集制限、§5-4打刻ログ突合、§5-6+7ロール変更の即時反映と
    監査ログ記録、§5-8締めた月のCSV出力、§5-9新入社員の初回ログイン、§5-11打刻ログの
    訂正・削除、§5-12日次勤怠の削除、§5-13追加の労働時間制度)。§5-17(会社カレンダーの
    ライフサイクル、`scenario-12-calendar-lifecycle.spec.ts`)はコード上は追加済み。
    §5-18(付与Schedule/Assessmentから一括付与まで、`scenario-15-paid-leave-schedule.spec.ts`)
    は実装・グリーン確認済み。

    本PR作成当時、`POST /dev/reset-database`のグローバルセットアップチェック
    (ALL_USERSグループのFeature割当数の期待値)がscenario-00等の既存シナリオも含めて
    全件失敗する状態だったため、当該シナリオ含め実行確認が取れていなかった。原因は
    `AccessControlSeeder`が「移行済み環境の現行運用」として既定でALL_USERSへ9Feature
    (打刻・勤怠入力・勤務表提出・汎用申請・休暇申請・経費入力)を割り当てる仕様に
    変わった一方、`frontend/e2e/global-setup.ts`の期待値が旧仕様(0件)のままだった
    ことによる不一致(本カレンダー機能とは無関係な既存の不整合)。ユーザー確認の上、
    `docs/31-user-group-access-foundation.md`(31.1節・31.17節)と
    `frontend/e2e/global-setup.ts`の期待値を実際の`AccessControlSeeder`の仕様
    (9Feature + `EMPLOYEE` RoleAssignment 1件が製品初期状態)に合わせて更新済み。
  - シナリオ2(月次入力ユーザーの日次入力)は、日次実績の新規作成画面がまだ無いため
    入力自体はAPIを直接叩いている(§4シナリオ2内の注記を参照)。
  - §5-3の実装過程で、`GET /attendance/months/to-approve`が「自分が承認者かつ
    submitted」のみを対象にしており、UC-A011が想定する「管理部(admin・hr_staff)が
    承認者を問わず全社員の承認済み月次を締める」という導線が実際には到達不能な
    バグだったため、backend側を修正した(admin・hr_staffにはapproved月次も追加で
    返す。回帰テストは`backend/tests/Feature/AttendanceFlowTest.php`に追加)。
  - 未実装(`test.skip`のTODO): §5-5(有給失効・年5日警告バッチ)のみ。artisanコマンド
    自体はあるが送信結果を確認できるAPI・画面が無く、ブラックボックスE2Eでは検証
    できない(通知履歴を返すAPIの追加が前提)。
- CIには繋がず、まずはローカルで `npm run test:e2e` として都度実行する運用から
  始め、安定してきたらGitHub Actionsに追加を検討する。

### 6.3 補助: バックエンドAPIのみを叩く確認(任意)

- 画面を介さずAPIの組み合わせだけを素早く確認したい場合向けに、Postman/Bruno等の
  HTTPクライアントで交換可能なコレクションを用意してもよい。ただしSSOの2段階
  (`/auth/microsoft/redirect` → モックOIDCでの選択 → `/auth/microsoft/callback` →
  `/auth/token`)をコレクション側で自動化するのはPlaywrightよりも面倒なため、
  優先度はPlaywrightより下げる。バックエンドは既に `l5-swagger` でOpenAPIドキュメントを
  自動生成しているので、疎通確認程度ならSwagger UI(`/api/documentation`)からの
  手動実行でも十分。

### 6.4 既存の自動テストとの役割分担

- `backend/tests/Feature/*`(PHPUnit): ユースケース単体の正しさを保証する回帰テスト。
  今後も機能追加のたびにここを拡充する。
- `frontend/src/**/*.test.tsx`(Vitest) / Storybook: コンポーネント単体の見た目・
  挙動を保証する。
- 本ドキュメントのシナリオテスト(Playwright): 上記2つでは拾えない「複数画面・
  複数ユーザー・複数日にまたがる業務フロー全体の整合性」を保証する。3層は互いに
  代替ではなく、テストピラミッドとして併存させる。

## 7. 今後のPHP実装作り直しを見据えて

「PHP部分は作り直すことも含めて検討する」という前提があるため、シナリオテスト自体を
実装の入れ替えに耐える資産にしておく。

- **本ドキュメントのシナリオ・Playwright E2Eテストは、HTTP API(またはブラウザ操作)
  だけに依存し、Laravelの内部実装(Eloquentモデル・CQRSのCommand/Event等)には
  一切依存しない。** バックエンドを別言語・別フレームワークで作り直しても、
  API契約(`docs/16-database-schema.md`のテーブル定義相当のレスポンス形状、
  `routes/api.php`のエンドポイント)さえ維持すれば、このシナリオテスト一式は
  そのまま回帰テストとして使い続けられる。
- 既存の `l5-swagger` によるOpenAPIドキュメントは、作り直し後の実装が同じ
  APIコントラクトを満たしているかを機械的に検証する契約テスト
  (例: Dredd、schemathesis等でOpenAPI定義に対するレスポンス検証)の元データとしても
  流用できる。作り直しプロジェクトの初期タスクとして「現行のOpenAPI定義をゴールデン
  マスターとして固定し、新実装がそれを満たすことを契約テストで確認する」進め方を
  推奨する。
- 逆に、**PHPUnitのFeatureテストはLaravelの実装に強く依存する**ため作り直し時に
  そのまま使い回せない。作り直しの際は「本ドキュメントのシナリオ + OpenAPI契約」を
  正として新実装のテストを書き直す前提で計画するとよい。
- `stored_events`(EventStore)を正とする設計のため、作り直し後もイベント一覧
  (`docs/17-events.md`)と集約単位のコマンド/イベント定義を維持すれば、
  Projection再生成や監査ログの考え方はそのまま移植しやすい。作り直しの際は
  「テーブルスキーマの移植」ではなく「イベントスキーマの移植」を優先すると
  この資産(シナリオテストや監査ログの過去データ)を失わずに済む。
