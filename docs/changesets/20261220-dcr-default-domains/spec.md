# DCRの許可redirectオリジンの既定値にメジャーなAIサービスを入れる

ステータス: 完了

## 変更要望
「メジャーなAIサービスのドメインをデフォルトで設定してもらえますか?」(2026-12-20)。DCRを有効にするとき、`MCP_REDIRECT_DOMAINS`を毎回指定しなくても、主要AIサービスのオリジンが許可されるようにする。

## 決定
- **既定の許可オリジン(`config/mcp.php`の定数)**: `https://claude.ai`、`https://claude.com`、`https://chatgpt.com`、`https://agent.meta.ai`(Muse。ユーザー提示のコールバックURI`https://agent.meta.ai/api/hatch/oauth/callback`)。Claude・ChatGPTの実コールバックURIはドキュメントの記載(docs/25)に基づく想定で**実機未確認**(確認結果は docs/25 の表に記録する)。これ以外(Gemini・Cursor・VS Code等)は実コールバックを確認してから追加する(追加は定数1か所+テスト)。
- **意味の区別**: 環境変数`MCP_REDIRECT_DOMAINS`が**未設定(unset)なら既定値**、設定されていれば**その値だけ**(空文字=許可なし)。`*`・非https(localhost除く)・パス付きは従来どおり禁止(設定時に検証。不正値は例外/起動時に拒否せず、既存のテストと同じ流儀で扱う)。
- **DCR自体の既定は無効のまま**(`MCP_DCR_ENABLED=false`)。許可オリジンの既定値は、DCRを有効にしたときだけ意味を持つ。
- `setup-mcp-env`: `dcr_enabled=true`のとき`redirect_domains`は**任意**(空なら`MCP_REDIRECT_DOMAINS`に触れず既定値を使う)。指定時は従来どおり検証して設定。`dcr_enabled=true`かつ`redirect_domains`空でも成功する。

## 仕様確定事項(実装用)
1. `mcp/config/mcp.php`: 既定オリジン定数配列を持ち、`MCP_REDIRECT_DOMAINS`が未設定(`env()`がnull)なら既定、設定済みならカンマ区切りをパース(空文字は空配列)。`*`を含まないことを保証する既存テスト(`ProtocolTest`・`DynamicClientRegistrationTest`)を更新: 既定が上記4オリジンであること、envで上書きすると既定は使われないこと、空文字で許可なし、`*`が含まれないこと。DCR有効時に既定オリジンのredirect URIが登録でき、それ以外(例 `https://evil.example`)は拒否されることのテスト。
2. `deploy/scripts/setup-mcp-env.sh`・`.github/workflows/setup-mcp-env.yml`: `dcr_enabled=true`で`redirect_domains`空を許可(キーに触れない)。シェルテスト更新(true+空=成功・キー無変更・シークレット不変)。`mcp.env.production.example`の`MCP_REDIRECT_DOMAINS=`は行をコメントアウトして「未設定=既定(Claude/ChatGPT/Muse)」と明記(空文字で書くと許可なしになるため)。
3. docs/25・27・28・mcp/README.md・mcp/CLAUDE.md・`mcp/.env.example`: 既定値の一覧、unsetと空文字の違い、追加手順、実機未確認の注記。frontend`aiConnectGuides.ts`の記述に影響があれば更新(無ければ変更しない)。

## 対象外
Gemini・Cursor・VS Code・Claude Code等のローカルredirect(`http://localhost`・カスタムスキーム)の許可。DCRの有効化そのもの(`20261220-enable-dcr`)。

## 実装結果(2026-12-20)
- `mcp/config/mcp.php`に既定4オリジン(claude.ai・claude.com・chatgpt.com・agent.meta.ai)。`MCP_REDIRECT_DOMAINS`未設定=既定、設定=その値、空文字=許可なし。`phpunit.xml`の固定の空値は削除。mcp 147件・シェルテスト72件成功、`config:cache`下でも既定が入ることを確認。
- 判断: 検証(`*`・非https・パス付き)は`setup-mcp-env`で行い、`config/mcp.php`は実行時に検証しない(従来どおり)。`https://claude.com`のコールバックURI(`/api/mcp/auth_callback`)は仮置きで実機未確認。
- 注意: `mcp/.env`に`MCP_REDIRECT_DOMAINS=`(空)の行があると既定が空になる。サーバー側に既存値があるとワークフローは触れない(既定へ戻すには行を外す)。`MCP_REDIRECT_DOMAINS=null`は未設定扱い。
