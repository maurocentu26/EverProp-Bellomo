// EVP-273: after every merge to main, main is merged into develop (CLAUDE.md). This warns on each PR to develop while
// develop (the PR base) is missing main commits. It never blocks: neutral until EVP-186 decides to make it required.
import { execFileSync } from 'node:child_process';
import { appendFileSync, writeFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';

const LIMIT = 30;
const git = (cwd, ...args) => execFileSync('git', args, { cwd, encoding: 'utf8' }).trim();

export function mainMissingFrom(base, { cwd = process.cwd(), main = 'origin/main', head } = {}) {
  const log = git(cwd, 'log', '--format=%h %s', `${base}..${main}`);
  const commits = log ? log.split('\n') : [];
  let headHasMain = null;
  if (head && commits.length) {
    try {
      headHasMain = git(cwd, 'rev-list', '--count', `${head}..${main}`) === '0';
    } catch {
      // Head not fetched (a fork PR): the count above still holds.
    }
  }
  return { commits, headHasMain };
}

export function report({ commits, headHasMain }) {
  const n = commits.length;
  if (!n) return { title: 'develop contiene todo main', summary: 'develop contiene todo main.' };
  const title = `develop no tiene ${n} commit${n === 1 ? '' : 's'} de main`;
  const fix = headHasMain
    ? 'Este PR trae todo main: al mergearlo, develop queda al día.'
    : 'Falta mergear main en develop con un PR de sincronización (rama `main` → `develop`). Este PR no se frena por esto.';
  const list = commits.slice(0, LIMIT).map((c) => `- ${c}`).join('\n') + (n > LIMIT ? `\n- … y ${n - LIMIT} más` : '');
  return { title, summary: `${title}.\n\n${fix}\n\n${list}` };
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const result = mainMissingFrom(process.env.BASE_SHA || 'origin/develop', { head: process.env.HEAD_SHA });
  const { title, summary } = report(result);
  console.log(summary);
  if (result.commits.length) console.log(`::warning title=main en develop::${title}`);
  if (process.env.GITHUB_STEP_SUMMARY) appendFileSync(process.env.GITHUB_STEP_SUMMARY, `## ${title}\n\n${summary}\n`);
  if (process.env.REPORT_FILE) writeFileSync(process.env.REPORT_FILE, summary);
  if (process.env.GITHUB_OUTPUT) appendFileSync(process.env.GITHUB_OUTPUT, `missing=${result.commits.length}\ntitle=${title}\n`);
}
