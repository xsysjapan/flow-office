#!/usr/bin/env bash
# deploy/scripts/setup-mcp-env.sh の検証。サーバーには触れず、一時ディレクトリだけを使う。
# 使い方: bash deploy/scripts/setup-mcp-env.test.sh   (全件合格で終了コード0、1件でも失敗すれば1)
set -uo pipefail

SCRIPT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/setup-mcp-env.sh"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

APP_URL="https://example.com/flow-office"
PASS=0
FAIL=0

ok() { PASS=$((PASS + 1)); echo "ok - $1"; }
ng() { FAIL=$((FAIL + 1)); echo "NG - $1"; }

# check_eq <label> <got> <want>
check_eq() {
  if [ "$2" = "$3" ]; then ok "$1"; else ng "$1 (got: $2, want: $3)"; fi
}

# 値(最後に現れるKEY=行)。無ければ空
val() { grep -E "^$2=" "$1" 2>/dev/null | tail -n 1 | cut -d= -f2- || true; }

# キーが存在するか(yes/no)
present() { if grep -qE "^$1=" "$2" 2>/dev/null; then echo yes; else echo no; fi; }

# 新しいBASE_DIRを作る。引数はmcp/.envへ追記する行(例: MCP_DCR_ENABLED=false)
new_env() {
  local name="$1" line
  shift
  BASE="$WORK/$name"
  mkdir -p "$BASE/shared/mcp" "$BASE/shared/backend"
  MCP="$BASE/shared/mcp/.env"
  BACKEND="$BASE/shared/backend/.env"
  printf 'APP_NAME=flow-office-mcp\n' > "$MCP"
  printf 'APP_NAME=flow-office\n' > "$BACKEND"
  for line in "$@"; do printf '%s\n' "$line" >> "$MCP"; done
}

# 実行。RC(終了コード)とOUT(標準出力+標準エラー)を設定する
run() {
  OUT="$(bash "$SCRIPT" "$@" 2>&1)"
  RC=$?
}

# 書き換え前後の比較用スナップショット
snapshot() {
  cp "$MCP" "$WORK/mcp.snap"
  cp "$BACKEND" "$WORK/backend.snap"
}
unchanged() {
  cmp -s "$MCP" "$WORK/mcp.snap" && cmp -s "$BACKEND" "$WORK/backend.snap"
}
# 共有シークレット(MCP_LINK_*)が書き換え前と同じか
secrets_unchanged() {
  [ "$(val "$MCP" MCP_LINK_REQUEST_KEY)" = "$SEC_REQ" ] &&
    [ "$(val "$MCP" MCP_LINK_SHARED_SECRET)" = "$SEC_SHARED" ] &&
    [ "$(val "$BACKEND" MCP_LINK_REQUEST_KEY)" = "$SEC_REQ" ] &&
    [ "$(val "$BACKEND" MCP_LINK_SHARED_SECRET)" = "$SEC_SHARED" ]
}
remember_secrets() {
  SEC_REQ="$(val "$MCP" MCP_LINK_REQUEST_KEY)"
  SEC_SHARED="$(val "$MCP" MCP_LINK_SHARED_SECRET)"
}
# mcp/.envのバックアップ数(.env.bak.<日時>。先頭が'.'のためglobで数える)
backup_count() {
  local f n=0
  for f in "$BASE/shared/mcp"/.env.bak.*; do
    [ -e "$f" ] && n=$((n + 1))
  done
  echo "$n"
}

# ---------- DCR_MODE=unchanged(DCRの両キーに触れない) ----------

new_env u1
run "$BASE" "$APP_URL" false unchanged ""
check_eq "U1 unchanged: exit 0" "$RC" 0
check_eq "U1 unchanged: MCP_DCR_ENABLED is not written" "$(present MCP_DCR_ENABLED "$MCP")" no
check_eq "U1 unchanged: MCP_REDIRECT_DOMAINS is not written" "$(present MCP_REDIRECT_DOMAINS "$MCP")" no
check_eq "U1 unchanged: MCP_ENABLED is set" "$(val "$MCP" MCP_ENABLED)" true

