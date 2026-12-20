# 入力元(操作経路)の記録・表示と、AI判断の即時反映(原則11の改定)

ステータス: 完了

## 変更要望(原文)
- 「4. について原則としてAIに確定を任せて良いです。AI側で判断した内容を即座に反映することは問題ないです。ただし、AI経由の操作であるということは画面上でわかるようにしてください。AIというよりは何から入力があったかということです。ただし、画面表示として基本は打刻のみ表示して、それ以外は監査ログ上で見られれば良いです。」(2026-12-20。直前の提案4「AI経由の操作の見える化」への回答)

## 解釈(決定事項。ユーザーの回答から)
1. **AIの判断内容の即時反映を認める**。これは`CLAUDE.md`原則11・`docs/03-architecture.md`3.7の「AI推定値はユーザー確認前に正データとして確定させない」を**改定する**ことを意味する。改定後も「AIは勤怠ルール(労働時間計算・休日判定・休暇残高・締め判定・承認ルール・権限)を決定しない。これらは勤怠管理API側で行う」は維持する(AIが決めるのは入力する内容であり、ルールではない)。
2. 重要なのは「AIか」ではなく**「何から入力されたか(入力元・操作経路)」**。Web・モバイル・ICカード・共有端末・個人端末・外部端末・個人API・MCP(AI連携)・管理者の代理操作を同じ軸で記録する。
3. **画面表示は打刻だけ**(打刻の一覧・日次勤怠の打刻欄に入力元を表示)。打刻以外の操作(勤怠編集・申請・月次提出など)は**監査ログ(UC-M003)で入力元を見られる**ようにする。

## 現状(As-Is。調査結果)
- `attendance_punches.source`はクライアントが送る文字列(`AttendancePunchController`: `'source' => required|string|max:50`)。frontendは`source: 'web'`を固定で送る。**呼び出し元が自己申告でき、なりすませる**(個人API・MCPトークンで`source: web`と送れる)。MCPの打刻ツールは`/attendance/clock-in`等の別エンドポイントを呼ぶ。
- 打刻元(`source`)は`attendance_days`の`source`(live/manual/punch)とは別の概念。画面(`AttendanceDayPage`)は打刻の入力元を表示していない。
- `application_integrations.operationRoute`(`mcp`等)は連携の登録時にのみ記録される。操作ごとのイベントには操作経路が一貫して残っていない可能性がある(要調査)。
- 監査ログ画面(`AuditLogPage`)は`stored_events`を検索するが、入力元の列・絞り込みは無い。
- docs/26・MCPのツールは「ユーザーが申請して明示した時点でのみ申請する」設計(下書き→確認→提出)。原則11の改定でこの確認の要否を見直す対象になる。

## 調査結果(要点。2026-12-20)
- イベントは`spatie/laravel-event-sourcing`の`stored_events`(`meta_data` json NOT NULL)。アプリ側でmetaを積むのは`BackOfficeTaskAggregate`の補正用1箇所のみで、操作経路のmetaはどこにも無い。操作主体は`event_properties`(`actorUserId`等、約107イベントでばらばら)。全Commandは`CommandBus::dispatch`を通るがリクエスト文脈を持たない。Handlerは各Aggregateを直接使う。
- 認証: Web=`createToken('api')`(ability`*`)。連携=`RegisterIntegrationHandler`が`createToken(clientName, scopes)`(`*`ではない)で、`application_integrations.personal_access_token_id`と`client_type`(api_client/mcp_client/ai_application/external_application)で引ける。端末は`$request->user()`が`Device`。`operationRoute`はイベントにしか無く、MCP登録以外はnull。
- 打刻: Webボタン(`/attendance/clock-in`等)は`WebPunchDispatcher`で`source:'web'`固定。**MCPの打刻も同じAPIを連携トークンで呼ぶため`web`として記録され、Webと区別できない**。`POST /attendance-punches`の`source`は申告(なりすまし可)。端末は`device:<device_type>`。`attendance_punches.integration_id`列はあるが未使用、`AttendancePunchRecorded`に`integrationId`が無い(docs/16・17は載せると記載=文書と実装の不一致)。
- 監査ログ(`AuditLogController`)は`stored_events`のaggregate_type/event_type/user_id/期間で検索。`meta_data`は検索も表示もしない。JSON列へのLIKEが既存の流儀。

