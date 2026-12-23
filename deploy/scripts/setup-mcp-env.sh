#!/usr/bin/env bash
# サーバー上でSSH経由で実行するMCP連携用の環境変数設定スクリプト。
# GitHub Actions (.github/workflows/setup-mcp-env.yml) がscpで配置し、手動実行(workflow_dispatch)から
# 呼び出す。初回セットアップ時、または共有シークレットのローテーション(overwrite=true)のときだけ使う。
#
# 対象はMCP連携の変数だけ(DB接続・APP_KEY・Entra資格情報は手動で管理する。docs/28-github-actions-deploy.md 2.3節)。
# MCP連携の変数: MCP_LINK_REQUEST_KEY・MCP_LINK_SHARED_SECRET(乱数・両アプリで同じ値)、
# MCP_ADMIN_SHARED_SECRET(OAuthクライアントの管理内部API用の乱数。MCP_LINK_*とは別の値・両アプリで同じ値)、
# MCP_ADMIN_BASE_URL(backendのみ。既定は $APP_URL/mcp)。
# shared/backend/.env と shared/mcp/.env が既に存在することを前提とし、無ければエラー終了する(新規作成はしない)。
#
# 使い方: setup-mcp-env.sh <BASE_DIR> <APP_PUBLIC_URL> <OVERWRITE(true|false)> <DCR_MODE(unchanged|true|false)> <REDIRECT_DOMAINS>
#
# OVERWRITE は共有シークレット(MCP_LINK_*・MCP_ADMIN_SHARED_SECRET)の再生成と既存のMCP値の上書きにだけ作用する。
# DCR_MODE は OVERWRITE と無関係に、明示された値で DCR のキーを更新する(値が違えば更新=入力が同意)。
#   unchanged : MCP_DCR_ENABLED・MCP_REDIRECT_DOMAINS の両方に触れない(既定)
#   true      : MCP_DCR_ENABLED=true を設定する。MCP_REDIRECT_DOMAINS は REDIRECT_DOMAINS が空でなければ
#               設定し(カンマ区切りの https://<host>[:port] 形式のみ可)、空なら両方に触れない。
#               キーが無いままなら config の既定オリジン(claude.ai・claude.com・chatgpt.com・agent.meta.ai)を使う
#   false     : MCP_DCR_ENABLED=false を設定する(MCP_REDIRECT_DOMAINS には触れない)
# DCRの更新ではシークレット(MCP_LINK_*・MCP_ADMIN_*)に触れない(OVERWRITE=false のとき)。
#
# 値はログに出さない(ログにはキー名と「設定」「維持」のみ)。.envはsourceせず、grep/awkで扱う。
set -euo pipefail

if [ "$#" -ne 5 ]; then
  echo "usage: setup-mcp-env.sh <BASE_DIR> <APP_PUBLIC_URL> <OVERWRITE(true|false)> <DCR_MODE(unchanged|true|false)> <REDIRECT_DOMAINS>" >&2
  exit 1
fi

BASE_DIR="$1"
APP_PUBLIC_URL_RAW="$2"
OVERWRITE="$3"
DCR_MODE="$4"
REDIRECT_DOMAINS_RAW="$5"

case "$OVERWRITE" in
  true|false) ;;
  *)
    echo "OVERWRITE must be true or false" >&2
    exit 1
    ;;
esac

case "$DCR_MODE" in
  unchanged|true|false) ;;
  *)
    echo "DCR_MODE must be unchanged, true or false" >&2
    exit 1
    ;;
esac

