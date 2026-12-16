import Constants from 'expo-constants';
import { randomUUID } from 'expo-crypto';
import { isDevice } from 'expo-device';
import { fetch } from 'expo/fetch';
import { Directory, File, Paths } from 'expo-file-system';
import * as SecureStore from 'expo-secure-store';
import * as Sharing from 'expo-sharing';
import { Platform } from 'react-native';

export interface Cutoff {
  start: string;
  end: string;
  due_on: string;
  state: 'unpaid' | 'processing' | 'paid' | 'open' | 'nothing';
  runs_count: number;
  share_cents: number;
  costs_cents: number;
  net_cents: number;
}

export interface OwnerStatement {
  name: string;
  company: string | null;
  currency: string;
  from: string;
  to: string;
  trucks: { id: string; plate: string; arrangement_label: string; owner_keeps_bp: number }[];
  unpaid_cents: number;
  cutoffs: Cutoff[];
}

const sessionKey = 'cargo-owners-session';
const deviceKey = 'cargo-owners-device';

function resolveOrigin(): string {
  const configured = process.env.EXPO_PUBLIC_API_URL?.trim();
  if (configured) return configured.replace(/\/+$/, '');
  if (!__DEV__) return 'https://api.cargorush-logistics.com';
  if (Platform.OS === 'android' && !isDevice) return 'http://10.0.2.2:8000';

  const metro = Constants.expoConfig?.hostUri;
  const host = metro ? new URL(`http://${metro}`).hostname : 'localhost';
  return `http://${host}:8000`;
}

const apiOrigin = resolveOrigin();

export class OwnerApiError extends Error {
  constructor(readonly status: number, message: string) {
    super(message);
    this.name = 'OwnerApiError';
  }
}

export async function readSession(): Promise<string | null> {
  const stored = await SecureStore.getItemAsync(sessionKey);
  if (!stored) return null;

  const session: { origin?: string; token?: string } = JSON.parse(stored);
  return session?.origin === apiOrigin && typeof session.token === 'string' ? session.token : null;
}

export async function saveSession(token: string): Promise<void> {
  await SecureStore.setItemAsync(sessionKey, JSON.stringify({ origin: apiOrigin, token }));
}

export async function clearSession(): Promise<void> {
  await SecureStore.deleteItemAsync(sessionKey);
  try {
    const directory = new Directory(Paths.cache, 'owner-statements');
    if (directory.exists) directory.delete();
  } catch {
    // Cache cleanup must not block sign-out if a shared file is still open.
  }
}

export async function signIn(email: string, password: string): Promise<string> {
  let device = await SecureStore.getItemAsync(deviceKey);
  if (!device) {
    device = randomUUID();
    await SecureStore.setItemAsync(deviceKey, device);
  }

  const response = await request('login', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ email, password, device_name: `Cargo Rush Owners ${device}` }),
  });
  const { meta }: { meta?: { token?: string } } = await response.json();
  if (!meta?.token) throw new Error('The server did not return a mobile session.');

  return meta.token;
}

export async function signOut(token: string): Promise<void> {
  await request('logout', { method: 'POST', headers: { Authorization: `Bearer ${token}` } });
}

export async function getStatement(token: string): Promise<OwnerStatement> {
  const response = await request('owners/me/statement', { headers: { Authorization: `Bearer ${token}` } });
  const { data }: { data: OwnerStatement } = await response.json();
  return data;
}

export async function shareStatement(token: string, cutoff: Cutoff): Promise<void> {
  if (!(await Sharing.isAvailableAsync())) throw new Error('File sharing is unavailable on this device.');

  const query = new URLSearchParams({ from: cutoff.start, to: cutoff.end });
  const response = await request(`owners/me/statement.pdf?${query}`, {
    headers: { Authorization: `Bearer ${token}`, Accept: 'application/pdf' },
  });
  if (!response.headers.get('Content-Type')?.startsWith('application/pdf')) {
    throw new Error('The server did not return a PDF statement.');
  }

  const folder = new Directory(Paths.cache, 'owner-statements', randomUUID());
  folder.create({ intermediates: true });
  const file = new File(folder, `owner-statement-${cutoff.start}-to-${cutoff.end}.pdf`);
  file.write(new Uint8Array(await response.arrayBuffer()));
  await Sharing.shareAsync(file.uri, { mimeType: 'application/pdf', UTI: 'com.adobe.pdf' });
}

async function request(path: string, options: { method?: string; headers?: Record<string, string>; body?: string }) {
  const response = await fetch(`${apiOrigin}/api/v1/${path}`, {
    ...options,
    headers: { Accept: 'application/json', ...options.headers },
  });
  if (!response.ok) {
    const error: { message?: string; errors?: { email?: string[] } } | null = await response.json().catch(() => null);
    throw new OwnerApiError(response.status, error?.errors?.email?.[0] ?? error?.message ?? 'The server refused the request.');
  }

  return response;
}
