import { readFileSync, writeFileSync } from 'node:fs';

function parts(version) {
  if (typeof version !== 'string' || !/^\d+\.\d+\.\d+$/.test(version)) {
    throw new Error('Expected a CargoApp version in major.minor.patch format.');
  }
  return version.split('.').map(Number);
}

// Start from EAS history so builds from a fresh checkout continue the same series.
// A higher local version can be a manual release or a retry before upload.
export function nextVersion(local, latest) {
  const current = parts(local);
  const previous = parts(latest);
  for (let i = 0; i < current.length; i++) {
    if (current[i] > previous[i]) return local;
    if (current[i] < previous[i]) break;
  }
  previous[2]++;
  return previous.join('.');
}

export function prepareVersion(path, history, preview) {
  const config = JSON.parse(readFileSync(path, 'utf8'));
  const last = history[0];
  if (!last?.app?.id || last.app.id !== config.expo.extra.eas.projectId) {
    throw new Error('Could not verify the latest CargoApp build in EAS.');
  }
  const version = nextVersion(config.expo.version, last.appVersion);
  if (!preview && config.expo.version !== version) {
    config.expo.version = version;
    writeFileSync(path, JSON.stringify(config, null, 2) + '\n');
  }
  return version;
}
