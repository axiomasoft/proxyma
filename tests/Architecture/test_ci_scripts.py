"""Unit tests for the CI helper scripts (contract, Squawk baseline, coverage floors, flaky and
mutation reports). They guard the guards: each script must fail on the case it exists for."""

import importlib.util
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


def load(name: str):
    spec = importlib.util.spec_from_file_location(name.replace('-', '_'), ROOT / 'scripts' / f'{name}.py')
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


contract = load('ci-contract')
squawk = load('squawk-migrations')
floors = load('coverage-floors')
flaky = load('flaky-repeat')
mutation = load('mutation-run')

GOOD_WORKFLOW = """name: x
on:
  push:
  pull_request:
  workflow_dispatch:
permissions:
  contents: read
concurrency:
  group: x
  cancel-in-progress: true
jobs:
  a:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1 # v7.0.1
        with:
          persist-credentials: false
      - uses: ./local/action
"""


class ContractTest(unittest.TestCase):
    def problems(self, text: str) -> list[str]:
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder) / 'w.yml'
            path.write_text(text)
            found: list[str] = []
            contract.check_file(path, found, workflow=True)
            return found

    def test_clean_workflow_passes(self):
        self.assertEqual(self.problems(GOOD_WORKFLOW), [])

    def test_schedule_is_forbidden(self):
        text = GOOD_WORKFLOW.replace('  workflow_dispatch:\n', "  workflow_dispatch:\n  schedule:\n    - cron: '0 3 * * *'\n")
        self.assertTrue(any('schedule' in p for p in self.problems(text)))

    def test_tag_pinned_action_is_rejected(self):
        text = GOOD_WORKFLOW.replace('actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1 # v7.0.1', 'actions/checkout@v7')
        self.assertTrue(any('40-character SHA' in p for p in self.problems(text)))

    def test_floating_major_tag_comment_is_rejected(self):
        text = GOOD_WORKFLOW.replace(' # v7.0.1', ' # v7')
        self.assertTrue(any('exact "# vX.Y.Z"' in p for p in self.problems(text)))

    def test_checkout_must_drop_credentials(self):
        text = GOOD_WORKFLOW.replace('          persist-credentials: false\n', '          fetch-depth: 0\n')
        self.assertTrue(any('persist-credentials' in p for p in self.problems(text)))

    def test_concurrency_and_permissions_are_required(self):
        text = GOOD_WORKFLOW.replace('  cancel-in-progress: true\n', '').replace('permissions:\n  contents: read\n', '')
        found = self.problems(text)
        self.assertTrue(any('permissions' in p for p in found))
        self.assertTrue(any('cancel-in-progress' in p for p in found))

    def test_plain_http_download_is_rejected(self):
        text = GOOD_WORKFLOW + '      - run: curl -fsSL http://example.test/tool\n'
        self.assertTrue(any('http://' in p for p in self.problems(text)))

    def test_triggers_and_jobs_are_parsed(self):
        self.assertEqual(contract.triggers(GOOD_WORKFLOW), {'push', 'pull_request', 'workflow_dispatch'})
        self.assertEqual(contract.top_level_jobs(GOOD_WORKFLOW), ['a'])

    def gate_and_deep(self, quality: str, deep: str) -> list[str]:
        with tempfile.TemporaryDirectory() as folder:
            original, contract.WORKFLOWS = contract.WORKFLOWS, Path(folder)
            try:
                (Path(folder) / 'quality.yml').write_text(quality)
                (Path(folder) / 'deep-checks.yml').write_text(deep)
                found: list[str] = []
                contract.check_ci(found)
                contract.check_deep(found)
                return found
            finally:
                contract.WORKFLOWS = original

    def test_gate_needs_every_job_but_the_on_demand_deep_call(self):
        jobs = GOOD_WORKFLOW + """  deep-checks:
    if: inputs.deep-checks != 'none'
    uses: ./.github/workflows/deep-checks.yml
  b:
    runs-on: ubuntu-latest
  ci-gate:
    if: always()
    needs: [a{extra}]
"""
        deep = 'on:\n  workflow_dispatch:\n  workflow_call:\njobs:\n'
        self.assertEqual(self.gate_and_deep(jobs.replace('{extra}', ', b'), deep), [])
        self.assertTrue(any("missing ['b']" in p for p in self.gate_and_deep(jobs.replace('{extra}', ''), deep)))

    def test_deep_checks_never_run_on_push(self):
        quality = GOOD_WORKFLOW + '  ci-gate:\n    if: always()\n    needs: [a]\n'
        found = self.gate_and_deep(quality, 'on:\n  workflow_dispatch:\n  push:\njobs:\n')
        self.assertTrue(any('deep-checks.yml must be triggered' in p for p in found))

    def test_repository_passes_its_own_contract(self):
        self.assertEqual(contract.main(), 0)


