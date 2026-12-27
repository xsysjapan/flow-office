# 受け入れ条件 — クライアントごとのリフレッシュトークンの扱い

| # | 条件 | 確認方法 | 結果 |
|---|---|---|---|
| 1 | 列 `refresh_token_policy` が追加され、既存の行は `rotate` | PHPUnit | 未確認 |
| 2 | `MCP_DCR_REFRESH_POLICY=reuse` のとき、DCR登録の公開クライアントは全て `reuse`(`dcr_register` の detail に `refresh_policy=reuse`)。既定(`rotate`・未設定)では `rotate` | PHPUnit | 未確認 |
| 3 | 既定が `rotate` で、許可リスト(`MCP_REUSABLE_REFRESH_REDIRECT_URIS`)に完全一致するDCR登録は `reuse`。一部だけ一致・ホストだけ一致・複数URIの一部だけ一致は `rotate` | PHPUnit | 未確認 |
| 4 | 管理画面・CLIで登録したクライアントは、設定に関係なく `rotate` | PHPUnit | 未確認 |
| 5 | 設定が既定(未設定・空)なら、誰も `reuse` にならない | PHPUnit | 未確認 |
| 6 | `reuse` の公開クライアントは、同じリフレッシュトークンで3回続けて更新でき、応答の `refresh_token` は同じ文字列・アクセストークンは毎回別・旧アクセストークンは期限まで有効・有効期限は不変 | PHPUnit | 未確認 |
| 7 | `reuse` のクライアントでは、再利用検知(系列の失効)が起きない | PHPUnit | 未確認 |
| 8 | `rotate` の公開クライアントの入れ替え・再利用検知は変わらない | 既存テスト | 未確認 |
| 9 | 連携の失効・バックエンド確認の失敗・スコープ拡張・期限切れの拒否は `reuse` でも変わらない | PHPUnit | 未確認 |
| 10 | `mcp:apply-refresh-policy` は、既定で対象を一覧表示するだけ(変更しない)。`--apply` で現在の設定に従って既存DCRクライアントを揃える。冪等。`--reset` で全DCRクライアントが `rotate` に戻る。`mcp:set-refresh-policy` で1件を変更できる(試し実行あり) | PHPUnit | 未確認 |
| 11 | `oauth_refresh_attempts` に `reuse` の更新が `presented_state=active`・`new_token_ref=null` で記録される | PHPUnit | 未確認 |
| 12 | 内部API・管理画面の一覧に `reuse` が「入れ替えなし」と併記される(1280px) | PHPUnit・実画面 | 未確認 |
| 13 | 実機(curl): DCR登録→認可→同じリフレッシュトークンで3回更新が成功。許可リスト外のクライアントは従来どおり入れ替わる | 実機 | 未確認 |
| 14 | mcp・backend・frontend の全件が通る | 全件 | 未確認 |
