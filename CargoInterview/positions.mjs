import { readFile } from 'node:fs/promises';
import { roles } from './questions.mjs';

export async function availablePositions(path) {
  if (!path) return Object.entries(roles).map(([id, { title }]) => ({ id, title }));

  const positions = JSON.parse(await readFile(path, 'utf8'));
  if (!Array.isArray(positions) || positions.some(position =>
    !position || typeof position.id !== 'string' || !position.id || position.id.length > 64 ||
    typeof position.title !== 'string' || !position.title.trim())) {
    throw new Error('Invalid positions file.');
  }

  return positions.map(({ id, title }) => ({ id, title }));
}