new_env u2 "MCP_DCR_ENABLED=true" "MCP_REDIRECT_DOMAINS=https://claude.ai"
run "$BASE" "$APP_URL" false unchanged ""
check_eq "U2 unchanged with existing DCR keys: exit 0" "$RC" 0
check_eq "U2 unchanged: existing MCP_DCR_ENABLED kept" "$(val "$MCP" MCP_DCR_ENABLED)" true
check_eq "U2 unchanged: existing MCP_REDIRECT_DOMAINS kept" "$(val "$MCP" MCP_REDIRECT_DOMAINS)" https://claude.ai

new_env u3
run "$BASE" "$APP_URL" false unchanged "*"
check_eq "U3 unchanged: redirect_domains is not validated (exit 0)" "$RC" 0
check_eq "U3 unchanged: MCP_REDIRECT_DOMAINS is not written" "$(present MCP_REDIRECT_DOMAINS "$MCP")" no

# ---------- DCR_MODE=true(有効化・検証・設定) ----------

# dcr_enabled=true・redirect_domains空: 成功し、MCP_REDIRECT_DOMAINSには触れない(既定オリジンを使う)
new_env n1 "MCP_DCR_ENABLED=false"
run "$BASE" "$APP_URL" false unchanged "" # シークレットを先に作る
remember_secrets
run "$BASE" "$APP_URL" false true ""
check_eq "N1 true + empty redirect_domains: exit 0" "$RC" 0
check_eq "N1 true + empty: MCP_DCR_ENABLED=true" "$(val "$MCP" MCP_DCR_ENABLED)" true
check_eq "N1 true + empty: MCP_REDIRECT_DOMAINS not written" "$(present MCP_REDIRECT_DOMAINS "$MCP")" no
check_eq "N1 true + empty: shared secrets unchanged" "$(secrets_unchanged && echo yes)" yes
check_eq "N1 true + empty: backend env not touched" "$(val "$BACKEND" MCP_LINK_REQUEST_KEY)" "$SEC_REQ"

new_env n2 "MCP_DCR_ENABLED=false" "MCP_REDIRECT_DOMAINS=https://claude.ai"
run "$BASE" "$APP_URL" false unchanged ""
remember_secrets
run "$BASE" "$APP_URL" false true ""
check_eq "N2 true + empty with an existing value: exit 0" "$RC" 0
check_eq "N2 true + empty: existing MCP_REDIRECT_DOMAINS kept as is" "$(val "$MCP" MCP_REDIRECT_DOMAINS)" https://claude.ai
check_eq "N2 true + empty: shared secrets unchanged" "$(secrets_unchanged && echo yes)" yes

new_env t1
run "$BASE" "$APP_URL" false true "https://agent.meta.ai"
check_eq "T1 true: exit 0" "$RC" 0
check_eq "T1 true: MCP_DCR_ENABLED=true" "$(val "$MCP" MCP_DCR_ENABLED)" true
check_eq "T1 true: MCP_REDIRECT_DOMAINS set" "$(val "$MCP" MCP_REDIRECT_DOMAINS)" https://agent.meta.ai
check_eq "T1 true: backup created before writing" "$(backup_count)" 1
check_eq "T1 true: log shows MCP_REDIRECT_DOMAINS 設定" "$(grep -c 'MCP_REDIRECT_DOMAINS: 設定' <<< "$OUT")" 1

secret="$(val "$MCP" MCP_LINK_REQUEST_KEY)"
check_eq "T2 shared secret is non-empty and matches backend" "$([ -n "$secret" ] && [ "$secret" = "$(val "$BACKEND" MCP_LINK_REQUEST_KEY)" ] && echo yes)" yes
if [ -n "$secret" ] && ! grep -qF -- "$secret" <<< "$OUT"; then ok "T2 log does not contain the secret value"; else ng "T2 log does not contain the secret value"; fi

