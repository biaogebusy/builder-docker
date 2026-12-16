#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
if git ls-files -- .env 'maraidb/*' 'mariadb/*' 'private/*' | grep -q .; then
  echo '禁止跟踪真实环境变量、数据库目录或私钥。' >&2; exit 1
fi
for script in install.sh scripts/*.sh; do bash -n "$script"; done
python3 - <<'PY'
from pathlib import Path
import re, json, hashlib
manifest=json.loads(Path('init.d/baseline-manifest.json').read_text())
for path,digest in manifest['provenance']['inputs'].items():
 assert hashlib.sha256(Path(path).read_bytes()).hexdigest()==digest,path
for p in [Path('.env.example'),Path('README.md')]:
 text=p.read_text()
 assert not re.search(r'(?m)^[ \t]*(?:DB_PASSWORD|DB_ROOT_PASSWORD|SITE_PASSWORD|HASH_SALT)[ \t]*=[ \t]*\S+',text),p
for path in ['.env','maraidb/marker','mariadb/marker','private/oauth/private.key']:
 import subprocess
 assert subprocess.run(['git','check-ignore','-q',path]).returncode==0,path
PY
tag=$(sed -n 's/^PHP_TAG=//p' .env.example)
docker run --rm --network none --entrypoint sh -v "$PWD:/package:ro" -w /package "wodby/drupal-php:$tag" -c \
  'php scripts/check-baseline.php init.d/drupal-base.gz init.d/baseline.json init.d/baseline-manifest.json >/dev/null && php scripts/test-baseline.php'
printf '安装包安全检查通过。\n'
