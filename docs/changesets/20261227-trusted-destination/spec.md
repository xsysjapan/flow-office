# 認定を「接続先(リダイレクトURI)」の単位にし、リフレッシュトークンの扱いを認定アプリ画面で設定する

ステータス: ユーザー確認待ち
受け入れ条件: [acceptance.md](./acceptance.md)

## 変更要望(原文)
- 「環境変数で設定は面倒です。出来れば認定アプリの設定画面で設定できるようにしてください。また、今の構成がわからないのですが、museでリンクを作成するたびに認定が必要です。redirect urlなどで判断して毎回認定する必要のないようにして欲しいです。連携の相手が毎回仕様が違うというのは考えづらいです。懸念があれば教えてください」(2026-12-27)
- 「完全なURLで判定する形で、変更セットを作ってください」(2026-12-27。完全なURL(パスまで)での判定を、懸念を理解したうえで承認)
- これ以前: 「MUSE以外でも発生する可能性を考えて、特別な対応ではなく、汎用的な対応をお願いします。」(汎用的な設定で切り替えられる形)

このチェンジセットは、`20261227-client-refresh-policy`(環境変数・mcp側の列で設定する案)を置き換える。

## 背景
- 認定(組織が更新系スコープを許す)は `client_id` 単位(`mcp_client.trusted`)。MuseはDCRで接続のたびに新しい `client_id` を作るため、**毎回、未認定になる**。
- Museは、更新で受け取った新しいリフレッシュトークンを使わない(接続時の初代を使い続ける)。DCRでは公開クライアント(`requested_auth=none`)を要求し、シークレットは使えない。入れ替えと再利用検知のもとでは切断になる。
- Museのリダイレクト先: `https://agent.meta.ai/api/hatch/oauth/callback`(本番の `oauth_clients` で確認)。認定済みイベントには、リダイレクトの**ホスト名だけ**が入っている(完全なURLは記録なし)。

## 区分
- ご依頼: 接続先(リダイレクトURI)での認定・認定アプリ画面での設定・完全なURLでの判定。
- 規格: 公開クライアントの入れ替え・再利用検知の要件(RFC 9700 §4.14.2・OAuth 2.1 §4.3.1)から、設定した接続先は外れる(ユーザーが承知した例外)。
- 私の提案: 下の決定事項の詳細(集約・イベント・判定の式・`/access/me` での受け渡し)。

## 懸念と対応(ユーザーへ説明済み)
1. **接続先が、Museだけでなく、Metaの基盤の共通のコールバックの可能性がある**。認定すると、同じURLで接続する他のコネクターにも、更新系スコープと「入れ替えなし」が及ぶ。→ 受け入れる判断をいただいた(完全一致の範囲)。画面の文言に、「この接続先から接続する全てのアプリに適用される」と明記する。
2. **ホスト名だけでは広すぎる**。→ 完全なURL(パスまで)の完全一致。MCPが署名する情報に `redirect_uris` を足す。
3. **名前の偽装**: DCRでは誰でも名前を名乗れる。認可コードは登録したURLにしか届かないため、トークンを得ることはできない。→ 許可画面・認定アプリ画面は、名前より接続先のURLを主表示にし、名前は「名乗っている名前」と表示する。
4. **既存の認定**: 完全なURLが記録されていない。→ 既存の認定は `client_id` のまま有効。過去のイベントは作り直さない(旧コードはURLを記録していなかった=存在しない事実)。接続先単位の認定は、新しい認定・管理者の追加から始まる。
5. **解除しても既存の連携のスコープは残る**(現行のクライアント認定の解除と同じ)。入れ替えなしは、解除・設定変更の次の更新から効く。

## 決定事項

### A. 接続先の認定(新ドメイン要素)
1. **集約 `McpDestinationTrust`**(`App\Domain\Integration`)。キーは接続先のURL(完全一致)から決まる決定的なUUID(UUIDv5。名前空間は定数)。URLの正規化は、前後の空白除去・スキームとホストの小文字化のみ(パス・クエリは変えない。末尾のスラッシュも別物)。クエリ・フラグメントを含むURLは対象外(DCRの登録時のURLにも含めさせない既存の検証に合わせる)。
2. **Command / Event**(原則17: 1操作=1Command):
   - `TrustMcpDestination`(redirectUri・label・refreshTokenPolicy・trustedByUserId・viaReactor)→ `mcp_destination.trusted`(destinationId・redirectUri・label・refreshTokenPolicy・trustedByUserId・trustedByUserName)。冪等(認定済みなら何もしない。設定は上書きしない)。
   - `UntrustMcpDestination` → `mcp_destination.untrusted`(未認定なら何もしない・422にしない)。
   - `ChangeMcpDestinationRefreshPolicy`(destinationId・refreshTokenPolicy)→ `mcp_destination.refresh_policy_changed`(同じ値なら何もしない。未認定は422)。
   - `refreshTokenPolicy` は `rotate`(入れ替える。既定)| `reuse`(入れ替えない)。
