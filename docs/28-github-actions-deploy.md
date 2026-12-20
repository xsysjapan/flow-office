# 28. GitHub Actions によるXSERVERへの自動デプロイ

`docs/27-release-runbook.md` の考え方(3アプリを単一ドメインの `/flow-office` 配下に配置)を、
実際のXSERVERアカウント構成に合わせて自動化したもの。ワークフロー本体は
`.github/workflows/deploy.yml`、補助ファイルは `deploy/` 配下。

対象サーバー:

```
ssh sshuser@ssh.example.com -p 10022
/home/sshuser/example.com/public_html/   … 既存ホームページのドキュメントルート(触らない)
```

## 1. 配置構成

`docs/27-release-runbook.md` のApache Alias方式ではなく、共有ホスティングでも設定ファイルの
編集権限なしで完結する**シンボリックリンクのCapistrano風リリース方式**を採る。

```
/home/sshuser/example.com/
├── public_html/
│   └── flow-office -> ../../flow-office/current/frontend/dist   … 初回デプロイ時に1度だけ作成、以後不変
└── flow-office/                                                  … ドキュメントルート外(Web非公開)
    ├── releases/
    │   ├── 20260720120500-abc1234/
    │   │   ├── backend/          Laravel(vendor込み)。storage/はshared/へのシンボリックリンク
    │   │   ├── mcp/               同上
    │   │   └── frontend/dist/
    │   │       ├── index.html, assets/...
    │   │       ├── .htaccess, robots.txt        (deploy/static/からビルド時にコピー)
    │   │       ├── api -> ../../backend/public   (相対シンボリックリンク)
    │   │       └── mcp -> ../../mcp/public       (相対シンボリックリンク)
    │   └── (直近5世代を保持し、古いものは自動削除)
    ├── current -> releases/20260720120500-abc1234   … デプロイのたびにアトミックに張替え
    └── shared/
        ├── backend/storage/    セッション・ログ・添付ファイル(storage/app)を永続化
        └── mcp/storage/        同上 + Passportの署名鍵(oauth-private.key/oauth-public.key。`php artisan passport:keys`で生成)
```

- `public_html/flow-office` のシンボリックリンクは**初回デプロイ時に1度だけ**作られ、以後は
  向き先(`current`)の中身が変わるだけなので触らない。
- `.env` と `storage/` はどちらも`shared/`に永続化し、リリースディレクトリからシンボリックリンク
  する。`.env`はGitHub Actionsからは一切生成・上書きしない。初回セットアップ時に
  `deploy/env/*.env.production.example` を元に**サーバー上で手動作成**し(2.3節)、以後の
  デプロイはそれをそのまま使い回す。`storage/`はセッション・ログ・添付ファイル・mcpのOAuth鍵を
  デプロイのたびに失わないための永続化。
- 3アプリの`migrate`・`*:cache`がすべて成功してから最後に`current`を張り替えるため、
  途中で失敗した場合は本番に影響が出ない(旧リリースが動き続ける)。
- ロールバックは `ln -sfn releases/<過去のタイムスタンプ> current` を実行するだけでよい
  (直近5世代は自動的に残してある)。

### 1.1 SPAのフォールバック(直接アクセス・リロード対策)

frontendはReact Router(`/login`・`/auth/callback`等)でルーティングしているため、これらの
パスへの直接アクセスやブラウザリロード時、Apache上に対応する実ファイルが無いと404になって
しまう。共有ホスティングでApache本体の設定(`docs/27-release-runbook.md`の`FallbackResource`
相当)を編集できない前提のため、`deploy/static/frontend.htaccess` を「Build frontend」ステップ
後に `frontend/dist/.htaccess` としてコピーし、mod_rewriteで実ファイル・実ディレクトリ以外を
`index.html`にフォールバックさせる。`api/`・`mcp/`はシンボリックリンク(実ディレクトリ)として
存在するため、この判定で自動的に除外され、それぞれの`public/.htaccess`が引き続き適用される。

