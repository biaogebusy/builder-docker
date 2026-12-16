#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
if git ls-files -- .env 'maraidb/*' 'mariadb/*' 'private/*' | grep -q .; then
  echo '禁止跟踪真实环境变量、数据库目录或私钥。' >&2; exit 1
fi
for script in install.sh scripts/*.sh; do bash -n "$script"; done
python3 - <<'CHECK'
from pathlib import Path
import re, subprocess
names=subprocess.check_output(['git','ls-files','-z']).decode().split('\0')
names += [line.split(' ',1)[1] for line in subprocess.check_output(['git','rev-list','--objects','HEAD']).decode().splitlines() if ' ' in line]
for name in names:
 if name:
  assert not re.search(r'(?i)(?:\.sql(?:\..*)?|\.dump(?:\..*)?|\.gz|(?:^|/)baseline-manifest\.json)$',name),'禁止提交数据库转储或交付 manifest：'+name
for p in [Path('.env.example'),Path('README.md')]:
 text=p.read_text()
 assert not re.search(r'(?m)^[ \t]*(?:DB_PASSWORD|DB_ROOT_PASSWORD|SITE_PASSWORD|HASH_SALT)[ \t]*=[ \t]*\S+',text),p
for path in ['.env','maraidb/marker','mariadb/marker','private/oauth/private.key','init.d/drupal-base.gz','init.d/baseline-manifest.json']:
 assert subprocess.run(['git','check-ignore','-q',path]).returncode==0,path
CHECK
tag=$(sed -n 's/^PHP_TAG=//p' .env.example)
docker run --rm --network none --user "$(id -u):$(id -g)" --entrypoint sh -v "$PWD:/package:ro" -w /package "wodby/drupal-php:$tag" -c \
  'set -e; for path in scripts/*.php init.d/settings.php; do php -l "$path" >/dev/null; done; php scripts/test-capture-baseline.php'
if [[ $# -gt 0 ]]; then
  artifact_dir=$(cd "$1" && pwd -P)
  python3 - "$artifact_dir/baseline-manifest.json" <<'CHECK'
from pathlib import Path
import json, hashlib, sys
manifest=json.loads(Path(sys.argv[1]).read_text())
for path,digest in manifest['provenance']['inputs'].items():
 assert hashlib.sha256(Path(path).read_bytes()).hexdigest()==digest,path
CHECK
  docker run --rm --network none --user "$(id -u):$(id -g)" --entrypoint sh \
    -v "$PWD:/package:ro" -v "$artifact_dir:/handoff:ro" -w /package "wodby/drupal-php:$tag" -c \
    'seed=/handoff/baseline-seed.json; php scripts/check-baseline.php /handoff/drupal-base.gz "$seed" /handoff/baseline-manifest.json >/dev/null && php scripts/test-baseline.php /handoff/drupal-base.gz /handoff/baseline-manifest.json "$seed"'
  printf '体验数据库校验与负向测试通过。\n'
fi
printf '仓库检查通过，未附带数据库转储。\n'
