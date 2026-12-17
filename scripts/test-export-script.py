"""Check the portable script, its embedded inputs and CMS directory binding."""
import base64
import io
import os
from pathlib import Path
import re
import shutil
import subprocess
import tarfile
import tempfile

root = Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='xinshi-export-script-') as temporary:
    work = Path(temporary)
    script = work/'export-baseline.sh'
    subprocess.run(['python3', str(root/'scripts/build-export-script.py'), str(script)], check=True, stdout=subprocess.DEVNULL)
    other = work/'other.sh'
    subprocess.run(['python3', str(root/'scripts/build-export-script.py'), str(other)], check=True, stdout=subprocess.DEVNULL)
    assert script.read_bytes() == other.read_bytes()
    subprocess.run(['bash', '-n', str(script)], check=True)
    payload = script.read_bytes().split(b'\n__XINSHI_BASELINE_PAYLOAD__\n', 1)[1]
    with tarfile.open(fileobj=io.BytesIO(base64.b64decode(payload)), mode='r:gz') as archive:
        members = archive.getmembers()
        assert len(members) == 8 and all(m.isfile() for m in members)
        for member in members:
            assert archive.extractfile(member).read() == (root/member.name).read_bytes()
    invalid = subprocess.run(['bash', str(script), 'cms', 'https://cms.example.test'], capture_output=True, text=True)
    assert invalid.returncode and 'CMS 根目录' in invalid.stderr
    cms = work/'cms'
    mounted = work/'another-cms'
    for path in [cms, mounted]:
        (path/'vendor/bin').mkdir(parents=True)
        (path/'vendor/bin/drush').touch()
        (path/'docroot/core').mkdir(parents=True)
    installed = cms/'export-baseline.sh'
    shutil.copy2(script, installed)
    binary = work/'bin'
    binary.mkdir()
    docker = binary/'docker'
    docker.write_text('#!/bin/sh\nif [ "$1" = inspect ]; then printf "%s\\n" "$TEST_CMS_MOUNT"; fi\n')
    docker.chmod(0o700)
    result = subprocess.run(['bash', str(installed), 'cms', 'https://cms.example.test'], cwd=work,
                            env={**os.environ, 'PATH':str(binary)+os.pathsep+os.environ['PATH'], 'TEST_CMS_MOUNT':str(mounted)},
                            capture_output=True, text=True)
    assert result.returncode
    log = Path(re.search(r'导出失败，请查看日志：(.+)/export.log', result.stderr)[1])
    try:
        assert 'CMS 容器挂载与脚本所在的 CMS 根目录不一致' in (log/'export.log').read_text()
        assert not (log/'private/baseline-source').exists()
        assert not (work/'xinshi-baseline-exports').exists()
        assert not (cms/'private').exists()
        assert {p.relative_to(cms).as_posix() for p in cms.rglob('*') if p.is_file()} == {'vendor/bin/drush', 'export-baseline.sh'}
    finally:
        shutil.rmtree(log)
print('Single-file inputs, deterministic generation and CMS-root binding passed.')
