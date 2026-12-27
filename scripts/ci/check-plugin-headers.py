#!/usr/bin/env python3
# Same checks as the 'Verify plugin versions and CSS integrity' step of
# package-plugins.yml, runnable on pull requests and locally.
import os, re, sys

errors = []
for slug in sorted(os.listdir('plugins')):
    p = os.path.join('plugins', slug)
    if not os.path.isdir(p):
        continue
    main = os.path.join(p, f'{slug}.php')
    if not os.path.isfile(main):
        errors.append(f'{slug}: missing main file {slug}.php')
        continue
    text = open(main, encoding='utf-8', errors='replace').read()
    m = re.search(r'^\s*\*?\s*Version:\s*([0-9][0-9A-Za-z._-]*)\s*$', text[:4096], re.M | re.I)
    if not m:
        errors.append(f'{slug}: Version header not found')
        continue
    ver = m.group(1).strip()
    for k, cv in re.findall(r"define\(\s*'([A-Z0-9_]*VERSION)'\s*,\s*'([^']+)'\s*\)", text):
        if 'DB_' in k:
            continue
        if cv != ver:
            errors.append(f'{slug}: header {ver} != {k} {cv}')
    rm = os.path.join(p, 'readme.txt')
    if os.path.isfile(rm):
        rt = open(rm, encoding='utf-8', errors='replace').read()
        sm = re.search(r'^Stable tag:\s*(\S+)', rt, re.M | re.I)
        if sm and sm.group(1).strip() != ver:
            errors.append(f'{slug}: header {ver} != readme.txt Stable tag {sm.group(1).strip()}')
    cl = os.path.join(p, 'CHANGELOG.md')
    if os.path.isfile(cl):
        ct = open(cl, encoding='utf-8', errors='replace').read()
        cm = re.search(r'^##\s+\[?v?([0-9][0-9A-Za-z.\-]*)\]?', ct, re.M)
        if cm and cm.group(1).strip() != ver:
            errors.append(f'{slug}: header {ver} != CHANGELOG.md top {cm.group(1).strip()}')
    for root, dirs, files in os.walk(p):
        dirs[:] = [d for d in dirs if d not in {'.git', '__pycache__', 'node_modules'}]
        for fn in files:
            if not fn.endswith('.css'):
                continue
            fp = os.path.join(root, fn)
            s = re.sub(r'/\*[\s\S]*?\*/', '', open(fp, encoding='utf-8', errors='replace').read())
            depth = min_depth = 0
            for ch in s:
                if ch == '{':
                    depth += 1
                elif ch == '}':
                    depth -= 1
                    if depth < min_depth:
                        min_depth = depth
            if depth != 0 or min_depth < 0:
                errors.append(f'CSS brace mismatch in {fp} (depth={depth}, min={min_depth})')

if errors:
    for e in errors:
        print(f'::error::{e}')
    sys.exit(1)
print('All plugin headers, version constants, changelogs, and CSS files passed.')
