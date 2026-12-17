import { copyFile, readdir } from 'node:fs/promises'
import path from 'node:path'

async function visit(directory) {
  for (const entry of await readdir(directory, { withFileTypes: true })) {
    if (!entry.isDirectory()) continue
    const child = path.join(directory, entry.name)
    if (!entry.name.startsWith('__next.')) {
      await visit(child)
      continue
    }
    await flatten(child, path.join(directory, entry.name))
  }
}

async function flatten(source, prefix) {
  for (const entry of await readdir(source, { withFileTypes: true })) {
    const child = path.join(source, entry.name)
    const target = prefix + '.' + entry.name
    if (entry.isDirectory()) await flatten(child, target)
    else if (entry.name.endsWith('.txt')) await copyFile(child, target)
  }
}

await visit(path.resolve(process.argv[2] || 'out'))
