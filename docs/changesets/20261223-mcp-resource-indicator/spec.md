# MCPの認可・トークン発行で`resource`(RFC 8707)を検証する

- 日付: 2026-12-23
- ステータス: 実装中(ユーザー指示 2026-12-23「全て対応をお願いします」。`20261223-mcp-revocation-policy`の対象外Aの具体化)

## 1. 事実(調査担当による実コード確認)
- mcpは`resource`パラメータを一切処理しない(読取・保存・照合なし)。league/Passportも未知パラメータを無視する。
- JWTの`aud`はクライアントID。`auth:api`(Passport TokenGuard)は`aud`をクライアント存在の確認にしか使わない。
- PRMの`resource`は`url('/'.$path)`(例 `https://xsys.co.jp/flow-office/mcp`、末尾スラッシュなし)。Laravelは`/mcp`と`/mcp/`を同じルートに解決する。
- MCP仕様(2026-07-28版を調査担当がウェブで取得。原文の直接確認は未): クライアントは認可・トークンの両リクエストに`resource`を付けなければならず、サーバーは自分宛てに発行されたトークンだけを受け入れなければならない(MUST)。正規形は末尾スラッシュなし。
- このPassportは、このMCPサーバー専用の認可サーバーである(他のリソースサーバー向けのトークンは発行しない)。よって「受け入れるトークンは全て自分宛て」は構造上成り立つ。欠けているのは、**他のリソース向けの発行要求を拒否すること**と、仕様が求めるエラー応答である。

## 2. 決定
| # | 論点 | 決定 | 理由 |
|---|---|---|---|
| 1 | 方式 | トークンへ`resource`を保存・照合する方式は取らない(migration・Passport entity差し替えなし)。**認可リクエスト(`/oauth/authorize`)とトークンリクエスト(`/oauth/token`。authorization_code・refresh_token)で、`resource`が送られたとき、このMCPサーバーの正規リソースURIと一致しなければ拒否する** | 単一リソースの認可サーバーでは、発行を限定すれば受入れ側の宛先検証は構造上満たされる。既存トークンを壊さない最小実装 |
| 2 | 照合規則 | 正規リソースURI=PRMの`resource`値(`ProtectedResourceMetadataController`と同じ導出を共有メソッド化)。比較は、scheme・hostを小文字化、パスの末尾スラッシュを除去、クエリ・フラグメントがあれば不一致。`/flow-office/mcp`と`/flow-office/mcp/`は同一視する。`resource`が複数ある場合は全て一致が必要 | 仕様(末尾スラッシュなしが正規形、大文字小文字は受け入れる) |
| 3 | 拒否の形 | 不一致は`invalid_target`(RFC 8707)。トークンエンドポイントはHTTP 400 `{"error":"invalid_target","error_description":"..."}`。認可エンドポイントはredirect_uriが検証済みなら`error=invalid_target`をリダイレクトのクエリ(`state`保持)で返し、未検証なら画面にエラーを表示する(既存の認可エラーの流儀に合わせる。実装時に`AuthorizationController`を読んで合わせる) | RFC 8707 §2 |
| 4 | `resource`未送信 | 拒否しない(従来どおり発行)。監査・ログにも出さない | 実クライアントが送るかは未検証(docs/25の接続検証は全項目未検証)。互換を優先 |
| 5 | 接続検証への影響 | docs/25の接続検証表に「resourceを送るか」の列を追加し、実機検証で埋める(今は「未検証」)。Museの報告は`resource https://xsys.co.jp/flow-office/mcp`で、実送信かは未確認 | 事実の記録 |

## 3. 対象外
- トークンに`resource`を保存して要求時に照合する方式(複数リソースを持つ場合に必要。現状は不要)。
- DCRのクライアントIDメタデータ文書(CIMD)対応。

## 4. ドキュメントへの影響
- `docs/25-usecases-integrations-mcp.md`: 「resourceの扱い」を追記(決定1〜4、接続検証表の列)。`mcp/README.md`のOAuth節。

## 5. 受け入れ条件・テスト
- [ ] `/oauth/token`(authorization_code・refresh_token)で、正規URI(末尾スラッシュあり/なし、大文字のhost)は通り、別のURI・クエリ付き・複数のうち不一致があるものは`invalid_target`(400)になる。
- [ ] `/oauth/authorize`で同様。不一致は発行されない。
- [ ] `resource`なしは従来どおり通る(既存の`AuthorizationFlowTest`が通る)。
- [ ] PRMの`resource`値と照合の正規URIが同じ導出(共有メソッド)であることをテストで固定する。
- [ ] mcp全テスト。