class SquawkBaselineTest(unittest.TestCase):
    baseline = {'m1': {'constraint-missing-not-valid': 2}}

    def test_equal_counts_pass(self):
        self.assertEqual(squawk.compare({'m1': {'constraint-missing-not-valid': 2}}, self.baseline), [])

    def test_growth_and_new_migrations_fail(self):
        problems = squawk.compare({'m1': {'constraint-missing-not-valid': 3}, 'm2': {'ban-drop-column': 1}}, self.baseline)
        self.assertEqual(len(problems), 2)
        self.assertIn('m2: ban-drop-column 1 > allowed 0', problems[1])

    def test_a_shrink_must_lower_the_baseline(self):
        problems = squawk.compare({}, self.baseline)
        self.assertEqual(len(problems), 1)
        self.assertIn('lower tests/squawk-baseline.json', problems[0])


class CoverageFloorsTest(unittest.TestCase):
    def test_floor_status(self):
        rows, problems = floors.check({'a': (90, 100), 'b': (80, 100), 'c': (99, 100), 'd': (0, 0)},
                                      {'a': 89.5, 'b': 85.0, 'c': 90.0, 'd': 10.0})
        self.assertEqual(len(rows), 3)
        self.assertEqual(len(problems), 3)
        self.assertIn('b: 80.00% < floor 85.00%', problems[0])
        self.assertIn('raise the floor', problems[1])
        self.assertIn('no statements', problems[2])

    def test_measure_sums_files_under_each_prefix(self):
        with tempfile.TemporaryDirectory() as folder:
            clover = Path(folder) / 'clover.xml'
            clover.write_text('<coverage><project>'
                              f'<file name="{ROOT}/packages/core/src/A/X.php"><metrics statements="10" coveredstatements="9"/></file>'
                              f'<file name="{ROOT}/packages/core/src/AB/Y.php"><metrics statements="10" coveredstatements="1"/></file>'
                              '</project></coverage>')
            measured = floors.measure(clover, ['packages/core/src/A', 'packages/core/src'])
        self.assertEqual(measured, {'packages/core/src/A': (9, 10), 'packages/core/src': (10, 20)})


class FlakyReportTest(unittest.TestCase):
    def test_flaky_broken_and_missing_are_separated(self):
        report = flaky.analyze([
            {'t1': 'passed', 't2': 'failed', 't3': 'passed', 't4': 'skipped'},
            {'t1': 'failed', 't2': 'failed', 't4': 'skipped'},
        ])
        self.assertEqual(list(report['flaky']), ['t1'])
        self.assertEqual(report['broken'], ['t2'])
        self.assertEqual(report['missing'], ['t3'])
        self.assertEqual(report['executed'], 3)


class MutationGuardTest(unittest.TestCase):
    profile = mutation.Profile('p', ('Proxyma\\Application\\Execution\\FiniteOutboundExecutor',), ('t.php',), 80.0, 10)
    source = 'packages/core/src/Application/Execution/FiniteOutboundExecutor.php'

    def test_real_run_passes(self):
        outcome = mutation.verify(self.profile, 0, f'RUN {self.source}\nMutations: 2 untested, 18 tested\nScore: 90.00%')
        self.assertEqual(outcome.total, 20)

    def test_false_hundred_percent_is_refused(self):
        for output in (f'RUN {self.source}\nMutations: 1 tested\nScore: 100.00%',
                       'Mutations: 20 tested\nScore: 100.00%',
                       f'RUN {self.source}\nFatal error: x\nMutations: 20 tested\nScore: 100.00%'):
            with self.assertRaises(mutation.MutationRunError):
                mutation.verify(self.profile, 0, output)

    def test_score_below_floor_fails(self):
        with self.assertRaises(mutation.MutationRunError):
            mutation.verify(self.profile, 0, f'RUN {self.source}\nMutations: 5 untested, 15 tested\nScore: 75.00%')

    def test_coloured_ci_summary_is_parsed(self):
        coloured = ('\x1b[39;22m\x1b[90mMutations:\x1b[39m\x1b[39;1m \x1b[39;22m\x1b[31;1m26 untested\x1b[39;22m'
                    '\x1b[90m,\x1b[39m \x1b[32;1m138 tested\x1b[39;22m\n  \x1b[90mScore:\x1b[39m     84.15%\n')
        outcome = mutation.parse_outcome(coloured)
        self.assertEqual(outcome.counts, {'untested': 26, 'tested': 138})
        self.assertEqual(outcome.score, 84.15)

    def test_profiles_point_at_real_files(self):
        for name in ('finite-executor', 'egress-guard', 'webhook-verifier'):
            self.assertGreater(mutation.load_profile(name).min_score, 0)


if __name__ == '__main__':
    unittest.main()
