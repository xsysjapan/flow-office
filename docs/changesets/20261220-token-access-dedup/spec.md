# 「フルアクセストークンか」の判定を1か所に一元化する(リファクタ)

ステータス: 完了

## 背景
承認者検索の是正(`20261220-approver-search-hardening`)で`UserSearchResource::isLimitedApproverSearch`を追加した結果、`Controller::currentTokenHasFullAccess`(`backend/app/Http/Controllers/Controller.php:40`)と「Sanctumトークンがability`*`か(トークン無し・セッション・actingAsはフル扱い)」の判定が重複した。

## 仕様確定事項(実装用)
1. 判定の実体を1か所に置く: `App\Support\TokenAccess::hasFullAccess(Request $request): bool`(`backend/app/Support/`の既存配置慣習に従う。無ければ作成)。ロジックは現行と同一(`$token === null || !method_exists($token,'can') || $token->can('*')`)。
2. `Controller::currentTokenHasFullAccess`は`TokenAccess::hasFullAccess`へ委譲(既存の呼び出し元5箇所は変更しない)。`UserSearchResource::isLimitedApproverSearch`は`! TokenAccess::hasFullAccess($request)`へ委譲(メソッドは残し、既存テスト・呼び出しを維持)。
3. 挙動は一切変えない。テスト: `TokenAccess`の単体テスト(セッション/トークン無し・`['*']`・限定能力・`can`を持たないトークンの4パターン)を追加し、既存テストが無修正で通ること(backend全件)。

## 実装結果(2026-12-20)
`TokenAccess::hasFullAccess`へ一元化。backend全件2754件成功。挙動変更なし。
