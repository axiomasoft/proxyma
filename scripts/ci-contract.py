#!/usr/bin/env python3
"""CI contract: the workflow rules the owner set for this repository, checked on every run.

  * no `schedule:` trigger anywhere: deep checks start by hand (workflow_dispatch), because
    minutes are paid once the repository is private;
  * no Dependabot / Renovate configuration: dependency updates are deliberate commits;
  * every third-party action is pinned to a full commit SHA with a version comment, and every
    checkout drops its credentials;
  * every workflow declares top-level `permissions:` and a cancel-in-progress `concurrency:`;
  * quality.yml keeps its push/pull_request triggers and its final `ci-gate` needs every other job
    (except the on-demand call into deep-checks.yml);
  * deep-checks.yml runs on workflow_dispatch (or a workflow_call from a dispatch) only;
  * downloads in workflows and the rig Dockerfile use https.

Text checks on purpose: the runner image has no YAML library, and these rules are line-shaped.
"""

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
WORKFLOWS = ROOT / '.github/workflows'
UPDATE_BOTS = ('.github/dependabot.yml', '.github/dependabot.yaml', 'renovate.json', 'renovate.json5',
               '.github/renovate.json', '.github/renovate.json5', '.renovaterc', '.renovaterc.json')
USES = re.compile(r'^\s*(?:-\s+)?uses:\s*(\S+)(.*)$')
PINNED = re.compile(r'^[\w.-]+/[\w./-]+@[0-9a-f]{40}$')


def top_level_jobs(text: str) -> list[str]:
    jobs, inside = [], False
    for line in text.splitlines():
        if re.match(r'^jobs:\s*$', line):
            inside = True
            continue
        if inside and re.match(r'^\S', line):
            break
        match = re.match(r'^  ([A-Za-z0-9_-]+):\s*$', line) if inside else None
        if match:
            jobs.append(match.group(1))
    return jobs


def triggers(text: str) -> set[str]:
    block = re.search(r'^on:\s*\n((?:[ \t]+.*\n|\s*\n)+)', text, re.MULTILINE)
    if block is None:
        return set()
    return set(re.findall(r'^  ([a-z_]+):', block.group(1), re.MULTILINE))


def check_file(path: Path, problems: list[str], workflow: bool | None = None) -> None:
    text = path.read_text()
    name = path.relative_to(ROOT).as_posix() if path.is_relative_to(ROOT) else path.name
    if re.search(r'^\s*schedule:', text, re.MULTILINE) or re.search(r'^\s*-?\s*cron:', text, re.MULTILINE):
        problems.append(f'{name}: schedule/cron triggers are forbidden; use workflow_dispatch')
    for number, line in enumerate(text.splitlines(), 1):
        match = USES.match(line)
        if match is None:
            continue
        target, rest = match.group(1).strip('\'"'), match.group(2)
        if target.startswith('./'):
            continue
        if target.startswith('docker://'):
            if '@sha256:' not in target:
                problems.append(f'{name}:{number}: docker action {target} must be pinned by digest')
            continue
        if not PINNED.match(target) or re.search(r'#\s*v?\d+\.\d+\.\d+\b', rest) is None:
            problems.append(f'{name}:{number}: {target} must be pinned to a 40-character SHA with an exact "# vX.Y.Z" (or "# X.Y.Z") comment')
    lines = text.splitlines()
    for number, line in enumerate(lines):
        if not re.search(r'uses:\s*actions/checkout@', line):
            continue
        indent = len(line) - len(line.lstrip(' -'))
        step = []
        for following in lines[number + 1:]:
            stripped = following.lstrip(' ')
            if stripped and (len(following) - len(stripped) < indent or stripped.startswith('- ')):
                break
            step.append(following)
        if not any(re.match(r'^\s*persist-credentials:\s*false\b', item) for item in step):
            problems.append(f'{name}:{number + 1}: actions/checkout must set persist-credentials: false')
    if re.search(r'http://(?!127\.0\.0\.1|localhost)', text):
        problems.append(f'{name}: plain http:// URL; downloads must use https')
    if path.parent == WORKFLOWS if workflow is None else workflow:
        if not re.search(r'^permissions:', text, re.MULTILINE):
            problems.append(f'{name}: top-level permissions: is required')
        if not re.search(r'^concurrency:\s*\n(?:\s+.*\n)*?\s+cancel-in-progress:\s*true', text, re.MULTILINE):
            problems.append(f'{name}: top-level concurrency with cancel-in-progress: true is required')


def check_ci(problems: list[str]) -> None:
    ci = WORKFLOWS / 'quality.yml'
    if not ci.is_file():
        problems.append('.github/workflows/quality.yml is missing')
        return
    text = ci.read_text()
    missing = {'push', 'pull_request', 'workflow_dispatch'} - triggers(text)
    if missing:
        problems.append(f'quality.yml must keep its triggers: missing {sorted(missing)}')
    jobs = top_level_jobs(text)
    if 'ci-gate' not in jobs:
        problems.append('quality.yml needs a final ci-gate job')
        return
    gate = text[text.index('\n  ci-gate:'):]
    needs = re.search(r'needs:\s*\[([^\]]*)\]', gate)
    listed = {item.strip() for item in needs.group(1).split(',')} if needs else set()
    on_demand = {job for job in jobs if re.search(rf'^  {re.escape(job)}:\n(?:    .*\n|\s*\n)*?    uses: \./\.github/workflows/deep-checks\.yml', text, re.MULTILINE)}
    absent = set(jobs) - {'ci-gate'} - on_demand - listed
    if absent:
        problems.append(f'ci-gate must need every job; missing {sorted(absent)}')
    if 'if: always()' not in gate:
        problems.append('ci-gate must run with if: always() so a skipped or failed job fails the gate')


def check_deep(problems: list[str]) -> None:
    deep = WORKFLOWS / 'deep-checks.yml'
    if not deep.is_file():
        problems.append('.github/workflows/deep-checks.yml is missing')
    elif 'workflow_dispatch' not in (found := triggers(deep.read_text())) or found - {'workflow_dispatch', 'workflow_call'}:
        problems.append('deep-checks.yml must be triggered by workflow_dispatch (and workflow_call) only')


def main() -> int:
    problems: list[str] = []
    for bot in UPDATE_BOTS:
        if (ROOT / bot).exists():
            problems.append(f'{bot}: automated dependency-update bots are not used in this repository')
    files = sorted(WORKFLOWS.glob('*.y*ml')) + sorted((ROOT / '.github/actions').rglob('action.y*ml'))
    for path in files:
        check_file(path, problems)
    check_ci(problems)
    check_deep(problems)
    dockerfile = ROOT / 'docker/test/Dockerfile'
    if re.search(r'http://', dockerfile.read_text()):
        problems.append('docker/test/Dockerfile: plain http:// URL; downloads must use https')
    for problem in problems:
        print(f'ci-contract: {problem}', file=sys.stderr)
    if problems:
        return 1
    print(f'CI contract passed ({len(files)} workflow and action files)')
    return 0


if __name__ == '__main__':
    sys.exit(main())
