#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
repo=$PWD
source_dir=$(cd "${1:-../builder-cms}" && pwd -P)
baseline_dir=$(cd "${2:-private/baseline}" && pwd -P)
[[ -f "$baseline_dir/drupal-base.gz" && -f "$baseline_dir/baseline-manifest.json" && -f "$baseline_dir/baseline-seed.json" ]]
umask 077
temporary=$(mktemp -d)
project="baseline_test_$(openssl rand -hex 5)"
cleanup() {
  (cd "$temporary" && compose down --volumes >/dev/null 2>&1) || true
  if [[ ${successful:-false} == true ]]; then rm -rf "$temporary";
  else printf '安装复验日志保存在私有目录：%s\n' "$temporary" >&2; fi
}
trap cleanup EXIT
compose() {
  if docker compose version --short 2>/dev/null | grep -Eq '^v?[0-9]+\.'; then docker compose -p "$project" "$@";
  else docker-compose -p "$project" "$@"; fi
}
cp -R scripts init.d .env.example docker-compose.yml install.sh .gitignore "$temporary"
(cd "$temporary" && if ./install.sh > missing.log 2>&1; then exit 1; fi
  grep -q '安装包不附带数据库' missing.log
  [[ ! -e .env && ! -e builder-cms/docroot/sites/default/settings.php ]])
mkdir -p "$temporary/private/baseline"
cp "$baseline_dir/drupal-base.gz" "$baseline_dir/baseline-manifest.json" "$temporary/private/baseline/"
cp "$baseline_dir/baseline-seed.json" "$temporary/private/baseline/"
mkdir "$temporary/builder-cms"
tar --exclude='.git' --exclude='auth.json' --exclude='.env' -C "$source_dir" -cf - composer.json composer.lock vendor docroot/core docroot/modules docroot/profiles docroot/themes \
  docroot/autoload.php docroot/autoload_runtime.php docroot/index.php \
  docroot/sites/default/default.settings.php docroot/sites/default/default.services.yml | tar -xf - -C "$temporary/builder-cms"
cd "$temporary"
mkdir web-builder
printf 'FROM scratch\n' > web-builder/Dockerfile
./scripts/prepare-env.sh > prepare.log
port=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1]); s.close()')
sed "s/^PROJECT_NAME=.*/PROJECT_NAME=$project/;s/^PROJECT_PORT=.*/PROJECT_PORT=$port/" .env > .env.next
mv .env.next .env
chmod 600 .env
./install.sh > install.log 2>&1
python3 -u scripts/test-install-http.py
php_ip=$(docker inspect --format '{{with index .NetworkSettings.Networks "'"${project}_fastcgi"'"}}{{.IPAddress}}{{end}}' "${project}_php")
db_ip=$(docker inspect --format '{{with index .NetworkSettings.Networks "'"${project}_database"'"}}{{.IPAddress}}{{end}}' "${project}_mariadb")
docker run --rm --network "${project}_web" --entrypoint php "wodby/drupal-php:$(sed -n 's/^PHP_TAG=//p' .env)" -r '
foreach (array_slice($argv, 1) as $i => $host) {
  $connection = @fsockopen($host, [80, 9000, 3306][$i], $errno, $error, 2);
  if (($i === 0) !== (bool) $connection) exit(1);
  if ($connection) fclose($connection);
}' "${project}_nginx" "$php_ip" "$db_ip"
printf 'Web 网络可访问 Nginx，不能直连 PHP-FPM 或数据库。\n'
set -a
source .env
set +a
db() { docker exec -e MYSQL_PWD="$DB_ROOT_PASSWORD" "${project}_mariadb" mariadb -uroot "$DB_NAME" "$@"; }
db -e "CREATE TABLE installer_marker (value VARCHAR(32)); INSERT INTO installer_marker VALUES ('preserve-this-data');"
before=$(shasum -a 256 builder-cms/docroot/sites/default/settings.php private/oauth/private.key)
if ./install.sh > repeat.log 2>&1; then echo '重复安装错误地接受了已有数据库。' >&2; exit 1; fi
[[ $(db -N -e 'SELECT value FROM installer_marker') == preserve-this-data ]]
[[ $(shasum -a 256 builder-cms/docroot/sites/default/settings.php private/oauth/private.key) == "$before" ]]
grep -q '目标数据库已有表' repeat.log
python3 - <<'PY'
from pathlib import Path
import subprocess, stat
old=Path('.env').read_text(); Path('.env').unlink()
subprocess.run(['./scripts/prepare-env.sh'],check=True,stdout=subprocess.DEVNULL)
new=Path('.env').read_text()
a=dict(x.split('=',1) for x in old.splitlines() if '=' in x and not x.startswith('#'))
b=dict(x.split('=',1) for x in new.splitlines() if '=' in x and not x.startswith('#'))
for k in ['DB_PASSWORD','DB_ROOT_PASSWORD','SITE_PASSWORD','HASH_SALT','OAUTH_CLIENT_ID']: assert a[k]!=b[k],k
assert stat.S_IMODE(Path('.env').stat().st_mode)==0o600
Path('.env').write_text(old)
PY
printf '已有库保护、文件与密钥保留、各实例随机凭据及 .env 权限通过。\n'
successful=true
