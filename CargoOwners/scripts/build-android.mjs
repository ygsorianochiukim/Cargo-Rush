import { spawnSync } from 'node:child_process';
import { dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

// Package this app alone. A repository-wide clone includes Laravel's storage symlink.
const root = dirname(fileURLToPath(new URL('../package.json', import.meta.url)));
const profile = process.argv[2] === 'apk' ? 'apk' : 'production';
const result = spawnSync(`eas build --platform android --profile ${profile}`, {
  cwd: root,
  env: { ...process.env, EAS_NO_VCS: '1', EAS_PROJECT_ROOT: root },
  shell: true,
  stdio: 'inherit',
});
if (result.error) throw result.error;
process.exitCode = result.status ?? 1;