3. **ReadModel**: `mcp_trusted_destinations`(destination_id 主キー・redirect_uri 一意・label・refresh_token_policy・trusted_by_user_id・trusted_by_user_name・trusted_at)。Projectorで再生成できる。
4. **権限**: 認定・設定変更・解除・一覧は `mcp_client.trust`(既存。管理者ロール)。Reactor経由は権限を要求しない(`viaReactor`。既存の認定のReactorと同じ)。

### B. 認定の判定
5. **検証済みの判定 `McpClientTrustPolicy::isVerified`** = (mcpが `verified=true` と署名)OR(`client_id` が認定済み)OR(署名された `redirect_uris` が空でなく、**全てのURI**が認定済みの接続先に完全一致)。許可画面の表示と許可(`McpLinkScopePolicy`)は、この判定だけを使う。
6. **mcp側(署名)**: `LinkRequestSigner` のクレームに `redirect_uris`(そのクライアントの登録済みURLの配列)を足す。`McpLinkRequestVerifier` は配列として返す(無ければ空配列)。mcpは認定を知らないまま(認定の判断はbackend)。
7. **認定の流れとの連携**: 既存の認定(許可画面の認定・依頼の承認・管理者登録時の認定)で `mcp_client.trusted` が記録されたら、**同期Reactor `TrustMcpDestinationsOnMcpClientTrusted`**(原則15)が、そのクライアントの各リダイレクトURIについて `TrustMcpDestination`(label=クライアント名・refreshTokenPolicy=`rotate`・viaReactor)を発行する。`McpClientTrusted` に `redirectUris`(nullable。旧イベントは null=接続先の認定なし)を足し、認定を発行するCommandが、クライアントのURL(許可の署名クレーム・管理者登録のURL)を渡す。
8. **管理者の直接操作**: 認定アプリ画面から、URL・名前(メモ)・「入れ替えなし」を指定して接続先を直接認定できる。URLの検証は、`https` のURL(ローカル開発用の `http://localhost`・`http://127.0.0.1` は可)・クエリ/フラグメント/ワイルドカードなし・2048字以内・重複は冪等。mcpの許可ドメイン(`MCP_REDIRECT_DOMAINS`)に含まれないURLも認定できる(mcpが登録を許したURLだけが実際に使われる。ここでは判定しない)。

### C. リフレッシュトークンの扱い
9. **連携に接続先を記録**: `ApplicationIntegrationRegistered` に `redirectUris`(nullable array)を足し、MCP連携の許可時に署名クレームの `redirect_uris` を記録する(`application_integrations.redirect_uris` json にProjectorで反映)。旧イベント(記録なし)は null=接続先なし(`rotate`)。
10. **有効な更新の扱いの導出(`RefreshTokenPolicyResolver`)**: 連携の `redirect_uris` が空でなく、**全てのURI**が認定済みの接続先に完全一致し、そのうち**全て**の `refresh_token_policy` が `reuse` なら `reuse`、それ以外は `rotate`。連携に `redirect_uris` が無ければ `null`。毎回、ReadModelから導出する(設定変更・解除が、次の更新から即時に効く)。
11. **`/access/me`** の応答に `refresh_token_policy`(`"rotate"`|`"reuse"`|`null`)を足す。MCP連携のトークンのときだけ値が入る(それ以外は `null`)。OpenAPIに説明を書く。
12. **mcp側**: `BackendLinkChecker::check` が `/access/me` の `refresh_token_policy` を返し、`BackendCheckedRefreshTokenGrant` は、**クライアントが機密、または `refresh_token_policy==='reuse'`** のとき、入れ替えなしの更新(`refreshWithoutRotation`。機密と同じ処理: 新しいアクセストークンを発行し、同じリフレッシュトークンを返し、旧アクセストークンは期限まで有効・有効期限は延ばさない・再利用検知はしない)を行う。`reuse` でも、バックエンド確認・スコープ上限・期限切れ・失効の拒否は変わらない。応答に項目が無い・`null`・`rotate` なら入れ替える(安全側)。
13. **`20261227-client-refresh-policy` の案は採用しない**: `oauth_clients.refresh_token_policy`・環境変数 `MCP_DCR_REFRESH_POLICY`・`MCP_REUSABLE_REFRESH_REDIRECT_URIS`・運用コマンド `mcp:apply-refresh-policy`・`mcp:set-refresh-policy` は作らない。