## 決定事項(論点ごと)
### 決定1: 入力元はサーバーが認証情報から決める(申告を信用しない)。`operation_route`は5値の表で1か所に定義
| 値 | 条件 | 付けるメタ |
|---|---|---|
| `web` | (a)ログイン済みで、トークンがability`*`(SPA)・セッション・テストの`actingAs()`。(b)**認証前のHTTP経路**(SSOコールバック・ローカルログイン・初回オンボーディング・`/integrations/mcp-link/exchange`。操作主体はイベント側の`event_properties`に残る)。(c)**管理画面から実行する運用コマンド**(補正・移行・リビルド) | なし |
| `integration` | ログイン済みで、トークンがability`*`でない(連携トークン)。`application_integrations`を`personal_access_token_id`で引き、あれば`integration_id`・`integration_client_type`を付ける。**引けない限定トークンも`integration`(client_typeなし)とし、`web`にフォールバックしない** | `integration_id`、`integration_client_type`(あれば) |
| `device` | `$request->user()`が`Device`(端末・IC・外部端末の打刻) | `device_id` |
| `system` | HTTPリクエストの外: CLI・キューのジョブ・schedule | なし |
| (メタなし=「不明」) | 過去イベント、および`stored_events`を直接書き換える経路(`RequestTypeEventMigrator`・`AttendanceBackOfficeTaskHistoryBackfiller`・`StoredEventCorrector`)。`system`扱いにしない | なし |
- 同期Reactorの連鎖は起点リクエストの文脈を引き継ぐ。**キュー・ジョブ内のCommandは`system`**(本番はDBキューのため。テストの`QUEUE_CONNECTION=sync`で引き継がれて本番と食い違わないよう、ジョブ経路のテストはキューを`fake`するか`database`で確認する)。
- 打刻APIの`source`のリクエスト入力は**常に無視**する(`required`を外し、受けても使わない。Webトークンでも`source`を偽装できないようにする)。frontendの`source:'web'`送信は廃止。OpenAPI・契約フィクスチャを更新。

### 決定2: 文脈は`OperationContext`(リクエスト単位)+`StoredEventRepository`のmeta合成の1か所
- `OperationContext`(`operation_route`・`integration_id`・`integration_client_type`・`device_id`)を、(1)API全体にかかるグローバルミドルウェア(認証前に`web`で初期化)と(2)認証後のミドルウェア(上表で精緻化)で設定し、**毎リクエスト上書き・`terminate`で必ずクリア**する(テストでHTTPの後に直接Commandをdispatchしたら`system`になることを確認)。解決ロジックは単体で呼べる純粋なクラスに分け、`TokenAccess::hasFullAccess`を再利用する。
- `config/event-sourcing.php`の`stored_event_repository`を`EloquentStoredEventRepository`の拡張に差し替え、**`persist`のオーバーライド1つ**(`persistMany`は内部で`persist`を呼ぶ)で、`$event->setMetaData($event->metaData() + $ctx)`してから`parent::persist()`する(既存キー・`history-normalization`・`created-at`を上書きしない。スナップショットは別リポジトリで対象外)。コンテキストが無いときは`operation_route=system`(定義は決定1の表の1か所のみ)。
- 業務状態はメタに依存させない(メタは監査用。打刻の`source`・`integration_id`はProjectorが使うため**イベントのプロパティ**に持たせる=決定3)。操作主体は従来どおり`event_properties`。

### 決定3: 打刻の`source`・`integration_id`と表示
- `source`の値は**`OperationContext`から決め、Handler(`RecordAttendancePunchHandler`)の直前の1か所**で組み立てる: `web`→`web`、`integration`→`integration:<client_type>`(client_typeなしは`integration`)、`device`→`device:<device_type>`(既存)。`WebPunchDispatcher`の固定`'web'`はやめる(MCP・連携トークン経由の`/attendance/clock-in`等も`integration:*`になる)。
- `AttendancePunchRecorded`と`AttendancePunchCorrected`に`integrationId`を**末尾・nullable・デフォルトnull**で追加(過去イベントの復元を壊さない)。訂正(`CorrectAttendancePunchHandler`)は元の打刻の`source`・`integrationId`を引き継ぐ(表示は「その打刻の入力元」)。Projectorで`attendance_punches.integration_id`へ反映。`ReadModelRebuilder`の再構築順でFK(`application_integrations`)違反が出ないか確認(連携行は物理削除しない)。docs/16・17の記述に合わせる。
- **表示ラベル表(打刻バッジと監査ログで共通)**: `web`=Web / `integration`+`mcp_client`・`ai_application`=AI連携 / `integration`+`api_client`・`external_application`=API連携 / `integration`+client_typeなし=連携 / `device:*`=端末(`device_type`の表示名を流用) / メタなし=不明。監査ログのラベルは`operation_route`+`integration_client_type`から導く(`ApplicationIntegrationRegistered.operationRoute`は別概念で使わない)。
- 画面表示は打刻のみ: `AttendanceDayPage`の`PunchLogRow`と`AttendanceReferencePage`の打刻行に`InputSourceBadge`。打刻以外の画面は変えない。

