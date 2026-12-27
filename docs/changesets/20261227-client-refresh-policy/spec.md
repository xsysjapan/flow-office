# クライアントごとのリフレッシュトークンの扱い(Museの切断対策)

ステータス: ユーザー確認待ち
受け入れ条件: [acceptance.md](./acceptance.md)

## 変更要望(原文)
- 「後から設定を変更して最初のリフレッシュトークンを使用する方式に変えられますか？もしくはmuseだけを特別扱いするべきですか？」(2026-12-27)
- 提案(クライアントごとの設定と、登録時の自動設定)に対し、`dcr_register` と `oauth_clients` の実データを提示(「結果を貼ってください」への回答)。

## 背景(本番の観測)
- Museは、更新で受け取った新しいリフレッシュトークンを使わず、接続時の初代トークンを使い続けている(`oauth_refresh_attempts` id=1: 初代トークンが入れ替えの約7時間後に再送された)。入れ替えと再利用検知のもとでは、2回目の更新が失敗し、系列が失効して切断になる。
- Museは、DCRで**公開クライアント**として登録を要求している(`dcr_register`: `requested_auth=none`)。シークレットは使えないため、機密クライアントにはできない(`20261227-confidential-client-refresh` はMuseには効かない)。
- Museは、接続のたびに新しいクライアントを登録する。クライアントごとの設定だけでは、再接続で失われる。
- Museのリダイレクト先は、`https://agent.meta.ai/api/hatch/oauth/callback`(ホスト `agent.meta.ai`。これまで想定していた `muse.ai` は誤り。他社の文書から取った想定だった)。同じホストを他のアプリが使う可能性があるため、完全なURLで判定する。

## 区分
- ご依頼: クライアントごとの設定(後から変更できる)とMuseの特別扱い。
- 規格: 公開クライアントは、リフレッシュトークンの入れ替え(または送信者の制約)と再利用検知が必須(RFC 9700 §4.14.2・OAuth 2.1 §4.3.1)。この変更は、**対象のクライアントについて、その要件から外れる**(ユーザーが承知した例外)。
- 私の提案: 下の決定事項の詳細(設定の名前・許可リストの形式・適用の方法)。

## 決定事項
1. **列**: `oauth_clients.refresh_token_policy`(`rotate` | `reuse`。NOT NULL。既定 `rotate`)。
   - `rotate`: 現状どおり(公開クライアントは入れ替え・系列・再利用検知。機密クライアントは入れ替えない=`20261227-confidential-client-refresh`)。
   - `reuse`: 入れ替えない。更新のたびに、新しいアクセストークンを発行し、**同じリフレッシュトークン**を有効のまま返す。有効期限は延ばさない(30日)。旧アクセストークンは期限まで有効(機密の入れ替えなし更新と同じ処理)。再利用検知(系列の失効)はしない。
2. **入れ替えない更新の条件**: クライアントが機密(`isConfidential()`)**または** `refresh_token_policy='reuse'`。同じ処理(`refreshWithoutRotation`)を使う。クライアント認証は、機密のときだけ(公開で `reuse` のクライアントは、`client_id`+PKCE相当の既存の更新要求のまま。シークレットは付かない)。
3. **登録時の自動設定**: 環境変数 `MCP_REUSABLE_REFRESH_REDIRECT_URIS`(カンマ区切り。リダイレクトURIの**完全一致**。既定は空=誰にも付かない)に、DCR登録のクライアントの `redirect_uris` の**全て**が含まれるとき、`refresh_token_policy='reuse'` で作る。含まれなければ `rotate`。管理画面・CLIで登録するクライアントは、常に `rotate`(自動設定は、DCRだけ)。
   - 本番の設定値: `https://agent.meta.ai/api/hatch/oauth/callback`。
4. **既存のクライアントへの適用**: 運用コマンド `mcp:apply-refresh-policy`(冪等)を新設する。許可リストに完全一致する既存のDCRクライアントを `reuse` にする(オプション `--dry-run` で対象を一覧表示。既定は dry-run で、`--apply` で実行)。マイグレーションでは設定を変えない(環境変数に依存させない)。
5. **設定の戻し方**: `MCP_REUSABLE_REFRESH_REDIRECT_URIS` を空にし、`mcp:apply-refresh-policy --apply --reset` を実行すると、`reuse` のDCRクライアントを `rotate` に戻す。`rotate` に戻したクライアントのリフレッシュトークンは、そのまま有効(次の更新から入れ替えが始まる)。
6. **監査・記録**: DCRの登録(`dcr_register`)の `detail` に `refresh_policy=reuse|rotate` を足す。`oauth_refresh_attempts` は、`reuse` の更新を `presented_state=active`・`new_token_ref=null` で記録する(既存の入れ替えなしの形)。コマンドの実行は、対象のクライアントIDと件数を標準出力に出す(秘密なし)。
7. **管理画面・一覧API**: mcpの内部API(`GET /internal/clients`)に `refresh_token_policy` を足す。管理画面の一覧の種別の列に、`reuse` のときだけ「入れ替えなし」を併記する(例: 「公開(認証なし)・入れ替えなし」)。backendは項目を通すだけ(イベント・ReadModelは変えない=派生した運用設定のため)。登録・編集の項目は変えない。
8. **セキュリティ上の扱い**: `reuse` のクライアントは、リフレッシュトークンが漏れると、30日間、検知できずに使われうる(シークレットもない)。緩和: 対象は、完全一致の許可リストのクライアントだけ・接続元IPとUser-Agentが `oauth_refresh_attempts` に残る・連携の失効で全トークンを失効できる。docs/25・docs/27に、規格から外れる例外であること・理由・戻し方を書く。
9. **仕様変更が過去のデータに及ぼす影響**: 列は新設で、既存の行は `rotate`(現状と同じ)。過去のリフレッシュトークン・系列には、影響しない(Museの失効済みの系列は、そのまま失効)。Museは、再接続するか、`mcp:apply-refresh-policy` で既存のクライアントを `reuse` にすれば、次の更新から効く(既存のクライアントのリフレッシュトークンが入れ替え前の状態で有効なら、そのまま使える)。
10. 変えないもの: 公開クライアントの入れ替え・再利用検知(許可リスト外)・機密クライアントの更新・認可の流れ・アクセストークンの有効期間・DCRの置き換え。

## 受け入れ条件
[acceptance.md](./acceptance.md)

## 対象外
- クライアント名での判定(DCRで誰でも名乗れる)。
- 管理画面から `refresh_token_policy` を変更する操作(必要になったら別の変更セット)。
- リフレッシュトークンの有効期限の延長・短縮。

## ドキュメントへの影響
- docs/25(リフレッシュの扱いの表に `reuse` を追加。規格から外れる例外としての説明と、戻し方)。docs/27(デプロイ後の手順: 環境変数の設定→マイグレーション→`mcp:apply-refresh-policy` の試し実行→適用→Museの再接続または既存クライアントでの確認)。

## 実装対象
- mcp: マイグレーション・`McpClient` の creating フック・設定(`config/mcp.php`・`.env.example`)・`BackendCheckedRefreshTokenGrant` の分岐・コマンド・DCR記録・内部API・テスト。
- backend: `OAuthClientDirectory` の項目の通し。frontend: 一覧の併記。
