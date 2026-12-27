# 受け入れ条件 — クライアントの認証方式

| # | 条件 | 確認方法 | 結果 |
|---|---|---|---|
| 1 | マイグレーションで、`secret` が空の行は `none`、ありの行は `client_secret_basic` になる | PHPUnit | 合格 |
| 2 | 管理画面・CLIの公開登録は `none`、機密登録は `client_secret_basic` で保存される | PHPUnit | 合格 |
| 3 | DCRで登録したクライアントは `none`。応答の `token_endpoint_auth_method` も `none` | PHPUnit | 合格 |
| 4 | DCRが `client_secret_basic`・`client_secret_post`・`private_key_jwt` を要求しても、拒否せず登録され、応答は `none` | PHPUnit | 合格 |
| 5 | DCRが `grant_types` に未対応の値を含めても登録され、応答は `authorization_code`・`refresh_token` | PHPUnit | 合格 |
| 6 | DCRの成功・拒否で `dcr_register` に、要求と応答の認証方式・グラントが記録され、シークレットは入らない | PHPUnit | 合格 |
| 7 | `none` のクライアントが `client_secret`/Basic を付けると `invalid_client` | PHPUnit | 合格 |
| 8 | 機密クライアントは、Basic・POSTのどちらでも認証でき、誤りは `invalid_client`、無しは `invalid_request`(現状どおり) | PHPUnit | 合格 |
| 9 | メタデータの `token_endpoint_auth_methods_supported` に3方式が載る | PHPUnit | 合格 |
| 10 | 内部APIの一覧に `token_endpoint_auth_method` が載り、管理画面の一覧に「公開(認証なし)」「機密(Basic)」と出る | PHPUnit・実画面(1280px) | 合格 |
| 11 | 既存のDCR・認可・リフレッシュ・管理画面のテストが通る(例外: `RefreshAttemptLogTest` の秘密の走査は、公開クライアントへのシークレット付与が拒否に変わったため、機密クライアントで検証) | mcp・backend・frontend 全件 | 合格 |