### 決定4: 監査ログに「操作経路」列と絞り込み
- `AuditLogController`の応答・CSVに`operation_route`・`integration_client_type`を追加(`meta_data`を取得)。絞り込み`operation_route`(web/integration/device/system)は**`where('meta_data->operation_route', $v)`のJSONパス**で実装する(LIKEは使わない。MySQL・SQLite両対応。MySQLのJSON正規化で`"key": "value"`となり文字列LIKEが一致しない恐れがあるため)。過去イベント・メタなしは列を「不明」と表示し、どの絞り込みにも該当しない。全件メモリ処理(`->get()`)は据え置き。

### 決定5: 原則11の改定(文言)
- `CLAUDE.md`原則11を次に置き換える: 「**AIは勤怠ルールを決定しない**: Claude等のAIアプリ・MCPサーバーは入力内容の読解・下書き・対話を担うが、労働時間計算・休日判定・休暇残高・締め判定・承認ルール・権限は必ず勤怠管理API側で行う。AI・外部アプリ経由の入力も、他の入力元と同じCommandで処理して即時に反映してよい(ユーザー確認を必須としない)。ただし**入力元(操作経路)を必ず記録し**、打刻は画面で、それ以外は監査ログで確認できるようにする(docs/03-architecture.md 3.5・3.7)。」
- `docs/03` 3.7の「AI推定値の確認要件」(L205-208)、`docs/25`(L192の未確認AI推定値の検証)、`docs/26`(L166-172・L233)、`mcp/README.md`・`mcp/CLAUDE.md`の確認前提の記述を合わせて改める。
- **「ユーザーの明示的な指示なしに月次申請しない」(docs/26 UC-R002手順3)は維持**する(AIが勝手に申請しない、という振る舞いの規定であり、推定値の確認とは別)。

### 決定6: MCPの確認ポリシー(**ユーザー決定済み 2026-12-20: A案**)
- `MCP_CONFIRM_SUBMIT`の既定を`direct`(提出時に未確認のAI推定値を理由に止めない)へ変更する。下書き→提出の2段階のツール構成・`draft_confirm`モード自体は残す(環境変数で戻せる)。提出は引き続き承認者の承認を要する。`ConfirmationPolicy`の既定値・`mcp/config/mcp.php`の既定・`.env.example`・関連テストの期待値(既定が`direct`になる)・docsを更新。**原則11の文言(決定5)もユーザー承認済み**。

## 仕様確定事項(実装用。決定6は回答後に確定)
1. backend: `OperationContext`・グローバル+認証後ミドルウェア・`StoredEventRepository`拡張(決定1・2)。
2. 打刻: `source`を無視してサーバー決定(`required`削除)、`WebPunchDispatcher`・`AttendancePunchController::store`・端末打刻の`source`決定を一本化、`AttendancePunchRecorded`・`AttendancePunchCorrected`に`integrationId`、Projector・docs/16・17(決定3)。frontendの`source`送信を廃止。
3. 監査ログAPI・CSV・`AuditLogPage`、共通`InputSourceBadge`+ラベル変換関数(決定3の表)。
4. docs・CLAUDE.md・mcp文書の改定(決定5)。決定6の結果に応じて`mcp/config/mcp.php`・`ConfirmationPolicy`・docsを更新。
5. テスト(PHPUnit): 経路ごと(web/連携/端末/system)の`meta_data`、認証前HTTP経路(ログイン・SSO・オンボーディング・mcp-link exchange)が`system`にならず`web`、引けない限定トークンが`integration`、Reactor連鎖の継承、キュー/ジョブは`system`、HTTP後の直接dispatchで文脈が残らない、Webトークンでも`source`申告が無視される、MCP経由の打刻が`integration:*`、過去イベントの再構築(`EventRestorabilityChecker`と`isOffline`欠落の確認を含む)、訂正が入力元を引き継ぐ、監査ログの絞り込み(JSONパス)。frontend: バッジ・ラベル変換、監査ログの列・フィルタ。画面はブラウザで確認し、モックとの差を実装結果に書く。

