#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
source_container=${1:?Usage: export-site-baseline.sh CMS_CONTAINER HTTPS_SOURCE_ORIGIN}
source_uri=${2:?Usage: export-site-baseline.sh CMS_CONTAINER HTTPS_SOURCE_ORIGIN}
[[ $source_container =~ ^[a-zA-Z0-9_.-]+$ && $source_uri =~ ^https://[a-zA-Z0-9.-]+(:[0-9]+)?/?$ ]] || { echo '无效的源容器或 HTTPS 来源。' >&2; exit 1; }
umask 077
mkdir .site-baseline-export.lock || { echo '已有源站导出任务，请先检查。' >&2; exit 1; }
stage="/tmp/xinshi-baseline-capture-$(openssl rand -hex 8)"
printf '源容器临时采集目录：%s:%s\n' "$source_container" "$stage" >&2
cleanup() {
  docker exec -u 0 "$source_container" rm -rf "$stage" >/dev/null 2>&1 || true
  rmdir .site-baseline-export.lock
}
trap cleanup EXIT
source_code=$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/var/www/html"}}{{.Source}}{{end}}{{end}}' "$source_container")
[[ -f "$source_code/vendor/bin/drush" && -d "$source_code/docroot/core" ]] || { echo '无法找到源站的宿主 CMS 代码挂载。' >&2; exit 1; }
mkdir -p private/baseline-source
chmod 700 private/baseline-source
docker exec -u 0 "$source_container" mkdir -m 755 "$stage"
docker cp scripts/capture-baseline.php "$source_container:$stage/capture-baseline.php"
docker cp scripts/check-baseline.php "$source_container:$stage/check-baseline.php"
docker exec -u 0 "$source_container" chmod 644 "$stage/capture-baseline.php" "$stage/check-baseline.php"
source_commit=$(git -C "$source_code" rev-parse HEAD 2>/dev/null || true)
source_changes=$(git -C "$source_code" status --porcelain --untracked-files=no -- composer.json composer.lock docroot/core docroot/modules docroot/profiles docroot/themes 2>/dev/null | wc -l | tr -d ' ')
docker exec -w /var/www/html -e XINSHI_BASELINE_SOURCE_URI="$source_uri" -e XINSHI_BASELINE_SOURCE_COMMIT="$source_commit" "$source_container" \
  vendor/bin/drush --uri="$source_uri" php:script "$stage/capture-baseline.php" > private/baseline-source/seed.pending.json
mv private/baseline-source/seed.pending.json private/baseline-source/baseline-seed.json
chmod 600 private/baseline-source/baseline-seed.json
code=(composer.json composer.lock vendor docroot/core docroot/modules docroot/profiles docroot/themes
  docroot/autoload.php docroot/index.php docroot/sites/default/default.settings.php docroot/sites/default/default.services.yml)
if [[ -f "$source_code/docroot/autoload_runtime.php" ]]; then code+=(docroot/autoload_runtime.php); fi
tar --exclude='.git' --exclude='auth.json' --exclude='.env' -C "$source_code" -cf private/baseline-source/source-code.tar "${code[@]}"
[[ -z $source_commit || $(git -C "$source_code" rev-parse HEAD) == "$source_commit" ]] || { echo '源码提交在采集期间发生变化。' >&2; exit 1; }
python3 - "$source_changes" <<'SOURCE'
from pathlib import Path
import json,hashlib,sys
root=Path('private/baseline-source'); p=root/'baseline-seed.json'; data=json.loads(p.read_text())
digest=hashlib.sha256()
with (root/'source-code.tar').open('rb') as archive:
 for chunk in iter(lambda:archive.read(1048576),b''): digest.update(chunk)
data['source']['code_archive_sha256']=digest.hexdigest()
data['source']['tracked_code_changes']=int(sys.argv[1])
p.write_text(json.dumps(data,ensure_ascii=False,indent=2)+'\n')
SOURCE
chmod 600 private/baseline-source/baseline-seed.json private/baseline-source/source-code.tar
printf '源站公开内容与匹配代码快照已保存到 private/baseline-source/，未生成源站数据库转储。\n'
