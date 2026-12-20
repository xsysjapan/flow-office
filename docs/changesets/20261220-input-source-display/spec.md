# 入力元(操作経路)の記録・表示と、AI判断の即時反映(原則11の改定)

ステータス: レビュー中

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
### 決定1: 入力元はサーバーが認証情報から決める(申告を信用しない)
- 入力元(`operation_route`)の値は4種: `web`(SPAのログイントークン=ability`*`)、`integration`(連携トークン。`application_integrations`を`personal_access_token_id`で引き、`client_type`も記録)、`device`(`Device`による端末打刻)、`system`(認証済みリクエストが無い経路=Reactor・バッチ・運用コマンド。リクエスト内のCommandから連鎖するReactorは**起点リクエストの文脈を引き継ぐ**)。値の追加は別途変更セットで決める。
- 連携トークンで`/attendance-punches`に`source`を送っても**無視**し、サーバー決定の値で記録する(Web・端末の既存の値は維持)。

### 決定2: 文脈の持たせ方は「リクエスト単位の`OperationContext`+`StoredEventRepository`のmeta合成」の1か所
- リクエストごとに`OperationContext`(`operation_route`・`integration_id`・`integration_client_type`・`device_id`)を認証後のミドルウェアで解決して保持する(`app()->scoped`)。
- `stored_event_repository`(config)を`EloquentStoredEventRepository`の拡張に差し替え、**全イベントの保存時に**`OperationContext`を`meta_data`へ合成する(キー: `operation_route`・`integration_id`・`integration_client_type`・`device_id`。値が無いキーは書かない)。Command・Handlerには何も足さない(原則9・17の違反にならず、打刻以外のイベントも一括で対象になる)。コンテキストが無い(CLI・キュー等)ときは`operation_route=system`。
- 操作主体は従来どおり`event_properties`(変更しない)。管理者の代理打刻で`actorUserId`が対象社員になる件は本件の対象外(別件として記録)。

### 決定3: 打刻の`source`と表示
- `attendance_punches.source`の値(Webボタン経路含む全入口、サーバー決定): `web`、`integration:<client_type>`(例`integration:mcp_client`)、`device:<device_type>`(既存)。MCP・連携トークン経由の`/attendance/clock-in`等も`WebPunchDispatcher`が`OperationContext`から決める(**固定`web`をやめる**)。
- `attendance_punches.integration_id`を埋める: `AttendancePunchRecorded`に`integrationId`(nullable、過去イベントはnull)を追加しProjectorで反映(docs/16・17の記述に合わせる)。
- **画面表示は打刻のみ**: 日次勤怠(`AttendanceDayPage`の`PunchLogRow`)と`AttendanceReferencePage`の打刻行に入力元バッジ。ラベル: `web`=Web、`integration:mcp_client`・`integration:ai_application`=AI連携、`integration:api_client`・`integration:external_application`=API連携、`device:*`=端末(`device:nfc_reader`=ICカード等の既存ラベルは`device_type`の表示名を流用)、不明な値は原文。打刻以外の画面は変えない。

### 決定4: 監査ログに「操作経路」列と絞り込み
- `AuditLogController`の応答・CSVに`operation_route`・`integration_client_type`を追加し、絞り込み`operation_route`(web/integration/device/system)を追加(`meta_data`のLIKE。既存の流儀)。`AuditLogPage`に列とフィルタ。**過去イベント(metaなし)は列を「不明」と表示**し、どの絞り込みにも該当しない(過去分のWeb/MCP区別は不可能なため推定しない)。
- 全件メモリ処理(`->get()`)は既存の制約として据え置く(記録のみ)。

### 決定5: 原則11の改定(文言)
- `CLAUDE.md`原則11を次に置き換える: 「**AIは勤怠ルールを決定しない**: Claude等のAIアプリ・MCPサーバーは入力内容の読解・下書き・対話を担うが、労働時間計算・休日判定・休暇残高・締め判定・承認ルール・権限は必ず勤怠管理API側で行う。AI・外部アプリ経由の入力も、他の入力元と同じCommandで処理して即時に反映してよい(ユーザー確認を必須としない)。ただし**入力元(操作経路)を必ず記録し**、打刻は画面で、それ以外は監査ログで確認できるようにする(docs/03-architecture.md 3.5・3.7)。」
- `docs/03` 3.7の「AI推定値の確認要件」(L205-208)、`docs/25`(L192の未確認AI推定値の検証)、`docs/26`(L166-172・L233)、`mcp/README.md`・`mcp/CLAUDE.md`の確認前提の記述を合わせて改める。
- **「ユーザーの明示的な指示なしに月次申請しない」(docs/26 UC-R002手順3)は維持**する(AIが勝手に申請しない、という振る舞いの規定であり、推定値の確認とは別)。