# MCP_REDIRECT_DOMAINSの検証と正規化(DCR_MODE=trueのときだけ呼ぶ)。結果はDCR_REDIRECT_DOMAINSへ入れる。
# 要素は https://<host>[:port] のみ可。末尾の'/'は除去する。パス・ワイルドカード(*)・http://・空要素・空白は不可。
# 失敗時はexitする($(...)の中で呼ぶとサブシェルのexitが効かないため、グローバル変数へ代入する)。
DCR_REDIRECT_DOMAINS=""
normalize_redirect_domains() {
  local raw="$1" rest item host_re='^https://[A-Za-z0-9.-]+(:[0-9]+)?$'
  rest="$raw"
  while true; do
    item="${rest%%,*}"
    while [ "${item%/}" != "$item" ]; do
      item="${item%/}"
    done
    if ! [[ "$item" =~ $host_re ]]; then
      echo "invalid redirect domain (must be https://<host>, without path, wildcard, http or empty elements)" >&2
      exit 1
    fi
    DCR_REDIRECT_DOMAINS="${DCR_REDIRECT_DOMAINS:+$DCR_REDIRECT_DOMAINS,}$item"
    case "$rest" in
      *,*) rest="${rest#*,}" ;;
      *) break ;;
    esac
  done
}

# 空のREDIRECT_DOMAINSは検証しない(MCP_REDIRECT_DOMAINSに触れず、config の既定オリジンを使う)
if [ "$DCR_MODE" = "true" ] && [ -n "$REDIRECT_DOMAINS_RAW" ]; then
  normalize_redirect_domains "$REDIRECT_DOMAINS_RAW"
fi

# APP_PUBLIC_URLの末尾スラッシュを全て除去してから"/mcp-link"等を連結する(二重スラッシュを避ける)
APP_URL="$APP_PUBLIC_URL_RAW"
while [ "${APP_URL%/}" != "$APP_URL" ]; do
  APP_URL="${APP_URL%/}"
done
if [ -z "$APP_URL" ]; then
  echo "APP_PUBLIC_URL is empty" >&2
  exit 1
fi

MCP_ENV="$BASE_DIR/shared/mcp/.env"
BACKEND_ENV="$BASE_DIR/shared/backend/.env"

# 両方の存在を確かめてから何も書き換える(片方だけ更新された状態を作らない)
for env_file in "$MCP_ENV" "$BACKEND_ENV"; do
  if [ ! -f "$env_file" ]; then
    echo "missing $env_file - create it manually before running this (see docs/28-github-actions-deploy.md 2.3)" >&2
    exit 1
  fi
done

TIMESTAMP="$(date -u +%Y%m%d%H%M%S)"
BACKUP_MCP=""
BACKUP_BACKEND=""

# キーの現在値を返す(最後に現れる KEY= 行の値。「""」「''」だけの場合は空として扱う。値は表示しない)
get_value() {
  local env_file="$1" key="$2" value
  value=$(grep -E "^${key}=" "$env_file" | tail -n 1 | cut -d= -f2- || true)
  value="${value//\"/}"
  value="${value//\'/}"
  printf '%s' "$value"
}

# 書き込み前に .env を同ディレクトリへ .env.bak.<UTC日時> として保存する(パーミッション600)。
# 同じ実行の中では1ファイルにつき1回だけ作る。
ensure_backup() {
  local env_file="$1" backup n=2
  if [ "$env_file" = "$MCP_ENV" ]; then
    [ -n "$BACKUP_MCP" ] && return 0
  else
    [ -n "$BACKUP_BACKEND" ] && return 0
  fi
  # 同じ秒に再実行された場合に既存のバックアップを上書きしないよう、衝突時は連番を付ける
  backup="$env_file.bak.$TIMESTAMP"
  while [ -e "$backup" ]; do
    backup="$env_file.bak.$TIMESTAMP-$n"
    n=$((n + 1))
  done
  if [ "$env_file" = "$MCP_ENV" ]; then
    BACKUP_MCP="$backup"
  else
    BACKUP_BACKEND="$backup"
  fi
  cp "$env_file" "$backup"
  chmod 600 "$backup"
  echo "backup: $backup"
}

