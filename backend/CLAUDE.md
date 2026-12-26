# backend/

Laravel API。CQRS + Event Sourcing 風の設計を採用している。設計原則の全体像はリポジトリ
ルートの `CLAUDE.md` と `docs/03-architecture.md` を参照。ユースケース・DBスキーマ・
イベント一覧は `docs/06`〜`docs/17` にある。

## セットアップ

```
cd backend
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite   # ローカル開発はsqlite、本番はMySQL
php artisan migrate --seed
php artisan serve                # http://localhost:8000
php artisan test
```

既存の開発DBは `php artisan migrate:fresh --seed` で作り直す(開発用シーダーが管理者の連携をイベントで作るため。
管理者にランダムなentra_user_idが入った古いDBでは連携が拒否される)。
リリース移行(`events:migrate-release`。本番は実行済み)の実装は削除済みで、`read-models:rebuild`は旧形式の検出による拒否をしない。旧形式のイベントが残る古い開発・ステージング・e2eのDBは`php artisan migrate:fresh --seed`で作り直す(旧実装はコミット`7a1fbea`から参照できる。`docs/27-release-runbook.md` 3.15)。

API仕様書(Swagger UI)の生成手順は `docs/02-tech-stack.md` を参照。

## ディレクトリ構成

```
app/
├── Domain/<DomainName>/       ドメインごとのCQRS+ES実装。詳細は下記
│   ├── Commands/              1コマンド1クラス
│   ├── Events/                1イベント1クラス。短い別名はconfig/event-sourcing.phpへ登録
│   ├── Handlers/               CommandHandler。検証 → イベント追記 → (必要なら)正データ更新
│   ├── Projectors/            Projection Table を再生成可能な形で更新する(あるドメインのみ)
│   └── Services/               ドメインロジック(計算・判定など)
├── Domain/EventSourcing/       CQRS+ESの共通実装(Command/CommandHandler、CommandBus、履歴補正)
├── Http/Controllers/Api/       Projection TableまたはEloquentモデルを読み取り、Commandを発行する
├── Http/Resources/             API レスポンス整形
├── Models/                     Eloquentモデル(正データ用・Projection用の両方をここに置く)
├── Listeners/                  Laravelイベントのリスナー
├── Jobs/                       DBキュー経由のジョブ(Teams通知など)
├── Console/Commands/           cron駆動のバッチ(月次警告・Projection再生成など)
└── Support/                    横断的なユーティリティ(LocalDateTimeなど)

tests/
├── Feature/<DomainName>/       HTTP経由のE2Eに近いテスト。app/Domain/ のグルーピングに合わせる
└── Unit/                       単体テスト

routes/api.php   APIルート定義(単一ファイル)
database/        migrations(タイムスタンプ順、素朴なLaravel構成) / factories / seeders
```

## CQRS + Event Sourcing の実装ルール

- **`stored_events.event_class` はPHPクラス名ではなく短い文字列**(`shift_pattern.created` の
  ような形式)。`config/event-sourcing.php`の`event_class_map`でPHPイベントクラスへ対応付ける。
  `enforce_event_class_map = true`のため、追加イベントの別名登録は必須である。
- ProjectorとReactorはSpatieの`auto_discover_projectors_and_reactors`で自動検出され、イベント
  永続化と同じ処理内で呼ばれる。再生にはSpatie標準の`event-sourcing:replay`を使用する。
- CommandHandlerは検証の上で必ず1つ以上のイベントを`stored_events`に追記する。イベントを
  書かない状態変更は作らない。
- イベント・コマンド・監査ログ・ログ・例外に秘密(パスワード・トークンの値・秘密鍵・APIキー等)を入れない。
  方針と例外の手順は`docs/03-architecture.md` 3.12、判定と許可リストは`App\Domain\EventSourcing\SensitiveKeyPolicy`、
  機械的な検査は`tests/Unit/Architecture/EventPayloadSecretGuardTest.php`。

### spatie/laravel-event-sourcing への移行(完了)

