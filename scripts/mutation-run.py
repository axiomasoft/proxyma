#!/usr/bin/env python3
"""Targeted mutation testing of the profiles in tests/mutation-profiles.json.

    mutation-run.py PROFILE [--summary FILE] [--out DIR]

Runs on demand only (.github/workflows/deep-checks.yml). A profile names a few critical
classes and the tests that pin them; `pest --mutate` changes each class and re-runs those
tests once per mutant. pest-plugin-mutate 5.x counts a mutant as killed whenever the child run
exits non-zero, so a broken child (missing temp folder, failing bootstrap) reports a false
100%. The guards below fail the run instead of publishing a score nobody can trust:

  * the selected tests pass on their own first, so a red suite cannot "kill" every mutant;
  * Pest runs serially: its --parallel mutation mode reports false scores (pestphp/pest#1937);
  * the plugin's temp folder exists (5.0.2 writes mutated sources there but never creates it);
  * the output has no PHP fatal or write failure, every listed class was mutated, and the
    number of mutants is at least the profile's `min_mutants`, so an empty run cannot pass.

Needs a coverage driver (pcov) for --covered-only.
"""

import argparse
import json
import re
import subprocess
import sys
from dataclasses import dataclass
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
PROFILES = ROOT / 'tests/mutation-profiles.json'
FORMAT = 'mutation-profiles/v1'
# The plugin resolves this relative to its own src/ (Mutation::TMP_FOLDER) and does not create it.
PLUGIN_TEMP = ROOT / 'vendor/pestphp/pest-plugin-mutate/.temp/mutations'
BUDGET_SECONDS = 2400
BROKEN_CHILD_MARKERS = ('Fatal error', 'Failed to open stream', 'Allowed memory size')
NAMESPACE_ROOTS = {'Proxyma\\Filament\\': 'packages/filament/src/', 'Proxyma\\': 'packages/core/src/'}


class MutationRunError(RuntimeError):
    pass


@dataclass(frozen=True)
class Profile:
    name: str
    classes: tuple[str, ...]
    tests: tuple[str, ...]
    min_score: float
    min_mutants: int


@dataclass(frozen=True)
class Outcome:
    counts: dict[str, int]
    score: float

    @property
    def total(self) -> int:
        return sum(self.counts.values())


def class_path(cls: str) -> str:
    for prefix, folder in NAMESPACE_ROOTS.items():
        if cls.startswith(prefix):
            return folder + cls.removeprefix(prefix).replace('\\', '/') + '.php'
    raise MutationRunError(f'{cls} is outside the mutated namespaces {sorted(NAMESPACE_ROOTS)}')


def load_profile(name: str, path: Path = PROFILES) -> Profile:
    document = json.loads(path.read_text())
    if document.get('format') != FORMAT:
        raise MutationRunError(f'{path.name}: expected format {FORMAT}')
    raw = document['profiles'].get(name)
    if raw is None:
        raise MutationRunError(f"unknown mutation profile {name!r}; known: {', '.join(sorted(document['profiles']))}")
    profile = Profile(name, tuple(raw['classes']), tuple(raw['tests']), float(raw['min_score']), int(raw['min_mutants']))
    if not profile.classes or not profile.tests or profile.min_mutants < 1:
        raise MutationRunError(f'profile {name!r} needs classes, tests and min_mutants >= 1')
    for test in profile.tests:
        if not (ROOT / test).is_file():
            raise MutationRunError(f'profile {name!r}: test file {test} does not exist')
    for cls in profile.classes:
        if not (ROOT / class_path(cls)).is_file():
            raise MutationRunError(f'profile {name!r}: class {cls} has no source file {class_path(cls)}')
    return profile


def mutate_command(profile: Profile) -> list[str]:
    return ['php', '-d', 'memory_limit=1G', '-d', 'pcov.enabled=1', 'vendor/bin/pest', '--mutate', '--covered-only',
            '--class=' + ','.join(profile.classes), *profile.tests]


