# リフレッシュ要求の詳細な記録(MCP認可サーバー・DBのみ。画面なし)

ステータス: ユーザー確認待ち
受け入れ条件: [acceptance.md](./acceptance.md)

## 変更要望(原文)
- 「Museからまた切断したそうです。調査方法を教えてください。」
- 「Museの動きが何かの仕様に沿った動きである可能性はありませんか？」「Museへの問い合わせはおそらく意味がないです。…こちらで調査する方法の選択肢を増やす方向でお願いします。」
- 「サーバーログは見に行きづらいのでできればDBに残してください。ただし、画面は不要です。(いずれ削除するので)」

## 背景・目的
本番の記録(2026-12-26): Museは、リフレッシュの成功の3秒後(13:18)・16秒後(19:54)に、更新済みの旧トークンを再送し、再利用検知で系列が失効して切断された。原因が「Museの並行する更新」か「応答のタイムアウトからの再試行」かは、今の`mcp_audit_logs`(時刻・成否・理由・client_id・利用者IDのみ)では判別できない。判別に必要な情報(処理時間・受信と完了の時刻・トークンの世代・接続元)を、DBに残す。

## 区分
- ご依頼: DBに残す・画面は作らない(いずれ削除する前提=一時的な調査用)。
- 私の提案: 記録する項目、専用テーブル、保持期間、削除コマンド。

## 決定事項
1. **専用テーブル `oauth_refresh_attempts`(MCPのDB。追記のみ)**。`mcp_audit_logs` は変えない(監査の既存の見方を保つ)。1リフレッシュ要求(`grant_type=refresh_token`)=1行。バックエンドのDB・イベントには触れない(MCPのDBだけ)。
2. **列**:
   - `id`、`request_id`(`mcp_audit_logs.request_id` と同じ値。突き合わせ用)。
   - `received_at`・`finished_at`(ミリ秒まで。`datetime(3)`)、`duration_ms`(処理全体)、`backend_check_ms`(バックエンド確認の所要。確認しなかった場合はnull)。
   - `outcome`(`success`・`failed`・`revoked`)、`reason`(監査と同じ理由コード)、`http_status`。
   - `client_id`、`mcp_user_id`。
   - `family_id`(提示されたトークンの系列。無ければnull)、`generation`(系列の初代からの世代。初代=0。旧行は不明でnull)。
   - `token_ref`(提示されたリフレッシュトークンのIDのSHA-256の先頭16桁。値そのものは残さない。同じトークンの2回目以降を突き合わせるため)、`new_token_ref`(成功時に発行した後継の同様の印)。
   - `presented_state`(提示時の行の状態: `active`・`rotated`・`revoked`・`expired`・`unknown`)、`seconds_since_used`(`rotated` だった場合、その行が入れ替えられてから経った秒。小数3桁)。
   - `inflight_same_token`(受信時に、同じ `token_ref` で処理中の要求の数。同時要求の判別用。取れなければnull)。
   - `remote_ip`、`forwarded_for`(先頭の1つ)、`user_agent`(255字まで)、`http_protocol`(`HTTP/1.1` 等)、`connection_header`、`content_length`。
3. **処理時間の測り方**: `received_at` は、`/oauth/token` のミドルウェアの先頭(リクエストの受信時刻。`LARAVEL_START`が使えれば、それ)。`finished_at` は応答生成後。バックエンド確認の所要は、`BackendLinkChecker` の呼び出しの前後で測る。
4. **同時要求の判別**: 同じ `token_ref` の要求を、キャッシュ(既存のキャッシュストア。無ければDB)に短い期間(60秒)数え、受信時の件数を `inflight_same_token` に残す。完了で減らす。取れなくても要求は止めない。
5. **記録の失敗は応答を変えない**(例外は握りつぶして `report()`)。応答のステータス・本文は、記録の追加で変わらない。
6. **秘密は残さない**: トークン・リフレッシュトークン・`client_secret`・リクエスト本文は残さない(`token_ref` は一方向の短い印。逆算できない)。
7. **保持と削除**: 30日で自動削除する(スケジュールするコマンド `mcp:prune-refresh-attempts`。既存のスケジューラの流儀に合わせる)。調査が終わったらテーブルごと削除できるよう、他のテーブルから参照しない(外部キーなし)。
8. **画面は作らない**。見方は、運用手順書(docs/27)にSQL例として載せる(同時要求か再試行かを判別するSQLを含む)。
9. 変えないもの: リフレッシュの検証・ローテーション・再利用検知・応答・`mcp_audit_logs` の既存の記録。

## 判別のしかた(運用手順書に載せる内容)
- **応答のタイムアウトからの再試行**: 初回成功の `duration_ms` が大きい(Museの待ち時間を超える)。再送の `received_at` が、初回の `finished_at` の直前か、それ以降。再送の `seconds_since_used` が、初回の `duration_ms` に近い。
- **並行する更新**: 同じ `token_ref` の2要求の `received_at` がほぼ同時(`finished_at` の前に始まる)。`inflight_same_token` が1以上。
- **古い保存の再送**: 初回の完了後に、十分な間をおいて再送(`seconds_since_used` が数十秒以上)。`user_agent`・`remote_ip` が初回と違えば、別のワーカーの可能性。

## 受け入れ条件
[acceptance.md](./acceptance.md)

## 対象外
- 画面(管理画面・API)。
- `/mcp` の401の記録(別の変更セット)。
- 猶予期間・再利用の扱いの変更。
- アクセストークンでの要求の記録。

## ドキュメントへの影響
- docs/27(リフレッシュの調査手順に、このテーブルの見方とSQL)。docs/25(監査の項に、1行の参照)。

## 実装対象
- mcp: マイグレーション、`OauthRefreshAttempt` モデル、`AuditRefreshGrant`(または並ぶ新しいミドルウェア)での記録、`BackendCheckedRefreshTokenGrant` からの属性の受け渡し、削除コマンドとスケジュール、テスト。
- backend・frontend は変更しない。
