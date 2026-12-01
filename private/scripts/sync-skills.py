"""CLI-only, immutable private snapshots of explicitly configured skill packages."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import secrets

TEXT_EXTENSIONS = {'.md', '.txt', '.py', '.js', '.mjs', '.cjs', '.ts', '.tsx', '.jsx', '.json', '.jsonl', '.yaml', '.yml', '.sh', '.ps1', '.css', '.html', '.xml', '.csv', '.tsv', '.toml', '.ini', '.sql', '.tex', '.svg', '.r', '.ipynb'}
EXCLUDED = {'node_modules', 'vendor', '__pycache__', '.git', 'dist', 'build', 'tmp', 'temp', 'logs', 'test-results'}
PACKAGE_DIRS = {'skills', 'docs', 'references', 'scripts', 'assets', 'examples'}


def within(path, parent):
    try:
        path.relative_to(parent)
        return True
    except ValueError:
        return False


def safe_directory(path):
    if path.is_symlink() or getattr(path, 'is_junction', lambda: False)() or (path.exists() and (not path.is_dir() or path.resolve() != path)):
        raise ValueError('Snapshot directories cannot contain links')
    path.mkdir(parents=True, exist_ok=True)
    if path.resolve() != path:
        raise ValueError('Snapshot directory leaves its expected path')


def description(text, fallback):
    match = re.search(r'^description:\s*(.+)', text, re.MULTILINE)
    if not match:
        return fallback
    value = match.group(1).strip()
    if value.startswith('"'):
        try:
            value = json.loads(value)
        except (json.JSONDecodeError, TypeError):
            value = value.strip('"')
    elif value.startswith("'"):
        value = value.strip("'").replace("''", "'")
    return value[:1200] if value not in ('>', '|', '>-', '|-') else fallback


def sync(sources, destination):
    config = json.loads(sources.read_text(encoding='utf-8'))
    roots = {key: Path(value).resolve(strict=True) for key, value in config['roots'].items()}
    entries = []
    names = set()
    for item in config['skills']:
        name = 'codex:' + item['name']
        if not re.fullmatch(r'codex:[A-Za-z0-9][A-Za-z0-9:-]{0,119}', name) or name in names:
            raise ValueError('Invalid or duplicate skill name')
        names.add(name)
        origin = roots[item['root']]
        main = (origin / item['path']).resolve(strict=True)
        package = (origin / item['package']).resolve(strict=True) if 'package' in item else main.parent
        if not within(package, origin) or not within(main, package) or not main.is_file():
            raise ValueError('Skill source leaves the configured root')
        entries.append((name, main, package, 'package' in item))
    destination = destination.absolute()
    safe_directory(destination)
    safe_directory(destination / 'versions')
    version = secrets.token_hex(16)
    snapshot = destination / 'versions' / version
    snapshot.mkdir(parents=True)
    index = {'format': 1, 'version': version, 'skills': [], 'packages': {}}
    total_bytes = 0
    for name, main, package, is_plugin in entries:
        package_id = hashlib.sha256(str(package).casefold().encode('utf-8')).hexdigest()[:16]
        if package_id not in index['packages']:
            resources = {}
            for current, dirs, files in os.walk(package, followlinks=False):
                here = Path(current)
                dirs[:] = sorted(d for d in dirs if d not in EXCLUDED and not d.startswith('.')
                                 and not (here / d).is_symlink() and not getattr(here / d, 'is_junction', lambda: False)()
                                 and within((here / d).resolve(strict=True), package))
                if is_plugin and here == package:
                    dirs[:] = [d for d in dirs if d in PACKAGE_DIRS]
                for filename in sorted(files):
                    file = here / filename
                    if filename.startswith('.') or file.is_symlink() or file.suffix.lower() not in TEXT_EXTENSIONS:
                        continue
                    resolved = file.resolve(strict=True)
                    if not within(resolved, package) or file.stat().st_size > 2 * 1024 * 1024:
                        continue
                    raw = file.read_bytes()
                    if b'\0' in raw:
                        continue
                    try:
                        raw.decode('utf-8')
                    except UnicodeDecodeError:
                        continue
                    relative = file.relative_to(package).as_posix()
                    if any(part in ('.', '..') or '\\' in part or ':' in part for part in file.relative_to(package).parts):
                        continue
                    total_bytes += len(raw)
                    if total_bytes > 64 * 1024 * 1024 or len(resources) >= 4096:
                        raise ValueError('Skill library exceeds its bounded snapshot budget')
                    output = snapshot / 'packages' / package_id / relative
                    safe_directory(output.parent)
                    output.write_bytes(raw)
                    resources[relative] = {'sha256': hashlib.sha256(raw).hexdigest(), 'size_bytes': len(raw)}
            index['packages'][package_id] = {'resources': resources}
        entry = main.relative_to(package).as_posix()
        if entry not in index['packages'][package_id]['resources']:
            raise ValueError('A required SKILL.md is not a supported bounded UTF-8 file')
        index['skills'].append({'name': name, 'description': description(main.read_text(encoding='utf-8'), name), 'package': package_id, 'entry': entry})
    temporary = destination / ('.index-' + secrets.token_hex(8) + '.json')
    temporary.write_text(json.dumps(index, ensure_ascii=False, separators=(',', ':')), encoding='utf-8')
    os.replace(temporary, destination / 'index.json')
    return {'skills': len(index['skills']), 'resources': sum(len(p['resources']) for p in index['packages'].values()), 'bytes': total_bytes, 'version': version}


if __name__ == '__main__':
    project = Path(__file__).resolve().parent.parent
    parser = argparse.ArgumentParser()
    parser.add_argument('--sources', type=Path, default=project / 'config' / 'skill-sources.json')
    parser.add_argument('--destination', type=Path, default=project / 'skills' / 'codex-library')
    args = parser.parse_args()
    print(json.dumps(sync(args.sources, args.destination), ensure_ascii=False))
