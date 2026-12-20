# 承認者候補検索の是正(部署・役職検索・名簿漏えい防止・UUID検証)

ステータス: 完了

## 背景(全体レビュー 2026-12-20 の指摘1・3・6)
1. `list_approver_candidates`は氏名・部署・役職で検索できると説明しているが、backend`GET /users/search`の`q`は氏名・メールにしか一致せず、部署・役職の検索が空になる。`truncated`/`total_matched`もメールだけの一致を含み、実際の返却件数と食い違う。
3. `approver:search`スコープのトークンは`/users/search`で`q`・`ids`・`permission`を自由に指定でき、メールも返るため、社員名簿(氏名・メール・部署)を引き出せる。
6. mcp`submit_monthly_attendance`の`approver_user_id`にUUID検証がなく、空文字・氏名などがそのままbackendへ送られる。

## 仕様確定事項(実装用)
### backend(`UserController::search`、`UserSearchResource`)
1. `q`は`name`・`email`に加え`department`・`job_title`にも部分一致(OR)する。全呼び出し元に適用(UserPickerは部署・役職でも探せるようになる)。
2. **スコープ限定トークンの扱い**: 現在のトークンが`*`能力を持たない(= `approver:search`等の限定スコープのトークン)場合、次を強制する。(a)`permission=approval.execute`かつ`matches_any_scope=true`に固定(リクエスト値は無視)、(b)`ids`は無視、(c)`q`は`name`・`department`・`job_title`にのみ一致(メールには一致させない)、(d)レスポンスに`email`を含めない(キー自体を出さない)。`*`能力のトークン(Web)の挙動は1以外変えない(メールも返す)。
3. `UserSearchResource`は、限定トークンのときだけ`email`を省く。判定は1か所(コントローラまたはResource内の1メソッド)に置き、テストで直接呼べるようにする。
4. 契約フィクスチャ`backend/tests/Contracts/mcp/users_search*.json`を`UPDATE_CONTRACTS=1`で更新(emailが消える・クエリが固定値になる)。OpenAPI注記・docs/25の`approver:search`説明・docs/16に上記を追記。
5. テスト(PHPUnit): 部署・役職でヒット/限定トークンでemailが出ない/限定トークンで`permission`・`ids`を指定しても承認権限者以外が返らない/限定トークンでメール文字列だけの`q`は0件/`*`トークンは従来どおりemailを返す。

### mcp
6. `ListApproverCandidates`はbackendが氏名・部署・役職で絞り・emailを返さなくなるため、PHP側の再フィルタ(`matchesNameOrDepartment`)を廃止し、`meta.total`を`total_matched`、`total > PER_PAGE`を`truncated`にする。返却項目はid・name・department・job_titleのまま(emailがあっても返さない=防御として維持)。UseCaseテスト・契約フィクスチャ駆動のシナリオを更新し、部署名のみで検索するケースを追加。
7. `SubmitMonthlyAttendanceTool`: `approver_user_id`は`nullable|uuid`でバリデーション(`rules()`とスキーマ`format`の両方)。空文字は null として扱う(use caseへ渡す前に正規化)。UUIDでない値はツール側で「承認者IDが不正です。`list_approver_candidates`で調べた候補のIDを指定してください」と返し、backendへは送らない。ToolテストとUseCaseテストを追加。

## 対象外(記録のみ・先送り)
- 指摘4: `MCP_CONFIRM_SUBMIT=direct`で提出した場合の監査ログ記録(原則11の改訂=`20261220-input-source-display`確定後に扱う)。
- 指摘5: 再提出時に前回の承認者が権限を失っている場合の422(各再提出経路が承認者を指定できるかの調査が必要。別件)。

## ドキュメントへの影響
docs/25(`approver:search`・`list_approver_candidates`)、docs/16(該当あれば)、OpenAPI注記。

## 実装結果(2026-12-20)
- backend: `/users/search`の`q`を部署・役職にも一致。限定トークン(`*`なし)は承認権限者に固定・`ids`無視・メール非一致・`email`キー非表示(判定`UserSearchResource::isLimitedApproverSearch`)。全件2750件成功。
- CI不具合(同日): 契約フィクスチャのページネーションURLが`APP_URL`依存(CIはlocalhost:8000)で4件失敗していた。`ContractRecorder`でorigin(スキーム+ホスト+ポート)を`{base_url}`へ正規化。`APP_URL`あり・なし両方で通過。
- mcp: 再フィルタ廃止、`approver_user_id`をnullable|uuid(空文字はnull)に。132件成功。
- 実装時の判断: 限定トークンでも`permission`等のバリデーションは従来どおり(不正UUIDの`ids`は422)。`isLimitedApproverSearch`とController内の`currentTokenHasFullAccess`の判定が重複(将来一元化)。`tools-list-full.json`は手動で1プロパティ更新(再生成手順なし)。
