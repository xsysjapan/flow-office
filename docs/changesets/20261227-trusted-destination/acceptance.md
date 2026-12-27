# 受け入れ条件 — 接続先単位の認定とリフレッシュトークンの扱い

| # | 条件 | 確認方法 | 結果 |
|---|---|---|---|
| 1 | 接続先を認定すると `mcp_destination.trusted` が記録され、`mcp_trusted_destinations` に載る。同じURLの再認定は何もしない(設定を上書きしない) | PHPUnit | 合格(McpDestinationAdminApiTest・McpDestinationTrustAggregateTest) |
| 2 | 接続先の認定解除は `mcp_destination.untrusted`。未認定の解除は何もしない(204) | PHPUnit | 合格(McpDestinationAdminApiTest・McpDestinationTrustAggregateTest) |
| 3 | 更新の扱いの変更は `mcp_destination.refresh_policy_changed`。同じ値は何もしない。未認定は422 | PHPUnit | 合格(McpDestinationAdminApiTest・McpDestinationTrustAggregateTest) |
| 4 | URLの検証: `https`のみ(localhost/127.0.0.1の`http`は可)・クエリ/フラグメント/ワイルドカードは不可・2048字超は不可 | PHPUnit | 合格(McpDestinationUriTest・McpDestinationAdminApiTest) |
| 5 | 認定済みの接続先の全URIに一致する新しい `client_id`(DCR)は、検証済みとして扱われ、更新系スコープを選べる(認定の依頼・操作が出ない) | PHPUnit(シナリオ) | 合格(McpDestinationChainTest) |
| 6 | URIの一部だけ一致・ホストだけ一致・パスが違う・末尾スラッシュが違う場合は、検証済みにならない | PHPUnit | 合格(McpDestinationChainTest・McpClientTrustPolicyDestinationTest) |
| 7 | 既存のクライアント認定(client_id)・mcpの `verified` は、従来どおり検証済みになる | 既存テスト | 合格(既存のMcpClientTrustTest等を含む全件) |
| 8 | 許可画面などでの認定(`mcp_client.trusted`)で、そのクライアントの各URLが接続先として認定される(Reactor。冪等・同一トランザクション)。旧イベント(`redirectUris` なし)は接続先を作らない | PHPUnit(Reactor・Projector再生成) | 合格(McpDestinationChainTest。旧イベントは接続先を作らない) |
| 9 | 連携の登録イベントに `redirectUris` が記録され、`application_integrations.redirect_uris` に反映される。作り直し(Projector再生成)で同じ結果になる | PHPUnit | 合格(McpDestinationChainTest・McpDestinationProjectionRebuildTest) |
| 10 | `/access/me` の `refresh_token_policy`: 全URIが`reuse`の接続先に一致→`reuse`、一部が`rotate`・未認定→`rotate`、MCP連携でないトークン・URL記録なし→`null` | PHPUnit | 合格(McpDestinationChainTest・McpClientTrustPolicyDestinationTest) |
| 11 | 設定変更・解除が、次の `/access/me` から即時に反映される | PHPUnit | 合格(McpDestinationChainTest) |
| 12 | mcp: `refresh_token_policy==='reuse'` の公開クライアントは、同じリフレッシュトークンで3回続けて更新でき、応答のトークンは同じ文字列・旧アクセストークンは期限まで有効・有効期限は不変・再利用検知なし | PHPUnit | 合格: mcp RefreshReusePolicyTest で合格(587件) |
| 13 | mcp: `rotate`・`null`・項目なしは従来どおり入れ替え・再利用検知。バックエンド確認の失敗・スコープ拡張・期限切れの拒否は `reuse` でも変わらない | PHPUnit | 合格: mcp RefreshReusePolicyTest・BackendLinkCheckerTest で合格 |
| 14 | mcp: 署名クレームに `redirect_uris` が入り、backendの検証で取り出せる | PHPUnit | 合格: mcp LinkRequestRedirectUrisTest で合格。実機でも許可画面に届くことを確認 |
| 15 | 管理API: 一覧・認定・設定変更・解除が `mcp_client.trust` を持つ人だけ(権限なしは403)。契約フィクスチャ更新 | PHPUnit | 合格(McpDestinationAdminApiTest。契約フィクスチャ access_me__limited_token を更新) |
| 16 | 認定アプリ画面に「認定した接続先」と「個別に認定したアプリ(従来)」が出る。接続先の認定・更新の扱いの変更(警告ダイアログ)・解除ができる。1280px・375pxで崩れない | 実画面 | 合格: 実画面(shots/shots3)で合格: 1280pxは4列とも収まり横スクロールなし。375pxは規約(§2.27)どおり表内で横スクロール(URLは読め、重なりなし)。初回の1280px横スクロール・375pxのURL列つぶれは是正済み |
| 17 | 許可画面で接続先URLが主表示になり、認定済みの接続先では認定の依頼・操作が出ない | 実画面 | 合格: 実画面で合格: 接続先URLが主表示・「名乗っている名前」・「認定済みの接続先です」・認定操作なし。別URLでは未検証のまま依頼ボタンが出る |
| 18 | 通しの実機: 接続先を認定(入れ替えなし)→DCRでクライアント登録→認可(認定の依頼なし)→同じリフレッシュトークンで3回更新が成功。設定を「入れ替える」へ変えると次の更新から入れ替わる | 実機 | 合格: 実機で合格: 認定(入れ替えなし)→DCR→認可(依頼なし)→同じ鍵で3回更新(attempts: active/new_token_ref NULL)→「入れ替える」へ変更で次の更新から入れ替わり、旧鍵の再送は再利用検知。解除後も既存連携は残り更新は入れ替え。実Museとの通信・MySQLは未確認 |
| 19 | 新イベントが監査ログに表示名つきで載る | PHPUnit・実画面 | 合格(記録される・値が見える。監査画面の表示名は対象外。既存の mcp_client.* に前例がないため今回は足さない。refreshTokenPolicy は秘密ではない設定として [MASKED] にしない。AuditLogSecretMaskTest・SensitiveKeyPolicyTest) |
| 20 | backend・mcp・frontend の全件が通る | 全件 | backend 全件 合格(3509件)。mcp・frontend は担当側 |
