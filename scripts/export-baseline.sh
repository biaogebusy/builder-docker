#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
source_dir=${1:-./builder-cms}
[[ -d "$source_dir/vendor" && -d "$source_dir/docroot/core" ]] || { echo '需要已安装 Composer 依赖的 Builder CMS 代码目录。' >&2; exit 1; }
source_dir=$(cd "$source_dir" && pwd -P)
source_seed=${2:-init.d/baseline.json}
[[ -f "$source_seed" ]] || { echo '缺少已审核的基准内容快照。' >&2; exit 1; }
source_seed=$(cd "$(dirname "$source_seed")" && pwd -P)/$(basename "$source_seed")
command -v python3 >/dev/null
umask 077
output_dir=private/baseline
mkdir -p "$output_dir"
chmod 700 "$output_dir"
mkdir .baseline-export.lock || { echo '已有导出任务，请先检查。' >&2; exit 1; }
job="xinshi-baseline-$(openssl rand -hex 6)"
network=$job
php_container=$job-php
db_container=$job-db
password=$(openssl rand -hex 32)
temporary=$(mktemp -d)
successful=false
cleanup() {
  docker rm -f "$php_container" "$db_container" >/dev/null 2>&1 || true
  docker network rm "$network" >/dev/null 2>&1 || true
  rmdir .baseline-export.lock
  if [[ $successful == true ]]; then rm -rf "$temporary";
  else printf '未通过的候选保存在私有临时目录：%s\n' "$temporary" >&2; fi
}
trap cleanup EXIT
code=(composer.json composer.lock vendor docroot/core docroot/modules docroot/profiles docroot/themes
  docroot/autoload.php docroot/autoload_runtime.php docroot/index.php
  docroot/sites/default/default.settings.php docroot/sites/default/default.services.yml)
inputs=(.env.example init.d/settings.php init.d/baseline.json scripts/baseline.php scripts/check-baseline.php scripts/export-baseline.sh scripts/capture-baseline.php scripts/export-site-baseline.sh)
snapshot_code() { tar --exclude='.git' --exclude='auth.json' --exclude='.env' -C "$source_dir" -cf - "${code[@]}"; }
snapshot_inputs() { tar -cf - "${inputs[@]}"; }
snapshot_code > "$temporary/code.tar"
snapshot_inputs > "$temporary/inputs.tar"
cp "$source_seed" "$temporary/baseline-seed.json"
tar -xf "$temporary/inputs.tar" -C "$temporary"
tag() { sed -n "s/^$1=//p" "$temporary/.env.example"; }
php_image="wodby/drupal-php:$(tag PHP_TAG)"
db_image="wodby/mariadb:$(tag MARIADB_TAG)"
docker network create --internal "$network" >/dev/null
docker run -d --name "$db_container" --network "$network" \
  -e MYSQL_ROOT_PASSWORD="$password" -e MYSQL_DATABASE=xinshi_baseline \
  -e MYSQL_USER=baseline -e MYSQL_PASSWORD="$password" "$db_image" >/dev/null
docker run -d --name "$php_container" --network "$network" --user 0 --entrypoint sh \
  -e DB_NAME=xinshi_baseline -e DB_USER=baseline -e DB_PASSWORD="$password" \
  -e DB_HOST="$db_container" -e DB_PORT=3306 -e HASH_SALT="$password" \
  -e XINSHI_BASELINE_BUILD=1 "$php_image" -c 'sleep infinity' >/dev/null
docker exec "$php_container" mkdir -p /app /var/www/private
# Only the explicit code snapshot enters the container. No production settings or uploads.
docker cp - "$php_container":/app < "$temporary/code.tar"
docker exec "$php_container" mkdir -p /app/docroot/sites/default/files /app/config/base/sync /app/scripts
docker cp "$temporary/init.d/settings.php" "$php_container":/app/docroot/sites/default/settings.php
docker cp "$temporary/scripts/." "$php_container":/app/scripts
docker cp "$temporary/baseline-seed.json" "$php_container":/app/scripts/baseline.json
docker exec "$php_container" php -r 'define("XINSHI_BASELINE_FUNCTIONS_ONLY", true); require "/app/scripts/check-baseline.php"; baselineReadSeed("/app/scripts/baseline.json");'
ready=false
for attempt in {1..60}; do
  if docker exec -e MYSQL_PWD="$password" "$db_container" mariadb -h127.0.0.1 -uroot -e 'SELECT 1' >/dev/null 2>&1; then ready=true; break; fi
  sleep 1
done
[[ $ready == true ]] || { echo '隔离数据库未就绪。' >&2; exit 1; }
drush() { docker exec -w /app "$php_container" vendor/bin/drush "$@"; }
drush site:install minimal --account-name=root --account-pass="$password" \
  --site-name='Xinshi baseline' --site-mail=root@example.test -y
for mode in seed finish prepare verify; do
  docker exec -e XINSHI_BASELINE_MODE="$mode" -w /app "$php_container" vendor/bin/drush php:script /app/scripts/baseline.php
  if [[ $mode == seed || $mode == finish ]]; then drush cache:rebuild; fi
