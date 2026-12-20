# MCP連携用の環境変数をサーバーへ設定するGitHub Actions(初回のみ手動実行)

ステータス: 完了

## 変更要望(原文)
- 「環境変数を設定するGitHub Actionsを作成して下さい。初回だけ手動で実行します」(2026-12-20。直前の`20261220-deploy-pipeline-mcp`で追加したenv検査を通すための設定)

## 方針(仕様確定事項)
- 新規`.github/workflows/setup-mcp-env.yml`。`workflow_dispatch`のみ(pushでは動かない)。入力`overwrite`(boolean、既定false)。デプロイと同じconcurrency group(`deploy-production`)。既存`deploy.yml`と同じSecrets・SSH設定手順(`DEPLOY_*`、`APP_PUBLIC_URL`)を使う。
- 対象は**MCP連携の変数だけ**。DB接続・APP_KEY・Entra資格情報はこれまでの方針どおりGitHub Secretsに置かず手動のまま(docs/28)。`shared/backend/.env`と`shared/mcp/.env`が**既に存在すること**を前提とし、無ければエラー終了(`.env`の新規作成はしない)。
- 設定する変数(サーバー上のシェルで実行。値はログに出さない。ログにはキー名と「設定/維持」のみ):
  - 両方に共通の乱数: `MCP_LINK_REQUEST_KEY`・`MCP_LINK_SHARED_SECRET`(`openssl rand -hex 32`。**同一の値をbackendとmcpに書く**)。既存の値が空でなければ維持(`overwrite`=trueのときだけ再生成。再生成するとbackend・mcpの両方を同時に更新する。片方だけが既存で片方が空のときは既存値を両方へ揃える)。
  - mcp: `MCP_ENABLED=true`、`MCP_FRONTEND_LINK_URL=${APP_PUBLIC_URL}/mcp-link`、`MCP_BACKEND_API_BASE_URL=${APP_PUBLIC_URL}/api/`、`MCP_DCR_ENABLED=false`(いずれも未設定または空のときだけ設定。`overwrite`時は上書き)。
  - backend: `MCP_LINK_CALLBACK_ALLOWED=${APP_PUBLIC_URL}/mcp/oauth/link/callback`(同上)。
- 更新は行の置換または追記(`KEY=`行があれば置換、無ければ末尾追記)。書き込み前に`.env`を同ディレクトリへ`.env.bak.<UTC日時>`として保存し(パーミッション600)、書き込み後に値が入っていること(空でない)を確認する。`config:cache`は実行しない(次回デプロイで反映。ワークフロー末尾のログでその旨を案内)。
- サーバー側ロジックは`deploy/scripts/setup-mcp-env.sh`に置き(`activate-release.sh`と同様にscpして実行)、ローカルで一時ディレクトリを使ってテストできるようにする。引数: `BASE_DIR APP_PUBLIC_URL OVERWRITE(true|false)`。
- 対象外: 本番での実行(ユーザーが初回のみ手動実行)、DB・APP_KEYの設定、docs/27の手順内容の変更。

## テスト
`setup-mcp-env.sh`を一時ディレクトリで確認: (a)変数なしの.envで両ファイルへ設定され値が一致、(b)再実行で値が変わらない(維持)、(c)overwrite=trueで値が変わり両ファイルで一致、(d)片方のみ既存の場合に揃う、(e)`.env`不在でexit 1、(f)ログに秘密値が出ない。`bash -n`・yaml構文。

## ドキュメントへの影響
docs/28(初回セットアップ手順にこのワークフローを追記、手動`.env`作成の範囲を明記)、docs/27のMCP連携リリース手順の該当手順にワークフローへの参照を1行。

## 実装結果
- 実装完了。両.envの既存値が食い違う場合(overwrite=false)は警告のうえ検証で不一致としてexit 1(デプロイ前に止める)。バックアップは書き込みが発生する場合のみ作成(同秒衝突は連番)。
- 検証: ローカルの一時ディレクトリで39件合格、shellcheck・actionlint問題なし。実際のActions/XSERVERでの実行は未確認。