ANSI = re.compile(r'\x1b\[[0-9;]*[A-Za-z]')


def parse_outcome(output: str) -> Outcome:
    # Pest prints e.g. "Mutations: 2 escaped, 3 untested, 36 tested" and "Score: 92.68%".
    # Locally laravel/pao emits JSON with plain lines; on a CI runner Pest colours the summary,
    # so escape codes sit between "Mutations:" and the counts and must be stripped first.
    output = ANSI.sub('', output)
    summary = re.search(r'Mutations:\s*((?:\d+ [a-z]+(?:, )?)+)', output)
    score = re.search(r'Score:\s*([0-9]+(?:\.[0-9]+)?)%', output)
    if summary is None or score is None:
        raise MutationRunError('pest --mutate printed no mutation summary')
    counts = {kind: int(number) for number, kind in re.findall(r'(\d+) ([a-z]+)', summary.group(1))}
    return Outcome(counts, float(score.group(1)))


def verify(profile: Profile, exit_code: int, output: str) -> Outcome:
    problems = [f'pest --mutate exited {exit_code}'] if exit_code != 0 else []
    problems += [f'output contains {marker!r}: a mutant child run broke' for marker in BROKEN_CHILD_MARKERS if marker in output]
    problems += [f'{cls} was never mutated' for cls in profile.classes if class_path(cls) not in output]
    outcome = parse_outcome(output)
    if outcome.total < profile.min_mutants:
        problems.append(f'only {outcome.total} mutants were generated, the profile expects at least {profile.min_mutants}')
    if outcome.score < profile.min_score:
        problems.append(f'score {outcome.score:.2f}% is below the profile floor {profile.min_score:.2f}%')
    if problems:
        raise MutationRunError('; '.join(problems))
    return outcome


def summary_line(profile: Profile, outcome: Outcome) -> str:
    counts = ', '.join(f'{n} {kind}' for kind, n in sorted(outcome.counts.items()))
    return f'| {profile.name} | {outcome.score:.2f}% | {counts} | {profile.min_score:.2f}% |'


def run(command: list[str]) -> subprocess.CompletedProcess:
    return subprocess.run(['timeout', '--kill-after=30', str(BUDGET_SECONDS), *command], cwd=ROOT, text=True,
                          capture_output=True, check=False)


def run_profile(profile: Profile, out: Path, summary: Path | None) -> None:
    out.mkdir(parents=True, exist_ok=True)
    PLUGIN_TEMP.mkdir(parents=True, exist_ok=True)
    plain = run(['php', '-d', 'memory_limit=1G', 'vendor/bin/pest', *profile.tests])
    (out / 'plain.log').write_text(plain.stdout + plain.stderr)
    if plain.returncode != 0:
        raise MutationRunError(f'the profile tests fail without mutations (exit {plain.returncode}); see plain.log')
    mutated = run(mutate_command(profile))
    output = mutated.stdout + mutated.stderr
    (out / 'mutate.log').write_text(output)
    outcome = verify(profile, mutated.returncode, output)
    (out / 'result.json').write_text(json.dumps({'profile': profile.name, 'score': outcome.score, 'counts': outcome.counts,
                                                 'min_score': profile.min_score}, indent=2) + '\n')
    line = summary_line(profile, outcome)
    if summary is not None:
        with summary.open('a') as handle:
            handle.write('| Profile | Score | Mutants | Floor |\n|---|---|---|---|\n' + line + '\n')
    print(line)


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('profile')
    parser.add_argument('--summary', type=Path)
    parser.add_argument('--out', type=Path, default=ROOT / 'build/mutation')
    args = parser.parse_args(argv)
    try:
        profile = load_profile(args.profile)
        run_profile(profile, args.out / profile.name, args.summary)
    except MutationRunError as failure:
        print(f'mutation-run: {failure}', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
