#!/usr/bin/env python3
"""Build a reproducible native plugin ZIP from committed Git blobs."""
import argparse
import hashlib
import json
import os
import re
from pathlib import Path
import subprocess
import zipfile
from datetime import datetime

def git(root, *args):
    return subprocess.run(['git', '-C', str(root), *args], check=True, capture_output=True).stdout

def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--output', default='dist')
    args = parser.parse_args()
    root = Path(__file__).resolve().parents[1]
    commit = git(root, 'rev-parse', '--verify', args.ref+'^{commit}').decode().strip()
    assets = json.loads(git(root, 'show', commit + ':docs/RELEASE-ASSETS.json'))
    tag = assets['version']
    release_tag = assets.get('release_tag', tag)
    if release_tag not in (tag, tag + '-r2', tag + '-r3'):
        raise SystemExit('Invalid release revision')
    if not re.fullmatch(r'v[0-9]+\.[0-9]+\.[0-9]+(-rc\.[0-9]+)?', tag):
        raise SystemExit('Invalid release version')
    if os.getenv('GITHUB_REF_TYPE') == 'tag' and os.environ['GITHUB_REF_NAME'] != release_tag:
        raise SystemExit('Tag differs from the committed release metadata')
    if assets['prerelease'] is not ('-rc.' in tag):
        raise SystemExit('Incorrect prerelease flag')
    installer = 'six_distribution-' + tag[1:] + '.zip'
    if (assets['installer'] != installer or assets['checksum_file'] != 'SHA256SUMS.txt'
            or assets['extract_to'] != 'public/plugins/'
            or assets['install_directory'] != 'public/plugins/addon/six_distribution'):
        raise SystemExit('Incorrect installer or installation path')
    for doc in ['docs/INSTALLATION.md', 'docs/COMPATIBILITY.md', 'docs/RELEASE-'+tag[1:]+'.md']:
        if not git(root, 'show', commit + ':' + doc).strip():
            raise SystemExit('Empty ' + doc)
    if not assets['prerelease']:
        link = f'https://github.com/006IDC/zjmf-v10-distribution/releases/download/{release_tag}/{installer}'
        for doc in ['README.md', 'docs/INSTALLATION.md']:
            if link.encode() not in git(root, 'show', commit + ':' + doc):
                raise SystemExit('Incorrect installer link in ' + doc)
    tree = git(root, 'ls-tree', '-r', '-z', commit).split(b'\0')
    entries = []
    for record in tree:
        if not record:
            continue
        metadata, raw_path = record.split(b'\t', 1)
        mode, kind, blob = metadata.decode().split()
        path = raw_path.decode()
        if path.startswith('public/plugins/addon/six_distribution/'):
            if kind != 'blob' or mode not in ('100644', '100755'):
                raise SystemExit('Only regular committed payload files are allowed')
            relative = path[len('public/plugins/addon/six_distribution/'):]
            if '\\' in relative or {'', '.', '..'}.intersection(relative.split('/')):
                raise SystemExit('Invalid payload path')
            data = git(root, 'cat-file', 'blob', blob)
            entries.append(('addon/six_distribution/'+relative, data))
    if not entries:
        raise SystemExit('Missing committed plugin payload')
    if len(entries) != assets['runtime_members']:
        raise SystemExit('Incorrect runtime file count')
    entry = dict(entries)['addon/six_distribution/SixDistribution.php']
    version = re.search(rb"""public\s+const\s+VERSION\s*=\s*['"]([^'"]+)['"]""", entry)
    if not re.search(rb"""['"]version['"]\s*=>\s*self::VERSION\b""", entry):
        raise SystemExit('Entry must use its VERSION constant')
    if not version or version[1].decode() != tag[1:]:
        raise SystemExit('Incorrect entry version')
    # Generated metadata is separate from the committed runtime file count.
    index = 'addon/six_distribution/v10-manifest.json'
    hashes = {name: hashlib.sha256(data).hexdigest() for name, data in entries}
    if index in hashes:
        raise SystemExit('Reserved offline manifest path')
    manifest = json.dumps({'version': tag[1:], 'files': hashes}, sort_keys=True)
    entries.append((index, (manifest + '\n').encode()))
    output = Path(args.output)
    output.mkdir(parents=True, exist_ok=True)
    archive = output/installer
    # ThinkPHP recompiles a template only when its file time increases.
    stamp = datetime.strptime(assets['archive_time_utc'], '%Y-%m-%dT%H:%M:%SZ').timetuple()[:6]
    with zipfile.ZipFile(archive, 'w', compression=zipfile.ZIP_DEFLATED, compresslevel=9) as package:
        for name, data in sorted(entries):
            info = zipfile.ZipInfo(name, stamp)
            info.create_system = 3
            info.external_attr = 0o100644 << 16
            info.compress_type = zipfile.ZIP_DEFLATED
            package.writestr(info, data, compress_type=zipfile.ZIP_DEFLATED, compresslevel=9)
    with zipfile.ZipFile(archive) as package:
        actual = {n: hashlib.sha256(package.read(n)).hexdigest()
                  for n in package.namelist() if n != index}
        if json.loads(package.read(index)) != {'version': tag[1:], 'files': actual}:
            raise SystemExit('Offline manifest mismatch')
    result = {
        'commit':commit, 'archive':archive.name,
        'sha256':hashlib.sha256(archive.read_bytes()).hexdigest(),
        'members':[{'path':name,'sha256':hashlib.sha256(data).hexdigest()} for name,data in sorted(entries)],
    }
    (output/'manifest.json').write_text(json.dumps(result, ensure_ascii=False, indent=2)+'\n')
    (output/'SHA256SUMS.txt').write_text(result['sha256']+'  '+archive.name+'\n')
    print(json.dumps({'commit':commit,'archive':str(archive),'sha256':result['sha256'],'files':len(entries)}))

if __name__ == '__main__':
    main()
