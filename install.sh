#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")"
baseline_dir=${1:-private/baseline}
[[ -f "$baseline_dir/drupal-base.gz" && -f "$baseline_dir/baseline-manifest.json" && -f "$baseline_dir/baseline-seed.json" ]] || {
  echo '安装包不附带数据库。请联系信使团队获取转储、内容快照和 manifest 三份文件，放入 private/baseline/ 或传入交付目录。' >&2; exit 1;
}
baseline_dir=$(cd "$baseline_dir" && pwd -P)
umask 077
baseline_snapshot=$(mktemp -d)
trap 'rm -rf "$baseline_snapshot"' EXIT
cp "$baseline_dir/drupal-base.gz" "$baseline_dir/baseline-manifest.json" "$baseline_dir/baseline-seed.json" "$baseline_snapshot/"
umask 022
./scripts/prepare-env.sh
set -a
source .env
set +a
for key in DB_NAME DB_USER PROJECT_NAME; do
  [[ ${!key} =~ ^[a-zA-Z0-9_-]+$ ]] || { echo "无效的标识符：$key" >&2; exit 1; }
done
[[ $DB_NAME =~ ^[a-zA-Z0-9_]+$ ]] || { echo '数据库名称只能包含字母、数字和下划线。' >&2; exit 1; }
for key in DB_PASSWORD DB_ROOT_PASSWORD SITE_PASSWORD HASH_SALT; do
  value=${!key}
  [[ ${#value} -ge 24 ]] || { echo "请为 $key 设置至少 24 个字符的独立值。" >&2; exit 1; }
done
[[ $FRONTEND_ORIGIN =~ ^https?://[a-zA-Z0-9.-]+(:[0-9]+)?$ ]] || { echo '前端地址必须是完整的 HTTP 或 HTTPS 来源。' >&2; exit 1; }
[[ -f builder-cms/vendor/bin/drush && -f builder-cms/docroot/sites/default/default.settings.php ]] || {
  echo '请先准备 Builder CMS 代码并安装 Composer 依赖。' >&2; exit 1;
}
compose() {
  if docker compose version --short 2>/dev/null | grep -Eq '^v?[0-9]+\.'; then docker compose -p "$PROJECT_NAME" "$@";
  else docker-compose -p "$PROJECT_NAME" "$@"; fi
}
php_image="wodby/drupal-php:$PHP_TAG"
docker run --rm --network none --user "$(id -u):$(id -g)" --entrypoint php \
  -v "$PWD/scripts:/checks:ro" -v "$PWD/init.d:/baseline:ro" -v "$baseline_snapshot:/handoff:ro" "$php_image" \
  /checks/check-baseline.php /handoff/drupal-base.gz /handoff/baseline-seed.json /handoff/baseline-manifest.json >/dev/null
compose up -d mariadb
db_container="${PROJECT_NAME}_mariadb"
php_container="${PROJECT_NAME}_php"
database() { docker exec -e MYSQL_PWD="$DB_ROOT_PASSWORD" "$db_container" mariadb --host=127.0.0.1 --user=root "$@"; }
ready=false
for attempt in {1..60}; do
  if database --skip-column-names -e 'SELECT 1' >/dev/null 2>&1; then ready=true; break; fi
  sleep 1
done
[[ $ready == true ]] || { echo '数据库未就绪，安装已停止。' >&2; exit 1; }
tables=$(database --skip-column-names -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME'")
[[ $tables == 0 ]] || { echo '目标数据库已有表，安装已停止。请使用新的空数据库。' >&2; exit 1; }
# No application files are changed until the empty-database check succeeds.
mkdir -p builder-cms/docroot/sites/default/files builder-cms/config/base/sync private
cp init.d/settings.php builder-cms/docroot/sites/default/settings.php
sed "s|__FRONTEND_ORIGIN__|$FRONTEND_ORIGIN|g" init.d/services.yml > builder-cms/docroot/sites/default/services.yml
chmod 644 builder-cms/docroot/sites/default/settings.php builder-cms/docroot/sites/default/services.yml
compose up -d php nginx
php_uid=$(docker exec "$php_container" id -u)
php_gid=$(docker exec "$php_container" id -g)
chmod 775 builder-cms/docroot/sites/default/files
chmod 700 private
docker exec -u 0 "$php_container" chown "$php_uid:$php_gid" /var/www/html/docroot/sites/default/files /var/www/private
gzip -dc "$baseline_snapshot/drupal-base.gz" | docker exec -i -e MYSQL_PWD="$DB_ROOT_PASSWORD" "$db_container" \
  mariadb --user=root --database="$DB_NAME"
drupal() { docker exec -w /var/www/html "$php_container" vendor/bin/drush "$@"; }
drupal cache:rebuild
drupal updatedb -y
drupal cache:rebuild
docker exec "$php_container" mkdir -p /tmp/xinshi-install
docker cp scripts/baseline.php "$php_container":/tmp/xinshi-install/baseline.php
docker cp scripts/check-baseline.php "$php_container":/tmp/xinshi-install/check-baseline.php
docker cp "$baseline_snapshot/baseline-seed.json" "$php_container":/tmp/xinshi-install/baseline.json
docker exec -u 0 "$php_container" chown -R "$php_uid:$php_gid" /tmp/xinshi-install
docker exec -w /var/www/html -e XINSHI_BASELINE_MODE=configure -e SITE_PASSWORD="$SITE_PASSWORD" \
  -e OAUTH_CLIENT_ID="$OAUTH_CLIENT_ID" -e FRONTEND_ORIGIN="$FRONTEND_ORIGIN" \
  "$php_container" vendor/bin/drush php:script /tmp/xinshi-install/baseline.php
docker exec "$php_container" rm -rf /tmp/xinshi-install
drupal cache:rebuild
printf 'CMS 已初始化。站点密码保存在本机 .env 中。\nOAuth Client ID：%s\n' "$OAUTH_CLIENT_ID"
printf '配置前端环境后，执行 docker compose up -d --build node。\n'