## 対象外(記録のみ)
- 管理者の代理打刻で`actorUserId`が対象社員になる件(代理操作の記録は別件)。
- 打刻以外の画面への入力元表示。個人トークンの方式変更。監査ログの全件メモリ処理の改善。過去データの入力元の推定。
- 新しい`operation_route`値の追加。管理者の代理打刻(入力元=`web`・操作者≠対象者。`actorUserId`が対象社員になる件)は別件。
- (`isOffline`の過去イベント欠落による再構築可否は対象外ではなく受け入れ条件に含める。決定3・テスト項)

## 受け入れ条件
- 連携トークンで`source: web`を送っても、記録される入力元は`integration:*`(なりすまし不可)。MCP経由の打刻はWeb打刻と区別できる。
- 認証済み・認証前のHTTP経路、端末、キュー/CLIを含む**`persist`を通る全イベント**の`meta_data`に操作経路が残り、監査ログで経路別に絞り込める(過去分と直接DB書き換え経路は「不明」)。
- 認証前HTTP経路が`system`にならない。引けない限定トークンは`integration`。HTTPの後に直接dispatchしても文脈が残らない。
- 打刻の表示に入力元が出る。打刻以外の画面は変わらない。
- 業務ルール・連鎖のテストで経路ごとの記録と上書きを網羅する。

## ドキュメントへの影響
CLAUDE.md原則11、docs/03(3.5・3.7)、docs/16(attendance_punches.source・integration_id)、docs/17(`AttendancePunchRecorded`、イベントmeta)、docs/25・26、docs/15(UC-M003監査ログ画面)、mcp/README.md・mcp/CLAUDE.md。

## 実装結果(2026-12-20)
- **決定**: ユーザー承認(A案=`MCP_CONFIRM_SUBMIT`既定`direct`、原則11の文言そのまま)。`CLAUDE.md`原則11を改定。
- **backend**: `OperationContext`(+Holder・Resolver)・グローバル/認証後ミドルウェア・`OperationContextStoredEventRepository`(`persist`でmeta合成)。打刻の`source`はサーバー決定(`PunchInputSource`: web / integration:<client_type> / device:<device_type> / system)、リクエストの`source`は無視。`AttendancePunchRecorded`・`Corrected`に`integrationId`(末尾nullable)、訂正は入力元を引き継ぐ。監査ログに`operation_route`・`integration_client_type`(一覧・CSV・JSONパス絞り込み)。全2807件成功。
- **mcp**: `MCP_CONFIRM_SUBMIT`既定`direct`。`validate_monthly_attendance`も未確認AI項目を理由に`needs_review`にしない(`draft_confirm`時は従来どおり)。`submit_monthly_attendance`の説明文を修正。138件成功。
- **frontend**: 打刻の入力元バッジ(`InputSourceBadge`・`lib/inputSource.ts`)、監査ログの「操作経路」列・絞り込み。2107件成功。スクリーンショットでモックと突合(差: 表ではなく行内バッジ、端末は既存の種別名「NFCリーダー」)。
- **実装時の判断**: 監査ログは`StoredEventResource`を変えず専用`AuditLogEventResource`を新設(共有する他の履歴APIが壊れたため)。system文脈の打刻は例外ではなく`source=system`。`OperationContextHolder`を追加。
- **未確認・別件**: (1)`AttendancePunchRecorded::$isOffline`は既定値が無く、キーの欠けた過去イベントは`EventRestorabilityChecker`で復元不可と検出される(本番データで欠けているかは未確認。要確認)。(2)MySQL実機での監査ログ絞り込みは未確認(生成SQLのみ確認)。(3)`validate_monthly_attendance`が、拒否行で付いた`needs_review`を`ready_to_submit`に上書きしうる(既存挙動。仕様確認が必要)。(4)frontendのe2eサポート(`frontend/e2e/support/api.ts`)は`source`を送るが無視される。(5)管理者の代理打刻で`actorUserId`が対象社員になる件。(6)Claude/ChatGPT/Muse実機確認は未実施。
