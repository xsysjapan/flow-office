# シナリオE2Eテスト (Playwright)

`docs/testing/scenario-tests.md` のシナリオをブラウザ操作で自動実行するためのテスト。
frontend の Vitest browser mode(Storybookのコンポーネントテスト用)とは別の、
独立したPlaywright E2Eテストスイート。

## 実行方法

`npm run test:e2e`(内部的には`playwright test`)は、テスト本体の実行前に
`globalSetup`(`global-setup.ts`)が`POST /dev/reset-database`を1回呼び、開発DBを
`migrate:fresh --seed` + `ScenarioSeeder`の状態へ自動的にリセットする
(`backend/app/Http/Controllers/Api/DevDatabaseResetController.php`参照)。そのため
**シナリオ用マスタデータの投入を手動で行う必要はない**(backend・mock-oidc・frontendが
起動してさえいればよい)。何度実行しても常に同じ初期状態から始まるため、前回実行分の
日次実績・有給付与・承認済み/締め済みステータスの蓄積や、それによる非冪等な失敗を
気にしなくてよい。

1. `docker compose up` (または devcontainer) で backend・frontend・mock-oidc を起動する。
2. E2Eテストを実行する: `cd frontend && npm run test:e2e`
   (実行開始時に自動でDBがリセットされる。手動で`ScenarioSeeder`を実行する必要はない)

devcontainerを使わずbackend/frontendをホストで直接動かしたい場合は、従来どおり
`cd backend && php artisan serve` / `cd frontend && npm run dev` をそれぞれ起動し、
`docker compose up -d mock-oidc` でモックOIDCだけ起動してもよい。

Dockerを一切使わずホストのPHP/Node/Composerだけで動かすこともできる(確認済み):

1. backend: `composer install` → `cp .env.example .env && php artisan key:generate` →
   `touch database/database.sqlite` → `.env`の`MICROSOFT_MOCK_ENABLED`を`true`に変更
   (devcontainer/docker-compose以外ではここが自動設定されないため必須。
   `POST /dev/reset-database`もこのフラグがtrueの時のみ有効になる)。あわせて
   `MICROSOFT_CLIENT_ID=mock-client-id`・`MICROSOFT_CLIENT_SECRET=mock-client-secret`・
   `MICROSOFT_TENANT_ID=mock`・`MICROSOFT_REDIRECT_URI=http://localhost:8000/api/auth/microsoft/callback`
   を設定する。`MICROSOFT_MOCK_INTERNAL_BASE_URL`は`.env.example`ではDocker用の`http://mock-oidc:9000`なので、ホストで動かすときは`http://localhost:9000`にする(`.devcontainer/post-create.sh`と同じ値。未設定だとSSO未設定扱いになりログイン画面に
   「Microsoftでログイン」ボタンが出ず、全シナリオがログインで失敗する) →
   `php artisan migrate --seed` → `php artisan serve`(ポート8000)。
   (`db:seed --class=ScenarioSeeder`を手動実行しておく必要はない。E2E実行時の
   `globalSetup`が`migrate:fresh --seed`+`ScenarioSeeder`を自動で行うため。
   backendを起動した直後にAPIの疎通だけ手動確認したい場合は、従来どおり
   `php artisan db:seed --class=ScenarioSeeder`を実行しても問題ない
   (`firstOrCreate`/`updateOrCreate`のみを使うため何度実行しても安全))
   既存の開発DBは`php artisan migrate:fresh --seed`で作り直す(管理者の連携をイベントで作るため)。