独自`EventStore`、独自Projector contract、`ProjectStoredEvent`は廃止済み。通常のイベント保存と
監査ログ検索はSpatie標準の`stored_events`だけを使用する。`legacy_stored_events`は過去DBとの
スキーマ互換のため残すが、アプリケーションから新規書き込みしない。本番履歴の最終補正は
`docs/32-stored-event-history-normalization.md`を参照する。

## 効率的なコード参照

- 「〇〇ドメインを直す」場合は`app/Domain/<DomainName>/`配下の対象イベント1本分
  (Command/Event/Handler、該当すればProjector)だけを読めば足りる。他ドメインの
  `Domain/`は基本的に読まなくてよい。
- ルーティング・レスポンス形状の確認は`routes/api.php`と該当`Http/Controllers/Api/`
  1ファイルに絞る。
- 横断的な調査(「このイベントを発行している箇所を全部探す」等)はGrepで
  `event_type`文字列を検索する。範囲が広がりそうならExploreサブエージェントに委譲する。
- `add-domain-event`・`add-projection`等のスキルに沿って1ドメイン分完結する実装は、
  対象ドメイン名と参照ファイルを指定してgeneral-purposeサブエージェントに実装自体を
  委譲し、メインの会話コンテキストを消費させない(ルート`CLAUDE.md`参照)。

## テスト

- `tests/Feature/<DomainName>/`は`app/Domain/<DomainName>/`のグルーピングに合わせる。
  ドメイン横断のテスト(監査ログ・Swaggerドキュメント生成など)は`tests/Feature/`直下に置く。
- `php artisan test` で Feature/Unit 両方を実行する。並列実行は `php artisan test --parallel --processes=$(nproc)`(ParaTest。CIの`tests`ジョブと同じ。各プロセスは別々の`:memory:` DBとファイルキャッシュを使う)。
- `php artisan events:export-history-types` は履歴画面に出るイベント種別を `frontend/src/generated/historyEventTypes.ts` へ書き出す(イベント追加後に実行し、生成物をコミットする。`--check` で比較のみ)。PHPUnitの `HistoryEventTypesExporterTest` も生成ファイルの最新性を確かめる。
- 業務ルールと文脈間のイベント連鎖は、UIに依存しないテスト(SQLite+Eloquent可)で網羅する。ルールのテストは
  `tests/Unit/<DomainName>/`、ユースケースの連鎖全体のシナリオテストは`tests/Feature/<DomainName>/`(ルート
  `CLAUDE.md`原則16、`.claude/skills/domain-test`)。

## 開発でよく使うパターン (スキル)

`.claude/skills/` 配下のスキルを、該当する作業の際は必ず参照すること。
利用者に返るメッセージ(`DomainRuleException`・バリデーション・通知文)を書く・直すときは`.claude/skills/ui-writing`
(`docs/35-ui-writing-guidelines.md`)に従う(開発用語・内部IDを出さず、理由と次の行動を書く)。

- `add-domain-event` — 新しいドメインイベント(Command/Event/Projector反映)を追加する
- `add-projection` — 新しいProjection Table + Projector + 再生成コマンドを追加する
- `api-design` — backend APIの仕様(エンドポイント・クエリ・JSON・レスポンス・OpenAPI)の決め方
- `add-workflow-request-type` — 新しい汎用申請種別(申請種別マスタ)を追加する
- `add-notification` — 新しいメール通知種別をDBキュー経由で追加する
- `data-correction` — データ補正・移行(stored_eventsの書き換え・作り直し)。コマンドは`AdminExecutable`にして管理画面の運用コマンドから試し実行・実行できるようにし(CLIだけにしない)、`stored_events`を書き換えるものは`ReadModelRebuildRunService::MAINTENANCE_COMMANDS`に登録、マイグレーションでデータを補正しない
- `attendance-calc-review` — 勤怠集計ロジック変更時のセルフレビューチェックリスト

## 常駐プロセスを前提にしない

XSERVER上ではDB queue + cron前提の`schedule:run`のみで運用する。supervisor常駐worker
などを前提にしない(`docs/02-tech-stack.md`)。
