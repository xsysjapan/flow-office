# tools-list-full.json の再生成手順を用意する

ステータス: 完了

## 背景
`mcp/tests/fixtures/tools-list-full.json`(全ツールを直接公開した場合の`tools/list`。遅延ロードの削減率の基準)は、ツールの追加・スキーマ変更のたびに更新が要るが、再生成手順が無く手編集になっている(承認者検索の是正で1プロパティを手編集。キー順がサーバー出力と異なる可能性)。

## 仕様確定事項(実装用)
1. `LazyLoadingTest`(またはフィクスチャ専用の小さなテスト)に、環境変数`UPDATE_FIXTURES=1`のときだけ現行の全ツール(遅延ロードを無効にして全登録した状態)の`tools/list`出力で`tests/fixtures/tools-list-full.json`を上書き生成する処理を足す。通常実行(環境変数なし)は従来どおり比較のみで、ファイルを書き換えない。形式は既存の基準と同じcompact(`json_encode(['tools'=>…], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)`、整形・末尾改行なし。サイズ比較の基準なので整形しない)で、キーはサーバー出力順のまま。再生成を2回しても差分が出ない。「全ツール」は、全スコープの利用者の遅延側24個+直接公開のうち`search_tools`・`execute_tools`を除いた8個(=現行の32ツール。`tools/list`と`search_tools`の出力から組み立て、`tools`配列の順は直接公開→遅延の名前昇順など一意に決める)。
2. 生成後の内容が現在のコミット済みフィクスチャとツール名集合で一致すること(再生成で意図せず増減しない)をテストで確認する。
3. 手編集版は実出力と不一致だったため(`annotations`の欠落、`additionalProperties`の欠落、キー順の差)、実出力の再生成版へ置換する。`approver_user_id`を含む差分はすべて再生成版の内容に従い、git diffでレビューしてコミットする。
4. `mcp/CLAUDE.md`(「`tools/list`が…40%を超えるので」の近く)と`mcp/README.md`に、再生成コマンド(`UPDATE_FIXTURES=1 php artisan test --filter=LazyLoadingTest`)と「ツール追加・スキーマ変更時に実行して差分をレビューする」を追記。

## 対象外
backendの契約フィクスチャ(別機構`UPDATE_CONTRACTS=1`)。

## 実装結果

- 再生成: `UPDATE_FIXTURES=1 php artisan test --filter=LazyLoadingTest`で`mcp/tests/fixtures/tools-list-full.json`を生成(テスト名`test_regenerate_tools_list_full_fixture`、環境変数なしではskip)。2回実行して出力は同一(md5一致)。並びは直接公開8個(`tools/list`の順)→遅延24個(名前昇順)。件数32・名前集合は既存テスト`test_destructive_tools_are_exposed_directly_and_never_deferred`で担保(再生成テストでは別途の名前集合比較を入れていない)。
- 差分の内訳(HEAD版→再生成版): 全32ツールに`annotations`が追加。`inputSchema`から`additionalProperties:false`が消えた(サーバー実出力に含まれないため。手編集版は実出力と不一致だった)。`inputSchema`内のキー順がサーバー実出力の順になった。末尾改行が無くなった(compact・末尾改行なしの仕様どおり)。`approver_user_id`は再生成版の内容で置換。
- サイズ: 13763 → 14380バイト(+617バイト)。`tools/list`の出力は4538バイトで、基準比は 33.0% → 31.6%。
- テスト: 通常の`php artisan test`全件は133件中132件通過・1件skip(再生成テスト)。40%以下のテストは通過。通常実行ではフィクスチャが書き換わらないことを確認済み。
- docs: `mcp/CLAUDE.md`と`mcp/README.md`に再生成コマンドと運用ルールを追記。
- コミットは未実施。
- 追記(2026-12-20): `20261220-tools-list-fixture-removal`で廃止。フィクスチャ`tests/fixtures/tools-list-full.json`と再生成テスト・`UPDATE_FIXTURES`は削除し、`LazyLoadingTest`が実装から全ツール一覧を組み立てて比較する。本節の再生成手順は履歴として残す(現在は無効)。