2. mock-oidc: `cd mock-oidc && node server.js`(ポート9000。`npm install`不要、
   Node標準ライブラリのみで動く)
   - scenario-13(外部連携送信)を実行する場合は、同様に`node mock-freee/server.js`
     (ポート9001)・`node mock-moneyforward/server.js`(ポート9002)も起動し、
     `backend/.env`の`FREEE_TOKEN_ENDPOINT`・`FREEE_ATTENDANCE_API_ENDPOINT`・
     `FREEE_EXPENSE_API_ENDPOINT`・`MF_EXPENSE_TOKEN_ENDPOINT`・
     `MF_EXPENSE_EX_TRANSACTIONS_ENDPOINT`・`MF_EXPENSE_UPLOAD_RECEIPT_ENDPOINT`を
     `http://localhost:9001/...`・`http://localhost:9002/...`へ向ける
     (`backend/.env.example`のコメント参照)。`docker compose up`利用時は
     `docker-compose.yml`の`app`サービスのenvironmentで自動的に向けられる。
3. frontend: `cp .env.example .env` → `npm run dev`(ポート5173)
4. E2E: `npx playwright install chromium`済みのバイナリと`@playwright/test`が期待する
   リビジョンが合わない場合は、下記のとおり`E2E_CHROMIUM_EXECUTABLE_PATH`を指定する。

`npx playwright install chromium` 済みのバイナリと `@playwright/test` が期待する
リビジョンが一致しない環境では `browserType.launch: Executable doesn't exist` の
ようなエラーになる。その場合は `npx playwright install chromium` を実行するか、
既存のChromiumバイナリのパスを `E2E_CHROMIUM_EXECUTABLE_PATH` に設定して実行する
(例: `E2E_CHROMIUM_EXECUTABLE_PATH=/opt/pw-browsers/chromium-1194/chrome-linux/chrome npm run test:e2e`)。

## ファイル構成

- `playwright.config.ts` — 設定(baseURLはfrontend dev server、`globalSetup`で
  `global-setup.ts`を指定)
- `global-setup.ts` — テスト実行開始時に1回だけ`POST /dev/reset-database`を呼び、
  開発DBを`migrate:fresh --seed` + `ScenarioSeeder`の状態にリセットする
- `support/auth.ts` — モックOIDCでのログインヘルパー(`loginAs`)
- `support/api.ts` — テスト前提を整えるためのAPI直叩きヘルパー(有給の追加付与、
  経費CSVの取得など。画面がまだ無い/繰り返し実行のための前提データ調整に使う)
- `scenario-00-master-data.spec.ts` 〜 `scenario-05-business-card.spec.ts` —
  `docs/testing/scenario-tests.md` の各シナリオに対応
- `scenario-06-attendance-corrections.spec.ts` — 同ドキュメント §5-11(打刻ログの訂正・削除)・
  §5-12(日次勤怠の削除)に対応
- `scenario-07-new-work-time-systems.spec.ts` — 1か月単位変形労働時間制・裁量労働制・
  管理監督者・法定休日「決めない方式」に対応(同ドキュメント §5に追加分として記載)
- `scenario-99-additional.spec.ts` — 同ドキュメント §5(その他のシナリオ)に対応
- `scenario-08-fiscal-year-cycle.spec.ts` — 同ドキュメント「シナリオ6: 通年運用
  シミュレーション(1年間)」に対応。専用カレンダー・総務担当者(中村恵)で
  2026年度(2026-04〜2027-03)の12か月連続サイクルを回すテストと、実時刻ベースの
  有給バッチ(`paid-leave:warn-expiring`/`warn-five-day-obligation`/`roll-schedules`・`assess-schedules`)を
  `child_process`経由で直接実行する境界条件テストの2本立て
- `scenario-09-cross-domain.spec.ts` — 同ドキュメント §5 項目14〜16(複数ユースケースの
  月内組み合わせ)に対応
- `scenario-10-user-management-access.spec.ts` — UserManagementを正本とするGroupType・Group・
  Membership・ExternalIdentity・所属変更・外部HR取込と、AccessControl側のFeature・Role・
  Permission・個別利用停止、有効アクセス、StoredEvent監査ログの統合確認
- `scenario-16-paid-leave-grant-revocation.spec.ts` — 有給付与の取消(UC-P008)。新しい付与を取り消したあと、
  消化済みの古い付与も画面から取り消せること(小林 誠を使用。最新でない付与の取消ボタンは無効)