remember_secrets
run "$BASE" "$APP_URL" false true "https://agent.meta.ai"
check_eq "T3 rerun with the same values: exit 0" "$RC" 0
check_eq "T3 rerun: log shows MCP_DCR_ENABLED 維持" "$(grep -c 'MCP_DCR_ENABLED: 維持' <<< "$OUT")" 1
check_eq "T3 rerun: MCP_REDIRECT_DOMAINS kept" "$(val "$MCP" MCP_REDIRECT_DOMAINS)" https://agent.meta.ai
check_eq "T3 rerun: shared secrets kept" "$(secrets_unchanged && echo yes)" yes

new_env t4
run "$BASE" "$APP_URL" false true "https://claude.ai,https://agent.meta.ai/"
check_eq "T4 multiple origins with a trailing slash: exit 0" "$RC" 0
check_eq "T4 trailing slash is removed" "$(val "$MCP" MCP_REDIRECT_DOMAINS)" "https://claude.ai,https://agent.meta.ai"

# DCRだけの更新(overwrite=false): 既存のDCR値が違っても更新され、シークレットには触れない
new_env t5 "MCP_DCR_ENABLED=false"
run "$BASE" "$APP_URL" false unchanged "" # シークレットを先に作る(空からの初回設定)
remember_secrets
run "$BASE" "$APP_URL" false true "https://agent.meta.ai"
check_eq "T5 DCR-only update (overwrite=false, existing false): exit 0" "$RC" 0
check_eq "T5 DCR-only update: MCP_DCR_ENABLED=true" "$(val "$MCP" MCP_DCR_ENABLED)" true
check_eq "T5 DCR-only update: MCP_REDIRECT_DOMAINS set" "$(val "$MCP" MCP_REDIRECT_DOMAINS)" https://agent.meta.ai
check_eq "T5 DCR-only update: shared secrets not regenerated" "$(secrets_unchanged && echo yes)" yes

new_env t6 "MCP_DCR_ENABLED=true" "MCP_REDIRECT_DOMAINS=https://claude.ai"
run "$BASE" "$APP_URL" false unchanged "" # シークレットを先に作る
remember_secrets
run "$BASE" "$APP_URL" false true "https://agent.meta.ai"
check_eq "T6 redirect change (overwrite=false): exit 0" "$RC" 0
check_eq "T6 redirect change: MCP_REDIRECT_DOMAINS updated" "$(val "$MCP" MCP_REDIRECT_DOMAINS)" https://agent.meta.ai
check_eq "T6 redirect change: shared secrets not regenerated" "$(secrets_unchanged && echo yes)" yes

# overwrite=trueは従来どおり共有シークレットを再生成する(DCRの値とは独立に作用する)
new_env t7 "MCP_DCR_ENABLED=false"
run "$BASE" "$APP_URL" false unchanged ""
remember_secrets
run "$BASE" "$APP_URL" true true "https://agent.meta.ai"
check_eq "T7 overwrite=true: exit 0" "$RC" 0
check_eq "T7 overwrite=true: shared secret regenerated" "$([ "$(val "$MCP" MCP_LINK_REQUEST_KEY)" != "$SEC_REQ" ] && echo yes)" yes
check_eq "T7 overwrite=true: both files hold the same secret" "$([ "$(val "$MCP" MCP_LINK_REQUEST_KEY)" = "$(val "$BACKEND" MCP_LINK_REQUEST_KEY)" ] && echo yes)" yes

# ---------- DCR_MODE=false(無効化。MCP_REDIRECT_DOMAINSは触れない) ----------

new_env f1 "MCP_DCR_ENABLED=true" "MCP_REDIRECT_DOMAINS=https://claude.ai"
run "$BASE" "$APP_URL" false unchanged ""
remember_secrets
run "$BASE" "$APP_URL" false false ""
check_eq "F1 false: exit 0" "$RC" 0
check_eq "F1 false: MCP_DCR_ENABLED=false" "$(val "$MCP" MCP_DCR_ENABLED)" false
check_eq "F1 false: MCP_REDIRECT_DOMAINS untouched" "$(val "$MCP" MCP_REDIRECT_DOMAINS)" https://claude.ai
check_eq "F1 false: shared secrets untouched" "$(secrets_unchanged && echo yes)" yes

