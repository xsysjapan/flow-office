# 実画面確認で見つかった不具合の修正(users/me の403・月次の代休警告の偽陽性・代休画面のモバイル崩れ)

- 日付: 2026-12-21
- ステータス: 完了(2026-12-21。1.1・1.2・1.4実装、1.5は対象外。取消側の警告は現行の操作では状態を作れずテスト未追加=警告は事実上、休日出勤の実績を修正申請等で取り消す経路が実装されるまで出ない)(実画面確認 2026-12-21 の結果。ユーザーの指示「実画面の確認」の続き)

## 1. 不具合と修正方針
### 1.1 [重大] 一般社員が「API・MCP連携」「端末」「認証キー」を使えない(403)
- 事実(実API確認+コード確認): `EnsureRouteFeatureAccess::featureFor`の`str_starts_with($path, 'users') => 'administration.users'`が、本人用の`users/me/*`(連携・端末・認証キー等)まで`administration.users`Featureの対象にしている。Featureカタログが設定されている環境(`allow_unconfigured_catalog=false`)では、administration.usersを持たない社員は`/users/me/integrations`等が403になる。
- 修正: `users/me`で始まる(`users/me`そのもの含む)パスは**Feature要求なし**(null)にする。`users/search`・`users/{id}/asset-loans`の既存の例外と同じ並びに置く。`users/me/*`の各ルートの認可は、ルート側の`ability`・`permission`・本人限定のままで変えない。他の`users/*`(管理)は従来どおり`administration.users`。
- テスト: `allow_unconfigured_catalog=false`で、`administration.users`を持たない一般社員が`GET /users/me/integrations`・`/users/me/devices`・`/users/me/authentication-keys`・`/users/me/integrations/mcp-link-requests`で200(または各APIの正常応答)、`GET /users/{他人のid}`等の管理系は従来どおり403。既存のFeature割当テスト(`EnsureRouteFeatureAccess`関連)を更新・追加。

### 1.2 [高] 月次勤怠の`compensatory_leave_warnings`の偽陽性
- 事実: `AttendanceMonthResource`の代休警告が、休日出勤の実績が存在するのに「取り消された」と出る。`attendance_days.work_date`をSQLiteで`2026-11-01 00:00:00`として保持し、`whereIn('work_date', ['2026-11-01'])`が一致しないため(MySQLのDATE列では一致する可能性が高いが、DB依存の比較は避ける)。
- 修正: 日付の比較をDB依存の文字列一致にしない(同リソース内の他の箇所が使う`where('work_date','like', "{$year_month}%")`の方式、または範囲指定`whereBetween`で月の日次を取得し、PHP側で`work_date->toDateString()`をキーにして突き合わせる)。付与ビュー側の`work_date`も同様に日付文字列化して比較する。
- テスト: 休日出勤の実績が**ある**まま代休を使用した月は警告が出ない(SQLiteで再現するテスト。現状は偽陽性で落ちる)/休日出勤が実績取消(休日でなくなる・削除)された月は警告が出る。

### 1.3 [中] 仕様の食い違い(解消)
- 食い違いではない。`20261221-compensatory-draft-consumption`の決定5(変更)で廃止したのは「未充当の代休を月次勤怠に警告する」案で、`20261221-ui-polish-wizard-warnings-labels` §1.2は既存の`compensatory_leave_warnings`(休日出勤の実績取消の整合性警告)を表示する別物。両specに一文ずつ注記して誤読を防ぐ。

### 1.4 [低] 代休画面のモバイル(390幅)の崩れ
- 代休申請一覧の行で「2026-12-24 / 全休 / 1日」が「2026-/12-24」「全/休」「1/日」と文字途中で折り返す。付与一覧の表が横スクロールになり、右端の「残日数」「状態(仮バッジ)」が初期表示で見えない。
- 修正: モバイルでは申請一覧の行を、日付・種別・量を単語単位で折り返す(`whitespace-nowrap`の項目+flex-wrap、または項目ごとの縦積み)。**付与一覧は変更しない**(`ui-interaction-patterns` §2.27が「表のカード型表示・列の優先度による非表示は作らない。横スクロール+端の影が標準」と定めているため。実装担当の指摘で確認。初期表示で右端が見えない点は標準の挙動として許容する)。申請一覧のみ直す。デスクトップの表示は変えない。
- テスト/確認: 既存Vitestを通し、Storybookのモバイル幅(390)で撮影して崩れが無いことを確認する。

### 1.5 [低] 403の空のエラー枠
- 403でAPIのmessageが空のとき、画面が文言なしの赤枠になる。**今回は対象外**(1.1で社員の403が解消され、他の403は権限不足の画面で扱う。別途、空messageのときの既定文言を共通のエラー表示に持たせるかは未決のまま記録)。

## 2. 対象外
- 接続用URLが開発環境でフロントのオリジン基準になる点(本番の配置の話。ユーザーがMuseで動作確認済み)。

## 3. 受け入れ条件
- [ ] 1.1・1.2のテストが追加され全件通る(backend)。
- [ ] 一般社員で`/integrations`が開け、連携の作成・許可範囲の変更ができる(実画面で再確認)。
- [ ] 休日出勤の実績がある月の月次勤怠に代休警告が出ない(実画面で再確認)。
- [ ] 代休画面がモバイル幅で崩れない(撮影で確認)。
- [ ] backend・mcp・frontendの全件・tsc・oxlintが通る。
