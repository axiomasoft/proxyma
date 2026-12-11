#!/usr/bin/env python3
"""Stability report: run the same Pest selection several times and compare JUnit outcomes.

    flaky-repeat.py --runs N --out DIR [--summary FILE] [--] PEST_ARGS...

Each run executes identical code against the same database, so a test that both passes and
fails across runs is flaky, and one that fails in every run is broken. Both fail the report.
Runs are sequential on purpose: the concurrency suites start their own worker processes and
measure lock interleavings, so parallel copies would only test the runner. Nothing retries.
"""

import argparse
import json
import subprocess
import sys
import time
import xml.etree.ElementTree as ET
from collections import defaultdict
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent


def outcomes(report: Path) -> dict[str, str]:
    result = {}
    for case in ET.parse(report).getroot().iter('testcase'):
        name = f"{case.get('file') or case.get('classname', '')}::{case.get('name', '')}"
        if case.find('failure') is not None or case.find('error') is not None:
            result[name] = 'failed'
        elif case.find('skipped') is not None:
            result[name] = 'skipped'
        else:
            result[name] = 'passed'
    return result


def analyze(runs: list[dict[str, str]]) -> dict:
    history: dict[str, list[str]] = defaultdict(list)
    for run in runs:
        for name, outcome in run.items():
            history[name].append(outcome)
    flaky = sorted(name for name, seen in history.items() if 'passed' in seen and 'failed' in seen)
    broken = sorted(name for name, seen in history.items() if set(seen) == {'failed'})
    missing = sorted(name for name, seen in history.items() if len(seen) != len(runs))
    executed = sum(1 for seen in history.values() if 'passed' in seen or 'failed' in seen)
    return {'runs': len(runs), 'tests': len(history), 'executed': executed,
            'flaky': {name: history[name] for name in flaky}, 'broken': broken, 'missing': missing}


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--runs', type=int, required=True)
    parser.add_argument('--out', type=Path, required=True)
    parser.add_argument('--summary', type=Path)
    parser.add_argument('pest_args', nargs=argparse.REMAINDER)
    args = parser.parse_args(argv)
    pest_args = [arg for arg in args.pest_args if arg != '--']
    if not 1 <= args.runs <= 50 or not pest_args:
        parser.error('--runs must be 1..50 and a Pest selection is required')
    args.out.mkdir(parents=True, exist_ok=True)
    runs = []
    for index in range(1, args.runs + 1):
        junit = args.out / f'run-{index:02d}.xml'
        started = time.monotonic()
        result = subprocess.run(['vendor/bin/pest', *pest_args, '--log-junit', str(junit)], cwd=ROOT,
                                text=True, capture_output=True, check=False)
        (args.out / f'run-{index:02d}.log').write_text(result.stdout + result.stderr)
        if not junit.is_file():
            print(f'flaky-repeat: run {index} wrote no JUnit report (exit {result.returncode})', file=sys.stderr)
            return 1
        runs.append(outcomes(junit))
        print(f'run {index}/{args.runs}: exit {result.returncode}, {len(runs[-1])} tests, {time.monotonic() - started:.1f}s', flush=True)
    report = analyze(runs)
    (args.out / 'flaky-report.json').write_text(json.dumps(report, indent=2, ensure_ascii=False) + '\n')
    lines = [f"Runs: {report['runs']}, tests: {report['tests']}, flaky: {len(report['flaky'])}, "
             f"broken: {len(report['broken'])}, missing in some runs: {len(report['missing'])}"]
    lines += [f'- flaky `{name}`: {" ".join(seen)}' for name, seen in report['flaky'].items()]
    lines += [f'- broken `{name}`' for name in report['broken']]
    print('\n'.join(lines))
    if args.summary is not None:
        with args.summary.open('a') as handle:
            handle.write('### Flaky-test report\n\n' + '\n'.join(lines) + '\n')
    if report['executed'] == 0:
        print('flaky-repeat: no test executed', file=sys.stderr)
        return 1
    return 1 if report['flaky'] or report['broken'] or report['missing'] else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
