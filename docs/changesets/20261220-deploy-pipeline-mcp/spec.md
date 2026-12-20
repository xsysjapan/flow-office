# デプロイパイプラインのMCP再構成への追従(不具合修正)

ステータス: 完了

## 変更要望(原文)
- 「デプロイスクリプトで必要なコマンドを実行してもらえますか?」→ 調査の結果、本番デプロイ(GitHub Actions)は実行できず、かつ`20261220-ai-connector-mcp`の変更に追従しておらず失敗する。「1をお願いします」(変更セットを作り`implementer`で修正する)

## 原因
mcp/をlaravel/mcp+Passportへ置き換えたが、デプロイ関連ファイルを更新していない。

## 修正方針(仕様確定事項)
1. `.github/workflows/deploy.yml`
   - Build mcpから`npm ci`・`npm run build`を削除(mcpのVite利用は未使用の`welcome.blade.php`のみ。composer installは残す)。
   - Health check: `/mcp/link`のcurlを削除。`/mcp/.well-known/oauth-authorization-server`を、パス付き形式`$BASE_URL/.well-known/oauth-protected-resource/flow-office/mcp`と`$BASE_URL/.well-known/oauth-authorization-server/flow-office/mcp`(実際の期待URL・形式は`docs/27-release-runbook.md`の「MCP連携リリース手順」のcurl例に合わせる)に置換。POST `$BASE_URL/mcp/`→401は維持。
2. `deploy/scripts/activate-release.sh`
   - 鍵生成を`php artisan passport:keys`に変更(`oauth-private.key`が無いときのみ。`mcp:oauth-keys`は廃止済み)。chmodは維持。
   - 初回/毎回、`shared/mcp/.env`に`MCP_LINK_REQUEST_KEY`・`MCP_LINK_SHARED_SECRET`・`MCP_FRONTEND_LINK_URL`、`shared/backend/.env`に`MCP_LINK_REQUEST_KEY`・`MCP_LINK_SHARED_SECRET`が空でないことを`config:cache`前に検査し、無ければエラー終了(切替前に失敗させる。backend側の変数名はbackend/.env.exampleに合わせる)。
3. `deploy/env/mcp.env.production.example`・`backend.env.production.example`: 新環境変数(MCP_ENABLED・MCP_FRONTEND_LINK_URL・MCP_LINK_*・MCP_DCR_ENABLED・MCP_REDIRECT_DOMAINS、backendのMCP_LINK_CALLBACK_ALLOWED等)を`mcp/.env.example`・`backend/.env.example`に合わせて追記し、旧`MCP_OAUTH_PRIVATE_KEY_PATH`等の廃止済み変数を削除。
4. `docs/28-github-actions-deploy.md`: `npm run build`(mcp)の記述削除、鍵の記述を`passport:keys`・`oauth-*.key`はPassport鍵と明記、必須env検査を追記。

## 対象外
本番デプロイの実行(ユーザーがworkflow_dispatchで実行)。route:cache回避・MCP_PATH関連は変更しない。

## テスト
スクリプト`bash -n`、yaml構文確認、検査ロジックを一時ディレクトリで空/設定済みの2パターン手動確認。

## ドキュメントへの影響
docs/28、deploy/env/*(上記)。docs/27は更新済み。

## 実装結果
- 実装: implementerが方針1〜4を実装。ヘルスチェックURLはdocs/27の正に合わせホストルート直下(`${BASE_URL%/flow-office}`)とした。MCP_OAUTH_ACCESS_TOKEN_TTL_MINUTESは例を15へ変更。
- 検証: bash -n、yaml構文、env検査の空/設定済み2パターン(exit 1 / 0)。本番デプロイは未実施(workflow_dispatchでユーザーが実行)。
