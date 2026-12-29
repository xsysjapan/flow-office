# 3. アーキテクチャ方針

## 3.1 書き込みと読み取りを分離する

書き込みは Command → CommandHandler → EventStore の流れにする。

読み取りは Projection Table を参照する。

（補足・変更セット `20261221-my-overview-and-leave-coverage`）複数の文脈にまたがる読み取り(自分の情報の総合など)は、
ReadModelを増やさず、各文脈の読み取りQuery(`App\Domain\<文脈>\Queries`)を合成クラス(`App\Queries\<用途>`)で呼んで作る。
Queryは自文脈のテーブルだけを読み、DTOを返す(Eloquentモデルを返すのは既存APIの応答整形に限る)。詳細は`docs/04-domains.md`。

```
Command
  ↓
CommandHandler
  ↓
EventStore
  ↓
Projector
  ↓
Projection Table
  ↓
Controller / UI
```

## 3.2 EventStore を正とする

業務イベントは `stored_events` に保存する。

Projection は画面表示用の派生データであり、再生成可能なものとして扱う。

直接書いてよい表は次の例外に限る(それ以外の正データ・ReadModelは Command → EventStore を経由して書く。一覧は docs/16 の「テーブル分類」)。例外の分類は3.11の規約(CLAUDE.md 原則18)による。
- **参照用名称マスター**(イベント管理の対象外。3.11 規約2の6条件を全て満たすもの): 直接の作成・更新・削除を認める。現時点で該当する既存テーブルは確認されていない(docs/16 の「マスタの規約上の分類」)。
- **非業務設定**(技術設定。3.11 規約5): 管理者専用APIから直接更新し、変更の監査記録を `stored_events` へ同一トランザクションで残す(監査記録はドメインイベントとは独立。対象は `system_settings` のうち技術設定の項目。例: メール・外部接続先・メンテナンスモード)。
  - `system_settings` の**業務設定**(承認の要否・閾値・締め日・休暇の扱いなど)は例外ではない。各業務ドメインのイベントへ移す対象である(候補 E6。項目ごとの業務/非業務の分類は E6 の変更セットで行う)。
- 申請種別マスタ(`request_types`)は、これらの例外ではない。`request_type.created/updated`のイベントで管理し、`RequestTypeProjector`だけが書く(変更セット `20261205-request-type-events`。以前は管理画面から直接書いており違反だった。アーキテクチャテスト `RequestTypesWrittenOnlyByProjectorTest` で Controller・Seeder・テストの直接書き込みが無いことを検査)。
- **技術的な記録**: `device_heartbeats`(端末の疎通確認の状態。最終通信日時・アプリのバージョン)。業務の事実ではない観測値のため、イベント化せず直接書く。Projector が書かないので作り直しの対象外。非業務設定に準ずる扱い。

## 3.3 勤怠の正は日次実績・勤務予定・有給付与

勤怠では以下を正とする。

- 勤務予定: `employee_calendar_entries`
- 勤務実績: `attendance_days` / `attendance_breaks`
- 有給付与: `paid_leave_grants`
- イベント履歴: `stored_events`

月次勤怠はこれらの集計結果であり、直接の入力元にはしない。

`attendance_punches` (打刻ログ) は正ではない。ICカード端末やモバイル端末など複数の経路から
届く打刻を、矛盾があっても必ず記録できる参考ログであり、矛盾なく1日分の勤務として組み立て
られた場合にのみ `attendance_days` / `attendance_breaks` に反映される
(docs/07-usecases-attendance.md UC-A012)。日次の記録(`attendance_days`)こそが最終的な
整合性を保証する正データであることに変わりはない。

## 3.4 日時の扱い: 内部はナイーブ、APIは常にオフセット付き、勤務実績は勤務日ごとに現地時刻を持つ

システムは複数のタイムゾーンで働く社員、および海外出張などで勤務日ごとに現地時刻が変わる
社員を前提とする。日時の扱いは以下のルールに統一する。

- **DB内部はタイムゾーンなし(ナイーブ)の壁時計時刻で保存する**。datetimeカラムはDBカラム
  自体にタイムゾーンを持たせず、常に「その値の文脈における現地時刻」の数字をそのまま保存する。
- **APIで使われる日時型は、リクエスト・レスポンスの両方で必ずオフセット付きISO8601
  (例: `2026-07-10T21:00:00+09:00`)とする**。オフセットなしの日時文字列はAPIの入力として
  拒否する。ただし、どのオフセットを使うかは以下の2系統に分かれる。

### 一般的な日時(last_login_at, submitted_at 等)

- ナイーブな壁時計時刻は、**システムのデフォルトタイムゾーン**(`system_settings.default_timezone`)
  における現地時刻として保存・解釈する。API出力時のオフセットもこのタイムゾーンを使う。
- **タイムゾーンはユーザーごとに保持する**(`users.timezone`)。これは画面表示専用の設定であり、
  APIが返す絶対時刻(ISO8601)を画面でどのタイムゾーンに変換して見せるかを決める
  (画面表示する時間はユーザーのタイムゾーンの時間)。
