#!/usr/bin/env node
// Sync the shared core and the built UI from a sightline checkout into this repo.
// Usage: node scripts/sync-core.mjs [path-to-sightline]   (default: ../sightline)
// Make shared changes only in robsiefken/sightline (core/), run `npm run build` there,
// then run this script here and commit the result.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const repo = path.resolve(here, '..');
const sourceArg = process.argv.slice(2).find((arg) => !arg.startsWith('--')) || '../sightline';
const source = path.resolve(process.cwd(), sourceArg);

if (!fs.existsSync(path.join(source, 'core'))) {
  console.error(`No core/ found in ${source}. Pass the path to a robsiefken/sightline checkout.`);
  process.exit(1);
}

function copyDir(from, to) {
  let copied = 0;
  fs.mkdirSync(to, { recursive: true });
  for (const entry of fs.readdirSync(from, { withFileTypes: true })) {
    const src = path.join(from, entry.name);
    const dest = path.join(to, entry.name);
    if (entry.isDirectory()) {
      copied += copyDir(src, dest);
      continue;
    }
    const data = fs.readFileSync(src);
    if (fs.existsSync(dest) && fs.readFileSync(dest).equals(data)) continue;
    fs.writeFileSync(dest, data);
    copied += 1;
  }
  return copied;
}

const coreCopied = copyDir(path.join(source, 'core'), path.join(repo, 'core'));
console.log(`core/: ${coreCopied} file(s) updated.`);

const dist = path.join(source, 'dist');
if (fs.existsSync(path.join(dist, 'index.html'))) {
  // Replace the built UI assets but keep the PHP front controller and server files in public/.
  const publicDir = path.join(repo, 'public');
  const assetsCopied = copyDir(path.join(dist, 'assets'), path.join(publicDir, 'assets'));
  copyDir(path.join(dist, 'shared-contacts'), path.join(publicDir, 'shared-contacts'));
  for (const file of ['index.html', 'favicon.svg']) {
    if (fs.existsSync(path.join(dist, file))) {
      fs.copyFileSync(path.join(dist, file), path.join(publicDir, file));
    }
  }
  console.log(`public/: UI synced from ${dist} (${assetsCopied} asset file(s) updated).`);
} else {
  console.log(`No built UI found at ${dist}; public/ UI was not changed. Run "npm run build" in ${source} first.`);
}

console.log('Done. Commit core/ and public/ changes in this repo.');
