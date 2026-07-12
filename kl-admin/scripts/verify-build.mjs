import { spawnSync } from 'node:child_process'
import { mkdtemp, readFile, readdir, rm } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { dirname, relative, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const projectRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const committedDir = resolve(projectRoot, '../admin/kl')
const tempDir = await mkdtemp(resolve(tmpdir(), 'mycelium-kl-admin-'))

async function filesUnder(root, directory = root) {
  const entries = await readdir(directory, { withFileTypes: true })
  const files = []

  for (const entry of entries) {
    const path = resolve(directory, entry.name)
    if (entry.isDirectory()) {
      files.push(...await filesUnder(root, path))
    } else {
      files.push(relative(root, path))
    }
  }

  return files.sort()
}

try {
  const vite = resolve(projectRoot, 'node_modules/vite/bin/vite.js')
  const build = spawnSync(
    process.execPath,
    [vite, 'build', '--outDir', tempDir, '--emptyOutDir'],
    { cwd: projectRoot, stdio: 'inherit' },
  )

  if (build.status !== 0) {
    throw new Error(`Vite build failed with exit code ${build.status ?? 'unknown'}`)
  }

  const committedFiles = await filesUnder(committedDir)
  const builtFiles = await filesUnder(tempDir)
  const allFiles = [...new Set([...committedFiles, ...builtFiles])].sort()
  const mismatches = []

  for (const file of allFiles) {
    if (!committedFiles.includes(file) || !builtFiles.includes(file)) {
      mismatches.push(file)
      continue
    }

    const [committed, built] = await Promise.all([
      readFile(resolve(committedDir, file)),
      readFile(resolve(tempDir, file)),
    ])
    if (!committed.equals(built)) mismatches.push(file)
  }

  if (mismatches.length > 0) {
    throw new Error(`Committed admin assets differ from source build: ${mismatches.join(', ')}`)
  }

  console.log(`Verified ${builtFiles.length} committed admin assets against a clean source build.`)
} finally {
  await rm(tempDir, { recursive: true, force: true })
}