new_env f2
run "$BASE" "$APP_URL" false false ""
check_eq "F2 false on a fresh env: exit 0" "$RC" 0
check_eq "F2 false: MCP_DCR_ENABLED=false written" "$(val "$MCP" MCP_DCR_ENABLED)" false
check_eq "F2 false: MCP_REDIRECT_DOMAINS not written" "$(present MCP_REDIRECT_DOMAINS "$MCP")" no

# ---------- 管理内部API(MCP_ADMIN_SHARED_SECRET・backendのMCP_ADMIN_BASE_URL) ----------

admin_secret() { val "$1" MCP_ADMIN_SHARED_SECRET; }

new_env ad1
run "$BASE" "$APP_URL" false unchanged ""
check_eq "AD1 fresh: exit 0" "$RC" 0
check_eq "AD1 fresh: MCP_ADMIN_SHARED_SECRET set in mcp" "$([ -n "$(admin_secret "$MCP")" ] && echo yes)" yes
check_eq "AD1 fresh: same MCP_ADMIN_SHARED_SECRET in backend" "$(admin_secret "$MCP")" "$(admin_secret "$BACKEND")"
check_eq "AD1 fresh: admin secret differs from MCP_LINK_SHARED_SECRET" "$([ "$(admin_secret "$MCP")" != "$(val "$MCP" MCP_LINK_SHARED_SECRET)" ] && echo yes)" yes
check_eq "AD1 fresh: MCP_ADMIN_BASE_URL in backend = APP_URL/mcp" "$(val "$BACKEND" MCP_ADMIN_BASE_URL)" "$APP_URL/mcp"
check_eq "AD1 fresh: MCP_ADMIN_BASE_URL not written to mcp" "$(present MCP_ADMIN_BASE_URL "$MCP")" no
check_eq "AD1 fresh: the admin secret value is not in the log" "$(grep -cF -- "$(admin_secret "$MCP")" <<< "$OUT")" 0

ad_secret="$(admin_secret "$MCP")"
run "$BASE" "$APP_URL" false unchanged ""
check_eq "AD2 rerun: exit 0" "$RC" 0
check_eq "AD2 rerun: admin secret kept" "$(admin_secret "$MCP")" "$ad_secret"
check_eq "AD2 rerun: backend admin secret kept" "$(admin_secret "$BACKEND")" "$ad_secret"

# 既存の本番を想定: 既存のMCP_LINK_*だけがある(MCP_ADMIN_*は無い)。新しいキーだけが追加され、既存の連携シークレットは変わらない
new_env ad3
printf 'MCP_LINK_REQUEST_KEY=existing-request-key-value\nMCP_LINK_SHARED_SECRET=existing-link-secret-value\n' >> "$MCP"
printf 'MCP_LINK_REQUEST_KEY=existing-request-key-value\nMCP_LINK_SHARED_SECRET=existing-link-secret-value\n' >> "$BACKEND"
run "$BASE" "$APP_URL" false unchanged ""
check_eq "AD3 existing install: exit 0" "$RC" 0
check_eq "AD3 existing install: MCP_LINK_REQUEST_KEY kept" "$(val "$MCP" MCP_LINK_REQUEST_KEY)" existing-request-key-value
check_eq "AD3 existing install: MCP_LINK_SHARED_SECRET kept" "$(val "$BACKEND" MCP_LINK_SHARED_SECRET)" existing-link-secret-value
check_eq "AD3 existing install: admin secret added to both" "$([ -n "$(admin_secret "$MCP")" ] && [ "$(admin_secret "$MCP")" = "$(admin_secret "$BACKEND")" ] && echo yes)" yes
check_eq "AD3 existing install: MCP_ADMIN_BASE_URL added to backend" "$(val "$BACKEND" MCP_ADMIN_BASE_URL)" "$APP_URL/mcp"

