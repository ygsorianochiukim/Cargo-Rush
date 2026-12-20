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

function findAdb() {
  const defaultSdk = process.platform === 'win32'
    ? join(process.env.LOCALAPPDATA || join(homedir(), 'AppData', 'Local'), 'Android', 'Sdk')
    : process.platform === 'darwin' ? join(homedir(), 'Library', 'Android', 'sdk') : join(homedir(), 'Android', 'Sdk');
  const adbName = process.platform === 'win32' ? 'adb.exe' : 'adb';
  return [process.env.ANDROID_HOME, process.env.ANDROID_SDK_ROOT, defaultSdk]
    .filter(Boolean).map((sdk) => join(sdk, 'platform-tools', adbName)).find(existsSync) ?? adbName;
}

const adb = findAdb();

function connectPhone(port) {
  const devices = spawnSync(adb, ['devices'], { encoding: 'utf8' }).stdout ?? '';
  const online = [...devices.matchAll(/^(\S+)\s+device\s*$/gm)].map(match => match[1]);
  if (online.length !== 1 || online[0].startsWith('emulator-')) return false;

  // Expo's localhost mode needs a separate reverse mapping for Laravel.
  const target = ['-s', online[0]];
  const mappings = spawnSync(adb, [...target, 'reverse', '--list'], { encoding: 'utf8' }).stdout ?? '';
  for (const number of [port, 8000]) {
    const socket = `tcp:${number}`;
    if (mappings.split(/\r?\n/).some(line => line.trim().endsWith(` ${socket} ${socket}`))) continue;
    if (spawnSync(adb, [...target, 'reverse', '--no-rebind', socket, socket]).status !== 0) {
      throw new Error(`Could not forward Android port ${number}. Check adb reverse --list.`);
    }
  }
  return true;
}

function openOnAndroid(port) {
  const phone = connectPhone(port);
  const url = `exp://${phone ? host : '10.0.2.2'}:${port}`;

  console.log(`Reusing the Owners Metro server on port ${port}.`);
  const target = phone ? [] : ['-e'];
  const ready = spawnSync(adb, [...target, 'wait-for-device'], { stdio: 'inherit', timeout: 15_000 });
  const result = ready.status === 0
    ? spawnSync(adb, [...target, 'shell', 'am', 'start', '-W', '-a', 'android.intent.action.VIEW', '-d', url, 'host.exp.exponent'], { stdio: 'inherit' })
    : ready;
  if (result.status !== 0) {
    const error = result.error?.message;
    throw new Error(`Could not open Android${error ? ` (${error})` : ''}. Open ${url} in Expo Go.`);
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
    openOnAndroid(requested);
    return;
  }

  let port;
  try {
    port = await availablePort(requested);
  } catch (error) {
    if (error.code !== 'EADDRINUSE') throw error;
    if (await isOwnersMetro(requested)) {
      openOnAndroid(requested);
      return;
    }
    port = await availablePort(0);
    console.log(`Port ${requested} is in use. Starting Owners Metro on port ${port}.`);
  }

  const portArguments = tokens.filter((token) => token.kind === 'option' && token.name === 'port')
    .flatMap((token) => token.inlineValue ? [token.index] : [token.index, token.index + 1]);
  const expoArguments = args.filter((_, index) => !portArguments.includes(index));
  connectPhone(port);
  const metro = spawn(process.execPath, [
    '--dns-result-order=ipv4first', join(project, 'node_modules', 'expo', 'bin', 'cli'),
    'start', '--go', '--android', '--localhost', '--port', String(port), ...expoArguments,
  ], { cwd: project, stdio: 'inherit' });
  const [code] = await once(metro, 'exit');

  // Another invocation may have started the same Metro server while Expo was loading.
  if (code && await isOwnersMetro(port)) {
    openOnAndroid(port);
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
