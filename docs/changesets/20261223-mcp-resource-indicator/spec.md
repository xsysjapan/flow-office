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

## 2.1 独立設計レビューの反映(§2を次のとおり修正・追加。矛盾する場合はこの節が優先)
| # | 修正 | 内容 |
|---|---|---|
| 1' | 複数・配列の検出(決定2) | PHPの`parse_str`は同名キーを後勝ちにするため、`resource`は**生のクエリ文字列(`QUERY_STRING`)/フォーム本文(`getContent()`)から同名キーを全て列挙**して検査する。`resource[]`など配列形式・空文字・非文字列は`invalid_target`(500にしない)。空文字は拒否 |
| 2' | 正規化(決定2) | 追加: 既定ポート(https:443・http:80)の明示は除去、パーセントエンコードの16進は大文字に正規化、空パスは不一致。末尾スラッシュ除去・scheme/host小文字化は従来どおり |
| 3' | **段階導入(最重要)** | 設定`MCP_RESOURCE_ENFORCEMENT=off\|log\|enforce`(`mcp.resource_enforcement`)を設け、**既定は`log`**。`log`は拒否せず、受信した`resource`の値(制御文字除去・255文字まで)と一致・不一致を`mcp_audit_logs`に記録する(`tool_name='oauth/resource'`、`result='match'\|'mismatch'`、新規列`detail`(string 255 null、受信値)を追加する新規migration。`client_id`・`request_id`付き。未送信は記録しない)。`enforce`は認可と`authorization_code`の発行で拒否する。**`refresh_token`のトークンリクエストは`enforce`でも拒否しない**(`log`と同様に記録のみ。既発行トークンの更新で開通済みの接続を壊さないため)。`off`は何もしない。実機(Claude・ChatGPT・Muse)の実値を`log`で確認してから`enforce`にする(別の運用判断。runbookに手順)。決定4の「ログにも出さない」は、送信された値については撤回(未送信のみ出さない) |
| 4' | 拒否の置き場所(決定3) | 認可: `S256OnlyAuthCodeGrant::validateAuthorizationRequest`の`parent::`の後(client_id・redirect_uri検証済み。ゲスト判定・backend承認ページへのリダイレクトより前)。`new OAuthServerException($msg, code, 'invalid_target', 400, $hint, $redirectUri)`を直接作り、redirect_uriが指定されていれば`S256OnlyAuthCodeGrant::withRedirect`を共通化して`state`付きでリダイレクト、無ければJSON 400(`generateHttpResponse`の既存の挙動。「画面表示」ではない)。トークン: `/oauth/token`はvendorの`AccessTokenController`を直接ルート指定しているため、grantに入る前に検査する自前コントローラまたはルートミドルウェアを置く(`BackendCheckedRefreshTokenGrant`より前。認可コードの消費前。不正な`resource`で副作用を出さない) |
| 5' | 正規リソースURI(決定2) | `resourceUri()`を共有メソッド化し`url('/'.trim(config('mcp.path','/'),'/'))`とする(PRMと照合の双方が使う)。`MCP_PATH='/'`と`'/mcp'`の両方でPRMのresource値と一致するテストで固定 |

追加の受け入れ条件: 複数(正規+不正)・配列形式・空文字・`:443`・大文字host・パーセントエンコード・末尾スラッシュ。拒否が承認ページ(backend)より前であること(`Http::fake`でbackend未呼出・nonce未開始)、`state`保持。`refresh_token`で副作用(`BackendLinkChecker`呼出)が出ないこと。`log`モードで拒否せず`mcp_audit_logs`に`oauth/resource`行が残ること。`enforce`のrefreshは拒否しない。docs/25の接続検証表に「送ったresourceの実値」を追記。
決定8(対象外)に追記: リフレッシュトークンの自然失効や`PruneClients`・`cascadeOnDelete`で行が消えた場合の扱いは別件。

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