# 既存の値(backend側だけ)はmcpへ揃え、MCP_ADMIN_BASE_URLの既存値は維持する
new_env ad4
printf 'MCP_ADMIN_SHARED_SECRET=backend-only-admin-secret\n' >> "$BACKEND"
printf 'MCP_ADMIN_BASE_URL=https://custom.example/mcp\n' >> "$BACKEND"
run "$BASE" "$APP_URL" false unchanged ""
check_eq "AD4 backend-only admin secret: exit 0" "$RC" 0
check_eq "AD4 backend-only admin secret copied to mcp" "$(admin_secret "$MCP")" backend-only-admin-secret
check_eq "AD4 existing MCP_ADMIN_BASE_URL kept" "$(val "$BACKEND" MCP_ADMIN_BASE_URL)" https://custom.example/mcp

# 両方が違う値のときは維持し、警告する(overwrite=falseでは変えない)
new_env ad5
printf 'MCP_ADMIN_SHARED_SECRET=mcp-admin-value\n' >> "$MCP"
printf 'MCP_ADMIN_SHARED_SECRET=backend-admin-value\n' >> "$BACKEND"
run "$BASE" "$APP_URL" false unchanged ""
check_eq "AD5 mismatched admin secrets: exit 1 (verification detects the mismatch)" "$RC" 1
check_eq "AD5 mismatched admin secrets: mcp value kept" "$(admin_secret "$MCP")" mcp-admin-value

# overwrite=trueは管理用シークレットも再生成し、両方に同じ値を書く
new_env ad6
run "$BASE" "$APP_URL" false unchanged ""
ad_before="$(admin_secret "$MCP")"
run "$BASE" "$APP_URL" true unchanged ""
check_eq "AD6 overwrite=true: exit 0" "$RC" 0
check_eq "AD6 overwrite=true: admin secret regenerated" "$([ "$(admin_secret "$MCP")" != "$ad_before" ] && echo yes)" yes
check_eq "AD6 overwrite=true: both files hold the same admin secret" "$(admin_secret "$MCP")" "$(admin_secret "$BACKEND")"

# ---------- 異常: DCR_MODE=trueのredirect_domainsの検証(書き込み前に終了) ----------

i=0
for value in "*" "https://*.meta.ai" "http://agent.meta.ai" " " "https://agent.meta.ai/api/hatch/oauth/callback" \
  "https://claude.ai,,https://agent.meta.ai" "https://agent.meta.ai," \
  ",https://agent.meta.ai" "https://agent.meta.ai, https://claude.ai" "https://"; do
  i=$((i + 1))
  new_env "a$i" "MCP_DCR_ENABLED=false"
  snapshot
  run "$BASE" "$APP_URL" false true "$value"
  check_eq "A$i true redirect_domains='${value}': exit 1" "$RC" 1
  check_eq "A$i nothing written" "$(unchanged && echo yes)" yes
done

# ---------- 異常: 引数・値の不正・.env不在 ----------

new_env b1
run "$BASE" "$APP_URL" false true
check_eq "B1 missing arguments (4 of 5): exit 1" "$RC" 1

new_env b2
run "$BASE" "$APP_URL" false yes "https://agent.meta.ai"
check_eq "B2 DCR_MODE=yes: exit 1" "$RC" 1

new_env b3
run "$BASE" "$APP_URL" false 1 "https://agent.meta.ai"
check_eq "B3 DCR_MODE=1 (not a choice value): exit 1" "$RC" 1

new_env b4
run "$BASE" "$APP_URL" maybe unchanged ""
check_eq "B4 OVERWRITE=maybe: exit 1" "$RC" 1

new_env b5
rm -f "$BACKEND"
run "$BASE" "$APP_URL" false unchanged ""
check_eq "B5 backend .env missing: exit 1" "$RC" 1

echo "passed: $PASS, failed: $FAIL"
[ "$FAIL" -eq 0 ]
