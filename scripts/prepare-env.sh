#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
command -v openssl >/dev/null
umask 077
[[ -e .env ]] || cp .env.example .env
chmod 600 .env
set -a
source .env
set +a
set_value() {
  local key=$1 value=$2 temporary
  temporary=$(mktemp .env.XXXXXX)
  if [[ $(sed -n "/^${key}=/p" .env) ]]; then
    sed "s|^${key}=.*|${key}=${value}|" .env > "$temporary"
  else
    cat .env > "$temporary"
    printf '%s=%s\n' "$key" "$value" >> "$temporary"
  fi
  chmod 600 "$temporary"
  mv "$temporary" .env
}
for key in DB_PASSWORD DB_ROOT_PASSWORD SITE_PASSWORD HASH_SALT; do
  [[ -n ${!key:-} ]] || set_value "$key" "$(openssl rand -hex 32)"
done
if [[ -z ${OAUTH_CLIENT_ID:-} ]]; then
  random_id=$(openssl rand -hex 16)
  set_value OAUTH_CLIENT_ID "${random_id:0:8}-${random_id:8:4}-4${random_id:13:3}-a${random_id:17:3}-${random_id:20:12}"
fi
[[ -n ${FRONTEND_ORIGIN:-} ]] || set_value FRONTEND_ORIGIN "http://localhost:${NODE_PORT:-4200}"
source .env
printf '环境配置已准备，OAuth Client ID：%s\n' "$OAUTH_CLIENT_ID"
