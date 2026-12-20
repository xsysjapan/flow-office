# 画面モック(テキスト)

## 日次勤怠の打刻行(入力元バッジ)
```
打刻                                             入力元
09:02  出勤   [Web]
12:00  休憩開始 [Web]
13:00  休憩終了 [Web]
18:05  退勤   [AI連携]      ← MCP・連携トークン経由
```
バッジは小さく(`Badge` variant=outline)。ラベル: Web / AI連携 / API連携 / 端末(ICカード等) / 不明な値は原文。

## 監査ログ(列・フィルタ追加)
```
絞り込み: [集約種別▼] [イベント種別▼] [ユーザーID] [期間]  [操作経路: すべて/Web/連携/端末/システム ▼]
| 日時 | 集約 | イベント | 操作経路 | 内容 |
| 12/20 10:00 | attendance_month | SubmitAttendanceMonth | 連携(MCP) | {...} |
| 6/1 09:00   | attendance_day   | ...                   | 不明      | {...} |   ← 過去イベント
```
CSV列: occurred_at / aggregate_type / aggregate_id / event_type / operation_route / integration_client_type / payload