### 決定6: MCPの確認ポリシー(**ユーザーに要確認の唯一の論点**)
- 推奨: `MCP_CONFIRM_SUBMIT`の既定を`direct`(提出時に未確認のAI推定値を理由に止めない)へ変更する。ユーザーの「AIに確定を任せてよい・即座に反映してよい」に沿う。下書き→提出の2段階のツール構成・`draft_confirm`モード自体は残す(必要な環境で戻せる)。提出は引き続き承認者の承認を要する。
- 代案: 既定は`draft_confirm`のまま改定を文書のみに留める(変更が最小。AIは従来どおりユーザー確認を待つ)。

## 仕様確定事項(実装用。決定6は回答後に確定)
1. backend`OperationContext`(`app/Support/`相当)+認証後ミドルウェア+`scoped`登録。解決ロジックは単体で呼べる純粋なクラスに分け、`TokenAccess::hasFullAccess`(`20261220-token-access-dedup`で新設)を再利用する。連携の特定は`application_integrations.personal_access_token_id`。
2. `EloquentStoredEventRepository`拡張(`config/event-sourcing.php`の`stored_event_repository`)で、`persist`・`persistMany`・スナップショット以外の保存で`OperationContext`をmetaへ合成。既存の`meta_data`キー(`history-normalization`・Spatieの`created-at`等)は上書きしない。
3. 打刻: `WebPunchDispatcher`・`AttendancePunchController::store`・端末打刻の`source`決定を`OperationContext`ベースに。`AttendancePunchRecorded.integrationId`追加(デフォルトnull)とProjector・docs/16・17。
4. 監査ログAPI・CSV・`AuditLogPage`に操作経路の列・フィルタ。打刻表示のバッジ(共通の`InputSourceBadge`コンポーネント+ラベル変換関数)を日次勤怠・参照画面に。
5. docs・CLAUDE.md・mcp文書の改定(決定5)。決定6の結果に応じて`mcp/config/mcp.php`・`ConfirmationPolicy`・docsを更新。
6. テスト(PHPUnit): 経路ごと(web/連携/端末/system)にイベントの`meta_data`が付くこと、Reactor連鎖で起点の経路を引き継ぐこと、連携トークンの`source`申告が無視されること、MCP経由の打刻が`integration:*`で記録されること、過去イベント(metaなし)の再構築・監査ログ表示が壊れないこと、監査ログの絞り込み。frontend: バッジとラベル変換、監査ログの列・フィルタ。画面はブラウザで確認し、モックとの差を実装結果に書く(モック: `assets/`に追加する)。

## 対象外(記録のみ)
- 管理者の代理打刻で`actorUserId`が対象社員になる件(代理操作の記録は別件)。
- 打刻以外の画面への入力元表示。個人トークンの方式変更。監査ログの全件メモリ処理の改善。過去データの入力元の推定。
- 新しい`operation_route`値の追加。`AttendancePunchRecorded::$isOffline`が過去イベントで欠落する場合の再構築可否は、実装時にテストで確認し、問題があれば別件。

## 受け入れ条件
- 連携トークンで`source: web`を送っても、記録される入力元は`integration:*`(なりすまし不可)。MCP経由の打刻はWeb打刻と区別できる。
- すべてのCommandのイベントの`meta_data`に操作経路が残り、監査ログで経路別に絞り込める(過去分は「不明」)。
- 打刻の表示に入力元が出る。打刻以外の画面は変わらない。
- 業務ルール・連鎖のテストで経路ごとの記録と上書きを網羅する。

## ドキュメントへの影響
CLAUDE.md原則11、docs/03(3.5・3.7)、docs/16(attendance_punches.source・integration_id)、docs/17(`AttendancePunchRecorded`、イベントmeta)、docs/25・26、docs/15(UC-M003監査ログ画面)、mcp/README.md・mcp/CLAUDE.md。
