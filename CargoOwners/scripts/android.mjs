import { spawn, spawnSync } from 'node:child_process';
import { once } from 'node:events';
import { existsSync } from 'node:fs';
import { createServer } from 'node:net';
import { homedir } from 'node:os';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';

const project = fileURLToPath(new URL('..', import.meta.url));
const host = '127.0.0.1';

async function isOwnersMetro(port) {
  try {
    const response = await fetch(`http://${host}:${port}/status`, {
      redirect: 'error', signal: AbortSignal.timeout(2000),
    });
    const root = response.headers.get('x-react-native-project-root');
    return response.ok && root && relative(project, decodeURI(root)) === ''
      && await response.text() === 'packager-status:running';
  } catch {
    return false;
  }
}

function openInEmulator(port) {
  const defaultSdk = process.platform === 'win32'
    ? join(process.env.LOCALAPPDATA || join(homedir(), 'AppData', 'Local'), 'Android', 'Sdk')
    : process.platform === 'darwin' ? join(homedir(), 'Library', 'Android', 'sdk') : join(homedir(), 'Android', 'Sdk');
  const adbName = process.platform === 'win32' ? 'adb.exe' : 'adb';
  const adb = [process.env.ANDROID_HOME, process.env.ANDROID_SDK_ROOT, defaultSdk]
    .filter(Boolean).map((sdk) => join(sdk, 'platform-tools', adbName)).find(existsSync) ?? adbName;
  const url = `exp://10.0.2.2:${port}`;

  console.log(`Reusing the Owners Metro server on port ${port}.`);
  const ready = spawnSync(adb, ['-e', 'wait-for-device'], { stdio: 'inherit', timeout: 15_000 });
  const result = ready.status === 0
    ? spawnSync(adb, ['-e', 'shell', 'am', 'start', '-W', '-a', 'android.intent.action.VIEW', '-d', url, 'host.exp.exponent'], { stdio: 'inherit' })
    : ready;
  if (result.status !== 0) {
    const error = result.error?.message;
    throw new Error(`Could not open the Android emulator${error ? ` (${error})` : ''}. Start your emulator and open ${url} in Expo Go.`);
  }
}

function availablePort(port) {
  return new Promise((resolve, reject) => {
    const probe = createServer();
    probe.once('error', reject);
    probe.listen(port, host, () => {
      const selected = probe.address().port;
      probe.close((error) => error ? reject(error) : resolve(selected));
    });
  });
}

async function main() {
  const args = process.argv.slice(2);
  const { values, tokens } = parseArgs({ args, strict: false, tokens: true, options: { port: { type: 'string', short: 'p' } } });
  const requested = Number(values.port ?? 8084);
  if (!Number.isInteger(requested) || requested < 0 || requested > 65535) throw new Error('Choose a valid Metro port.');

  if (requested && await isOwnersMetro(requested)) {
    if (args.includes('--clear') || args.includes('-c')) console.log('Stop the running Metro server before starting with --clear.');
    openInEmulator(requested);
    return;
  }

  let port;
  try {
    port = await availablePort(requested);
  } catch (error) {
    if (error.code !== 'EADDRINUSE') throw error;
    if (await isOwnersMetro(requested)) {
      openInEmulator(requested);
      return;
    }
    port = await availablePort(0);
    console.log(`Port ${requested} is in use. Starting Owners Metro on port ${port}.`);
  }

  const portArguments = tokens.filter((token) => token.kind === 'option' && token.name === 'port')
    .flatMap((token) => token.inlineValue ? [token.index] : [token.index, token.index + 1]);
  const expoArguments = args.filter((_, index) => !portArguments.includes(index));
  const metro = spawn(process.execPath, [
    '--dns-result-order=ipv4first', join(project, 'node_modules', 'expo', 'bin', 'cli'),
    'start', '--go', '--android', '--localhost', '--port', String(port), ...expoArguments,
  ], { cwd: project, stdio: 'inherit' });
  const [code] = await once(metro, 'exit');

  // Another invocation may have started the same Metro server while Expo was loading.
  if (code && await isOwnersMetro(port)) {
    openInEmulator(port);
  } else {
    process.exitCode = code ?? 1;
  }
}

try {
  await main();
} catch (error) {
  console.error(error.message);
  process.exitCode = 1;
}