### 1.2 検索エンジンからの非公開

社内システムのため検索エンジンにインデックスさせない。frontend/backend/mcpそれぞれの
`robots.txt`(`Disallow: /`)に加え、`.htaccess`で`X-Robots-Tag: noindex, nofollow`ヘッダーを
付与している。ただし**`robots.txt`はドメインルート(`public_html/robots.txt`)でしか
クローラーに解釈されない**ため、`/flow-office/robots.txt`単体では効果が保証されない。
既存ホームページの`public_html/robots.txt`はこのデプロイの管理外(触らない)なので、確実に
除外したい場合はそのファイルへ手動で以下を追記すること。

```
Disallow: /flow-office/
```

## 2. 一度だけ行う手動セットアップ

GitHub Actionsからは行えない(あるいは行うべきではない)作業。

### 2.1 デプロイ用SSH鍵

ローカルまたは信頼できる端末で鍵ペアを作成し、公開鍵をサーバーの
`~/.ssh/authorized_keys` に追加する。秘密鍵はGitHub Secretsにのみ登録し、他に保存しない。

```
ssh-keygen -t ed25519 -f deploy_key -N "" -C "github-actions-flow-office"
ssh-copy-id -i deploy_key.pub -p 10022 sshuser@ssh.example.com
ssh-keyscan -p 10022 ssh.example.com   # → DEPLOY_SSH_KNOWN_HOSTS に登録する出力
```

### 2.2 PHPバイナリの実パスを確認

XSERVERは複数PHPバージョンが共存するため、`composer.lock`が要求するPHP 8.4系の実パスを
SSHで確認しておく(`docs/27-release-runbook.md` 8節の既知課題参照)。

```
ssh sshuser@ssh.example.com -p 10022 'which php8.4 || ls /usr/bin/php*'
```

### 2.3 .env の作成(サーバー上、手動、初回のみ)

`.env`はGitHub Actionsからは生成しない。`deploy/env/backend.env.production.example`・
`deploy/env/mcp.env.production.example` を元に、サーバー上で直接作成する。

```
ssh sshuser@ssh.example.com -p 10022
mkdir -p /home/sshuser/example.com/flow-office/shared/backend
mkdir -p /home/sshuser/example.com/flow-office/shared/mcp
vi /home/sshuser/example.com/flow-office/shared/backend/.env   # backend.env.production.exampleを元に作成
vi /home/sshuser/example.com/flow-office/shared/mcp/.env       # mcp.env.production.exampleを元に作成
```

`APP_KEY`は暗号化データ(セッション等)の整合性のため、`.env`作成時に一度生成したら
以後は変更しない。

```
php artisan key:generate --show   # backend/mcp それぞれのディレクトリで実行し、.envのAPP_KEYに設定
```

MCP連携(SSO承認)の以下の値は、空のままだと`activate-release.sh`がデプロイを中止する
(`current`を切り替える前に検査する)。値は`backend/.env.example`・`mcp/.env.example`と同じ
名前で、`deploy/env/*.env.production.example`にも記載してある。

| ファイル | 必須の変数 |
|---|---|
| `shared/mcp/.env` | `MCP_LINK_REQUEST_KEY`・`MCP_LINK_SHARED_SECRET`・`MCP_FRONTEND_LINK_URL` |
| `shared/backend/.env` | `MCP_LINK_REQUEST_KEY`・`MCP_LINK_SHARED_SECRET` |

`MCP_LINK_REQUEST_KEY`と`MCP_LINK_SHARED_SECRET`は別々の値(32文字以上の乱数)にし、backendと
mcpで同じ値を設定する。

mcpのPassport署名鍵(`oauth-private.key`・`oauth-public.key`)は、`shared/mcp/storage/oauth-private.key`が
無いときだけ`activate-release.sh`が`php artisan passport:keys`で生成する(以後は使い回す)。
生成された鍵ファイルはPassportの鍵であり、権限は`600`に保つ(`activate-release.sh`が毎回強制する)。

