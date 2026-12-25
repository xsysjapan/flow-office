# 打刻の「時刻指定」の区別と、MCPでの打刻の時刻指定・訂正・削除

ステータス: 完了

受け入れ条件: [acceptance.md](./acceptance.md)

## 変更要望(原文)
「他にも打刻の修正もできるようにして欲しいです。時刻指定された打刻とされていない打刻は画面上で扱いを変えてください。WEBからの打刻入力も同様にしてください」
確認の回答(2026-12-24): 区別=「押した時刻か、指定した時刻か」/画面=「バッジで区別」/MCPの範囲=打刻の時刻指定・打刻の訂正と削除(+休暇申請=`20261224-mcp-leave-requests`、承認=`20261224-mcp-approvals`)。

## 現状(調査 2026-12-24)
- 打刻ボタン(Web `TodayAttendancePanel`、MCP `clock_in`等)は時刻を受け取らず、サーバー時刻で記録する(`AttendanceController`→`ClockInHandler`→`WebPunchDispatcher`→`RecordAttendancePunch`)。
- 時刻を指定して打刻を追加できるのは `POST /attendance-punches`(`AttendancePunchController::store`。`punched_at`・`work_date`必須)で、Webでは勤務日画面の`PunchAddForm`(編集モード)だけ。訂正は`PUT /attendance-punches/{id}`、削除は`DELETE`(UC-A013・A014)。
- 「時刻指定」を表す項目は無い(`is_offline`=端末の再送、`source`=入力元は別概念)。画面は`InputSourceBadge`と訂正済み・削除済みバッジのみ。
- MCPに打刻の時刻指定・訂正・削除は無い。

## 決定
| # | 論点 | 決定 | 理由 |
|---|---|---|---|
| 1 | 区別の定義 | `is_time_specified`(真偽値)。**指定あり**=利用者が時刻を入力して記録した打刻(`POST /attendance-punches`・訂正・MCPで時刻を指定した打刻)。**指定なし**=押した瞬間のサーバー時刻の打刻(`/attendance/clock-in`等・端末・システム)。`is_offline`・`source`とは独立 | ユーザーの回答 |
| 2 | 保存 | `attendance_punches.is_time_specified`(nullable boolean)と、`attendance_punch.recorded`/`corrected`イベントの`isTimeSpecified`(nullable)。訂正で作られる新しい行は常に`true`。サーバーが入口で決める(リクエストの申告値は受けない。`source`と同じ流儀) | 申告で偽装されない |
| 3 | 過去データ(原則2) | 旧コードの書き手で決められる分は**過去イベントを作り直す**(管理画面の運用コマンド。`data-correction`。試し実行・検証・リビルド): `attendance_punch.corrected`=`true`(訂正は利用者が時刻を入力した操作でしか作られない)、`recorded`のうち`source`が`device:*`・`system`・`integration*`(MCPの旧`clock_*`は時刻指定できない)=`false`。**`source=web`の`recorded`は、`punched_at`の秒以下(ミリ秒・マイクロ秒を含む。イベントのpayloadに残る値で判定)がすべて0なら`true`(日次画面は分単位で入力するため)、0でなければ`false`(打刻ボタンは押した瞬間の秒を持つ)とする**(ユーザー指示 2026-12-24「記録済みの打刻にバッジをつけて欲しい。秒以下が0で判定できる」。ミリ秒まで見るため誤判定はほぼ起きない(ユーザー確認済み)。イベントにミリ秒が残っていない旧データは秒までで判定し、試し実行で秒0の件数を確認する)。`source`が上記以外の旧い自由記述(`mobile`等)は推測せず`null`のまま。旧行は`attendance_punches`のリビルドで反映。**移行はリリース時に必ず実行する前提**(ユーザー指示 2026-12-24。docs/27 3.19の手順。実行前の旧行は`null`でバッジが出ない) | 決められる事実は過去へ反映する |
| 4 | 入口ごとの値 | Webの打刻ボタン=`false`、**Webの日次画面(`PunchAddForm`・訂正)からの入力=`true`**(ユーザー確認 2026-12-24「現行の日次画面からの入力は時刻指定での打刻とみなす」)、MCP `clock_*`で`punched_at`省略=`false`、指定=`true`(`POST /attendance-punches`)。端末・system=`false` | ユーザーの回答 |
| 5 | 画面 | 打刻ログの行(勤務日画面`AttendanceDayPage`・`AttendanceReferencePage`の2か所。管理者の打刻ログ専用画面は無い)で、`is_time_specified=true`の行に「時刻指定」バッジ(`InputSourceBadge`の隣、「訂正済み」「削除済み」と並べる)。`false`・`null`は出さない。**訂正後の行は常に`true`**なので全て「時刻指定」になる(訂正前の行は「訂正済み」)。`AttendancePunchResource`に`is_time_specified`を追加(OpenAPI・型・story・test)。入力フォームの説明に「時刻を入力した打刻は『時刻指定』として記録されます」。モックは`assets/punch-row.txt` | ユーザーの回答(バッジ) |
| 6 | Webの打刻ボタン | 変更しない(ユーザー確認済み: 日次画面の入力が時刻指定の入口) | ユーザーの回答 |
| 7 | MCPの時刻指定 | 既存4ツールに任意の`punched_at`(ISO8601・**オフセット必須**。利用者のオフセットは`get_my_profile`のタイムゾーンから。ツール説明に明記)と任意の`work_date`(省略=`punched_at`の日付)を追加。指定時は`POST /attendance-punches`を呼ぶ。**`/attendance-punches`は矛盾(二重出勤等)があっても記録成功し、日次勤怠への反映だけが条件付き**(`AttendanceDayPunchSyncer`。提出済み月は反映されない)なので、応答に「記録された/日次勤怠へ反映された・されていない」を返す(`AttendancePunchResource`に`is_reflected`を追加せず、MCPは`get_my_attendance_day`の再取得を案内する。実装時に最小の方法を確認)。**未来時刻も拒否しない**(ユーザー指示 2026-12-24「未来時刻でも良い。手動の記録か正しい記録かが分かれば足りる」。当初の「現在+5分超は422」は取り下げ、`PunchFutureTimeRule`と適用箇所・テストを削除する)。ツールの`requiredFeatures`は`clock_*`が`attendance.clock`、時刻指定時は`attendance.entry`も要る: 指定時に`attendance.entry`が無い会社では案内を返す(宣言は`attendance.clock`のまま) | 打刻漏れの後入力・誤入力防止 |
| 8 | MCPの訂正・削除 | 新ツール `correct_attendance_punch`(`punch_id`(UUID)・`punch_type`・`punched_at`・`reason`)と `delete_attendance_punch`(`punch_id`・`reason`)。`PUT`/`DELETE /attendance-punches/{id}`を呼ぶ。`punch_id`は`get_my_attendance_events`の応答の`id`で、**`status=active`のものだけ**が対象(ツール説明に明記。訂正済み・削除済みは422)。**`reason`は任意**(ユーザー指示 2026-12-24。backendの`PUT`/`DELETE`も`reason`を任意(nullable)にし、`attendance_punch.corrected`/`deleted`イベントの`reason`をnullableにする。Webの画面の入力欄は変更しない)。ツール説明に「`reason`は利用者が言った場合だけ、利用者の言葉で入れる。AIが推測・作文して入れてはならない。言われていなければ省略する」と書く。新スコープ`attendance:self:punch_correct`。`delete`は`IsDestructive`(直接公開)、`correct`は注釈なしで遅延ロード | 既存仕様UC-A013・A014・ツール上限 |
| 9 | 権限 | 本人は元から`PUT`/`DELETE`を呼べる(所有者判定は`abortUnlessOwnerOrAdmin`、他人は403)。足りないのは限定トークン用の`ability:attendance:self:punch_correct`だけ(デフォルト拒否=`EnsureFullAccessOrExplicitAbility`)。ルートに追加し、契約フィクスチャ`tool_route_requirements.json`を再生成 | レビューで訂正 |
| 10 | 入力元の記録(原則11) | **訂正後の新しい行の`source`・`integration_id`は、訂正した操作の入力元にする**(従来は元の行を引き継いでいた=`CorrectAttendancePunchHandler`のコメントを仕様変更。`is_time_specified=true`の行が`device:*`のままになる矛盾を避ける)。変更は過去データに影響しない(過去の訂正行は元のまま。事実の記録)。削除は行の`status`と`stored_events`のメタ(`operation_route`等。全イベントに自動付与)で足りる。MCP監査ログに実ツール名 | 原則11 |
| 11 | 訂正した操作者の記録 | 訂正後の新しい行の`actor_user_id`に、訂正した利用者(`correctedByUserId`)を記録する(ユーザー指示 2026-12-24「ないとは思うが監査の役に立つので記録に残す」)。過去の訂正行も、リビルドで`correctedByUserId`から`actor_user_id`が入る(イベントに事実がある)。運用コマンドの作り直し検証は、この列の変化を許容する | 監査 |