# KEY=行があれば置換し、無ければ末尾へ追記する。値はENVIRON経由で渡すため、記号を含んでも壊れない。
# 書き込みは既存ファイルへ内容を流し込む(パーミッション・所有者を保つ)。
write_value() {
  local env_file="$1" key="$2" value="$3" tmp
  ensure_backup "$env_file"
  tmp="$(mktemp "$(dirname "$env_file")/.env.tmp.XXXXXX")"
  if ! SETENV_KEY="$key" SETENV_VALUE="$value" awk '
    BEGIN {
      prefix = ENVIRON["SETENV_KEY"] "="
      val = ENVIRON["SETENV_VALUE"]
      found = 0
    }
    index($0, prefix) == 1 {
      print prefix val
      found = 1
      next
    }
    { print }
    END {
      if (!found) print prefix val
    }
  ' "$env_file" > "$tmp"; then
    rm -f "$tmp"
    echo "failed to update $key" >&2
    exit 1
  fi
  cat "$tmp" > "$env_file"
  rm -f "$tmp"
}

# 未設定・空のときだけ設定する(overwrite=trueのときは常に設定する)
set_if_empty() {
  local label="$1" env_file="$2" key="$3" value="$4" current
  current="$(get_value "$env_file" "$key")"
  if [ "$OVERWRITE" = "true" ] || [ -z "$current" ]; then
    write_value "$env_file" "$key" "$value"
    echo "[$label] $key: 設定"
  else
    echo "[$label] $key: 維持"
  fi
}

# 乱数(MCP_LINK_REQUEST_KEY・MCP_LINK_SHARED_SECRET・MCP_ADMIN_SHARED_SECRET)の設定。
# 同一の値をbackendとmcpに書く。既存値の扱いは次のとおり:
#   overwrite=true            : 両方を新しい乱数で更新する
#   両方とも空                : 新しい乱数を両方へ書く
#   片方だけ既存              : 既存値を空の側へ揃える
#   両方既存かつ同じ値        : 維持
#   両方既存かつ違う値        : 維持(警告。値の不一致は overwrite=true での再設定で解消する)
set_shared_secret() {
  local key="$1" mcp_current backend_current new_value
  mcp_current="$(get_value "$MCP_ENV" "$key")"
  backend_current="$(get_value "$BACKEND_ENV" "$key")"

  if [ "$OVERWRITE" = "true" ]; then
    new_value="$(openssl rand -hex 32)"
    write_value "$MCP_ENV" "$key" "$new_value"
    write_value "$BACKEND_ENV" "$key" "$new_value"
    echo "[mcp] $key: 設定"
    echo "[backend] $key: 設定"
  elif [ -n "$mcp_current" ] && [ -n "$backend_current" ]; then
    if [ "$mcp_current" = "$backend_current" ]; then
      echo "[mcp] $key: 維持"
      echo "[backend] $key: 維持"
    else
      echo "[mcp] $key: 維持(backendと値が一致しない。overwrite=trueで再設定すると揃う)" >&2
      echo "[backend] $key: 維持(mcpと値が一致しない。overwrite=trueで再設定すると揃う)" >&2
    fi
  elif [ -n "$mcp_current" ]; then
    write_value "$BACKEND_ENV" "$key" "$mcp_current"
    echo "[mcp] $key: 維持"
    echo "[backend] $key: 設定(mcpの既存値へ揃えた)"
  elif [ -n "$backend_current" ]; then
    write_value "$MCP_ENV" "$key" "$backend_current"
    echo "[mcp] $key: 設定(backendの既存値へ揃えた)"
    echo "[backend] $key: 維持"
  else
    new_value="$(openssl rand -hex 32)"
    write_value "$MCP_ENV" "$key" "$new_value"
    write_value "$BACKEND_ENV" "$key" "$new_value"
    echo "[mcp] $key: 設定"
    echo "[backend] $key: 設定"
  fi
}

# DCRのキーを明示された値へ更新する(OVERWRITEとは無関係。現在値と違えば更新する=入力が同意)。
# 同じ値なら維持する。シークレット(MCP_LINK_*)には触れない。
set_dcr_key() {
  local key="$1" value="$2" current
  current="$(get_value "$MCP_ENV" "$key")"
  if [ "$current" = "$value" ]; then
    echo "[mcp] $key: 維持"
  else
    write_value "$MCP_ENV" "$key" "$value"
    echo "[mcp] $key: 設定"
  fi
}