### 2.3.1 MCP連携の変数をGitHub Actionsで設定する(初回のみ手動実行)

2.3節で`shared/backend/.env`・`shared/mcp/.env`を作成した後、MCP連携の変数は
`.github/workflows/setup-mcp-env.yml`(Actionsの「Setup MCP env (XSERVER)」)を**手動実行**して設定できる
(`workflow_dispatch`のみ。pushでは動かない)。ロジックは`deploy/scripts/setup-mcp-env.sh`にあり、
`activate-release.sh`と同様にscpで配置してSSH経由で実行する。

- **手動で作成する範囲**: DB接続情報・`APP_KEY`・Entra ID資格情報は対象外で、従来どおり2.3節で
  サーバー上の`.env`に直接書く。ワークフローは`.env`を新規作成しない(両ファイルが既に存在しなければ
  エラーで終了する)。
- 設定するのは以下のMCP連携の変数だけ。いずれも**未設定または空のときだけ**設定し、既に値があれば維持する。
  - `MCP_LINK_REQUEST_KEY`・`MCP_LINK_SHARED_SECRET`: `openssl rand -hex 32`で生成した乱数。
    `shared/backend/.env`と`shared/mcp/.env`に**同じ値**を書く。片方だけ既存なら既存値を空の側へ揃える。
  - mcp: `MCP_ENABLED=true`・`MCP_FRONTEND_LINK_URL=${APP_PUBLIC_URL}/mcp-link`・
    `MCP_BACKEND_API_BASE_URL=${APP_PUBLIC_URL}/api/`(いずれも未設定または空のときだけ設定)。
    DCRのキーは入力`dcr_enabled`に従う(上記。`unchanged`のときは触れない)
  - backend: `MCP_LINK_CALLBACK_ALLOWED=${APP_PUBLIC_URL}/mcp/oauth/link/callback`
  - `APP_PUBLIC_URL`(GitHub Secrets)の末尾のスラッシュは除去してから連結する。
- 入力`overwrite`(既定`false`)。`true`にすると共有シークレットを再生成して backend・mcpの両方を同時に更新する
  (シークレットのローテーションに使う。`docs/27-release-runbook.md` MCP連携節の5番。承認の途中のリクエストは10分で失効する)。
  `overwrite`はDCRの設定には作用しない。
- 入力`dcr_enabled`(選択: `unchanged`(既定)・`true`・`false`)と`redirect_domains`(カンマ区切り文字列)でDCR(動的クライアント登録)を設定する。
  `overwrite`と無関係に、入力された値で`MCP_DCR_ENABLED`(・`MCP_REDIRECT_DOMAINS`)を更新する。現在値と違えば更新する(入力が同意)。
  - `unchanged`(既定): `MCP_DCR_ENABLED`・`MCP_REDIRECT_DOMAINS`の両方に触れない。
  - `true`: `MCP_DCR_ENABLED=true`を設定する。`redirect_domains`は任意。
    - 入力した場合: `MCP_REDIRECT_DOMAINS`に設定する。各要素は`https://<host>[:port]`形式のみ(パス・`*`・`http://`・空要素・空白は不可。末尾の`/`は除去する)。違反は終了コード1で止まる。
      例: `redirect_domains=https://agent.meta.ai`(Museのredirect URIのオリジン。Claude・ChatGPTも併記する場合はそのオリジンを追記する)。
    - 空の場合: `MCP_REDIRECT_DOMAINS`には触れない(キーが無ければ書かれず、既存値があればそのまま残る)。キーが無いときは既定の許可オリジン
      (`https://claude.ai`・`https://claude.com`・`https://chatgpt.com`・`https://agent.meta.ai`)を使う。既存の値を既定へ戻すには、サーバーの`shared/mcp/.env`の行を手で外す。
      既定のオリジンのredirect URIのうち、Claude・ChatGPTのものは実機未確認(`docs/25`の表)。
  - `false`: `MCP_DCR_ENABLED=false`を設定する。`MCP_REDIRECT_DOMAINS`には触れない。
  - DCRの更新ではシークレット(`MCP_LINK_*`)に触れない(再生成されない)。
  - `redirect_domains`に`A-Z a-z 0-9 : / . , _ -`以外の文字(引用符・空白・記号)があれば、サーバーへ接続する前のステップで失敗する。
