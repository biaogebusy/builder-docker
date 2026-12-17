"""Build the one-file operator entry from the existing export inputs."""
import base64
import gzip
import io
from pathlib import Path
import re
import shlex
import subprocess
import sys
import tarfile

if len(sys.argv) != 2:
    raise SystemExit('Usage: build-export-script.py OUTPUT_SCRIPT')
root = Path(__file__).resolve().parents[1]
inputs = shlex.split(re.search(r'^inputs=\(([^\n]+)\)$', (root/'scripts/export-baseline.sh').read_text(), re.M)[1])
revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=root, text=True).strip()
archive = io.BytesIO()
with tarfile.open(fileobj=archive, mode='w') as files:
    for name in inputs:
        info = files.gettarinfo(str(root/name), arcname=name)
        info.uid = info.gid = info.mtime = 0
        info.uname = info.gname = ''
        with (root/name).open('rb') as source:
            files.addfile(info, source)
entry = r'''#!/usr/bin/env bash
set -euo pipefail
# Generated from builder-docker @REVISION@; maintain the source scripts there.
source_container=${1:?Usage: bash export-baseline.sh CMS_CONTAINER HTTPS_SOURCE_ORIGIN}
source_uri=${2:?Usage: bash export-baseline.sh CMS_CONTAINER HTTPS_SOURCE_ORIGIN}
cms_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)
[[ -f "$cms_dir/vendor/bin/drush" && -d "$cms_dir/docroot/core" ]] || { echo '请把脚本放到含 vendor/ 和 docroot/ 的 CMS 根目录。' >&2; exit 1; }
command -v python3 >/dev/null
umask 077
work_dir=$(mktemp -d)
successful=false
cleanup() {
  if [[ $successful == true ]]; then rm -rf "$work_dir";
  else printf '本次临时文件与失败日志保存在：%s\n' "$work_dir" >&2; fi
}
trap cleanup EXIT
python3 - "${BASH_SOURCE[0]}" "$work_dir" <<'PY'
import base64,io,sys,tarfile
from pathlib import Path
payload=Path(sys.argv[1]).read_bytes().split(b'\n__XINSHI_BASELINE_PAYLOAD__\n',1)[1]
with tarfile.open(fileobj=io.BytesIO(base64.b64decode(payload)),mode='r:gz') as archive:
 archive.extractall(sys.argv[2])
PY
if ! XINSHI_BASELINE_SOURCE_DIR="$cms_dir" bash "$work_dir/scripts/export-site-baseline.sh" \
  "$source_container" "$source_uri" > "$work_dir/export.log" 2>&1; then
  printf '导出失败，请查看日志：%s/export.log\n' "$work_dir" >&2
  exit 1
fi
output_root="$(dirname "$cms_dir")/xinshi-baseline-exports"
mkdir -p "$output_root"
output_dir="$output_root/$(date -u +%Y%m%dT%H%M%SZ)-$(openssl rand -hex 4)"
mv "$work_dir/private/baseline" "$output_dir"
mv "$work_dir/export.log" "$output_dir.log"
successful=true
printf '导出完成。交付文件目录：%s\n导出日志：%s.log\n' "$output_dir" "$output_dir"
exit 0
__XINSHI_BASELINE_PAYLOAD__
'''
payload = base64.encodebytes(gzip.compress(archive.getvalue(), mtime=0)).decode('ascii')
output = Path(sys.argv[1])
output.write_text(entry.replace('@REVISION@', revision) + payload)
output.chmod(0o700)
print(output)
