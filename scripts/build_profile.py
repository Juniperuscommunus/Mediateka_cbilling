"""Refresh plugin hashes without learning/accepting new firmware automatically."""
from pathlib import Path
import hashlib
import json

def refresh(root):
    plugin = root / 'plugin'
    path = plugin / 'compatibility.json'
    profile = json.loads(path.read_text(encoding='utf-8'))
    assert profile['schema'] == 1 and len(profile['firmware']) >= 12
    protected = sorted(p for p in plugin.rglob('*') if p.is_file()
                       and (p.suffix in {'.php', '.sh', '.ini'} or p.name == 'stream'))
    profile['plugin'] = {p.relative_to(plugin).as_posix(): hashlib.sha256(p.read_bytes()).hexdigest()
                         for p in protected}
    path.write_text(json.dumps(profile, indent=2) + '\n', encoding='utf-8', newline='\n')

if __name__ == '__main__':
    refresh(Path(__file__).resolve().parents[1])
