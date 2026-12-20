# DCR(動的クライアント登録)を有効にして、クライアントIDなしでAIアプリを接続できるようにする

ステータス: 完了

## 変更要望・背景
実機でMuse(想定)を接続したところ「クライアントIDを求められる」。mcpはDCR(RFC 7591)を既定で無効(`MCP_DCR_ENABLED=false`)にしており、事前登録したクライアントIDが無いと接続できない。ユーザー決定(2026-12-20): **B案=DCRを有効にする**(社員が各自つなげる手軽さを優先)。実装(`mcp/routes/api.php`のDCR登録ルート・`redirect_domains`による許可制・スロットル・未使用クライアントの削除、`DynamicClientRegistrationTest`)は既にあり、必要なのは**運用設定の有効化・手順・画面案内の更新**。

## 決定
- DCRは`MCP_DCR_ENABLED=true`で有効化し、`MCP_REDIRECT_DOMAINS`に**許可するredirect URIのオリジンを明示**する(カンマ区切り・前方一致。`*`・`http://`(localhost除く)・空は不可。例: `https://claude.ai,https://chatgpt.com,https://agent.meta.ai`)。DCRで登録されたクライアントは未検証として扱い、同意画面は毎回表示する(既存。docs/25)。事前登録クライアントも引き続き使える(併用)。
- 本番への反映は運用(`setup-mcp-env`ワークフロー)で行う。**MuseのコールバックURI(redirect URI)は`https://agent.meta.ai/api/hatch/oauth/callback`**(ユーザーがMuse側の案内から確認した値。2026-12-20)。許可オリジンは`https://agent.meta.ai`。`MCP_REDIRECT_DOMAINS`の値は運用の入力(`setup-mcp-env`)で渡す(スクリプトには決め打ちしない)。Claude(`https://claude.ai`)・ChatGPTのオリジンも併記する場合は実機のコールバックURIで確認する。

## 仕様確定事項(実装用)
1. `deploy/scripts/setup-mcp-env.sh`と`.github/workflows/setup-mcp-env.yml`に入力を追加: `dcr_enabled`(選択: `unchanged`(既定・両キーに触れない)/`true`/`false`(MCP_DCR_ENABLED=falseのみ設定))、`redirect_domains`(カンマ区切り文字列)。`dcr_enabled=true`のとき`redirect_domains`は必須で、各要素が`https://<host>`形式(パス・ワイルドカード`*`・`http://`・空要素は不可。末尾`/`は除去)であることを検証し、違反ならexit 1。`shared/mcp/.env`の`MCP_DCR_ENABLED`・`MCP_REDIRECT_DOMAINS`を既存の流儀(upsert・バックアップ・`overwrite`入力・値が違えば明示がない限りexit 1)で設定。`dcr_enabled=false`の場合は両キーに触れない。既存のシェルテスト(`deploy/scripts`配下)を拡張し、検証の正常・異常(`*`・http・空・パス付き・必須欠落)を網羅。
2. `deploy/env/mcp.env.production.example`のDCR記述を「有効にする場合の手順は`setup-mcp-env`」と整合させる。
3. 画面案内(`aiConnectGuides.ts`に`MUSE_REDIRECT_URI = 'https://agent.meta.ai/api/hatch/oauth/callback'`を`CLAUDE_REDIRECT_URI`と同様に定数で追加。管理者向けMuse手順の「クライアントIDが必要な場合(事前登録)」の注記に、このURIをCopyableValueで表示し、運用担当者が`php artisan mcp:register-client "Muse" "<このURI>"`で発行する手順を載せる)。frontend`aiConnectGuides.ts`+テスト・社員向け/管理者向けのMuse手順): DCRが有効な環境では**クライアントIDの入力は不要**(接続画面でクライアントIDを求められた場合は管理者に`mcp:register-client`での発行を依頼する、という注記を残す)。Museの管理者向け・社員向けの手順文言を「管理者の組織登録は不要・クライアントID不要。つながらない場合の注記」へ。Claude・ChatGPTの手順は事前登録のまま(DCR有効でも事前登録は併用可。変更しない)。
4. docs: docs/25(認可・接続手順・Museの行。DCR有効時の挙動と未検証クライアント・redirect_domainsの運用)、docs/27(§事前登録クライアント・環境変数・疎通確認の`registration_endpoint`期待値をDCR有効/無効で分けて記述)、docs/28(ワークフロー入力)、mcp/README.md・mcp/CLAUDE.mdのDCR記述。実機結果として「Museは接続時にクライアントIDを求めた(DCR無効のため)」を記録。
5. ヘルスチェック(`.github/workflows/deploy.yml`)の`oauth-authorization-server`確認が`registration_endpoint`の有無を断定していれば、DCR有効/無効のどちらでも通るように直す(断定していなければ変更しない)。

## 実行手順(ユーザー。実装・push後)
`setup-mcp-env`を手動実行: `dcr_enabled=true`、`redirect_domains=https://agent.meta.ai`(Claude・ChatGPTも併記する場合はそのオリジンを追記)、`overwrite`は既存値が異なる場合のみ。完了後、`config:cache`の再実行など反映手順はdocs/28に従う。DCR無効のままクライアントIDで接続する場合は、`php artisan mcp:register-client "Muse" "https://agent.meta.ai/api/hatch/oauth/callback"`で発行したIDをMuseへ入力する。

## 対象外
- 本番サーバーへの設定反映・ワークフローの実行(ユーザーが実行)。DCRクライアントの承認制・クライアントごとの権限制限(別件)。

## セキュリティ上の注意(ドキュメントに記載)
DCRを有効にすると、許可オリジン配下のredirect URIを持つクライアントを誰でも登録できる(未検証クライアントとして同意画面は毎回表示。スロットル・未使用クライアントの自動削除あり)。`MCP_REDIRECT_DOMAINS`は必要最小限のオリジンだけにする。

## 実装結果(2026-12-20)
- `setup-mcp-env`: 入力`dcr_enabled`(3値)・`redirect_domains`。DCRキーは`overwrite`と無関係に`dcr_enabled`の明示入力で更新し、**DCR更新ではシークレット(`MCP_LINK_*`)に触れない**(当初案の「overwrite=trueが必要」だとシークレットが再生成される副作用があるため変更)。ワークフローは`[A-Za-z0-9:/.,_-]`以外を含む`redirect_domains`をSSH前に拒否。新規シェルテスト`deploy/scripts/setup-mcp-env.test.sh`64件成功(既存のテストは無かった)。
- 画面: Museの社員向け・管理者向け手順を「クライアントID通常不要」に。管理者向けに事前登録の注記(redirect URIコピー+`mcp:register-client`)。スクリーンショットで確認。frontend該当テスト成功。
- docs: 25・27・28、mcp/README・CLAUDE。ヘルスチェックは変更不要。
- **実機結果**: Museは接続時にクライアントIDを求めた(DCR無効のため)。DCR有効化後の再確認は未実施(ユーザーが`setup-mcp-env`を実行後)。
