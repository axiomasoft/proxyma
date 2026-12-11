#!/usr/bin/env python3
"""Squawk gate for Proxyma migrations with a shrink-only baseline.

    squawk-migrations.py SQL_DIR [--squawk PATH] [--baseline FILE] [--write-baseline]

SQL_DIR holds one <migration>.sql per migration (scripts/migration-sql.php renders it from a
real migration run). Every finding counts per (migration, rule). A migration that is not in
the baseline must be clean; a baselined migration may only lose findings, and a lower count
fails until the baseline is lowered too, so it can never grow back. Rules are configured in
.squawk.toml.
"""

import argparse
import collections
import json
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
BASELINE = ROOT / 'tests/squawk-baseline.json'
FORMAT = 'squawk-baseline/v1'


def findings(sql_dir: Path, squawk: str) -> dict[str, dict[str, int]]:
    files = sorted(sql_dir.glob('*.sql'))
    if not files:
        raise SystemExit(f'squawk-migrations: no .sql files in {sql_dir}')
    result = subprocess.run([squawk, '--reporter', 'json', *map(str, files)], cwd=ROOT, text=True,
                            capture_output=True, check=False)
    if result.returncode not in (0, 1):
        raise SystemExit(f'squawk-migrations: squawk exited {result.returncode}: {result.stderr.strip()}')
    counts: dict[str, collections.Counter] = collections.defaultdict(collections.Counter)
    for finding in json.loads(result.stdout or '[]'):
        counts[Path(finding['file']).stem][finding['rule_name']] += 1
    return {migration: dict(sorted(rules.items())) for migration, rules in sorted(counts.items())}


def compare(actual: dict[str, dict[str, int]], baseline: dict[str, dict[str, int]]) -> list[str]:
    problems = []
    for migration in sorted(set(actual) | set(baseline)):
        for rule in sorted(set(actual.get(migration, {})) | set(baseline.get(migration, {}))):
            now, allowed = actual.get(migration, {}).get(rule, 0), baseline.get(migration, {}).get(rule, 0)
            if now > allowed:
                problems.append(f'{migration}: {rule} {now} > allowed {allowed} (fix the statement; the baseline only shrinks)')
            elif now < allowed:
                problems.append(f'{migration}: {rule} dropped to {now} from {allowed}; lower tests/squawk-baseline.json')
    return problems


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('sql_dir', type=Path)
    parser.add_argument('--squawk', default='squawk')
    parser.add_argument('--baseline', type=Path, default=BASELINE)
    parser.add_argument('--write-baseline', action='store_true')
    args = parser.parse_args(argv)
    actual = findings(args.sql_dir, args.squawk)
    if args.write_baseline:
        args.baseline.write_text(json.dumps({'format': FORMAT, 'migrations': actual}, indent=2, ensure_ascii=False) + '\n')
        print(f'wrote {args.baseline}')
        return 0
    document = json.loads(args.baseline.read_text())
    if document.get('format') != FORMAT:
        raise SystemExit(f'squawk-migrations: {args.baseline} is not {FORMAT}')
    problems = compare(actual, document['migrations'])
    for problem in problems:
        print(problem, file=sys.stderr)
    total = sum(sum(rules.values()) for rules in actual.values())
    print(f'squawk: {len(list(args.sql_dir.glob("*.sql")))} migrations, {total} baselined findings, {len(problems)} problems')
    return 1 if problems else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
