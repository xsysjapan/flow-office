---
name: add-domain-event
description: Use when adding a new domain event to flow-office's CQRS + Event Sourcing system (e.g. adding a new attendance/workflow/paid-leave state transition). Guides creating the Command, CommandHandler, Event class, and wiring it into stored_events and the relevant Projector, following docs/03-architecture.md.
---

# 新しいドメインイベントを追加する

> 規約: マスター・設定を含む業務情報をイベントで管理するかどうかは CLAUDE.md 原則18・`docs/03-architecture.md` 3.11(CQRS・Event Sourcing 適用規約)に従う。

flow-office は Command → CommandHandler → EventStore (`stored_events`) → Projector →
Projection Table の流れを守る (`docs/03-architecture.md`)。新しい業務イベントを追加する
際は必ずこの順序で実装する。

## 手順

1. **命名を決める**: `<aggregate>.<past_tense_verb>` 形式 (例: `attendance_punch.recorded`,
   `paid_leave.granted`)。既存の一覧は `docs/17-events.md` を参照し、重複や表記ゆれが
   ないか確認する。追加したら `docs/17-events.md` にも追記する。

2. **Command を定義する**: 意図を表す入力オブジェクト。集約ID (aggregate_id) と
   バリデーション対象の値のみを持たせる。副作用を持たせない。

3. **CommandHandler を実装する**:
   - 業務ルールを検証する (例: 締め後は編集不可、有給残数が足りない場合は申請不可など)。
     ルールは `docs/07〜docs/09` の該当ユースケースを確認する。
   - 検証を通過したら、`stored_events` に1件以上のイベントを追記する。
     `aggregate_type` / `aggregate_id` / `version` / `event_type` / `payload` /
     `metadata` / `occurred_at` を必ず埋める。
   - **状態変更をイベント追記なしに行わない**。CommandHandlerの外で直接
     正データ(例: `attendance_days`)を更新する処理を書かない。

4. **正データを更新する**: 集約の「正」テーブル (`docs/16-database-schema.md` の
   「正データ」分類を参照) をイベントと同一トランザクションで更新する。

5. **Projector を更新する**: このイベントが画面表示に影響する場合、対応する
   Projector にハンドラを追加し、Projection Table を更新する。Projection は
   いつでも `stored_events` から再生成できることを確認する
   (再生成コマンドがあれば実行して差分がないか確認する)。

6. **通知が必要なら** `add-notification` スキルを使って通知ジョブをキューイングする。

7. **監査ログとの整合性を確認する**: `docs/15-usecases-admin.md` の UC-M003 は
   `stored_events` を参照する前提。新イベントが監査ログ画面で意味の通る形で
   表示されるか確認する。

## 取消・差戻し系イベントを設計する場合

承認イベントは状態遷移のトリガーに過ぎず、取り消す・書き換える操作は設けない。状態を
巻き戻したいときは既存イベントを消さず、`*.cancelled`/`*.returned`のような新しい別イベント
として`stored_events`に追記する。締め後の巻戻しを許可する場合は権限を限定する。

## 他の文脈のイベントに反応する場合(Reactor)

ルート`CLAUDE.md`原則15。他の文脈の変化には、そのイベントを購読するReactorから自文脈のCommandを発行して反応する
(他文脈の集約・テーブルを直接操作しない)。詳細は`docs/03-architecture.md` 3.10・`docs/29`。

- Reactorから発行するCommandは`bool $viaReactor = false`と`?string $initiatedByUserId`を持ち、起点の操作者は起点の
  イベントのpayloadから引き継ぐ。`viaReactor=true`のHandlerは、対象が既に目的の状態なら何もせず正常終了する(冪等)。
- 既存のイベントに項目を足すときは、null許容・既定値付きにして旧イベントを読めるようにする(必須の引数にしない)。旧データの補正は
  管理画面の運用コマンドで行い、補正前でもログイン・管理画面が動くようにする(`data-correction`の「実行の経路」。ユーザーの指示2026-11-24)。
- Reactorが必要とする値は起点のイベントに持たせ、他文脈のテーブルを読まない(不足する項目はイベントの末尾に既定値付きで追加)。
- 同じイベント内ではProjectorがReactorより先に処理される。Projectorは行が無ければ何もしない(順序非依存。`findOrFail`を使わない)。
- 連鎖全体を通すシナリオテストを書く(`.claude/skills/domain-test`)。

## シーダー・前提データの投入

シーダー(`database/seeders/`)・migration・運用コマンドでReadModel(Projectorが書くテーブル)の行を作るときも、Command(CommandBus)を
発行してイベントを記録する。`Model::create`・`DB::table()->insert`等で直接書かない。直接書いた行はイベントから作り直せず、
ReadModelの作り直しで消える(開発用の管理者・ロールの割り当て・機能の割り当てが消えた)。
- 直接書いてよいのは、Projectorが書かない参照マスタ(`ReadModelTableLister`の対象外。雇用区分・経費区分等)だけ。
- 再実行に耐えるよう、既にあれば何もしない(同じIDやメールで存在を確かめてからCommandを発行する)。
- 先例: 申請種別マスタ(`request_types`。`RequestTypeSeeder`・テストの`tests/Support/CreatesRequestTypes`)は`CreateRequestType`/`UpdateRequestType`のCommandで作る。IDは`code`から決まる`uuid5`なので、既にあれば何もしない(`whereKey(RequestTypeIds::uuid($code))`で存在確認)だけで再実行に耐える。直接書かないことはアーキテクチャテスト`RequestTypesWrittenOnlyByProjectorTest`が検査する。
- 確認:シーダーの後に作り直しの試し実行(`read-models:rebuild --dry-run`)をすると、変更のあるテーブルが0件になる。

## チェックリスト (実装後)

- [ ] `docs/17-events.md` に新イベントを追記した
- [ ] APIの入出力は`api-design`スキルに従っている
- [ ] イベントの真偽値の項目名(camelCase。例: `isOffline`)は`api-design`スキルの「命名」に従っている
- [ ] CommandHandler以外で正データを直接更新している箇所がない
- [ ] イベントを書かずに状態だけ変える経路がない
- [ ] Projectionはイベントから再生成可能 (直接書き換えていない)
- [ ] シーダー・migration・運用コマンドでもReadModelの行をCommand経由で作っている
- [ ] `docs/20-implementation-notes.md` のチェックリストに抵触していない
- [ ] 他文脈のイベントに反応する場合、Reactor経由のCommandが冪等(`viaReactor`)で、他文脈のテーブルを読んでいない
- [ ] 履歴画面に出る接頭辞(`paid_leave_account.` `paid_leave_request.` `special_leave.` `special_leave_account.` `compensatory_leave.` `compensatory_leave_account.` `asset.`)のイベントを足したら `php artisan events:export-history-types` で frontend/src/generated/historyEventTypes.ts を再生成し、frontend/src/utils/statusLabels.ts の表示名・詳細文を足す(足りないと backend のテストと frontend の tsc が失敗する)。新しい履歴画面を作る場合は HistoryEventTypesExporter に接頭辞を足す。
