# デプロイのヘルスチェック修正(well-knownのホストルート直下確認で404、不具合修正)

ステータス: 完了

## 変更要望(原文)
- 「Deployがエラーになりました。原因の調査をお願いします」→「ヘルスチェックの修正を進めてください」

## 原因
Deploy(ラン50578500428)はactivate-release.sh(マイグレーション・env検査・current切替)まで成功し、Health checkのcurlが404で失敗。`20261220-deploy-pipeline-mcp`でヘルスチェックをホストルート直下の`/.well-known/...`(`${BASE_URL%/flow-office}`)に変えたが、サーバーのApache側でホストルートのwell-knownをmcpへ転送する設定(docs/27「4. well-knownの転送」)が未設定と推定される。また`curl -fsS`はURLを出さず、どのURLで落ちたか分からなかった。

## 修正方針(仕様確定事項)
`.github/workflows/deploy.yml`のHealth checkのみ変更。
1. 各確認の前にURLと期待を`echo`し、失敗時にどのURLか分かるようにする(curl失敗時は`::error::`でURLを出して終了)。判定用のシェル関数(例`check_200 URL`・`check_status URL EXPECTED`)にまとめてよい。
2. **必須**(失敗でデプロイ失敗): `$BASE_URL/`、`$BASE_URL/api/onboarding/status`、mcpアプリ自体の確認としてサブパス側の`$BASE_URL/mcp/.well-known/oauth-protected-resource`と`$BASE_URL/mcp/.well-known/oauth-authorization-server`(実際に200で返るURLかをmcp/で`php artisan route:list`・`mcp/README.md`・routesで確認し、200 JSONになる正しいパスを使う。mcpの`tests/`に当該ルートのテストがあれば参照)、POST `$BASE_URL/mcp/`→401。
3. **警告のみ**(失敗にしない。`::warning::`で出力しGITHUB_STEP_SUMMARYにも書く): ホストルート直下の`$ORIGIN/.well-known/oauth-protected-resource/flow-office/mcp`と`.../oauth-authorization-server/flow-office/mcp`。200でなければ「サーバーのwell-known転送が未設定。AIクライアントの接続に必須。docs/27 4.・docs/28参照」と案内。
4. `docs/28-github-actions-deploy.md`の疎通確認の記述を、必須/警告の区別に合わせて更新。`docs/27`の該当curl例は変更しない。

## 対象外
サーバー側Apache設定の変更(ユーザーが実施)、activate-release.sh。

## テスト
yaml構文・actionlint(あれば)。ヘルスチェックのシェル部分は、ローカルでダミーHTTPサーバー(python3 -m http.server等)に対し成功・404・警告のみ失敗の3パターンを実行して確認。

## 実装結果
- check_status(必須。失敗時はURLと実/期待ステータスを::error::で出力)とwarn_status(警告のみ。::warning::+GITHUB_STEP_SUMMARY)を追加。サブパス側`$BASE_URL/mcp/.well-known/...`のPRM・AS(mcpのroute:list・実起動・DiscoveryTestで200 JSONを確認)と`/`・`/api/onboarding/status`・POST `/mcp/`→401を必須、ホストルート直下のパス付きwell-knownを警告のみとした。GETは厳密に200判定(従来の3xx許容から変更)。
- 検証: yaml・actionlint、ダミーHTTPサーバーで3パターン(exit 0/1/0)。本番Apacheで`$BASE_URL/mcp/.well-known/...`が200になるかは未確認(ドット始まりパスの許可が必要な場合あり)。