- `scenario-17-special-leave.spec.ts` — 特別休暇の種類の作成・無効化/有効化(管理画面)と、
  手動付与→従業員の申請→承認→申請一覧の承認済み・残数減少→申請し直し(`?typeId=`)での種類復元まで。
  種類IDはUUID文字列で、画面から API までの契約を確かめる(対象社員は高橋 健太・承認者は渡辺 直樹)
- `scenario-13-external-integration.spec.ts` — 外部連携(freee/マネーフォワード)の送信フロー。
  管理者が`/admin/external-integration-connections`にfreee(OAuth2)・マネーフォワード(APIキー)の
  接続情報を登録すると一覧・有効化トグルに反映されること、freee向けの勤怠確定データ送信
  (`POST /exports/attendance/external-publish`)・マネーフォワード向けの経費確定データ送信
  (`POST /exports/expenses/external-publish`)が、リポジトリルートの`mock-freee/`・
  `mock-moneyforward/`(`mock-oidc/`と同じNode標準ライブラリのみの軽量HTTPサーバー)へ
  実際にHTTPリクエストとして送られることを、各モックの`GET /_debug/last-request`で検証する

## 実装状況

実装・グリーン確認済み:

- シナリオ0: 管理画面への遷移確認、カレンダー作成〜公開〜勤務形態作成〜シフト生成〜
  有給付与ルール作成〜手動付与
- シナリオ1: 打刻ユーザーの出勤・休憩・退勤(1日ぶん)
- シナリオ2: 月次入力ユーザーが打刻せず日次実績を新規作成(UC-A016)し、月次提出〜承認〜
  締めまで進める
- シナリオ3: 有給残数画面の表示確認、終日有給・半休それぞれの申請〜承認〜勤怠反映
- シナリオ4: 交通費申請〜承認〜経理タスク処理(発注〜支払予定〜完了)〜経費CSV確認
- シナリオ5: 名刺申請〜承認〜総務タスク処理(発注〜発送〜完了)
- その他(§5-1): 承認差し戻し→再申請
- その他(§5-2): 申請取消(提出後)
- その他(§5-3): 月次締め後は日次実績が編集できない(月次を提出〜承認〜締めまで進め、
  締め済みの日を編集しようとするとブロックされることを確認)
- その他(§5-4): 打刻ログと日次実績の不一致確認(矛盾する打刻を記録しても
  `attendance_days`には反映されないことを確認。専用の「要確認」UIはまだ無いため、
  APIでの前提投入+週次画面での確認のハイブリッド)
- その他(§5-6+7): ロール変更が同じSanctumトークンのまま即座に反映されること、
  および監査ログに記録されること
- その他(§5-8): 締めた月の勤怠CSV出力(管理画面からダウンロードし内容を確認)
- その他(§5-9): Entra ID初回ログイン(新入社員オンボーディング)。mock-oidcの
  未使用ユーザーで初回ログインし、employeeロールの自動付与・その後の入社日設定と
  hr_staffロール付与までを確認
- その他(§5-11): 打刻ログの訂正・削除。誤った出勤打刻を訂正すると日次勤怠が
  組み立て直され、元の打刻は「訂正済み」として理由付きで参照できること、重複打刻を
  削除すると「削除済み」として残ることを確認
- その他(§5-12): 日次勤怠の削除。承認前は削除できるが、月次が承認済みになった時点で
  (締めの有無によらず)削除・編集ともにできなくなることを確認
- その他(§5-19): 承認者=申請者本人のスキップ承認(汎用申請・有給・月次勤怠それぞれで
  提出と同時に「承認済み」まで確定すること)。「承認不要」システム設定時に承認者選択欄が
  表示されないことは、system_settingsがE2Eの共有DBを書き換えるグローバル設定のため
  E2Eでは確認せず、各ドメインのフロントエンド単体テストでカバーする