- 書き込み前に各`.env`を同じディレクトリへ`.env.bak.<UTC日時>`として保存する(パーミッション600)。
  書き込み後に必要な値が空でないこと、共有シークレットが両ファイルで一致することを確認し、
  満たさなければ終了コード1で止まる(バックアップは残る)。
- ログには値を出さず、キー名と「設定」「維持」だけを出す。
- `config:cache`は実行しない。設定した値は**次回のデプロイ**(`activate-release.sh`が`config:cache`を
  実行する時点)で反映される。
- 両方の`.env`に既存の異なる値がある場合は、それぞれ維持したうえで不一致として終了コード1になる。
  `overwrite=true`で実行すると両方が揃う。

### 2.4 データベース

- backend用: 既存の `mysql.example.com` / `example_db` / `example_user` を利用する。
- mcp用: backend/とは別データベースが必要(`mcp/README.md`参照)。XSERVERのサーバーパネル
  (MySQL管理)で新規データベース・ユーザーを作成する(例: `example_db_mcp`)。GitHub Actionsから
  DB作成は行わない(XSERVERのMySQL管理はSSHではなくサーバーパネル経由のため)。
  作成したホスト・DB名・ユーザー・パスワードは2.3節の`shared/mcp/.env`に直接書く
  (GitHub Secretsには含めない)。

### 2.5 cron設定

3アプリとも常駐ワーカーを前提にしないため、`current`シンボリックリンク経由でcronに登録する
(デプロイのたびにパスを変更しなくてよい)。XSERVERのサーバーパネルのcron設定、または
契約プランで許可されていればcrontabに以下を登録する。

```cron
* * * * * cd /home/sshuser/example.com/flow-office/current/backend && /usr/bin/php8.4 artisan schedule:run >> /dev/null 2>&1
* * * * * cd /home/sshuser/example.com/flow-office/current/mcp     && /usr/bin/php8.4 artisan schedule:run >> /dev/null 2>&1
```

## 3. GitHub Secrets 一覧

リポジトリの Settings → Secrets and variables → Actions に登録する。

| Secret | 例 | 用途 |
|---|---|---|
| `DEPLOY_SSH_HOST` | `ssh.example.com` | 接続先ホスト |
| `DEPLOY_SSH_PORT` | `10022` | SSHポート |
| `DEPLOY_SSH_USER` | `sshuser` | SSHユーザー |
| `DEPLOY_SSH_KEY` | (秘密鍵本文) | 2.1で作成した秘密鍵 |
| `DEPLOY_SSH_KNOWN_HOSTS` | (`ssh-keyscan`の出力) | known_hosts検証用 |
| `DEPLOY_BASE_DIR` | `/home/sshuser/example.com/flow-office` | Web非公開のリリース領域 |
| `DEPLOY_PUBLIC_HTML_LINK` | `/home/sshuser/example.com/public_html/flow-office` | 公開ドキュメントルートのリンク先パス |
| `DEPLOY_PHP_BIN` | `/usr/bin/php8.4` | 2.2で確認した実パス |
| `APP_PUBLIC_URL` | `https://example.com/flow-office` | 公開URL(末尾スラッシュなし)。frontendのビルド(`VITE_API_BASE_URL`)と疎通確認のcurlにのみ使う |

