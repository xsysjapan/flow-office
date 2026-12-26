# 受け入れ条件 — リフレッシュ要求の詳細な記録

| # | 条件 | 確認方法 | 結果 |
|---|---|---|---|
| 1 | 成功したリフレッシュで1行が記録され、`duration_ms`・`received_at`・`finished_at`・`token_ref`・`new_token_ref`・`generation`・`user_agent`・`remote_ip` が入る | PHPUnit | 未確認 |
| 2 | 失敗(期限切れ・失効・別クライアント・形式不正・バックエンド確認の失敗)でも1行が記録され、`reason` が監査と一致する | PHPUnit | 未確認 |
| 3 | 再利用検知で `outcome=revoked`・`presented_state=rotated`・`seconds_since_used` が入る | PHPUnit | 未確認 |
| 4 | 同じトークンの2回目の要求の `token_ref` が、1回目と一致する | PHPUnit | 未確認 |
| 5 | バックエンド確認の所要が `backend_check_ms` に入る(確認しない場合はnull) | PHPUnit | 未確認 |
| 6 | トークン・`client_secret`・本文が、どの列にも入らない | PHPUnit(全列を走査) | 未確認 |
| 7 | 記録の失敗(テーブルなし等)でも、応答のステータス・本文が変わらない | PHPUnit | 未確認 |
| 8 | 既存のリフレッシュ・再利用検知・監査のテストが変わらず通る | mcp 全件 | 未確認 |
| 9 | 30日より古い行が、削除コマンドで消え、新しい行は残る | PHPUnit | 未確認 |
| 10 | 実機(curl)で、更新→直後の再送の2行が、運用手順書のSQLで時間差つきで並ぶ | 実機 | 未確認 |
| 11 | 並行する要求で `inflight_same_token` が1以上になる(取れる環境のみ) | 実機 | 未確認 |
