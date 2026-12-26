# 連携の失効後、ReadModelの personal_access_token_id を再生でも空にする(不具合修正)

ステータス: 実装中
受け入れ条件: [acceptance.md](./acceptance.md)

## 変更要望(原文)
- 本番の打刻移行(時刻指定の区別)が「作り直しで打刻以外のReadModelが変わりました(application_integrations, attendance_punches)」で止まった。診断は「application_integrations: 内容が違う行 2件、違った列: personal_access_token_id」。
- 「トークンID食違いの修正もお願いします」(2026-12-26)

## 原因
- 連携を失効すると `RevokeIntegrationHandler` が認証トークン(Sanctum)を削除し、DBの外部キー `nullOnDelete` により `application_integrations.personal_access_token_id` が**イベントなしで**NULLになる。
- `IntegrationProjector` の Revoked の再生はこの列を触らないため、作り直し(イベントからの再生)では旧IDが残り、ライブ(NULL)と食い違う(原則2違反: ReadModelがイベントだけで再現できない)。
- 同じ食い違いは、再発行の後に失効した連携でも起きる。無効化(disable)ではトークンを消さないので起きない。

## 変更内容
- `IntegrationProjector` の `ApplicationIntegrationRevoked` の再生で、`personal_access_token_id` を NULL にする。
- 過去のイベントは変えない(失効イベントが「トークンを消した」ことの記録であり、再生の解釈だけを直す)。データ移行・補正は不要。ライブの値(外部キーによるNULL)はすでにNULLで、再生と一致する。
- `ChangeIntegrationScopesHandler` など、列がNULLの連携を扱う既存の処理は変えない。

## 対象外
- 外部キー `nullOnDelete` への依存の見直し(列の削除・イベントにIDを持たせる案は採らない。過去イベントに値がなく、読み替えになるため)。
- 作り直しの指紋の仕組みの変更。

## 過去データ
影響なし。過去の失効イベントは、再生すると列がNULLになり、現在の本番(NULL)と一致する。再発行→失効の順の連携も同じ。
