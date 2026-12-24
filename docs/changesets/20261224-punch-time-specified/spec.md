# 打刻の「時刻指定」の区別と、MCPでの打刻の時刻指定・訂正・削除

ステータス: ユーザー確認待ち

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
| 3 | 過去データ(原則2「仕様変更が過去データに及ぼす影響」) | 旧イベントには区別が記録されていない=**過去の事実が決められない**。旧行・旧イベントは`null`(未記録)のままにし、バッジを出さない。推測で`true/false`を埋めない(読み替えもしない)。リビルドでも同じ(`null`)。移行コマンドは作らない | 事実が不明なものを作らない |
| 4 | 入口ごとの値 | Webの打刻ボタン=`false`、Web `PunchAddForm`=`true`、訂正=`true`、MCP `clock_in/out/start_break/end_break`で`punched_at`省略=`false`(従来どおり`/attendance/*`)、指定=`true`(`POST /attendance-punches`)。端末・system=`false` | 入口で決まる |
| 5 | 画面 | 打刻ログの一覧(勤務日画面・履歴・管理者の打刻ログ)で、`is_time_specified=true`の行に「時刻指定」バッジ(`InputSourceBadge`の隣。訂正済み・削除済みと並べられる)。`false`・`null`は何も出さない。入力フォーム(`PunchAddForm`・訂正)の説明に「時刻を入力した打刻は『時刻指定』として記録されます」を出す。モックは`assets/punch-row.txt` | ユーザーの回答(バッジ) |
| 6 | Webの打刻ボタン | 変更しない(時刻指定の入口にしない) | 要望は『打刻入力』=ログの追加・訂正 |
| 7 | MCPの時刻指定 | 既存4ツールに任意の`punched_at`(ISO8601・オフセット付き。省略=今)と任意の`work_date`(省略=`punched_at`のローカル日付。夜勤で別日に属する場合に指定)を追加。指定時は`POST /attendance-punches`を呼ぶ(スコープ`attendance:self:clock`は既存)。未来時刻はbackendで拒否(422「未来の時刻は指定できません。」。現状は検証が無い=ルール追加。`is_time_specified=true`の入口のみ。端末の時刻ずれ・再送には影響しない) | 打刻漏れの後入力を可能にし、誤入力を防ぐ |
| 8 | MCPの訂正・削除 | 新ツール `correct_attendance_punch`(`punch_id`・`punch_type`・`punched_at`・`reason`)と `delete_attendance_punch`(`punch_id`・`reason`)。`PUT`/`DELETE /attendance-punches/{id}`を呼ぶ。新スコープ `attendance:self:punch_correct`(「自分の打刻を訂正・削除する」。4か所に登録)。月次提出済み以降の拒否はbackend(`AttendanceEditGuard`)。`delete`は`IsDestructive`。`punch_id`は`get_my_attendance_events`の応答のidを使う(応答にidが無ければ追加=実装時に確認) | 既存仕様UC-A013・A014 |
| 9 | 権限 | 訂正・削除は本人の打刻のみ(MCPは本人トークン)。backendの`permission:attendance.update,any`は管理者向けで、MCPから呼ぶ経路に`ability:attendance:self:punch_correct`と本人判定(他人の打刻はnot found)を足す。**限定トークンのデフォルト拒否(`EnsureFullAccessOrExplicitAbility`)に注意**: `ability:`が無いルートは403 | 調査 |
| 10 | 入力元の記録(原則11) | 訂正・削除のイベントに`integration_id`・`source`を記録(既存の`AttendancePunchCorrected`は引き継ぎ。削除に無ければ追加)。MCP監査ログに`correct_attendance_punch`等 | 原則11 |

## 対象外
Webの今日の打刻ボタンへの時刻入力、日次勤怠(`attendance_days`)の直接編集のMCP化(別の機能=`BulkUpdateAttendanceDays`が既にある)、過去の打刻の`is_time_specified`の補完。

## ドキュメントへの影響
docs/16(列)・17(イベント項目)・07(UC-A012〜A014に区別と入口別の値)・25(スコープ表・ツール一覧)・mcp/README。

## 受け入れ条件
- [ ] 各入口の`is_time_specified`が決定4のとおり記録され、旧イベントのリビルドで`null`になる。
- [ ] 画面で`true`の行にバッジが出て、`false`・`null`は出ない。実画面を撮影して`assets/punch-row.txt`と突合する。
- [ ] MCPで時刻指定・訂正・削除ができ、未来時刻・提出済み月・他人の打刻は拒否される。スコープ4か所の一致テスト・ToolRouteRequirements・LazyLoadingの上限テストが通る。
- [ ] 限定トークン(`attendance:self:punch_correct`のみ等)で403にならない。
