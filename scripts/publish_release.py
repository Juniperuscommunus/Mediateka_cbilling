"""Publish the validated packages using only the repository-scoped Actions token."""
import hashlib
import json
import os
import sys
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
from pathlib import Path

root = Path(__file__).resolve().parents[1]
feed = ET.parse(root / 'update_info.xml').getroot().find('plugin_version_descriptor')
version = feed.findtext('version')
manifest = ET.parse(root / 'plugin/dune_plugin.xml').getroot()
assert version == manifest.findtext('version')
assert feed.findtext('version_index') == manifest.findtext('version_index')
packages = root / 'packages'
checks = {}
for line in (packages / 'SHA256SUMS.txt').read_text().splitlines():
    digest, name = line.split(None, 1)
    name = name.strip()
    assert Path(name).name == name
    assert hashlib.sha256((packages / name).read_bytes()).hexdigest() == digest
    checks[name] = digest
update_name = Path(urllib.parse.urlparse(feed.findtext('url')).path).name
payload = (packages / update_name).read_bytes()
assert len(payload) == int(feed.findtext('size'))
assert hashlib.md5(payload).hexdigest() == feed.findtext('md5')
if '--check' in sys.argv:
    print('Release packages and update feed verified:', version)
    sys.exit(0)

repo = os.environ['GITHUB_REPOSITORY']
assert repo == 'Juniperuscommunus/Mediateka_cbilling'
token = os.environ['GITHUB_TOKEN']
api = 'https://api.github.com/repos/' + repo

def request(url, data=None, method=None, binary=False):
    headers = {'Authorization': 'Bearer ' + token, 'Accept': 'application/vnd.github+json',
               'X-GitHub-Api-Version': '2022-11-28', 'User-Agent': 'Mediateka-Cbilling-release'}
    if data is not None:
        headers['Content-Type'] = 'application/octet-stream' if binary else 'application/json'
        if not binary:
            data = json.dumps(data).encode()
    req = urllib.request.Request(url, data=data, headers=headers, method=method)
    with urllib.request.urlopen(req, timeout=60) as response:
        return json.load(response)

tag = 'v' + version
try:
    release = request(api + '/releases/tags/' + tag)
except urllib.error.HTTPError as error:
    if error.code != 404:
        raise
    release = request(api + '/releases', {
        'tag_name': tag, 'target_commitish': os.environ['GITHUB_SHA'],
        'name': 'Медиатека cbilling ' + version,
        'body': (root / 'RELEASE_NOTES_RU.md').read_text(encoding='utf-8'),
        'draft': False, 'prerelease': False}, method='POST')
upload = release['upload_url'].split('{')[0]
assert urllib.parse.urlparse(upload).hostname == 'uploads.github.com'
existing = {a['name']: a for a in release['assets']}
for name in list(checks) + ['SHA256SUMS.txt']:
    contents = (packages / name).read_bytes()
    if name in existing:
        asset = existing[name]
        expected = 'sha256:' + hashlib.sha256(contents).hexdigest()
        digest = asset.get('digest')
        if not digest:
            with urllib.request.urlopen(asset['browser_download_url'], timeout=60) as response:
                digest = 'sha256:' + hashlib.sha256(response.read()).hexdigest()
        assert digest == expected, 'Existing release asset differs: ' + name
        print('Already published:', name)
        continue
    asset = request(upload + '?' + urllib.parse.urlencode({'name': name}),
                    contents, method='POST', binary=True)
    assert asset['state'] == 'uploaded' and asset['size'] == len(contents)
    print('Published:', name)
print(release['html_url'])
