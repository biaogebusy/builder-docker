"""Verify missing handoff and deleted historical SQL are rejected."""
import io
import shutil
import subprocess
import tarfile
import tempfile
from pathlib import Path

root = Path(__file__).resolve().parents[1]
temporary = Path(tempfile.mkdtemp(prefix='xinshi-package-policy-'))

def run(*args, check=True):
    return subprocess.run(args, cwd=temporary, capture_output=True, text=True, check=check)

try:
    archive = subprocess.check_output(['git', 'archive', 'HEAD'], cwd=root)
    with tarfile.open(fileobj=io.BytesIO(archive)) as files:
        files.extractall(temporary)
    run('git', 'init', '-q')
    run('git', 'config', 'user.name', 'Installation policy test')
    run('git', 'config', 'user.email', 'test@example.test')
    run('git', 'config', 'commit.gpgsign', 'false')
    run('git', 'add', '.')
    run('git', 'commit', '-qm', 'Clean package')
    missing = run('./install.sh', check=False)
    assert missing.returncode != 0 and '安装包不附带数据库' in missing.stderr
    assert not (temporary / '.env').exists()
    (temporary / 'historical-test.sql').write_text('Synthetic policy test only.\n')
    run('git', 'add', '-f', 'historical-test.sql')
    run('git', 'commit', '-qm', 'Add synthetic SQL')
    (temporary / 'historical-test.sql').unlink()
    run('git', 'add', '-u')
    run('git', 'commit', '-qm', 'Delete SQL from current files')
    assert not run('git', 'ls-files', '*.sql').stdout.strip()
    historical = run('./scripts/check-security.sh', check=False)
    assert historical.returncode != 0 and 'historical-test.sql' in historical.stderr
    print('Missing handoff and SQL retained only in Git history are both rejected.')
finally:
    shutil.rmtree(temporary)
