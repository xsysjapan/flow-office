# 認証キーの旧`suspended`の読み替えを削除する

ステータス: 完了(ユーザー指示 2026-12-24「プログラムの仕様が変わった場合は過去に遡ってイベントを修正するのが正しい運用です。ルールを見直してください」)

## 変更要望(原文)
「違います。プログラムの仕様が変わった場合は過去に遡ってイベントを修正するのが正しい運用です。ルールを見直してください」
(前提の質問: 「イベントの補正と、ReadModelの再作成は不要ということですか?」)

## 背景・目的
`20261224-auth-key-disable-enable-delete`の決定8で「旧`suspended`の行は`disabled`として読み替える」互換コードを入れた(`AuthenticationKeyStatus::normalize`、リソース・ハンドラ・テスト)。これは`data-correction`の「旧系統の読み替えを残さず、過去のイベントを作り直す」とユーザーの「旧仕様を残す必要はありません」に反する。

## 調査(旧コードの確認)
- 旧(`origin/main`)で`authentication_keys.status`に書く経路は`AuthenticationKeyProjector`のみ(Issued→`active`、Disabled→`disabled`)。`suspended`は定数だけで書き手が無い。→ 本番の`stored_events`にもReadModelにも`suspended`は**存在しえない**。
- 連携の旧「停止」は`application_integration.revoked`のまま(意味不変)。`reason`は任意項目で旧イベントは`null`(事実が不明なので過去へ補完しない)。→ イベントの作り直しは不要。

## 決定
| # | 論点 | 決定 | 理由 |
|---|---|---|---|
| 1 | 互換コード | `AuthenticationKeyStatus::SUSPENDED`と`normalize`を削除。リソース・`EnableAuthenticationKeyHandler`は`status`をそのまま扱う。`suspended`を前提にしたテスト2件を削除 | 存在しえない値のための読み替えは仕様を濁す |
| 2 | 移行 | 作らない(存在しえないため)。デプロイ前に`SELECT status,COUNT(*) FROM authentication_keys GROUP BY status`で`active`・`disabled`だけであることを確認(想定外があれば`data-correction`に従い原因を調べる) | |
| 3 | ルール | `changeset`スキルに「仕様変更が過去のデータに及ぼす影響」を必須項目として追加、`delegate-implementer`に「読み替えを実装させない」を追加(実施済み) | 再発防止 |
| 4 | 旧変更セット | `20261224-auth-key-disable-enable-delete`の決定8を本変更セットで訂正する旨を追記 | |

## 受け入れ条件
- [x] `suspended`・`normalize`が`backend/app`・`backend/tests`のauth key関連から消える(他の`account_status`の`suspended`は別物で残す)。
- [x] backend全件が通る。