done
keep='config,key_value,users,users_field_data,user__roles,node,node_field_data,node_revision,node_field_revision,node__body,node_revision__body,path_alias,path_alias_revision,consumer,consumer_field_data,consumer__grant_types,consumer__authorization_code_scopes,taxonomy_term_data,taxonomy_term_field_data,taxonomy_term_revision,taxonomy_term_field_revision,taxonomy_term__parent,taxonomy_term_revision__parent,taxonomy_term__icon,taxonomy_term_revision__icon,node__category,node_revision__category,node__icon,node_revision__icon,node__mark,node_revision__mark'
structure=$(drush sql:query --extra=--skip-column-names "SELECT table_name FROM information_schema.tables WHERE table_schema='xinshi_baseline' AND FIND_IN_SET(table_name,'$keep')=0" | tr '\n' ',' | sed 's/,$//')
drush sql:dump --result-file=/tmp/baseline.sql --structure-tables-list="$structure" \
  --extra-dump='--skip-comments --skip-add-locks --skip-dump-date --skip-triggers --skip-disable-keys --hex-blob'
docker cp "$php_container":/tmp/baseline.sql "$temporary/baseline.sql"
gzip -n -c "$temporary/baseline.sql" > "$temporary/drupal-base.gz"
docker cp "$temporary/drupal-base.gz" "$php_container":/tmp/drupal-base.gz
docker exec "$php_container" php /app/scripts/check-baseline.php /tmp/drupal-base.gz /app/scripts/baseline.json > "$temporary/manifest.json"
snapshot_code | shasum -a 256 > "$temporary/code-after.sha"
snapshot_inputs | shasum -a 256 > "$temporary/inputs-after.sha"
[[ $(shasum -a 256 < "$temporary/code.tar") == "$(cat "$temporary/code-after.sha")" && \
   $(shasum -a 256 < "$temporary/inputs.tar") == "$(cat "$temporary/inputs-after.sha")" ]] || { echo '构建输入发生变化，拒绝发布。' >&2; exit 1; }
[[ $(shasum -a 256 < "$source_seed") == "$(shasum -a 256 < "$temporary/baseline-seed.json")" ]] || { echo '基准内容快照发生变化，拒绝交付。' >&2; exit 1; }
cms_commit=$(git -C "$source_dir" rev-parse HEAD 2>/dev/null || true)
cms_dirty=$( { git -C "$source_dir" status --porcelain --untracked-files=no 2>/dev/null || true; } | wc -l | tr -d ' ')
php_version=$(docker exec "$php_container" php -r 'echo PHP_VERSION;')
drush_version=$(drush --version)
php_digest=$(docker image inspect "$php_image" --format '{{.Id}}')
db_digest=$(docker image inspect "$db_image" --format '{{.Id}}')
python3 - "$temporary" "$cms_commit" "$cms_dirty" "$php_version" "$drush_version" "$php_image" "$php_digest" "$db_image" "$db_digest" <<'PY'
import sys, json, hashlib, datetime, pathlib
p=pathlib.Path(sys.argv[1]); m=json.loads((p/'manifest.json').read_text())
m['provenance']={'generated_at':datetime.datetime.now(datetime.timezone.utc).isoformat(),
 'cms_commit':sys.argv[2], 'cms_tracked_changes':int(sys.argv[3]), 'php':sys.argv[4], 'drush':sys.argv[5],
 'images':dict(zip([sys.argv[6],sys.argv[8]],[sys.argv[7],sys.argv[9]])),
 'source_snapshot_sha256':hashlib.sha256((p/'code.tar').read_bytes()).hexdigest(),
 'input_snapshot_sha256':hashlib.sha256((p/'inputs.tar').read_bytes()).hexdigest(),
 'inputs':{str(f.relative_to(p)):hashlib.sha256(f.read_bytes()).hexdigest() for f in [p/'.env.example', *sorted((p/'scripts').glob('*')), *sorted((p/'init.d').glob('*'))]}}
m['source']=json.loads((p/'baseline-seed.json').read_text()).get('source',{'kind':'synthetic-local'})
if not m['provenance']['cms_commit']: m['provenance']['cms_commit']=m['source'].get('cms_commit')
(p/'manifest.json').write_text(json.dumps(m,ensure_ascii=False,indent=2)+'\n')
PY
mv "$temporary/drupal-base.gz" "$output_dir/drupal-base.gz"
cp "$temporary/manifest.json" "$output_dir/baseline-manifest.json"
chmod 600 "$output_dir/drupal-base.gz" "$output_dir/baseline-manifest.json"
cp "$temporary/baseline-seed.json" "$output_dir/baseline-seed.json"
chmod 600 "$output_dir/baseline-seed.json"
successful=true
printf '已用 Drush 生成并校验体验数据库。文件仅保存在 private/baseline/，请通过受控方式交付。\n'