- **新規ユーザーはシステム設定のデフォルトタイムゾーンで作成する**(`system_settings.default_timezone`)。
  SSO初回ログイン・MS365同期のどちらで作成される場合も同じ既定値を使う。既存ユーザーの
  タイムゾーンはMS365同期・SSO再ログインで上書きしない([UC-002](./06-usecases-auth.md#uc-002-ms365ユーザーを同期する))。
  管理者は [UC-003](./06-usecases-auth.md#uc-003-システム設定default_timezoneを管理する) で
  デフォルトタイムゾーンを変更できる。

### 勤怠の勤務実績(attendance_days / attendance_breaks / attendance_punches)

- 勤務実績の日時(`actual_start_at` / `actual_end_at` / 休憩 / 打刻)は、社員本人の既定
  タイムゾーン(`users.timezone`)ではなく、**その勤務日自身が保持するUTCオフセット**
  (`attendance_days.utc_offset_minutes` / `attendance_punches.utc_offset_minutes`、分単位の整数)
  で解釈する。海外出張などで深夜残業の判定に使う「現地時刻」が勤務日ごとに変わるため、
  固定のタイムゾーン名では表現できない。
- 画面から入力・打刻デバイスから送信されるオフセット付きISO8601は、タイムゾーン変換をせず
  「入力された通りの現地時刻」としてそのまま保存し、そのオフセットを勤務日/打刻に記録する。
  1つの勤務日に複数の異なるオフセットが混在することは許さない(1回の編集で送る全ての時刻は
  同じオフセットである必要がある。打刻は複数件が集まって初めて1日分の勤務として組み立てる
  ため、その全件のオフセットが一致しない場合は矛盾ありとして日次勤怠に反映しない)。
- 画面表示も、社員本人の既定タイムゾーンには変換せず、その勤務日に記録されたオフセットの
  ままの時刻を表示する(※勤務時間は当該作業日のオフセット時間で表示)。

いずれの系統も、変換ロジックは `App\Support\LocalDateTime` に集約し、個々のCommandHandler・
Controller・Resourceが直接タイムゾーン変換を書かないようにする。

「今日」の判定(出勤時にどの `work_date` に属するか等)は、サーバーやUTCの日付ではなく、
その社員の `users.timezone` における現在の日付を基準に行う(勤務実績のオフセットとは別の
話であることに注意。「今日」の判定は今まさに出勤しようとしている社員本人の基準時刻であり、
既に確定した勤務実績のオフセットは事後的に勤務日ごとへ個別に記録される)。

## 実装上のポイント

- CommandHandler はドメインルールを検証した上で、必ず1つ以上のイベントを `stored_events` に
  追記する。イベントを書かない状態変更は存在しない。
- Projector はイベントを購読し、Projection Table (読み取り専用の非正規化テーブル) を更新する。
  Projection は障害時・スキーマ変更時にイベントから再生成できる設計にする
  (再生成コマンド `projections:rebuild` のようなものを Phase 1 で用意する)。
- Controller / UI は Projection Table のみを参照し、書き込みは Command 経由のみとする。
- `attendance_daily_calculations` や `attendance_months.snapshot_json` のような集計結果も
  Projection の一種であり、日次実績・勤務予定・有給付与から再計算可能であることを保証する。

### 集約ルート自体をProjector化する場合は主キーをUUIDにする

`workflow_requests` / `backoffice_tasks` のように、テーブル自体が集約ルート(行の作成イベントも
含めて全ライフサイクルをイベントから再生成したい対象)である場合、主キーをDB自動採番の
連番にしてはいけない。CommandHandlerは「行を作ってIDを確定させてからイベントに書く」しか
できず、作成イベント自体はProjectorの再生パスに乗らない(Projectorはイベントを見てから行を
作る側なので、イベントに書くべきIDがまだ存在しないという鶏卵問題になる)。

そのため、こうした集約ルートは主キーをコマンド側で生成できるUUID(Eloquentの`HasUuids`)に
する。UUIDはDBへの書き込みなしに生成できるため、CommandHandlerは行を直接作らず「UUIDを
発番してイベントに積む」だけで済み、行の新規作成も含めて対応するProjectorに完全に委ねられる。
`WorkflowRequestProjector` / `BackOfficeTaskProjector` がこのパターンの実装例
(`.claude/skills/add-projection`参照)。

一方、1回のCommandHandlerが複数の文脈(集約・テーブル)にまたがる副作用を持つ場合は、
CommandHandlerが他の文脈の正データを直接読み書きせず、自文脈の集約だけを書き込み、
他の文脈へはイベントで伝える(3.10節・設計原則15)。以前の「複数集約にまたがる副作用は
CommandHandlerが直接読み書きする」という方針は、休暇まわりの変更(変更セット
`20261009-keep-leave-work-type-on-edit`)で廃止した。休暇の申請Handlerは勤怠日・残数・他の
休暇申請を直接読み書きせず、それぞれの文脈がReactorで反応する。

## 3.5 操作経路と業務ロジックを分離する(Web/Android打刻リーダー/個人端末/外部端末/API/MCP共通)

勤怠を操作できる入口(操作経路、`OperationChannel`)は複数存在する。

- Webアプリ画面 (`web`)
- モバイルアプリ・個人端末 (`personal_device`)
- 共有Android打刻リーダー等の組織共有端末 (`shared_device`)
- NFCリーダー・生体認証端末などの外部端末 (`external_device`)
- 個人が登録するAPI/MCPクライアント (`api` / `mcp`)
- 管理者のWeb操作 (`admin_web`)

**入口ごとに勤怠計算ロジックを持たせない**。どの経路から来た操作であっても、最終的には
必ず既存の Command → CommandHandler → EventStore の流れ(3.1節)に集約し、`AttendanceCalculator`
等の計算ロジックは1つだけに保つ。新しい経路(端末、MCPサーバー等)を追加する際、その経路専用の
Controller/認証層を用意すること自体は構わないが、その先で呼び出す `RecordAttendancePunch` /
`EditAttendanceDay` 等のCommand・Handlerは既存のものを再利用し、経路ごとに計算ロジックを
複製・分岐させない(`docs/23-usecases-devices.md` の端末ドメイン、`docs/25-usecases-integrations-mcp.md`
のMCPサーバーの責務を参照)。

具体例: WEB画面の出退勤ボタン(UC-A001〜A004)も、共有端末・個人端末(UC-A020)と同じ
`RecordAttendancePunch`コマンド・`AttendanceDayPunchSyncer`を経由する(`WebPunchDispatcher`)。
WEB画面のControllerフォームHandlerで持つのは「本日は既に出勤処理済み」等の画面固有の事前
検証のみで、状態遷移・休憩の組み立て・標準休憩の自動補完・日次計算のロジックは
`AttendanceDayPunchSyncer`の1箇所に保つ。

操作主体(誰が)と操作経路(どこから)・対象ユーザー(誰の勤怠か)は、`attendance_punches`
その他の正データ・イベントpayloadに常に区別して記録する(3.7節、`docs/17-events.md`参照)。
共有端末では認証キーから解決した本人が操作主体、管理者が代理操作した場合は管理者が操作主体、
MCP経由の場合はユーザー本人(Claude等のAIアプリはあくまでクライアントであり操作主体にはならない)
となる。

操作経路は入力元(どの入口から入力されたか)として記録する。AI連携(MCP)経由の操作も他の入力元と
同じCommandで処理して即時に反映し、入力元を記録する(3.7節)。入力元の記録と、打刻の画面表示・
監査ログでの確認は変更セット`20261220-input-source-display`で実装中(記録の方式・表示の対象は同変更セットを参照)。

## 3.6 打刻と勤怠編集を区別する

「打刻」と「勤怠編集」は目的が異なる別の操作として扱う。

- **打刻**: その場で発生した事実の記録(出勤・休憩開始・休憩終了・退勤)。`attendance_punches`
  への追記のみで、既存行を削除・上書きしない(UC-A012〜UC-A014、docs/07参照)。
- **勤怠編集**: 過去または任意日時に対する勤怠情報の作成・修正(出退勤時刻の補完、休憩時間の
  追加、勤務場所の登録、作業内容の登録、月次勤怠の一括作成、修正申請)。`attendance_days`を
  対象とし、打刻ログを参照しながら日次勤怠を補正する操作として扱う(UC-A005/UC-A016参照)。

月次一括作成(`docs/26-usecases-monthly-import.md`)や作業報告書インポートも「勤怠編集」に
分類され、打刻ログを書き換えることはない。

## 3.7 AIは勤怠ルールを決定しない

Claude等のAIアプリケーション・MCPサーバーが担当してよいのは次に限る。

- 作業報告書の読解・日別勤務情報の抽出
- 勤怠入力候補(下書き)の生成
- 不足情報や矛盾のユーザーへの説明
- MCPツールの選択、ユーザーとの対話

次の判定・計算は必ず勤怠管理API(既存の`AttendanceCalculator`・CommandHandler群)側で行い、
AIやMCPサーバー側に重複実装しない。

- 所定労働時間・法定内残業・法定外残業・深夜時間・休日労働の判定/計算
- 休憩不足・重複打刻・休暇との矛盾の検出
- 月次締め状態の確認、勤怠申請可否の判定
- 権限判定

## 3.8 承認は状態遷移の橋渡しであり、承認という行為自体は取り消さない

承認(`*.approved`イベント)は「未確定→確定」等のステータス遷移を引き起こすトリガーに
過ぎない。承認そのものを取り消す・書き換える操作は設けない。状態を巻き戻したい場合は、
「承認取消」ではなく差戻し・取消・巻戻しといった別の専用Command/Eventとして新しい状態
遷移を`stored_events`に追記する(3.2節参照)。既存の承認イベントは削除・書き換えの対象と
しない。

締め後(ロック後)の状態を戻す操作は権限を限定する(例: 管理者・バックオフィス担当者のみ)。
申請者自身の通常操作としては提供しない(`CancelPaidLeaveRequestHandler`の
`isAdminAction`分岐、`docs/09-usecases-paid-leave.md`「実装上のポイント」参照)。

AI推定値(`AI_INFERRED`)は、他の入力元と同じCommandで処理して即時に反映してよい(ユーザー確認を
必須としない。CLAUDE.md 原則11の改定。変更セット`20261220-input-source-display`)。その代わり、値の出所
(`field_provenances`で項目ごとに保持。docs/26参照)と入力元(操作経路)を必ず記録し、打刻は画面で、
それ以外は監査ログで確認できるようにする(docs/26-usecases-monthly-import.md「AI生成値の出所管理」参照)。
MCP(`mcp/`)の月次申請では、未確認のAI推定値を理由に提出を止める運用(`MCP_CONFIRM_SUBMIT=draft_confirm`)も
選べる。既定は`direct`(止めない)。

入力元の表示(打刻は画面、それ以外は監査ログ)は`20261220-input-source-display`で実装中。

## 3.9 「申請(ワークフロー)」と「業務」を分離する

「申請」(誰が・何を・いつ申請し、誰が承認するかという進行状況)はドメインを横断して
統合的に扱う仕組み(`workflow_requests`)として設計する。一方、各ドメイン固有の
未確定ステート・金額計算・残高計算・確定処理などの「業務」ロジックは、統合ワークフロー
側に混入させず専用ドメイン(`App\Domain\PaidLeave`/`CompensatoryLeave`/`ShiftSwap`/
`Expense`等)に留める。両者は`workflow_requests.subject_type`/`subject_id`のような
ポリモーフィック関連で連携するに留め、統合ワークフロー側のテーブル・イベントに業務固有の
詳細な計算結果を持たせない(docs/10-usecases-workflow.md「実装上のポイント」の
振替休日申請・代休申請の実装例を参照)。

業務によっては、承認ワークフローを経由せず直接処理される「申請不要」のケースがある
(例: 代休の「付与」は勤怠実績から自動導出されるため申請不要だが、「消化」は申請制、
`compensatory_leave_requests`テーブルのコメント参照)。統合ワークフローの仕組みは
「申請が実際に発生したケースのみ」を扱うものとして設計し、申請不要で自動導出・自動確定
される業務データを無理に`workflow_requests`側に取り込まない。

## 3.10 文脈間はイベントで連携する(コレオグラフィー、設計原則15)

文脈(集約・テーブルの所有単位)は、自分の集約・テーブルだけを書き込む。他の文脈の集約を
操作したり、他の文脈のテーブル(ReadModelを含む)を直接読み書きしたりしない。他の文脈の
変化には、そのイベントを購読して次のいずれかで反応する。

- Reactor: 自文脈のCommandを発行する(正データを変える)。
- Projector: 自文脈の読み取りビューを作る(派生データ)。

休暇まわりの文脈とその連携は次のとおり(変更セット`20261009-keep-leave-work-type-on-edit`の
文脈と責務)。

```
[申請・承認]  workflow_request.drafted/submitted/approved/returned/cancelled
      │ Reactor(休暇申請側)
      ▼
[休暇申請]   *_leave_request.requested/approved/returned/cancelled
      │ Reactor(残数側)                    │ Reactor(申請・承認側): 休暇申請の取消→ワークフロー取消
      ▼
[残数・使用] 利用者単位の口座集約(有給・特別・代休): 消化記録の作成・確定・取消、付与の残数

[休暇申請] ──Projector(勤怠側の休暇ビュー)・Reactor(勤怠側: 衝突・締めの検証、日次再計算)──▶ [勤怠]
             休暇ビュー(attendance_day_leaves)・月次集計は休暇ビューを読む
```

連携の向きは「申請・承認→休暇申請→残数・使用→勤怠」の一方向を基本とする。承認済みの休暇の取消の申請
(変更セット`20261128-leave-cancellation-request`)も同じ向きで、取消の申請のワークフロー
(`*_leave_cancellation`)の下書き・承認・差戻し・取消を休暇の文脈のReactor(休暇の申請自身のワークフローを受けるReactorとは
購読を分ける)が受け、休暇の集約の取消の申請の開始・終わり(承認なら休暇の取消)を記録する。対応表の用途(申請・取消)で、
取消の申請のワークフローが休暇の申請の連鎖(差戻し・取消・承認)に作用しない。逆方向は次の4つだけである。

- 休暇申請の申請(`*.shared`)→ワークフローの提出
- 取消の申請の開始(`*.cancellation_requested`)→取消の申請のワークフローの提出
- 休暇申請の承認(まとめ申請の兄弟)→兄弟ワークフローの承認
- 休暇申請の取消→ワークフローの取消(管理者の取消などで休暇が取り消されたとき、申請中の取消の申請のワークフローも自動で取り下げる)

このほか、勤怠→代休の口座(日次計算からの代休付与の同期、月次提出での付与確定)は、休暇の連鎖とは
別の向きの連携として維持する。

### 外部副作用を持つCommand(外部先行・成功後に記録。例外の記録)

Commandの処理がシステムの外(別アプリのHTTP API等)の状態を変える場合は、次の順で行う。これは原則1(イベントが正)の
例外として記録する(変更セット `20261224-admin-oauth-client-management` 決定R5)。

1. 権限・業務ルールは**外部を呼ぶ前に**検査する(足りなければ外部へ何も送らない)。
2. 外部を呼ぶ(成功したら、そのあとのイベントの記録を行う)。外部の失敗(到達不能・タイムアウト・拒否)は、
   固定メッセージのDomainRuleException(422)にし、イベントを記録しない。シークレット・応答本文は例外・ログに出さない。
3. 外部の成功後にイベントを`stored_events`へ記録する(集約・Reactorの連鎖も同じトランザクション)。
4. 記録に失敗したら、外部の操作を取り消す補償を best effort で試み、元の例外を投げ直す。補償の失敗は既知の限界として
   ログに残す(外部の一覧で確認できる)。

既知の限界: トランザクション中のHTTP待ち(最大10秒)を許容する。外部の成功と記録の失敗が同時に起きると、補償が
失敗したときは外部に残るため、外部の一覧で確認する。先例は`RevokeIntegrationHandler`のSanctumトークン削除
(同一DBで、外部HTTPではない)。外部HTTPを伴う最初の例は`RegisterMcpClientHandler`・`UpdateMcpClientHandler`・
`DeleteMcpClientHandler`(mcpの内部管理API。`McpAdminClient`)。

### 連携の横断ルール

- **入口は1つのCommand(設計原則17)**: API・MCP等の入口は、1回の呼び出しで1つのCommandだけをdispatchする。
  複数の集約・文脈にまたがる変更は、入口で複数のCommandを並べず、そのCommandのイベントを起点とする同期Reactorの
  連鎖で整合させる(全体が1トランザクションになり、途中の拒否で全体が戻る)。複数の変更を1回で受ける操作(まとめて
  保存等)は、その単位を1つのCommand(とイベント)として設計する。承認の要否などの業務の判定は入口に置かず、
  ドメイン(Handler・Aggregate・判定クラス)に置く。根拠: ユーザーの指示(2026-11-27)。
  - 既存の例外(入口で複数のCommandを発行している): 2026-11-28 時点で是正済み。
    - 変更セット`20261128-single-command-entrypoints`: 利用者詳細・ロール詳細のまとめて保存、ロールの複製、経費の明細のまとめて登録、
      週の残業の振分、休暇・振替休日の申請、付与予定の再判定。
    - 変更セット`20261128-bulk-operations`: 一括操作(バックオフィスの一括完了・担当の一括変更、申請の一括取消・承認の一括、
      休暇の手動付与、付与予定の一括付与、備品の一括操作)。一括は1つのCommandで、各件を同じ文脈の1件のCommandで行い、
      1件でも失敗したら全体を戻す(`BulkItemRunner`・`BulkOperationRejected`)。
    - 変更セット`20261128-remaining-entrypoints`: 利用者の作成と所属、カレンダーの作成と年度・年度の作り直し、端末の管理者の初回の登録と
      認証キー、グループの作成と初期ロール、経費の明細と添付、月次勤怠の承認・差戻し(ワークフローの経路だけ)。
  - 原則15の残り(経費・振替休日・月次勤怠)は解消済み(変更セット`20261129-workflow-link-tables`、2026-11-29): 経費精算・振替休日・勤怠の各文脈が
    自分の対応表(`expense_claim_workflow_links`・`shift_swap_workflow_links`・`attendance_month_workflow_links`・
    `attendance_confirmation_revert_workflow_links`)を`workflow_request.drafted`から作り、承認・差戻し・取消・確定取消依頼の
    Reactorはその表だけを読む(`workflow_requests`・`request_types`を読まない)。業務のCommandを発行するReactorは業務の`Reactors/`へ移した。
    アーキテクチャテスト`WorkflowTablesNotReadByOtherContextsTest`が他の文脈のコードを検査する。
  - 振替休日の承認が勤怠の集約(`EmployeeCalendarEntryAggregate`)を直接書いていた違反は是正済み(変更セット`20261205-month-submit-guard-and-shiftswap-reactor`、
    2026-12-05。この節に元の記述は無く、是正の記録として足す): `ShiftSwapRequestApprover`は承認の記録(`shift_swap.request_approved`)だけを行い、
    勤怠文脈のReactor(`EmployeeScheduleOnShiftSwapRequestApprovedReactor`)が勤怠の振替休日ビュー(`attendance_shift_swap_requests`)から社員・日付を引いて
    `SwapEmployeeSchedule`で勤務予定を入れ替える(両日の締め判定・実績判定・振替先日の行の作成も勤怠側。失敗は承認ごと取り消す)。
    アーキテクチャテスト`ShiftSwapDoesNotWriteAttendanceEntriesTest`が、ShiftSwap文脈が`EmployeeCalendarEntryAggregate`を参照しないこと、勤務予定のモデルを
    書かないことを検査する。残り: 申請時の検証(`RequestShiftSwapHandler`)は勤務予定(`employee_calendar_entries`)を読む(読み取りのみ。別の変更で勤怠側の読み取りビューへ置き換える)。
  - 備品の貸出の申請とバックオフィスのタスク作成は、対応表(`asset_loan_workflow_links`・`backoffice_workflow_task_settings`)を読むように直した
    (解消。変更セット `20261129-workflow-link-tables`。申請時点の設定と移行は docs/27 の3.13)。バックオフィスの遷移の判定も申請時点の設定で行う。
  - Controller・Consoleの`workflow_requests`の読み取り(是正済み。変更セット `20261205-approval-api-unification`、2026-12-05。元の記述は
    「提出済み」などの状態を引くため対象外として残していた。B2): 経費精算・振替休日・月次勤怠の詳細・一覧の応答の`workflow_request_id`は、
    自文脈の対応表(`expense_claim_workflow_links`・`shift_swap_workflow_links`・`attendance_month_workflow_links`)から引き、
    提出済みかどうかはドメインの`status`で判定する。承認・差戻しは共通の`POST /workflow-requests/{id}/approve|return`だけにし、
    ドメイン別の承認・差戻し・承認待ち一覧の入口は廃止した(休暇3種・振替休日・経費・月次勤怠)。`BackOfficeTaskController`の`loadMorph`と
    `exists:workflow_requests`(`resubmission_of`・確定取消の`workflow_request_id`)も外した。アーキテクチャテスト
    `WorkflowTablesNotReadByOtherContextsTest`が`app/Http/Controllers/Api`と`app/Console`を走査し、許可リストは
    Workflow文脈自身のController(`WorkflowRequestController`・`RequestTypeController`・`AttachmentController`)だけにする。
    `RepairCancelledAttendanceMonthsCommand`は変更セット `20261205-release-migration-removal` で扱う。
  - 特別休暇の種別の読み取り(是正済み。変更セット `20261205-attendance-special-leave-type-view`、2026-12-05。元の課題は変更セット `20261129-special-leave-type-events` で残した B3): 勤怠の特別休暇の残数警告(`AttendanceController`・`SpecialLeaveBalanceWarningPolicy`)・
    月次の時間外計算(`MonthlyOvertimeCalculator`)・Export(`AttendanceExcelBuilder`)は、特別休暇の種別の表(`special_leave_types`)を読まず、勤怠文脈の読み取りビュー
    (`attendance_special_leave_types`)を読む。ビューは特別休暇の種別のイベント(`special_leave_type.created`・`updated`)を`AttendanceSpecialLeaveTypeProjector`が購読して作る(原則15の形)。
    アーキテクチャテスト`AttendanceDoesNotReadSpecialLeaveTypesTest`が、勤怠・Exportの`special_leave_types`・`SpecialLeaveType`の参照を検査する。
  - 申請種別マスタ(`request_types`)の直接書き込み(是正済み。変更セット `20261205-request-type-events`、2026-12-05。元の記述はこの節に無く、是正の記録として足す): 以前は`RequestTypeController::store/update`・
    `RequestTypeSeeder`・テストが`request_types`を直接書いていた(イベントなし。3.11の規約違反)。今は`CreateRequestType`・`UpdateRequestType`のCommand
    (`RequestTypeAggregate`・`request_type.created/updated`)を1つだけdispatchし、`RequestTypeProjector`だけが表を書く。IDは`code`から決まるUUID(`uuid5`)。
    アーキテクチャテスト`RequestTypesWrittenOnlyByProjectorTest`が、Controller・Seeder・テストの直接の書き込みが無いことを検査する。移行(運用コマンド`events:migrate-request-types`)は実行済みのため廃止した(docs/27 3.17)。
  - **一括操作の同期・非同期**(ユーザーの指示 2026-11-28): 一括操作は、対象を画面で選んで(IDを指定して)行うのを基本とし、
    同期で処理する。非同期(DBキュー・cron)にするのは、IDを指定せず条件で数千件を処理するような一括処理を作るときだけ
    (現状は該当なし)。期間の休暇の申請は1つの申請として扱い、どれか1日でも拒否されたら全部申請しない。

- **同期実行と1トランザクション**: Reactorは同期実行する。1回の利用者操作から始まる連鎖全体を
  1トランザクションとし、途中のReactor/Handlerで例外が出れば全体を取り消して利用者にエラーを返す。
  業務ルール違反(締め済み・同じ日の休暇の衝突等)は、そのルールを持つ文脈が自分のCommand内で例外を
  投げて表す。
- **実行者と認可**: 利用者・管理者の操作は入口(Controller・入口のCommand)で認可する。Reactorが発行する
  Commandは`initiatedByUserId`(連鎖の起点となった操作者。起点イベントのpayloadの操作者IDを引き継ぐ。
  システム処理ではnull)と`viaReactor=true`を持ち、利用者向けの本人確認・権限チェックは行わず、状態の
  ガードのみを行う。
- **冪等性**: `viaReactor=true`のCommandは、対象が既に目的の状態なら何もせず正常終了する(例外にしない)。
  利用者の操作として同じCommandが来た場合は従来どおり状態不正を例外にする。双方向の連動(ワークフローの
  取消と休暇の取消)はこの冪等性で無限連鎖を防ぐ。同じイベントを2回処理しても各文脈の状態は変わらない。
- **Reactorの独立性**: 同じイベントを購読するReactorが複数あっても、互いの結果に依存しない(実行順に
  依存しない)。通知は状態を確定させた文脈が出し、同じ利用者操作の連鎖で同じ通知を二重に出さない。
- **リビルド**: ReadModel(Projector)は、自文脈のイベントと購読している他文脈のイベントだけから、空の状態から
  再生成できる。Projectorは再生順に依存しない(行の存在を前提とする更新は、行が無ければ何もしない)。
  replayではReactorは走らないため、Reactorが発行するCommandの結果は、そのCommandが記録したイベントだけで
  再現できる必要がある。
- **テスト**: 業務ルール(計算・状態遷移の可否・判定)は、テストで直接呼べる単位(Aggregate・判定クラス)に
  置いてPHPUnitで網羅する。文脈間の連鎖は、ユースケースの操作(APIまたはCommand)から関係する全文脈の状態まで
  を確かめるUI非依存のシナリオテストで確かめる(`.claude/skills/domain-test`、設計原則16)。

## 3.11 CQRS・Event Sourcing 適用規約

CLAUDE.md の原則18の詳細。CRUD と Event Sourcing(ES)の使い分けは、データの複雑さではなく、業務ドメインに属するかどうかで判断する。マスターや設定であることを理由に ES の対象から外さない。
ユーザー提示の規約(2026-12-05。全文は `docs/changesets/20261205-architecture-convention/assets/convention-draft.md`)の内容を次に記載する。

### 規約1 基本方針

本システムでは、CQRS および Event Sourcing を基本アーキテクチャとして採用する。
業務ドメインに属する情報の作成、変更、廃止および状態遷移は、原則としてドメインイベントによって表現する。
マスターデータや設定情報であることを理由として、Event Sourcing の適用対象から除外してはならない。
Event Sourcing を適用するかどうかは、データの構造、変更頻度、実装の容易さではなく、その情報が持つ業務上の意味によって判断する。

### 規約2 イベント管理の対象外

業務データのうち、以下の条件をすべて満たすものに限り、イベントを伴わない直接的なデータの作成、更新、削除を認める。

- 名称の表示または入力候補の提示のみを目的としている。
- 業務ドメイン上の識別子(ID)を必要としない。
- 他の業務エンティティから ID によって参照されない。
- 業務上の判断、計算、制約および状態遷移に影響を与えない。
- 過去の業務状態を再構築する際に参照する必要がない。
- 名称の変更や削除によって既存の業務データの意味が変化しない。

このようなデータを「参照用名称マスター」と定義する。
永続化の都合による内部的な ID の付与は許容するが、その ID を業務ドメインに持ち込んではならない。
参照用名称マスターから選択された値は、原則として名称そのものを業務データに保持する。

### 規約3 業務マスターの管理

業務上の識別子を持つマスターや、他の業務エンティティから参照されるマスターは、業務ドメインの構成要素として扱う。
これらの作成、名称変更、属性変更、有効化、無効化などはドメインイベントとして表現する。
名称のみを持つマスターであっても、業務上の同一性を維持する必要がある場合は、イベント管理の対象とする。
業務マスターの変更履歴はイベントストアによって管理し、別途マスターのバージョン管理機構を原則として設けない。

### 規約4 業務設定の取り扱い

業務上の判断、計算、制約、権限、承認条件などに影響を与える項目は、汎用的なシステム設定として管理してはならない。
これらは、それぞれが属する業務ドメインのルール、ポリシーまたは状態として明示的にモデル化する。
業務ルールの制定、変更および廃止についても、その意味を表すドメインイベントを定義する。
例: AttendanceClosingDayChanged / LeavePaymentPolicyChanged / PaidLeaveGrantPolicyChanged / ApprovalRequirementChanged / OvertimePolicyChanged
業務上の異なる概念を、汎用的なキー・バリュー形式の設定や SystemSettingChanged などのイベントに集約することは避ける。
なお、業務ルールを管理するために、ルールごとに独立した Aggregate を作成する必要はない。集約境界は業務上の整合性によって決定する。

### 規約5 非業務設定の取り扱い

システムの技術的な動作や表示にのみ関係する情報については、業務ドメインの外部として扱い、Event Sourcing の適用対象外とする。

- 外部サービスの接続先
- メールサーバーの設定
- ログ出力レベル
- キャッシュ設定
- メンテナンスモード
- 表示テーマ
- 画面表示上の個人設定

必要に応じて、環境変数、設定ファイル、Secret 管理または通常のデータベースを使用する。
監査やセキュリティ上の必要性に応じた変更履歴の記録は、ドメインイベントとは独立して実施する。

### 規約6 業務ルールの時間的な管理

業務ルールの変更を特定の日付から適用する必要がある場合は、ドメインイベントに適用開始日時を含める。
イベントが記録された日時と、業務上の効力が発生する日時は区別する。
適用予定の変更や取り消しについても、必要に応じて独立したドメインイベントとして表現する。
現在有効なルールおよび将来適用されるルールは、イベントから構築される状態または Projection によって管理する。

### 規約7 イベントの再現性

イベントの再生によって業務状態を再構築する際は、変更可能なマスターや現在の業務ルールに依存してはならない。
業務処理の実行時に確定した値、判断結果および必要な適用条件は、イベントに保持する。
過去の業務ルールに基づく再計算が必要な場合は、対象時点に適用されたルールをイベント履歴などから取得する。
過去の業務結果を変更する必要がある場合は、既存イベントを書き換えず、訂正または再計算を表す新たなイベントを追加する。

### 規約8 設計上の禁止事項

- マスターであることを理由にイベント管理から除外すること。
- 業務ルールを汎用的なシステム設定に格納すること。
- 業務上必要な識別子を持つデータを直接更新すること。
- イベント管理対象の Projection を直接編集すること。
- イベントの再生時に現在の業務設定によって過去の判断結果を変化させること。
- イベントストアとは別に、同じ目的の汎用的なマスターバージョン管理機構を設けること。

### 規約9 判断原則

業務データにおける Event Sourcing の適用除外は例外として扱う。
参照用名称マスターの条件を満たすことが明確でない場合は、業務ドメインとしてモデル化し、イベント管理の対象とする。

### 適用判断フロー

1. 業務上の識別子・参照・判断への影響があるか → あれば業務ドメイン(イベント管理)。
2. 参照用名称マスターの6条件(規約2)を全て満たすか → 満たせば例外(直接の作成・更新・削除を認める)。
3. 技術・表示にのみ関係するか → 非業務設定(ES の対象外。監査記録は独立して行う)。
4. 迷う場合 → イベント管理する(規約9)。

### 適用例

| 管理対象 | イベント管理 | 理由 |
|---|---|---|
| 訪問先名称の入力候補 | 不要 | 文字列の入力補助 |
| 経費摘要の入力候補 | 不要 | 文字列の入力補助 |
| 備考の定型文 | 不要 | 文字列の入力補助 |
| 休暇種別 | 必要 | 業務上の識別・参照 |
| 経費種別 | 必要 | 経費の分類・集計 |
| 備品種別 | 必要 | 備品の分類・管理 |
| 申請種別 | 必要 | 申請の識別・制御 |
| 部署・グループ | 必要 | 所属関係の管理 |
| ロール・権限 | 必要 | 業務上の操作制約 |
| 勤務形態 | 必要 | 勤怠計算 |
| 勤怠締め日 | 必要 | 業務期間の決定 |
| 会社カレンダー | 必要 | 営業日・休日の決定 |
| 有給付与ルール | 必要 | 付与日数の決定 |
| 承認ルート | 必要 | 承認条件の決定 |
| UIテーマ | 不要 | 表示上の設定 |
| SMTP接続設定 | 不要 | 技術的な設定 |

### 名称マスターと業務マスターの違い

- 参照用名称マスター(例: 訪問先名称 株式会社A/B/C)。交通費申請に「訪問先: 株式会社A」と名称そのものを保存する。候補を削除しても過去の申請には影響しない。
- 業務マスター(例: 休暇種別 年次有給休暇・慶弔休暇・産前産後休業)。休暇申請は LeaveTypeId で識別子によって参照する。名称や属性が変わっても同一性を維持する。
- 名称しか持たないデータであっても、ID によって業務上の関連を構築するのであれば、ES の対象にする。

### 業務設定をドメインに取り込む例

採用しない設計: SystemSettings(attendance.closing_day = 25 / leave.half_day_enabled = true / approval.required_count = 2)
採用する設計: Attendance ドメイン=AttendanceClosingDayChanged / Leave ドメイン=HalfDayLeaveEnabled / Approval ドメイン=ApprovalRequirementChanged

画面上に「システム設定」というメニューが存在すること自体は問題ない。内部的にはそれぞれの業務ドメインに対する Command を実行する画面として実装する。

## 3.12 イベント・監査ログに秘密を入れない

変更セット `20261226-event-secret-guard`。

### 方針

パスワード(ハッシュを含む)・トークンの値・秘密鍵・APIキー・確認コード等の秘密を、イベント・コマンドの永続化
(`stored_events`)・監査ログ・ログ・例外メッセージに入れない。必要な場合は次のいずれかにする。

- トークンの**ID**(例: `personalAccessTokenId`)を入れる。
- 「設定済み」の印(真偽値。例: `hasPassword`)だけを入れる。

秘密の置き場は既存の流儀に従う。

- 暗号化して保存する値: モデルの `encrypted` キャスト(例: `ExternalIntegrationConnection` の `access_token`・`client_secret`)。
- 専用のテーブルに置き、業務のイベントには載せない。
- 照合だけが必要な値: 鍵付きハッシュ(HMAC-SHA256、`AuthenticationKeyHasher`)。平文は保存しない。

### 許可リスト(例外)

秘密を示す名前の項目でも、次の2種は作り直し・照合・照会に必要なためイベントに残す。どちらも平文の認証情報ではなく、
権限を与えない値である。許可は「イベントに入れてよい」だけを意味し、監査画面では常に `[MASKED]` にする(後述)。

| イベント | 項目 | 理由 |
|---|---|---|
| `AuthenticationKeyIssued` | `keyHash` | 鍵付きハッシュ(HMAC-SHA256)。打刻時の照合と、キーの作り直し(投影の再構築)に必要。 |
| `DeviceAdminSessionStarted` | `registeredKeyHash` | 端末管理者のブートストラップで同時に登録する認証キーの鍵付きハッシュ。`keyHash` と同じ理由。 |
| `AssetRegistered` | `qrToken` | 備品のQR識別子。認証ではなく備品の照会に使い、作り直しに必要。 |
| `AssetQrCodeReissued` | `qrToken` | 再発行後の備品のQR識別子。`AssetRegistered.qrToken` と同じ理由。 |

許可リストの正は `backend/app/Domain/EventSourcing/SensitiveKeyPolicy.php` の `ALLOWED_SENSITIVE_FIELDS`
(イベントの短縮名 → 項目名 → 理由)。

**例外を足す手順**: (1) `ALLOWED_SENSITIVE_FIELDS` へ理由つきで追加する。(2) この節の表へ追記する。
(3) 追加したイベントの項目が検査で通ることを確かめる。例外は変更セットで理由を示す。

### 判定(SensitiveKeyPolicy)

項目名(camelCase・snake_case・kebab-case)を単語に分けて判定する。
- 除外: 末尾の単語が `id`・`ids`・`count`・`counts`(IDや件数)、末尾の単語が `policy`(設定の種別。例: `refreshTokenPolicy` は `rotate`・`reuse` の設定で、トークンの値ではない)、先頭の単語が `is`・`has`(真偽値)。
- 秘密を示す語: `password`・`secret`・`token`(`tokens` を含む)・`credential`・`otp`・`passcode`、`apiKey`・`privateKey`・`keyHash`
  (`api`+`key`・`private`+`key`・`key`+`hash` の連続)。`qrToken` は `token` に含まれる。

### 機械的な検査

`tests/Unit/Architecture/EventPayloadSecretGuardTest.php` が `app/Domain/**/Events/` の全イベントのコンストラクタ項目名を
リフレクションで走査し、秘密を示す名前で許可リストに無いものがあれば失敗する(失敗メッセージにクラス名・項目名・この節と
許可リストの場所を示す)。許可リストの項目が実在し秘密を示す名前であることも確かめる。検査そのものが効くことは、
秘密を示す名前を持つテスト用のイベントで確かめる。判定規則の単体テストは `tests/Unit/EventSourcing/SensitiveKeyPolicyTest.php`。

### 監査画面のマスク

監査ログAPI(`GET /api/admin/audit-log` と CSV 出力)は、`payload` のうち秘密を示す名前の項目(入れ子・配列の中も再帰)を
`[MASKED]` に置き換えて返す(値が null の項目も対象)。ID・通常の項目・イベント種別・日時・操作経路は変わらない。
保存済みのイベント・他のAPI・ReadModel・認証キーの照合・備品QRの照会・作り直しは変えない(表示の変換のみ)。
