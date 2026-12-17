import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { mainMissingFrom, report } from './check-main-in-develop.mjs';

const script = fileURLToPath(new URL('./check-main-in-develop.mjs', import.meta.url));
const who = { GIT_AUTHOR_NAME: 'ci', GIT_AUTHOR_EMAIL: 'ci@e2e.invalid', GIT_COMMITTER_NAME: 'ci', GIT_COMMITTER_EMAIL: 'ci@e2e.invalid' };
// The CLI must not inherit the runner's step summary/outputs: this test runs inside the `name` job.
const cli = (cwd, env) => execFileSync(process.execPath, [script], {
  cwd, encoding: 'utf8', env: { ...process.env, GITHUB_STEP_SUMMARY: '', GITHUB_OUTPUT: '', REPORT_FILE: '', BASE_SHA: '', HEAD_SHA: '', ...env },
});

test('EVP-273: warns with the exact main commits develop is missing and goes quiet once main is merged', () => {
  const cwd = mkdtempSync(join(tmpdir(), 'evp273-'));
  const git = (...args) => execFileSync('git', args, { cwd, encoding: 'utf8', env: { ...process.env, ...who } }).trim();
  try {
    git('init', '-q', '-b', 'main');
    git('commit', '-q', '--allow-empty', '-m', 'base');
    git('branch', 'develop');
    git('commit', '-q', '--allow-empty', '-m', 'hotfix: CVE');
    git('commit', '-q', '--allow-empty', '-m', 'release: cartera');
    git('update-ref', 'refs/remotes/origin/main', 'main');

    // A ticket PR on a develop that is behind: exact count and titles, and the PR does not fix it.
    let result = mainMissingFrom('develop', { cwd, head: 'develop' });
    assert.deepEqual(result.commits.map((c) => c.replace(/^\w+ /, '')), ['release: cartera', 'hotfix: CVE']);
    assert.equal(result.headHasMain, false);
    assert.equal(report(result).title, 'develop no tiene 2 commits de main');

    // The CLI the workflow runs: same count in the outputs, a warning annotation, and the report for the check run.
    const out = join(cwd, 'out.txt');
    const reportFile = join(cwd, 'report.md');
    const stdout = cli(cwd, { BASE_SHA: 'develop', HEAD_SHA: 'develop', GITHUB_OUTPUT: out, REPORT_FILE: reportFile });
    assert.match(stdout, /::warning title=main en develop::develop no tiene 2 commits de main/);
    assert.match(readFileSync(out, 'utf8'), /^missing=2$/m);
    assert.match(readFileSync(reportFile, 'utf8'), /hotfix: CVE/);

    // The main -> develop sync PR itself says it brings everything.
    git('checkout', '-q', '-b', 'sync', 'develop');
    git('merge', '-q', '--no-ff', '-m', 'sync main', 'main');
    result = mainMissingFrom('develop', { cwd, head: 'sync' });
    assert.equal(result.headHasMain, true);
    assert.match(report(result).summary, /Este PR trae todo main/);

    // Once merged, develop holds all of main: no warning.
    git('checkout', '-q', 'develop');
    git('merge', '-q', '--ff-only', 'sync');
    result = mainMissingFrom('develop', { cwd, head: 'develop' });
    assert.deepEqual(result.commits, []);
    assert.equal(report(result).title, 'develop contiene todo main');
    const quiet = cli(cwd, { BASE_SHA: 'develop', GITHUB_OUTPUT: out });
    assert.doesNotMatch(quiet, /::warning/);
    assert.match(readFileSync(out, 'utf8'), /^missing=0$/m);
  } finally {
    rmSync(cwd, { recursive: true, force: true });
  }
});