## 対象外
Webの今日の打刻ボタンへの時刻入力、日次勤怠(`attendance_days`)の直接編集のMCP化(別の機能=`BulkUpdateAttendanceDays`が既にある)、過去の打刻の`is_time_specified`の補完。

## ドキュメントへの影響
docs/16(列)・17(イベント項目)・07(UC-A012〜A014に区別と入口別の値)・25(スコープ表・ツール一覧)・mcp/README。

## 受け入れ条件
- [ ] 過去イベントの作り直し(運用コマンド): 試し実行で変化なし、本実行、2回目は対象なし、リビルドで同じ結果、`source=web`の`recorded`は`null`のまま。
- [ ] 各入口の`is_time_specified`が決定4のとおり記録され、旧イベントのリビルドで`null`になる。
- [ ] 画面で`true`の行にバッジが出て、`false`・`null`は出ない。実画面を撮影して`assets/punch-row.txt`と突合する。
- [ ] MCPで時刻指定・訂正・削除ができ、(訂正・削除の)提出済み月・他人の打刻は拒否される。提出済み月への時刻指定追加は記録されるが日次へ反映されない旨が応答で分かる。スコープの全登録箇所(mcp/config・IntegrationScopeType・McpLinkScopePolicyの4表・integrationScopes.ts(+test)・types.ts・McpScopeCatalogMatchesTest・McpLinkScopePolicyCoverageTest)・ToolScopeCoverageTest・ToolRouteRequirementsTest・LazyLoadingTestの定数・契約フィクスチャ再生成を更新し、全て通る。
- [ ] 限定トークン(`attendance:self:punch_correct`のみ等)で403にならない。
