"""Verify the built installer advances ThinkPHP's template and browser cache keys."""
import json
from pathlib import Path
import re
import subprocess
import zipfile

meta = 'docs/RELEASE-ASSETS.json'
release = json.loads(Path(meta).read_text())
# Earlier packages used constant 2000 or 2026 timestamps. Later versions
# must also advance from the last distinct release, including patch releases.
previous = '2026-01-01T00:00:00Z'
history = subprocess.check_output(['git', 'log', '--format=%H', '--', meta], text=True)
for commit in history.splitlines():
    prior = json.loads(subprocess.check_output(['git', 'show', commit + ':' + meta]))
    if prior['version'] != release['version']:
        previous = prior.get('archive_time_utc', previous)
        break

with zipfile.ZipFile(Path('dist') / release['installer']) as package:
    pages = [f for f in package.infolist() if f.filename.endswith('.html')]
    if not pages:
        raise SystemExit('No plugin templates found')
    for page in pages:
        stamp = '%04d-%02d-%02dT%02d:%02d:%02dZ' % page.date_time
        if stamp <= previous or stamp != release.get('archive_time_utc'):
            raise SystemExit(f'{page.filename}: ZIP time {stamp} must advance beyond {previous} and match release metadata')
        html = package.read(page).decode()
        for path, query in re.findall(r'''(?:src|href)=["']/plugins/([^"'?]+\.(?:js|css))([^"']*)["']''', html):
            if path not in package.namelist() or query != '?v=' + release['version'][1:]:
                raise SystemExit(f'{page.filename}: missing or stale asset {path}{query}')
print(f'PASS {len(pages)} templates, ZIP time {stamp} > {previous}, versioned assets')
