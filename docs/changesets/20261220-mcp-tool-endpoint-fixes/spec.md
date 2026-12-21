# MCPツール3本の呼び先の不具合修正(存在しないAPI・ability欠落による連携の失効)

- 日付: 2026-12-20
- ステータス: 完了

## 原因(調査済み・実測)
前変更(許可範囲の変更)の `ToolScopeCoverageTest` の監査で発見。
1. `delete_attendance_day_draft` → `DELETE /attendance/days/{id}` に `ability:` が無く `permission:attendance.update,any` のみ(backend/routes/api.php)。限定トークンは `EnsureFullAccessOrExplicitAbility` で**403**になり、mcpは403で**連携ごと失効**させる(`TokenRevoker`)。このツールを1回使うと連携が切れる。
2. `get_my_calendar` → `GET /work-calendars`、3. `get_my_work_schedule` → `GET /employee-shift-assignments`。どちらもbackendにルートが無い(404)。mcpのテストはHttp::fakeで検知できなかった。正しい経路は `GET /employee-calendar-entries`(`ability:schedule:self:read`・`user_id`・`from`・`to` 必須。本人の勤務予定=日別の勤務区分・休日区分を返す)。
- (前変更の調査で「削除APIで限定トークンがabilityを超えて削除できる恐れ」と報告したが誤り。実際は403で拒否される=安全側。ただしmcpのツールが使えず失効する別の不具合になる。)

## 決定
- backend: `DELETE /attendance/days/{attendanceDay}` に `ability:attendance:self:update` を付ける(permissionは現状維持。controllerの`abortUnlessOwnerOrAdmin`で本人以外は403)。限定トークンは本人の日次しか消せない(`abortUnlessOwnerOrAdmin`は「全権トークン+administration」でないと他人不可)。
- mcp `get_my_work_schedule`: 呼び先を `GET /employee-calendar-entries`(`user_id`=自分、`from`、`to`)に直す。`requiredScopes`は`schedule:self:read`のまま。
- mcp `get_my_calendar`: 会社カレンダー(限定トークンでは読めない)をやめ、**自分の勤務カレンダー**として `GET /employee-calendar-entries` を年(`year`、既定は今年)の1/1〜12/31で取得する。ツール説明を「対象年の自分の勤務カレンダー(所定休日・法定休日等)を取得する」に変え、`year`(任意・4桁)を追加。`requiredScopes`は`schedule:self:read`。
- mcpの契約テスト: `employee-calendar-entries` を実backendの応答で記録する契約テスト(`tests/Contracts/mcp`・`ContractRecorder`)を追加し、mcpの2ツールのテストはその形のfakeを使う(存在しないパスを返すfakeを許さない)。`ToolScopeCoverageTest`の表(`null`は不整合の注記)を更新し、`null`のabilityを持つ呼び出しが無いことを確かめるアサーションを足す(今後、abilityの無い・存在しないAPIを呼ぶツールが入らないようにする)。

- mcp `delete_attendance_day_draft`: `attendance_day_id` がschema・検証とも`integer`だが、`attendance_days.id`はUUID(実測: migration a4_create_attendance_days_table)で実IDを渡せない。`string`+`uuid`検証に直す(不正な値はbackendを呼ばず検証エラー)。
- 空白の`year`(get_my_calendar): Laravelのトリムでnullになり既定(今年)として扱う(仕様どおり)。

## テスト
- backend: 限定トークン(`attendance:self:update`+`profile:self:read`)で本人の日次を `DELETE` できる・他人の日次は403・abilityが無い限定トークンは403。
- mcp: 2ツールが`/employee-calendar-entries`を正しいクエリで呼ぶ(Http::fakeで呼び出し先を検証)、契約フィクスチャとfakeの形が一致、`year`の検証。`ToolScopeCoverageTest`の新アサーション。

## 対象外
- 会社カレンダー全体の参照ツール、デフォルトの休日表示。

## ドキュメントへの影響
- docs/25(ツール表の呼び先・`get_my_calendar`の説明)、mcp/README.md。
