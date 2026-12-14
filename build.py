"""Build only explicitly allowlisted plugin files; private research never enters ZIPs."""
from pathlib import Path
import hashlib
import json
import subprocess
import os
import shutil
import tempfile
import zipfile
import tarfile

ROOT = Path(__file__).resolve().parent
WORKSPACE = ROOT.parent
PHP = Path(os.environ.get('CBML_PHP', str(WORKSPACE / '.tools/php53/php.exe')))
RELEASE = ROOT / 'dist'

def build():
    from scripts.build_profile import refresh
    refresh(ROOT)
    # PHP 5.3 for Windows cannot open some OneDrive directories while they are synced.
    # Run the same sources and fixtures in a private temporary directory outside OneDrive.
    with tempfile.TemporaryDirectory(prefix='cbml-check-', dir=os.environ.get('CBML_BUILD_TEMP')) as temp:
        stage = Path(temp)
        shutil.copytree(ROOT / 'plugin', stage / 'plugin')
        shutil.copytree(ROOT / 'tests', stage / 'tests')
        (stage / 'test-work').mkdir()
        fwlib = Path(os.environ.get('CBML_FIRMWARE_LIB', str(WORKSPACE / 'research/cbilling/shell_ext/lib')))
        dune_api = Path(os.environ.get('CBML_DUNE_API', str(WORKSPACE / 'research/cbilling/reference/dune_api.php')))
        (stage / 'firmware/lib').mkdir(parents=True)
        for name in ('rows_factory.php', 'gcomps_factory.php', 'gcomp_geom.php', 'gcomp_margins.php', 'control_factory.php', 'action_factory.php', 'user_input_handler_registry.php', 'user_input_handler.php'):
            shutil.copyfile(fwlib / name, stage / 'firmware/lib' / name)
        shutil.copyfile(dune_api, stage / 'firmware/dune_api.php')
        hdutils = Path(os.environ.get('CBML_HDUTILS', str(WORKSPACE / 'research/cbilling/live-022/dune_utils.php')))
        shutil.copyfile(hdutils, stage / 'firmware/dune_utils.php')
        # Exercise the actual installed movie preview renderer and its dependencies.
        fwroot = fwlib.parent
        for folder in ('movies', 'common', 'lib'):
            for source in (fwroot / folder).glob('*.php'):
                dest = stage / 'firmware' / folder / source.name
                dest.parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(source, dest)
        for source in fwroot.glob('*.php'):
            shutil.copyfile(source, stage / 'firmware' / source.name)
        (stage / 'firmware/dunelib').mkdir(exist_ok=True)
        dune_lib = Path(os.environ.get('CBML_DUNE_LIB', str(WORKSPACE / 'research/cbilling/reference')))
        for name in ('dune_countries.php', 'dune_languages.php'):
            shutil.copyfile(dune_lib / name,
                            stage / 'firmware/dunelib' / name)
        test_env = dict(os.environ, CBML_TEST_FIRMWARE_ROOT=str(stage / 'firmware'),
                        CBML_TEST_DUNE_API=str(stage / 'firmware/dune_api.php'), CBML_TEST_HDUTILS=str(stage / 'firmware/dune_utils.php'),
                        CBML_TEST_PHP=str(PHP))

        for source in (stage / 'plugin').rglob('*.php'):
            subprocess.run([str(PHP), '-l', str(source)], check=True)
        scope = os.environ.get('CBML_TEST_SCOPE', 'full')
        if scope not in ('full', 'services'):
            raise RuntimeError('Unknown test scope')
        subprocess.run([str(PHP), str(stage / 'tests/test_safety.php')], check=True, env=test_env)
        if scope == 'full':
            subprocess.run([str(PHP), str(stage / 'tests/test_probe.php')], check=True, env=test_env)
        else:
            print('Scoped validation: services/menu integration; full r25 UI suite not run', flush=True)
        icons=WORKSPACE/'online-service-tiles/plugin'
        shutil.copytree(icons,stage/'icons-peer')
        test_env['CBML_TEST_ICONS_ROOT']=str(stage/'icons-peer')
        subprocess.run([str(PHP), str(stage/'tests/test_spacing.php')],check=True,env=test_env)
        subprocess.run([str(PHP), str(stage / 'tests/test_services.php')], check=True, env=test_env)
        subprocess.run([str(PHP), str(stage / 'tests/test_continue.php')], check=True, env=test_env)
        subprocess.run([str(PHP), '-n', str(stage / 'tests/test_relay.php')], check=True)
    RELEASE.mkdir(exist_ok=True)
    plugin_files = sorted(p for p in (ROOT / 'plugin').rglob('*') if p.is_file())
    expected = {'bin/update_supplier.php', 'runtime.php', 'safety.php', 'compatibility.json', 'lib/spacing.php', 'lib/continue.php', 'lib/continue_screen.php', 'bin/continue_native.php', 'lib/services.php', 'bin/service_guard.php', 'lib/preview.php', 'lib/metadata.php', 'icons/loading.png', 'icons/missing.png', 'icons/plugin-icon-108.png', 'icons/service-icon-108.png', 'icons/cover-transparent.png', 'icons/service.png', 'lib/catalog.php', 'bin/catalog_worker.php', 'icons/next.png', 'icons/previous.png', 'bin/movie_suppliers_update.sh', 'icons/logo.png', 'www/cgi-bin/stream', 'lib/menu.php', 'lib/firmware_ui.php', 'lib/control_adapter.php', 'lib/native.php', 'main.php', 'lib/relay.php', 'www/cgi-bin/stream.php', 'lib/api.php', 'bin/supplier.sh', 'www/cgi-bin/php.ini', 'dune_plugin.xml'}
    for source in plugin_files:
        if source.suffix in {'.php', '.xml', '.ini', '.sh'} or source.name == 'stream':
            raw = source.read_bytes()
            if b'\r' in raw:
                raise RuntimeError('Package text must use LF: ' + source.name)
            if b'fixture-public' in raw or b'fixture-private-token' in raw:
                raise RuntimeError('Test credentials in install package')
    actual = {p.relative_to(ROOT / 'plugin').as_posix() for p in plugin_files}
    if actual != expected:
        raise RuntimeError(f'Package allowlist mismatch: {actual ^ expected}')
    package = RELEASE / 'dune_plugin_mediateka_cbilling_1.0.12.zip'
    with zipfile.ZipFile(package, 'w', zipfile.ZIP_DEFLATED) as z:
        for p in plugin_files:
            info = zipfile.ZipInfo(p.relative_to(ROOT / 'plugin').as_posix())
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = (0o100755 if p.name in {'stream', 'supplier.sh', 'movie_suppliers_update.sh'} else 0o100744) << 16
            z.writestr(info, p.read_bytes())
    update_package = RELEASE / 'dune_plugin_mediateka_cbilling_1.0.12.tar.gz'
    with tarfile.open(update_package, 'w:gz') as archive:
        for p in plugin_files:
            info = archive.gettarinfo(str(p), p.relative_to(ROOT / 'plugin').as_posix())
            info.uid = info.gid = 0
            info.uname = info.gname = ''
            info.mode = 0o755 if p.name in {'stream', 'supplier.sh', 'movie_suppliers_update.sh'} else 0o644
            with p.open('rb') as f:
                archive.addfile(info, f)
    payload = update_package.read_bytes()
    feed = f'''<?xml version="1.0" encoding="UTF-8"?>
<dune_plugin_update_info>
  <schema>2</schema><name>cbilling_media_library_test</name>
  <next_check_update_timeout>21600</next_check_update_timeout>
  <plugin_version_descriptor>
    <version_index>1012</version_index><version>1.0.12</version>
    <beta>no</beta><critical>no</critical>
    <url>https://raw.githubusercontent.com/Juniperuscommunus/Mediateka_cbilling/main/packages/{update_package.name}</url>
    <md5>{hashlib.md5(payload).hexdigest()}</md5><size>{len(payload)}</size>
    <caption>Медиатека cbilling 1.0.12</caption>
  </plugin_version_descriptor>
</dune_plugin_update_info>
'''
    (ROOT / 'update_info.xml').write_text(feed, encoding='utf-8', newline='\n')
    sources = RELEASE / 'mediateka_cbilling_1.0.12_sources.zip'
    with zipfile.ZipFile(sources, 'w', zipfile.ZIP_DEFLATED) as z:
        for p in plugin_files + sorted((ROOT / 'tests').rglob('*.php')) + sorted((ROOT / 'tests').rglob('*.json')) + [
                ROOT / 'build.py', ROOT / 'scripts/build_profile.py', ROOT / 'README_RU.md', ROOT / 'VALIDATION_RU.md', ROOT / 'SAFETY_TEST_PLAN_RU.md', ROOT / 'RELEASE_NOTES_RU.md', ROOT / 'update_info.xml']:
            z.write(p, p.relative_to(ROOT).as_posix())
    receipts = []
    for p in (package, update_package, sources):
        receipts.append({'name': p.name, 'bytes': p.stat().st_size,
                         'sha256': hashlib.sha256(p.read_bytes()).hexdigest()})
    (RELEASE / 'SHA256SUMS.txt').write_text(''.join(f"{r['sha256']}  {r['name']}\n" for r in receipts), encoding='utf-8')
    print(json.dumps(receipts, indent=2))

if __name__ == '__main__':
    build()