set_shared_secret MCP_LINK_REQUEST_KEY
set_shared_secret MCP_LINK_SHARED_SECRET
set_shared_secret MCP_ADMIN_SHARED_SECRET

set_if_empty mcp "$MCP_ENV" MCP_ENABLED true
set_if_empty mcp "$MCP_ENV" MCP_FRONTEND_LINK_URL "$APP_URL/mcp-link"
set_if_empty mcp "$MCP_ENV" MCP_BACKEND_API_BASE_URL "$APP_URL/api/"
set_if_empty backend "$BACKEND_ENV" MCP_LINK_CALLBACK_ALLOWED "$APP_URL/mcp/oauth/link/callback"
set_if_empty backend "$BACKEND_ENV" MCP_ADMIN_BASE_URL "$APP_URL/mcp"

# DCR。DCR_MODE=unchangedのときは両キーに触れない(既存の値もそのまま残す)
case "$DCR_MODE" in
  true)
    set_dcr_key MCP_DCR_ENABLED true
    if [ -n "$DCR_REDIRECT_DOMAINS" ]; then
      set_dcr_key MCP_REDIRECT_DOMAINS "$DCR_REDIRECT_DOMAINS"
    else
      echo "[mcp] MCP_REDIRECT_DOMAINS: 未指定(キーには触れない)"
    fi
    ;;
  false)
    set_dcr_key MCP_DCR_ENABLED false
    ;;
  unchanged) ;;
esac

# 書き込み後の確認: 必要な値が空でないこと、共有シークレットが両ファイルで一致すること(値は表示しない)
verify_failed=0
for key in MCP_LINK_REQUEST_KEY MCP_LINK_SHARED_SECRET MCP_ADMIN_SHARED_SECRET MCP_FRONTEND_LINK_URL MCP_ENABLED MCP_BACKEND_API_BASE_URL; do
  if [ -z "$(get_value "$MCP_ENV" "$key")" ]; then
    echo "verify: empty $key in $MCP_ENV" >&2
    verify_failed=1
  fi
done
case "$DCR_MODE" in
  true)
    if [ "$(get_value "$MCP_ENV" MCP_DCR_ENABLED)" != "true" ]; then
      echo "verify: MCP_DCR_ENABLED is not true in $MCP_ENV" >&2
      verify_failed=1
    fi
    if [ -n "$DCR_REDIRECT_DOMAINS" ] && [ "$(get_value "$MCP_ENV" MCP_REDIRECT_DOMAINS)" != "$DCR_REDIRECT_DOMAINS" ]; then
      echo "verify: MCP_REDIRECT_DOMAINS differs from the requested value in $MCP_ENV" >&2
      verify_failed=1
    fi
    ;;
  false)
    if [ "$(get_value "$MCP_ENV" MCP_DCR_ENABLED)" != "false" ]; then
      echo "verify: MCP_DCR_ENABLED is not false in $MCP_ENV" >&2
      verify_failed=1
    fi
    ;;
esac
for key in MCP_LINK_REQUEST_KEY MCP_LINK_SHARED_SECRET MCP_ADMIN_SHARED_SECRET MCP_ADMIN_BASE_URL MCP_LINK_CALLBACK_ALLOWED; do
  if [ -z "$(get_value "$BACKEND_ENV" "$key")" ]; then
    echo "verify: empty $key in $BACKEND_ENV" >&2
    verify_failed=1
  fi
done
for key in MCP_LINK_REQUEST_KEY MCP_LINK_SHARED_SECRET MCP_ADMIN_SHARED_SECRET; do
  if [ "$(get_value "$MCP_ENV" "$key")" != "$(get_value "$BACKEND_ENV" "$key")" ]; then
    echo "verify: $key differs between mcp and backend" >&2
    verify_failed=1
  fi
done
if [ "$verify_failed" -ne 0 ]; then
  echo "MCP link/admin settings verification failed (see above). Backups are kept as .env.bak.$TIMESTAMP." >&2
  exit 1
fi

echo "== done: MCP link/admin settings are in place (config:cache is not run; it is applied on the next deploy) =="