### D. 画面・文言
14. **認定アプリ画面**(`/admin/ai-connect-setup` 相当。`AiConnectSetupPage`):
    - 「認定した接続先」(新設): 接続先のURL(主表示・コピー)・名乗っている名前・認定した人・認定日時・更新の扱い(「入れ替える」/「入れ替えなし」バッジ)・操作⋯(「更新の扱いを変える」「認定を解除」)。「接続先を認定する」ボタン(ダイアログ: URL・名前(メモ)・「更新用の鍵を入れ替えない」チェック)。0件の空表示。
    - 既存の「認定したアプリ」(client_id単位)は「個別に認定したアプリ(従来)」として残す(一覧・解除のみ。説明文に「新しい認定は接続先ごとです」)。
    - 「入れ替えない」の説明・確認ダイアログの文言(`ui-writing` に沿う): 「この接続先から接続する全てのアプリに適用されます。アプリが新しい更新用の鍵を保存しない場合にだけ使ってください。鍵が漏れると、30日間、気づかずに使われる恐れがあります。」「解除・設定変更は、次の更新から効きます。」
    - 規約・用語は `ui-interaction-patterns`・`docs/35-ui-writing-guidelines.md` に従う。
15. **許可画面**(`McpLinkPage`): 接続先のURLを主表示にし、名前は「名乗っている名前」と表示する。接続先が認定済みなら「認定済みの接続先です」と表示し、認定の依頼・認定の操作を出さない。
16. **API**: `GET /admin/mcp-destinations`・`POST /admin/mcp-destinations`・`PATCH /admin/mcp-destinations/{destinationId}`(`refresh_token_policy`)・`DELETE /admin/mcp-destinations/{destinationId}`(204。未認定でも204)。命名・OpenAPIは `api-design` に従う。

### E. その他
17. **監査**: 3つの新イベントは監査ログに載る(表示名・ラベルの登録箇所に追加)。`mcp_client.trusted` の `redirectUris` は、監査画面に出る(秘密ではない)。
18. **仕様変更が過去のデータに及ぼす影響**: 新しいイベント・列は、旧イベントでは null(旧コードにURLの記録はなく、事実として存在しない)。過去のイベントは作り直さず、互換の読み替えもしない(null=「接続先の記録なし」という意味の値)。Museの現在の連携(接続先の記録なし)は `rotate` のままで、**再接続すると**接続先が記録される。
19. **変えないもの**: 機密クライアントの入れ替えなし・公開クライアントの入れ替え(接続先が `reuse` でないもの)・DCR・`verified`(mcp)・認定の依頼のワークフロー・クライアント単位の認定の効果。

## 運用手順(デプロイ後)
1. 認定アプリ画面で「接続先を認定する」: URL `https://agent.meta.ai/api/hatch/oauth/callback`・名前 Muse・「更新用の鍵を入れ替えない」にチェック。
2. Museを再接続(新しい連携ができ、接続先が記録される)。認定の依頼は不要(認定済みの接続先)。
3. `oauth_refresh_attempts` で、同じ `token_ref` の更新が `presented_state=active`・`new_token_ref=null` で続くことを確認。

## 受け入れ条件
[acceptance.md](./acceptance.md)

## 対象外
- クライアント名・ホスト名だけでの判定。
- リフレッシュトークンの有効期限の変更。
- 既存の認定(client_id)の接続先単位への移行(記録がないため。再度、認定すれば接続先単位になる)。
- 接続先の認定解除時に、既存の連携を止めること(現行と同じく、利用者が停止する)。

## ドキュメントへの影響
- docs/04(権限は既存の `mcp_client.trust` を流用)・16(`mcp_trusted_destinations`・`application_integrations.redirect_uris`)・17(新イベント3種と変更2種)・25(UC-I005の更新・接続先単位の認定・リフレッシュの扱い・例外としての `reuse` と戻し方)・27(デプロイ後の手順・確認SQL)・35(用語: 接続先・入れ替えなし)。

## 実装対象
- backend: 集約・Command・Event・Handler・Reactor・Projector・Policy・Resolver・`EffectiveAccessController`・管理API・テスト(業務ルールと連鎖のPHPUnit)。
- mcp: `LinkRequestSigner`・`BackendLinkChecker`・`BackendCheckedRefreshTokenGrant`・テスト。
- frontend: 認定アプリ画面・許可画面・api/hook/型・story・test。
