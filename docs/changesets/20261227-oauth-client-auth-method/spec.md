# OAuthクライアントの認証方式(token_endpoint_auth_method)の明示とDCRの扱い

ステータス: 完了
受け入れ条件: [acceptance.md](./acceptance.md)

## 変更要望(原文)
- 「OAuth 2.1・MCP準拠のクライアント管理およびリフレッシュトークン実装」(2026-12-26。クライアント種別・認証方式・DCR)のうち、リフレッシュ以外の部分。
- 「クライアント種別・認証方式の管理は実装済みかと思っていました。先にそちらをお願いします。」(2026-12-27)

## 現状(調査済み。mcp/)
- 管理画面(`20261224-admin-oauth-client-management`)で、**公開と機密の登録・種別の表示は実装済み**。機密のシークレットは登録直後の1回だけ表示。
- **認証方式は、どこにも保存していない**。種別は `oauth_clients.secret` が空かどうかだけで決まる。
- DCR(`POST /oauth/register`)は laravel/mcp 標準の処理。常に公開クライアントを作り、応答は `token_endpoint_auth_method=none`。要求された認証方式・グラントの種類は無視され、**記録も残らない**(拒否した登録だけ記録)。
- 本番のクライアントは5件すべて公開(Muse)。Museが登録時に何を要求しているかは、分からない。

## 区分
- 規格: RFC 7591 §3.2.1(サーバーは、要求されたメタデータを、受け入れられない場合に、別の値に置き換えて返してよい。クライアントは、応答の値に従う)。RFC 8414(`token_endpoint_auth_methods_supported` で、サポートする方式を案内する)。
- ご依頼: 種別・認証方式の管理の実装。
- 私の提案: 下の決定事項の詳細。**DCRで、機密を要求されても拒否せず、公開として置き換える**(前に「拒否」と書いたが、Museの登録要求が分からない今、拒否するとMuseが接続できなくなる恐れがあるため)。

## 決定事項
1. **列の追加**: `oauth_clients.token_endpoint_auth_method`(`none`・`client_secret_basic`・`client_secret_post`。NOT NULL)。マイグレーションで既存の行を設定する(`secret` が空→`none`、あり→`client_secret_basic`)。
2. **登録時の設定**: 管理画面・CLIで公開として登録したクライアントは `none`、機密は `client_secret_basic`(管理画面に選択肢は設けない。イベントも変えない)。DCRのクライアントは `none`。
3. **トークンエンドポイントでの扱い**:
   - `none` のクライアントが、クライアント認証(`client_secret`・`Authorization: Basic`)を付けた要求は、`invalid_client` で拒否する(公開クライアントに、シークレットを持たせない)。
   - `client_secret_basic` のクライアントは、`client_secret_basic` と `client_secret_post` の**どちらでも**認証できる(RFC 6749 §2.3.1。サーバーは、両方を受け付ける。厳密な方式の一致は強制しない。理由: Museなどが、どちらを使うか分からず、接続できなくなるのを避ける)。シークレットが誤りなら `invalid_client`、無い場合は `invalid_request`(いずれも現状どおり。実装の確認で、仕様の「無しも invalid_client」は誤りと分かり、現状に合わせた)。
4. **DCRの扱い**: 要求の `token_endpoint_auth_method` が、`none` 以外(`client_secret_basic`・`client_secret_post`・`private_key_jwt` 等)でも、**拒否しない**。公開クライアントとして登録し、応答は `token_endpoint_auth_method=none`(置き換え。RFC 7591 §3.2.1)。`grant_types` に `authorization_code`・`refresh_token` 以外があっても、同様に置き換えて、応答は実際の値(`authorization_code`・`refresh_token`)を返す。
5. **DCRの要求の記録(調査用)**: DCRの**成功・拒否の両方**で、`mcp_audit_logs`(`tool_name='dcr_register'`)に、要求された `token_endpoint_auth_method` と `grant_types`、応答で返した値を `detail` に残す(例: `requested_auth=client_secret_basic; granted_auth=none; requested_grants=authorization_code,refresh_token`)。シークレット・本文全体は残さない。
6. **メタデータ**: `/.well-known/oauth-authorization-server` の `token_endpoint_auth_methods_supported` に、`none`・`client_secret_basic`・`client_secret_post` を載せる(laravel/mcp の標準の出力を確認し、必要なら上書きする)。`grant_types_supported`・`code_challenge_methods_supported`(`S256`)も、標準の出力を確認して、実装と合っていなければ直す。
7. **管理画面・一覧API**: mcpの内部API(`GET /internal/clients`)の応答に `token_endpoint_auth_method` を足す。backend・frontendの一覧は、種別の表示を「公開(認証なし)」「機密(Basic/Post)」にする。登録・編集の項目は変えない。backendの `OAuthClientDirectory` は、項目を通すだけ(イベント・ReadModelは変えない=認証方式は、種別から決まる派生情報のため)。
8. **仕様変更が過去のデータに及ぼす影響**: 既存のクライアントは、マイグレーションで `secret` の有無から設定する(旧コードで、書き手が他に無い。`secret` の有無が種別の正)。Museの既存5件は `none`。
9. 変えないもの: リフレッシュトークンの扱い(別の変更セット `20261227-confidential-client-refresh`)・認可の流れ・アクセストークン。

## 受け入れ条件
[acceptance.md](./acceptance.md)

## 対象外
- シークレットの再発行(別の機会)。
- 認証方式を、画面から選ぶこと(`private_key_jwt`・`client_secret_post` の個別指定)。
- DCRで機密クライアントを作ること。
- リフレッシュトークンの入れ替え(`20261227-confidential-client-refresh`)。

## ドキュメントへの影響
- docs/25(クライアント種別・認証方式の表・DCRの置き換えの説明・メタデータ)。docs/27(Museの登録要求の確認方法: `dcr_register` の記録の見方)。

## 実装対象
- mcp: マイグレーション・`ClientRegistrar`・DCRコントローラ(要求の記録・置き換え)・トークンエンドポイントの認証・メタデータ・内部API・テスト。
- backend: `OAuthClientDirectory` の通し。frontend: 一覧の種別の表示。
