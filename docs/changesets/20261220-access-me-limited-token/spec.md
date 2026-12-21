# 限定スコープのトークンで `/access/me` が403になる不具合の修正

- 日付: 2026-12-20
- ステータス: 完了

## 原因
`routes/api.php` の `GET /access/me` に `ability:` が無く、グローバルの `EnsureFullAccessOrExplicitAbility`(abilityに`*`を持たないトークンは`ability:`付きルート以外403)で、API連携・MCP連携の限定トークン(`profile:self:read`等)が403になる(実測: 403)。
mcp は `/access/me` で実行時の Feature/Permission を確認し、401/403 を受けると連携を失効させる(`BackendSession::revokeIfBackendRejected`)ため、MCP連携が失効する恐れがある。mcpのテストは `/access/me` を Http::fake しており検知できなかった。

## 決定
- `GET /access/me` を `ability:profile:self:read` で許可する(全連携トークンが必ず持つスコープ。端末トークン等 `profile:self:read` を持たない限定トークンは従来どおり403)。応答は本人の features/permissions のみで、他者の情報は含まない。
- 通常ログイン(`*`)の挙動は変えない。

## テスト
- backend: `profile:self:read` のみのトークンで `/access/me` が200で本人の features/permissions を返す。`punch:self` 等 `profile:self:read` を持たない限定トークンは403のまま。
- backend契約: `/access/me` を限定トークンで呼ぶ契約テスト(`tests/Contracts/mcp`)を既存の ContractRecorder の流儀で追加し、mcp側の Http::fake がその形になることを確認する(可能な範囲)。

## 対象外・影響
- 既に失効した連携は自動では戻らない(再接続が必要)。docs/25 へ注記。
