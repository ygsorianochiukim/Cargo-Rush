import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { nextVersion, prepareVersion } from './build-version.mjs';

test('patch versions continue across checkouts and digit boundaries', () => {
  assert.equal(nextVersion('1.0.0', '1.0.0'), '1.0.1');
  assert.equal(nextVersion('1.0.0', '1.0.9'), '1.0.10');
  assert.equal(nextVersion('1.0.12', '1.1.1'), '1.1.2');
  assert.equal(nextVersion('2.0.0', '1.9.8'), '2.0.0');
});

test('preview, failed lookup and retry do not consume extra versions', t => {
  const dir = mkdtempSync(join(tmpdir(), 'cargoapp-versions-'));
  t.after(() => rmSync(dir, { recursive: true, force: true }));
  const path = join(dir, 'app.json');
  const config = { expo: { version: '1.0.0', extra: { eas: { projectId: 'cargo' } } } };
  const history = [{ app: { id: 'cargo' }, appVersion: '1.0.0' }];
  writeFileSync(path, JSON.stringify(config));
  assert.equal(prepareVersion(path, history, true), '1.0.1');
  assert.throws(() => prepareVersion(path, [], false));
  assert.throws(() => prepareVersion(path, [{ app: { id: 'other' }, appVersion: '3.0.0' }], false));
  assert.throws(() => prepareVersion(path, [{ app: { id: 'cargo' } }], false));
  assert.deepEqual(JSON.parse(readFileSync(path, 'utf8')), config);
  assert.equal(prepareVersion(path, history, false), '1.0.1');
  assert.equal(prepareVersion(path, history, false), '1.0.1');
  history[0].appVersion = '1.0.1';
  assert.equal(prepareVersion(path, history, false), '1.0.2');
  assert.equal(JSON.parse(readFileSync(path, 'utf8')).expo.version, '1.0.2');
});

test('all CargoApp build profiles increment remote build numbers', () => {
  const { cli, build } = JSON.parse(readFileSync(new URL('../eas.json', import.meta.url)));
  assert.equal(cli.appVersionSource, 'remote');
  for (const [name, profile] of Object.entries(build)) {
    assert.equal(profile.autoIncrement ?? build[profile.extends]?.autoIncrement, true, name);
  }
});