- 追加分(1か月単位変形労働時間制): あらかじめ8時間を超える所定労働時間を設定した日
  (UC-C006)は、その所定を超えた分のみが法定時間外になること、実績が既にある日は
  事後に予定を変更できないこと(振替防止ガード)を確認
- 追加分(裁量労働制): 雇用区分「正社員」と組み合わせ、打刻せずに出勤日を作成しても
  みなし時間(deemed_daily_minutes)が給与計算上の労働時間になることを確認
- 追加分(管理監督者): 長時間勤務でも法定内・法定外残業として計上されないことを確認
- 追加分(法定休日「決めない方式」、UC-C007): 週内で自動推定された休日への出勤が
  法定休日労働として計上されること、管理者が別の日を指定し直すと既存の実績の計算が
  再実行され、指定した日の出勤が法定休日労働として計上されることを確認
- シナリオ6(通年運用シミュレーション): 専用カレンダー(2026-04〜2027-03、GW・お盆・
  年末年始を会社休日クラスタとして設定)・総務担当者(中村恵)で12か月連続の
  勤務予定生成→日次実績入力(通常勤務・遅刻日・残業日・法定休日出勤日・有給消化日を
  毎月混在)→月次提出〜承認(一部の月は締めまで)を実施し、年度またぎでもシフト生成・
  日次入力・月次締めが途切れないこと、有給残数が年間を通じて正しく累積して減ることを
  確認。実時刻基準の3バッチ(`paid-leave:warn-expiring`/`warn-five-day-obligation`/
  `roll-schedules`・`assess-schedules`)は別testブロックで、実際の今日の日付から境界条件を満たすデータを
  作成した上で`child_process`経由でartisanコマンドを直接実行し、標準出力の件数
  (失効警告・年5日警告)または完走のみ(付与予定の作成・出勤率判定、判定データの用意
  コストが高いため疎通確認にとどめる)で確認する
- その他(§5-14): 有給消化(全休+半休)と月60時間超残業判定が同一月内で共存しても、
  実働日だけで残業が正しく積算されることを確認
- その他(§5-15): 固定時間制・1か月単位変形労働時間制・裁量労働制・管理監督者が
  混在する月でも、承認者の月次一覧・一括承認・管理者の締め処理が労働時間制度に
  よらず正しく動くことを確認
- その他(§5-16): 月次勤怠を締めた後も、同月内に発生した交通費精算・名刺申請の
  バックオフィスタスクが通常どおり完了まで進められることを確認(承認とバックオフィス
  処理が独立したステータス系列であることの回帰確認)
- ユーザー・グループ・アクセス管理基盤: システムのGroupType・ID/管理元設定・アクセス管理画面と、
  人事・組織のユーザー・グループ/所属・人事データ連携画面からGroupType・Group・Membership・
  ExternalIdentity・所属変更下書きを操作でき、Group経由のFeature・Role・Permissionと
  個別Feature停止が有効アクセスへ即時反映されること、外部HR CSVの差分確認・取込、
  `stored_events`を直接検索する監査画面へのイベント反映を確認。人事担当者には人事系メニューだけを
  表示し、アクセス管理・ID/管理元設定の直URLと管理APIを拒否することも確認
- アクセス境界・ライフサイクル: 製品初期OFF、個別停止時のメニュー・直URL・API拒否、
  User直接Role・Group Scope・配下・有効期間・Role複製、複数所属のFeature/Permission合成と
  付与元説明、所属変更の複数一括適用・競合時ロールバック・失敗理由、主要アクセス管理イベントの
  監査検索、外部HR管理項目の編集拒否・最終同期、無効化後のユーザー詳細・過去勤怠参照を確認
