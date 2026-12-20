# tests.ymlのワークフロー名をMCPを含む名前に変更

ステータス: 完了

## 変更要望(原文)
- 「tests.ymlのnameをMCPも含む名前に変更して」

## 原因・方針
`test-mcp`ジョブ追加後も`name: Backend Tests`のままで実態とずれる。`.github/workflows/tests.yml`1行目を`name: Backend & MCP Tests`に変更する。他の参照は過去の記録(delegation-reviews・changesets)のみで、履歴なので変更しない。ジョブ名・deploy.ymlは変更しない(`uses`はファイルパス参照のため影響なし)。

## テスト
yaml構文確認。
