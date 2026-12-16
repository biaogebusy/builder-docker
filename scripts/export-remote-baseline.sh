#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
ssh_target=${1:?Usage: export-remote-baseline.sh SSH_TARGET CMS_CONTAINER HTTPS_SOURCE_ORIGIN}
source_container=${2:?Usage: export-remote-baseline.sh SSH_TARGET CMS_CONTAINER HTTPS_SOURCE_ORIGIN}
source_uri=${3:?Usage: export-remote-baseline.sh SSH_TARGET CMS_CONTAINER HTTPS_SOURCE_ORIGIN}
[[ $ssh_target =~ ^[a-zA-Z0-9][a-zA-Z0-9@._:-]*$ && $source_container =~ ^[a-zA-Z0-9_.-]+$ && \
   $source_uri =~ ^https://[a-zA-Z0-9.-]+(:[0-9]+)?/?$ ]] || { echo '无效的 SSH 目标、源容器或 HTTPS 来源。' >&2; exit 1; }
umask 077
mkdir .remote-baseline-export.lock || { echo '已有远程导出任务，请先检查。' >&2; exit 1; }
job=$(openssl rand -hex 8)
remote_dir="/tmp/xinshi-baseline-tools-$job"
printf '本次任务：%s；源站临时工具目录：%s\n' "$job" "$remote_dir" >&2
mkdir -p private/baseline-source
local_dir="$PWD/private/baseline-source/job-$job"
mkdir -m 700 "$local_dir"
remote() { ssh -o BatchMode=yes -o StrictHostKeyChecking=yes -o ConnectTimeout=10 -o ServerAliveInterval=15 -o ServerAliveCountMax=3 -- "$ssh_target" "$@"; }
cleanup() {
  remote "rm -rf '$remote_dir'" >/dev/null 2>&1 || true
  rmdir .remote-baseline-export.lock
}
trap cleanup EXIT
remote "umask 077; mkdir '$remote_dir'"
tar -cf - scripts/capture-baseline.php scripts/check-baseline.php scripts/export-site-baseline.sh | \
  remote "tar -xf - -C '$remote_dir'"
remote "cd '$remote_dir'; bash scripts/export-site-baseline.sh '$source_container' '$source_uri'" > "$local_dir/capture.log"
remote "cat '$remote_dir/private/baseline-source/baseline-seed.json'" > "$local_dir/baseline-seed.json"
remote "gzip -1 -c '$remote_dir/private/baseline-source/source-code.tar'" > "$local_dir/source-code.tar.gz"
python3 - "$local_dir" <<'SOURCE'
from pathlib import Path, PurePosixPath
import gzip,hashlib,json,os,posixpath,sys,tarfile,urllib.request
root=Path(sys.argv[1]); seed=json.loads((root/'baseline-seed.json').read_text())
if hashlib.sha256(Path('scripts/capture-baseline.php').read_bytes()).hexdigest()!=seed['source']['capture_script_sha256']: raise SystemExit('源站采集脚本版本不一致。')
with urllib.request.urlopen(seed['source']['origin']+'/api/v3/node/component',timeout=30) as response:
 if hashlib.sha256(response.read()).hexdigest()!=seed['source']['catalog_response_sha256']: raise SystemExit('源容器与公开 HTTPS 目录不一致，或目录在采集期间发生变化。')
archive=root/'source-code.tar'
digest=hashlib.sha256(); size=0
with gzip.open(root/'source-code.tar.gz','rb') as source, archive.open('wb') as output:
 while True:
  chunk=source.read(1048576)
  if not chunk: break
  size+=len(chunk)
  if size>2000000000: raise SystemExit('源码快照超过 2 GB。')
  digest.update(chunk); output.write(chunk)
if digest.hexdigest()!=seed['source']['code_archive_sha256']: raise SystemExit('源码传输摘要不一致。')
target=root/'source-code'; target.mkdir(mode=0o700)
def allowed(name):
 p=PurePosixPath(name)
 if p.is_absolute() or '..' in p.parts: return False
 return name.rstrip('/') in ['composer.json','composer.lock','vendor','docroot/core','docroot/modules','docroot/profiles','docroot/themes',
  'docroot/autoload.php','docroot/autoload_runtime.php','docroot/index.php','docroot/sites/default/default.settings.php','docroot/sites/default/default.services.yml'] or \
  any(name.startswith(prefix) for prefix in ['vendor/','docroot/core/','docroot/modules/','docroot/profiles/','docroot/themes/'])
with tarfile.open(archive) as files:
 members=files.getmembers()
 for member in members:
  if not allowed(member.name) or member.isdev(): raise SystemExit('源码归档包含不允许的路径或文件类型。')
  if member.issym() or member.islnk():
   destination=posixpath.normpath(posixpath.join(posixpath.dirname(member.name),member.linkname) if member.issym() else member.linkname)
   if not allowed(destination): raise SystemExit('源码归档包含越界链接。')
  member.uid=os.getuid(); member.gid=os.getgid(); member.uname=None; member.gname=None; member.mode &= 0o777
 files.extractall(target,members=members)
if hashlib.sha256((target/'composer.lock').read_bytes()).hexdigest()!=seed['source']['composer_lock_sha256']: raise SystemExit('源站与代码快照的 Composer lock 不一致。')
SOURCE
./scripts/export-baseline.sh "$local_dir/source-code" "$local_dir/baseline-seed.json"
printf '%s\n' "$local_dir/source-code" > private/baseline-source/latest-code-path.txt
chmod 600 private/baseline-source/latest-code-path.txt
printf '远程公开基准内容已通过 SSH 采集，体验数据库在本机构建完成。\n代码快照：%s\n' "$local_dir/source-code"
