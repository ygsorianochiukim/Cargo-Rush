import { spawnSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { createRequire } from 'node:module';
import { homedir } from 'node:os';
import { join } from 'node:path';

// Expo's emulator lookup needs ANDROID_HOME even when adb finds the default SDK.
const env = { ...process.env };
if (!env.ANDROID_HOME) {
  const defaults = {
    win32: [join(env.LOCALAPPDATA || join(homedir(), 'AppData', 'Local'), 'Android', 'Sdk')],
    darwin: [join(homedir(), 'Library', 'Android', 'sdk')],
    linux: ['Sdk', 'sdk'].map(name => join(homedir(), 'Android', name)),
  };
  const sdk = env.ANDROID_SDK_ROOT || defaults[process.platform]?.find(path => existsSync(path));
  if (sdk) env.ANDROID_HOME = sdk;
}

const require = createRequire(join(process.cwd(), 'package.json'));
const cli = require.resolve('expo/bin/cli');
const result = spawnSync(process.execPath, [cli, 'start', '--android', ...process.argv.slice(2)], {
  env, stdio: 'inherit',
});
if (result.error) throw result.error;
process.exitCode = result.status ?? 1;
