"""Build the B13 pilot trial ZIP from local, already-installed dependencies."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import stat
import subprocess
import tempfile
from zipfile import ZipFile, ZipInfo, ZIP_DEFLATED

ROOT = Path(__file__).resolve().parents[1]
ASSETS = ROOT / 'scripts/remote-trial'
TOOLS = ROOT / '.tools'
OUTPUT = ROOT / 'docs/build-reports/evidence/B13-remote-trial.zip'
PHP = shutil.which('php')
NODE = shutil.which('node')
COMPOSER = Path('C:/ProgramData/ComposerSetup/bin/composer.phar')


def copy_tree(source, target):
    for path in [source, *source.rglob('*')]:
        if path.is_symlink() or getattr(path, 'is_junction', lambda: False)():
            raise ValueError(f'Linked path cannot be packaged: {path}')
    shutil.copytree(source, target)


def build(stage, php, node, composer):
    env = {**os.environ, 'NEXT_PUBLIC_REMOTE_TRIAL': '1', 'NEXT_PUBLIC_PANEL_BASE': '/trial', 'NEXT_PUBLIC_ACCOUNTING_API': '/trial/api/v1',
           'NEXT_PUBLIC_ACCOUNTING_LOGO': '', 'NEXT_TELEMETRY_DISABLED': '1', 'COMPOSER_DISABLE_NETWORK': '1'}
    private = stage / 'private'
    private.mkdir()
    for name in ('app', 'bootstrap', 'config', 'resources', 'routes', 'vendor'):
        copy_tree(ROOT / name, private / name)
    for cache in (private / 'bootstrap/cache').glob('*.php'):
        cache.unlink()
    copy_tree(ROOT / 'database/migrations', private / 'database/migrations')
    for name in ('artisan', 'composer.json', 'composer.lock'):
        shutil.copy2(ROOT / name, private / name)
    for name in ('setup.php', 'guard.php', 'host.env.example'):
        shutil.copy2(ASSETS / name, private / name)
    for name in ('trial-fixture.php', 'trial-presentation.php'):
        shutil.copy2(ROOT / 'scripts' / name, private / name)
    for name in ('storage/app', 'storage/app/private', 'storage/framework/cache/data', 'storage/framework/sessions',
                 'storage/framework/views', 'storage/logs'):
        (private / name).mkdir(parents=True, exist_ok=True)

    subprocess.run([php, composer, 'install', '--no-dev', '--prefer-dist', '--no-scripts', '--no-plugins',
                    '--no-interaction', '--optimize-autoloader'], cwd=private, env=env, check=True)
    metadata = json.loads((private / 'vendor/composer/installed.json').read_text(encoding='utf-8'))
    prod = {p['name'] for p in json.loads((private / 'composer.lock').read_text(encoding='utf-8'))['packages']}
    assert not metadata['dev'] and {p['name'] for p in metadata['packages']} == prod
    print(f'Production vendor verified: {len(prod)} locked packages.', flush=True)

    subprocess.run([node, ROOT / 'node_modules/next/dist/bin/next', 'build', 'apps/accounting', '--turbopack'],
                   cwd=ROOT, env=env, check=True)
    docroot = stage / 'docroot'
    docroot.mkdir()
    trial = docroot / 'trial'
    copy_tree(ROOT / 'apps/accounting/.remote-trial-out', trial)
    shutil.copy2(ASSETS / 'docroot.htaccess', trial / '.htaccess')
    shutil.copy2(ASSETS / 'front.php', trial / 'index.php')
    shutil.copy2(ASSETS / 'robots.txt', trial / 'robots.txt')
    shutil.copy2(ASSETS / 'robots.txt', docroot / 'robots-trial.txt')

    for p in trial.rglob('*'):
        if p.is_file() and (p.suffix in {'.php', '.map'} or p.name.startswith('.')) and p.name not in {'index.php', '.htaccess'}:
            raise ValueError(f'Unexpected file in static output: {p}')
    assert (trial / 'index.html').is_file() and (trial / 'sale-print/index.html').is_file()


def archive(stage):
    OUTPUT.parent.mkdir(parents=True, exist_ok=True)
    temporary = stage / 'archive.zip.tmp'
    entries = [p for p in stage.rglob('*')]
    with ZipFile(temporary, 'w', compression=ZIP_DEFLATED, compresslevel=6) as output:
        for path in sorted(entries):
            name = path.relative_to(stage).as_posix()
            if path.is_dir():
                item = ZipInfo(name + '/')
                item.create_system = 3
                item.external_attr = (stat.S_IFDIR | 0o755) << 16 | 0x10
                output.writestr(item, b'')
            else:
                output.write(path, name)
    with ZipFile(temporary) as result:
        names = set(result.namelist())
        assert not any('\\' in n or n.startswith('/') or '..' in n.split('/') for n in names)
        for required in ('private/storage/framework/cache/data/', 'private/storage/framework/sessions/',
                         'private/storage/framework/views/', 'private/storage/logs/', 'private/bootstrap/cache/',
                         'private/vendor/psr/log/src/LoggerInterface.php', 'docroot/trial/.htaccess',
                         'docroot/trial/index.php', 'private/setup.php'):
            assert required in names, required
        assert 'private/.env' not in names and not any('b13-credentials' in n for n in names)
        assert not result.testzip()
        print(f'ZIP entries: {len(names)}', flush=True)
    os.replace(temporary, OUTPUT)
    with OUTPUT.open('rb') as handle:
        digest = hashlib.file_digest(handle, 'sha256').hexdigest()
    print(f'{OUTPUT.name}: {OUTPUT.stat().st_size} bytes')
    print(f'SHA-256: {digest}')
    OUTPUT.with_suffix('.sha256').write_text(f'{digest}  {OUTPUT.name}\n', encoding='ascii')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', default='C:/xampp/php/php.exe' if Path('C:/xampp/php/php.exe').is_file() else PHP)
    bundled = TOOLS / 'node-v22.24.0-win-x64/node.exe'
    parser.add_argument('--node', default=str(bundled) if bundled.is_file() else NODE)
    parser.add_argument('--composer', default=str(COMPOSER) if COMPOSER.is_file() else None)
    parser.add_argument('--output', type=Path, default=OUTPUT)
    args = parser.parse_args()
    OUTPUT = args.output.resolve()
    if not all((args.php, args.node, args.composer)):
        parser.error('Supply PHP 8.2, Node 22, and the path to composer.phar.')
    TOOLS.mkdir(exist_ok=True)
    with tempfile.TemporaryDirectory(prefix='b13-build-', dir=TOOLS) as temp:
        stage = Path(temp)
        build(stage, args.php, args.node, args.composer)
        archive(stage)