`APP_KEY`・DB接続情報・Entra ID資格情報はいずれもGitHub Secretsには置かない。前者2つは
2.3節でサーバー上の`.env`に直接書き、Entra ID(Microsoft Client ID/Secret等)は
`system_settings`テーブルで管理する(初回オンボーディング画面 `POST /api/onboarding` から
登録する。`docs/06-usecases-auth.md`参照)。

## 4. デプロイの流れ

`main`ブランチへのpush、または手動実行(workflow_dispatch)で `.github/workflows/deploy.yml` が
起動する。`deploy` ジョブは `test-backend`(`.github/workflows/tests.yml` の再利用)・
`test-frontend`(`.github/workflows/frontend.yml` の再利用)の両方が成功するまで実行されない
(`needs:`)。テストが失敗した場合はビルド・転送・切替のいずれも行われない。

0. backend/frontendのテスト・lintがすべて成功していること(`test-backend`・`test-frontend`)。
1. backend(`composer install --no-dev`)・mcp(同左。Viteビルドは行わない)・frontend
   (`npm run build`、`VITE_BASE_PATH=/flow-office/`)をGitHub Actionsランナー上でビルドする
   (`.env`はここでは一切生成しない)。
2. `releases/<タイムスタンプ>-<sha>/` へrsyncで転送する(`.env`は含まれない)。
3. SSHでサーバーに入り、`deploy/scripts/activate-release.sh` を実行する。このスクリプトが
   `shared/backend/.env`・`shared/mcp/.env`(2.3節で作成済みのもの)をリリースディレクトリへ
   シンボリックリンクし、MCP連携の必須env(前節)が空でないことを確認する(足りなければ
   ここで終了し、`current`は切り替わらない)。その後**backend・mcp両方について**`migrate --force`と
   各種`*:cache`を実行、最後に`current`を一括切替、古いリリースを整理する。
4. ヘルスチェック(`deploy.yml`の`Health check`ステップ)で疎通を確認する。確認の前に各URLと期待値を
   表示し、失敗時はどのURLが期待と異なったかを`::error::`で出す。
   - **必須**(失敗するとデプロイ失敗): `$BASE_URL/`と`$BASE_URL/api/onboarding/status`が200、
     mcpアプリ自体として`$BASE_URL/mcp/.well-known/oauth-protected-resource`・
     `$BASE_URL/mcp/.well-known/oauth-authorization-server`が200、`POST $BASE_URL/mcp/`が401。
   - **警告のみ**(失敗にしない。`::warning::`とジョブサマリーに出す): ホストルート直下の
     `https://<ホスト>/.well-known/oauth-protected-resource/flow-office/mcp`と
     `.../oauth-authorization-server/flow-office/mcp`が200であること。404などの場合はサーバーの
     well-known転送が未設定なので、AIクライアントの接続(docs/27 5節4.)に必要な設定を入れる。
     転送が入っていなくてもデプロイ自体は成功する。

## 5. ロールバック

直近5世代のリリースが`releases/`配下に残っているので、問題が起きたら該当タイムスタンプへ
`current`を戻すだけでよい(DBスキーマを戻す変更を含む場合は別途マイグレーションのrollback判断が必要)。

```
ssh sshuser@ssh.example.com -p 10022
ln -sfn /home/sshuser/example.com/flow-office/releases/<戻したいタイムスタンプ> \
        /home/sshuser/example.com/flow-office/current
```

## 6. 既知の注意点

`docs/27-release-runbook.md` 8節の注意点(`route:cache`とサブパス配置の組み合わせでの
405、Apacheの`Alias`宣言順、MySQL識別子長制限、外部キー参照順序、composer.jsonの
PHPバージョン要件、OAuth鍵ファイルの権限)はこの自動デプロイでも同様に該当する。
特にOAuth鍵の600権限は`activate-release.sh`が毎回`chmod 600`で強制しているが、
`shared/mcp/storage`ディレクトリ自体のパーミッションがWebサーバー実行ユーザーから
読めることも確認しておくこと。