- シナリオ13(外部連携送信): 管理者が外部連携設定画面(`ExternalIntegrationConnectionsPage`)で
  freee(OAuth2、access_token/refresh_token/token_expires_at含む)・マネーフォワード(APIキー)の
  接続を登録すると一覧・有効化トグルが実際のAPI状態を反映すること、月次入力ユーザーの
  承認済み月次勤怠をfreeeへ(`POST /exports/attendance/external-publish`)、承認スキップ閾値以下で
  自動承認された経費精算をマネーフォワードへ(`POST /exports/expenses/external-publish`)送信すると
  `successes`に対象者が含まれ、`mock-freee`/`mock-moneyforward`(リポジトリルート、`mock-oidc`と
  同じ軽量Node HTTPサーバー)が期待したパス・認可ヘッダー・ボディで受信することを確認。
  OAuth2の認可コードフロー自体(実UI)は対象外で、`ExternalIntegrationConnectionController`を
  拡張したaccess_token/refresh_token/token_expires_atの直接投入で代替している。また、外部連携先の
  従業員番号マッピング(`external_employee_mappings`)を登録する管理者向けAPIがまだ無いため、
  `POST /dev/external-employee-mappings`(`MICROSOFT_MOCK_ENABLED=true`時のみ到達可能な開発専用
  エンドポイント、`DevDatabaseResetController`と同じ考え方)経由でブラックボックスのまま投入する

§5-3の実装にあたり、`GET /attendance/months/to-approve`が「自分が承認者かつ
`submitted`」のみを対象にしており、UC-A011が想定する「管理部(admin・hr_staff)が
承認者を問わず全社員の承認済み(締め処理待ち)月次を締める」導線が実際には
到達不能なバグだったため、`backend/app/Http/Controllers/Api/AttendanceController.php`
の`monthsToApprove`を修正した(admin・hr_staffには`approved`月次も追加で返す)。
`backend/tests/Feature/AttendanceFlowTest.php`に回帰テストを追加済み。

シナリオ2(月次入力ユーザーの日次入力)は、日次実績の新規作成画面(UC-A016に対応する
画面)がまだ無いため、日次実績の新規作成→週次画面での確認→月次提出→承認→締め、
という流れのうち新規作成部分のみAPIを直接叩く。

シナリオ5の注記(バックオフィスタスク画面に申請者情報が出ない件)は
`docs/testing/scenario-tests.md`のシナリオ5を参照。

追加分(1か月単位変形労働時間制・裁量労働制・管理監督者・法定休日「決めない方式」)は
`scenario-07-new-work-time-systems.spec.ts`のファイル冒頭コメントに記載のとおり、
以下の管理画面未対応事項がある(いずれもAPIを直接叩いて確認):

- 勤務形態作成フォーム(`WorkStylesPage`)に、雇用区分・みなし時間
  (deemed_daily_minutes)・変形期間の起算日(variable_period_start_day)・法定休日
  「決めない方式」の入力欄がまだ無く、`calendar_id`も必須のままになっている
  (バックエンドは2026-07-12時点でnullable)
- 週次勤怠画面(`WeekAttendancePage`)は労働時間(work_minutes)しか表示せず、
  給与計算上の労働時間(payroll_work_minutes)・みなし時間(deemed_work_minutes)・
  法定内/法定時間外・法定休日労働などの内訳を表示しない
- 「打刻漏れ」警告が`day.status !== 'clocked_out'`のみで判定されており、裁量労働制の
  ように打刻自体が不要な勤務形態を考慮していない(実際には出退勤していないのに
  警告が出てしまう)
- 1か月単位変形労働時間制の所定編集(UC-C006)、法定休日「決めない方式」の指定操作
  (UC-C007)にも専用画面がまだ無い

§5-5(有給失効・年5日警告バッチ)は、送信結果を確認できるAPI・画面が無く(Teams通知
ジョブをキューに積むのみ)、本スイートが前提とするブラックボックスE2E(HTTP/画面操作
のみで完結)では検証できない。`scenario-08-fiscal-year-cycle.spec.ts`の「境界条件の
単発確認」で、`docs/testing/scenario-tests.md`シナリオ6手順4が明示的に許容する例外
(`child_process`経由でのartisanコマンド直接実行)として実装済み。
