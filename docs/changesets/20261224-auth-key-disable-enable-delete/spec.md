# 認証キーを「無効化(有効化できる)」と「削除(一覧から消える)」に分ける

- 日付: 2026-12-24
- ステータス: 完了(ユーザー指示 2026-12-24「無効化と削除に分けてください。無効化したものは有効化でき、削除したら一覧から消してください。他の機能でも基本的にそのようにしてください」)
- 置き換える変更セット: `20261224-hide-disabled-authentication-keys`(「無効化=恒久で一覧から消える」を、本変更セットで「無効化=有効化できる・削除=消える」に改める。旧仕様は残さない)

## 1. 事実
- 認証キーの状態は`active`・`suspended`・`disabled`。`suspended`にする操作は無く、再開もできない(実装は無効化のみ)。直前の変更で`disabled`は一覧から消えるようにした。
- 端末(`devices`)は既に無効化(disable)・有効化(enable)・失効・削除(`deleted_at`)の形で、本基準と同じ構造。
- 同じキー値の登録は、他ユーザーの有効な行だけを拒否する(`IssueAuthenticationKeyHandler`)。
- 外部の先例: 元に戻せる停止は「無効化」、恒久は「削除・失効」(Google Cloud・FIDO2トークン管理等)。「一時停止」は一般的でない。

## 2. 決定
| # | 論点 | 決定 | 理由 |
|---|---|---|---|
| 1 | 状態 | `active`と`disabled`の2つ。`suspended`は廃止(型・定数・バッジ・文言から削除)。削除は状態でなく`deleted_at`(論理削除。端末と同じ)で表す | ユーザーの指示・基準§2.30 |
| 2 | 操作 | 無効化(`active`→`disabled`)、有効化(`disabled`→`active`)、削除(`active`または`disabled`→削除済み)。削除済みは有効化できない(新しく登録する) | 同上 |
| 3 | Command/イベント | `DisableAuthenticationKey`(既存。`authentication_key.disabled`)、`EnableAuthenticationKey`(新。`authentication_key.enabled`: enabledByUserId・enabledAt)、`DeleteAuthenticationKey`(新。`authentication_key.deleted`: deletedByUserId・deletedAt)。集約は既に同じ状態なら何も記録しない(冪等)。削除済みへの無効化・有効化・削除は`DomainRuleException`(422) | 原則1・2・17。1回の呼び出し=1 Command |
| 4 | API | `POST /authentication-keys/{id}/disable`(既存)、`POST /authentication-keys/{id}/enable`、`DELETE /authentication-keys/{id}`。権限は既存の無効化と同じ判定(本人または`authentication_key`の管理権限。Controllerで既存の判定を共通化して使う) | 一貫性 |
| 5 | 一覧 | 3つの一覧(`indexMine`・`indexForUser`・端末管理者モードUC-D006)は`deleted_at`が付いた行を返さない。`disabled`は返す(前の変更の「disabledを除外」は取り消す。旧仕様を残さない) | 基準§2.30-3 |
| 6 | 有効化の検証 | 有効化するとき、同じ`(key_type, key_hash)`で有効かつ削除されていない行が(他ユーザーでも同じユーザーでも)既に存在する場合は、`DomainRuleException`で拒否する(「同じ認証キーが既に有効です。」)。登録時の重複判定は`deleted_at`が付いた行・`disabled`の行を除外する(既存の「有効な行」のまま。`deleted_at`を考慮する) | 同じ値で複数の有効行ができるのを防ぐ |
| 7 | 身元解決 | `AuthenticationKeyResolver`は`status='active'`かつ`deleted_at`が空かつ有効期間内のみ(`deleted_at`の条件を追加) | UC-A012 |
| 8 | 既存データ | 既存の`disabled`の行は、`disabled`のまま(一覧に出て、有効化・削除できる)。`suspended`の行があれば`disabled`として扱う(実装上作られないが、型を2値にするため、Projectorのリビルド・読み取りで`suspended`が来ても落ちないこと。データ移行は不要)。`authentication_keys`に`deleted_at`(nullable)を追加するマイグレーション | 旧仕様を残さない・データの意味を変えない |
| 9 | リビルド | Projectorは`enabled`で`status='active'`、`deleted`で`deleted_at`を設定。リビルドで同じ結果になる | 原則2 |
| 10 | 画面(`AuthenticationKeysPanel`) | 有効な行=「有効」バッジ+「無効化」「削除」、無効な行=「無効」バッジ+「有効化」「削除」。削除は確認ダイアログ(破壊的操作)。無効化は確認なし(元に戻せる)または既存の確認を維持。成功後は一覧を再取得(削除した行は消え、無効化した行は「無効」で残る)。文言: 無効化=「無効化しました」、有効化=「有効化しました」、削除=「削除しました」。「一時停止」の文言は無くす | 基準§2.30-5 |
| 11 | 他の機能 | 端末は適合済み。連携(API・MCP)の「停止」は元に戻せない失効=基準の「削除」に相当し、一覧から消える。連携の「無効化・有効化」は作らない(必要になったときに足す)。祝日カレンダーソースなど他の無効化を持つ一覧は、本変更では変更しない。基準は§2.30に記録し、今後の新規機能・変更に適用する | ユーザーの指示範囲(「基本的に」=基準化)と実装規模 |

## 3. 対象外
`suspended`の再開、連携の無効化・有効化、管理者の「削除済みを表示」、履歴画面への追加、他の一覧。

## 4. ドキュメントへの影響
- `.claude/skills/ui-interaction-patterns/SKILL.md` §2.30(改訂済み)。
- docs/24: 画面の記述(無効化・有効化・削除)、UC・状態(`active`/`disabled`+論理削除)。docs/17: `authentication_key.enabled`・`authentication_key.deleted`。docs/16: `authentication_keys.deleted_at`。
- `docs/changesets/20261224-hide-disabled-authentication-keys/spec.md`: 冒頭に「`20261224-auth-key-disable-enable-delete`で置き換え」と注記。

## 5. 受け入れ条件・テスト
- [ ] 無効化→有効化で`active`に戻り、打刻の身元解決が再び使える。無効化中は使えない。
- [ ] 削除すると3つの一覧から消え、行・`deleted_at`・イベントは残る。削除済みの有効化・無効化は422。身元解決は使えない。
- [ ] 同じ値の有効な行がある状態で有効化すると422。削除した値は再登録できる。
- [ ] 既に同じ状態への操作は冪等(イベントを重ねない)。
- [ ] Projectorのリビルドで同じ結果。`suspended`の行が来ても落ちない。
- [ ] 権限: 本人・管理者は操作可、他人は不可(既存の無効化と同じ)。
- [ ] frontend: バッジ・ボタンの出し分け、削除の確認、各操作後の再取得。全テスト・tsc・oxlint。

> 訂正(2026-12-24): 決定8の「`suspended`を`disabled`として読み替える」は、旧コードに`suspended`の書き手が無く存在しえないため不要。読み替えは`20261224-remove-legacy-suspended-compat`で削除した。
