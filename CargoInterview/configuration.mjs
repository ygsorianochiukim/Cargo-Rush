import { createCipheriv, createDecipheriv, createHash, randomBytes, timingSafeEqual } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';

export function digestKey(key) {
  return createHash('sha256').update(key).digest('hex');
}

export function hasAccess(authorization, expectedHash) {
  if (!expectedHash || !authorization?.startsWith('Bearer ')) return false;
  return timingSafeEqual(Buffer.from(digestKey(authorization.slice(7)), 'hex'), Buffer.from(expectedHash, 'hex'));
}

export function createConfiguration(db, dataPath, environment) {
  db.exec(`
    CREATE TABLE IF NOT EXISTS configuration (
      id INTEGER PRIMARY KEY CHECK (id = 1),
      settings TEXT NOT NULL
    )
  `);
  const read = db.prepare('SELECT settings FROM configuration WHERE id = 1');
  const write = db.prepare(`INSERT INTO configuration (id, settings) VALUES (1, ?)
    ON CONFLICT (id) DO UPDATE SET settings = excluded.settings`);
  const defaults = {
    aiEnabled: true,
    model: environment.OPENAI_MODEL || 'gpt-4.1-mini',
    reviewerHash: environment.REVIEW_ACCESS_KEY ? digestKey(environment.REVIEW_ACCESS_KEY) : '',
  };
  const keyPath = `${dataPath}.settings-key`;
  let encryptionKey;

  function encryptionKeyFor(createIfMissing) {
    if (encryptionKey) return encryptionKey;
    if (dataPath === ':memory:') {
      encryptionKey = randomBytes(32);
      return encryptionKey;
    }
    if (createIfMissing) {
      try {
        writeFileSync(keyPath, randomBytes(32), { flag: 'wx', mode: 0o600 });
      } catch (error) {
        if (error.code !== 'EEXIST') throw error;
      }
    }
    const key = readFileSync(keyPath);
    if (key.length !== 32) throw new Error('Invalid configuration encryption key.');
    encryptionKey = key;
    return encryptionKey;
  }

  function seal(value) {
    const iv = randomBytes(12);
    const cipher = createCipheriv('aes-256-gcm', encryptionKeyFor(true), iv);
    const ciphertext = Buffer.concat([cipher.update(value, 'utf8'), cipher.final()]);
    return [iv, cipher.getAuthTag(), ciphertext].map(part => part.toString('base64')).join('.');
  }

  function open(value) {
    const [iv, tag, ciphertext] = value.split('.').map(part => Buffer.from(part, 'base64'));
    const decipher = createDecipheriv('aes-256-gcm', encryptionKeyFor(false), iv);
    decipher.setAuthTag(tag);
    return Buffer.concat([decipher.update(ciphertext), decipher.final()]).toString('utf8');
  }

  function readSettings() {
    return JSON.parse(read.get()?.settings || '{}');
  }

  function status(settings = readSettings()) {
    const { aiEnabled, model, reviewerHash } = { ...defaults, ...settings };
    return {
      aiEnabled,
      model,
      openAiKeySet: Boolean(settings.openAiSecret ?? environment.OPENAI_API_KEY),
      reviewerKeySet: Boolean(reviewerHash),
    };
  }

  return {
    status,
    reviewerHash() {
      return readSettings().reviewerHash ?? defaults.reviewerHash;
    },
    aiCredentials() {
      const settings = readSettings();
      const { aiEnabled, openAiKeySet, model } = status(settings);
      if (!aiEnabled || !openAiKeySet) return null;
      return { model, apiKey: settings.openAiSecret ? open(settings.openAiSecret) : environment.OPENAI_API_KEY };
    },
    save({ aiEnabled, model, openAiKey, clearOpenAiKey, reviewerKey, clearReviewerKey }) {
      // Keep unchanged credentials in place even when they originally came from .env.
      const settings = { ...readSettings(), aiEnabled, model };
      if (clearOpenAiKey) settings.openAiSecret = '';
      if (clearReviewerKey) settings.reviewerHash = '';
      if (openAiKey) settings.openAiSecret = seal(openAiKey);
      if (reviewerKey) settings.reviewerHash = digestKey(reviewerKey);
      write.run(JSON.stringify(settings));
      return status(settings);
    },
  };
}
