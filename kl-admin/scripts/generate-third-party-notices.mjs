import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const scriptDirectory = dirname(fileURLToPath(import.meta.url));
const adminDirectory = resolve(scriptDirectory, '..');
const repositoryRoot = resolve(adminDirectory, '..');
const outputPath = join(repositoryRoot, 'THIRD_PARTY_NOTICES.md');
const checkOnly = process.argv.includes('--check');

function mitLicense(copyright) {
  return `The MIT License (MIT)

Copyright (c) ${copyright}

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in
all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
THE SOFTWARE.`;
}

// These published tarballs declare MIT but omit the repository license file.
// Keep exceptions version-specific so an upgrade requires a fresh review.
const licenseOverrides = new Map([
  ['@vue/devtools-api@6.6.4', mitLicense('2014-present Evan You')],
  ['lodash-unified@1.0.3', mitLicense('2021 Jack Works')],
]);

const dependencyTree = JSON.parse(
  execFileSync('pnpm', ['list', '--prod', '--depth', 'Infinity', '--json'], {
    cwd: adminDirectory,
    encoding: 'utf8',
  }),
);

const packages = new Map();

function collectDependencies(dependencies = {}) {
  for (const dependency of Object.values(dependencies)) {
    if (!dependency.path || !dependency.version) {
      continue;
    }

    const manifestPath = join(dependency.path, 'package.json');
    const manifest = JSON.parse(readFileSync(manifestPath, 'utf8'));
    const key = `${manifest.name}@${manifest.version}`;
    packages.set(key, { key, path: dependency.path, manifest });

    collectDependencies(dependency.dependencies);
    collectDependencies(dependency.optionalDependencies);
  }
}

for (const project of dependencyTree) {
  collectDependencies(project.dependencies);
  collectDependencies(project.optionalDependencies);
}

const notices = [];
const missingNotices = [];

for (const pkg of [...packages.values()].sort((a, b) => a.key.localeCompare(b.key))) {
  const noticeFiles = readdirSync(pkg.path)
    .filter((name) => /^(license|licence|copying|notice)(\.|$)/i.test(name))
    .sort((a, b) => a.localeCompare(b));

  const text = noticeFiles.length > 0
    ? noticeFiles
      .map((name) => readFileSync(join(pkg.path, name), 'utf8').trim())
      .filter(Boolean)
      .join('\n\n')
    : licenseOverrides.get(pkg.key);

  if (!text) {
    missingNotices.push(pkg.key);
    continue;
  }

  notices.push({
    key: pkg.key,
    declaredLicense: pkg.manifest.license ?? 'Not declared',
    text,
  });
}

if (missingNotices.length > 0) {
  throw new Error(`No bundled license or notice text found for: ${missingNotices.join(', ')}`);
}

const groupedNotices = new Map();

for (const notice of notices) {
  const digest = createHash('sha256').update(notice.text).digest('hex');
  const existing = groupedNotices.get(digest);

  if (existing) {
    existing.packages.push(`${notice.key} (${notice.declaredLicense})`);
  } else {
    groupedNotices.set(digest, {
      packages: [`${notice.key} (${notice.declaredLicense})`],
      text: notice.text,
    });
  }
}

const sections = [...groupedNotices.values()]
  .sort((a, b) => a.packages[0].localeCompare(b.packages[0]))
  .map(({ packages: packageNames, text }) => [
    `## ${packageNames.join(', ')}`,
    '',
    '```text',
    text.replaceAll('```', '``` '),
    '```',
  ].join('\n'));

const output = [
  '# Third-Party Notices',
  '',
  'Mycelium includes compiled frontend code from the production packages listed below.',
  'This file is generated from `kl-admin/pnpm-lock.yaml`; do not edit it manually.',
  '',
  ...sections.flatMap((section) => [section, '']),
].join('\n');

if (checkOnly) {
  const committed = readFileSync(outputPath, 'utf8');
  if (committed !== output) {
    throw new Error('THIRD_PARTY_NOTICES.md is stale. Run `pnpm --dir kl-admin notices:generate`.');
  }
  console.log(`Verified notices for ${packages.size} production packages.`);
} else {
  writeFileSync(outputPath, output, 'utf8');
  console.log(`Wrote notices for ${packages.size} production packages to ${outputPath}.`);
}
