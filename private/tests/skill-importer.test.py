import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
import os
import subprocess

loader = importlib.util.spec_from_file_location('skill_sync', Path(__file__).resolve().parents[1] / 'scripts' / 'sync-skills.py')
module = importlib.util.module_from_spec(loader)
loader.loader.exec_module(module)


class SkillImporterTest(unittest.TestCase):
    def test_existing_versions_junction_cannot_redirect_snapshot_writes(self):
        with tempfile.TemporaryDirectory(prefix='private-ai-skill-junction-') as temp:
            root = Path(temp)
            source = root / 'source'
            source.mkdir()
            (source / 'SKILL.md').write_text('# Skill', encoding='utf-8')
            settings = root / 'sources.json'
            settings.write_text(json.dumps({'roots': {'local': str(source)}, 'skills': [{'name': 'demo', 'root': 'local', 'path': 'SKILL.md'}]}), encoding='utf-8')
            destination = root / 'library'
            destination.mkdir()
            outside = root / 'outside'
            outside.mkdir()
            (destination / 'index.json').write_bytes(b'PREVIOUS_INDEX')
            if os.name == 'nt':
                helper = root / 'junction.ps1'
                helper.write_text("param($Link,$Target)\n$ErrorActionPreference='Stop'\nNew-Item -ItemType Junction -Path $Link -Target $Target | Out-Null", encoding='utf-8')
                pwsh = Path(os.environ['LOCALAPPDATA']) / 'Programs/CodexTools/PowerShell/7.6.5/pwsh.exe'
                subprocess.run([str(pwsh), '-NoProfile', '-File', str(helper), '-Link', str(destination / 'versions'), '-Target', str(outside)], check=True, creationflags=subprocess.CREATE_NO_WINDOW)
            else:
                (destination / 'versions').symlink_to(outside, target_is_directory=True)
            with self.assertRaises(ValueError):
                module.sync(settings, destination)
            self.assertEqual((destination / 'index.json').read_bytes(), b'PREVIOUS_INDEX')
            self.assertEqual(list(outside.iterdir()), [])

    def test_snapshot_preserves_exact_sources_and_keeps_live_version_on_failure(self):
        with tempfile.TemporaryDirectory(prefix='private-ai-skill-import-') as temp:
            root = Path(temp)
            source = root / 'source'
            skill = source / 'package' / 'skills' / 'demo'
            skill.mkdir(parents=True)
            (source / 'package' / 'docs').mkdir()
            raw = b'---\nname: demo\ndescription: "A test skill"\n---\n# Exact bytes\r\n'
            (skill / 'SKILL.md').write_bytes(raw)
            (source / 'package' / 'docs' / 'reference.md').write_text('Shared reference', encoding='utf-8')
            (source / 'package' / 'docs' / 'binary.txt').write_bytes(b'not\0text')
            config = {'roots': {'local': str(source)}, 'skills': [{'name': 'demo', 'root': 'local', 'package': 'package', 'path': 'package/skills/demo/SKILL.md'}]}
            settings = root / 'sources.json'
            settings.write_text(json.dumps(config), encoding='utf-8')
            destination = root / 'private-library'
            result = module.sync(settings, destination)
            index_before = (destination / 'index.json').read_bytes()
            index = json.loads(index_before)
            entry = index['skills'][0]
            copied = destination / 'versions' / result['version'] / 'packages' / entry['package'] / entry['entry']
            self.assertEqual(copied.read_bytes(), raw)
            self.assertEqual(result['skills'], 1)
            self.assertIn('docs/reference.md', index['packages'][entry['package']]['resources'])
            self.assertNotIn('docs/binary.txt', index['packages'][entry['package']]['resources'])
            config['skills'][0]['path'] = '../outside/SKILL.md'
            settings.write_text(json.dumps(config), encoding='utf-8')
            with self.assertRaises((ValueError, FileNotFoundError)):
                module.sync(settings, destination)
            self.assertEqual((destination / 'index.json').read_bytes(), index_before)


if __name__ == '__main__':
    unittest.main()
