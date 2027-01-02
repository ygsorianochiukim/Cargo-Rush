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
  fuel_cents?: number;
  fuel_charges?: {
    on: string;
    plate: string | null;
    source: string;
    receipt_no: string | null;
    litres: number | null;
    cents: number;
  }[];
  net_cents: number;
}

export interface OwnerStatement {
  name: string;
  company: string | null;
  email: string | null;
  username: string | null;
  currency: string;
  from: string;
  to: string;
  trucks: { id: string; plate: string; arrangement_label: string; owner_keeps_bp: number }[];
  unpaid_cents: number;
  cutoffs: Cutoff[];
}

export type TripView = 'today' | 'upcoming' | 'history';
export type CutoffSelection = { start: string; end?: string };

export interface OwnerTrip {
  id: string;
  reference: string;
  origin: string;
  destination: string;
  plate: string | null;
  status: string;
  scheduled_at: string | null;
  delivered_at: string | null;
  reminder_due: boolean;
}

export interface TripPage {
  trips: OwnerTrip[];
  today: string;
  cutoff: { start: string; end: string; previous: string | null; next: string | null } | null;
  next_page: number | null;
}

export interface GpsUnit extends Pick<OwnerTrip, 'id' | 'reference' | 'origin' | 'destination' | 'plate'> {
  position: {
    location: string | null;
    lat: number | null;
    lng: number | null;
    speed_kph: number;
    recorded_at: string;
  } | null;
}

export interface GpsPage {
  units: GpsUnit[];
  next_page: number | null;
}

const sessionKey = 'cargo-owners-session';
const deviceKey = 'cargo-owners-device';

function developmentOrigin(): string {
  const configured = process.env.EXPO_PUBLIC_API_URL?.trim();
  if (configured) return configured.replace(/\/+$/, '');
  if (Platform.OS === 'android' && !isDevice) return 'http://10.0.2.2:8000';

  const metro = Constants.expoConfig?.hostUri;
  const host = metro ? new URL(`http://${metro}`).hostname : 'localhost';
  return `http://${host}:8000`;
}

// Local overrides are for Expo Go and development builds only.
const apiOrigin = __DEV__ ? developmentOrigin() : 'https://api.cargorush-logistics.com';

export class OwnerApiError extends Error {
  constructor(readonly status: number, message: string, readonly code?: string) {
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

export async function signIn(login: string, password: string, replacement?: { password: string; confirmation: string }): Promise<string> {
  let device = await SecureStore.getItemAsync(deviceKey);
  if (!device) {
    device = randomUUID();
    await SecureStore.setItemAsync(deviceKey, device);
  }

  const response = await request('owners/login', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      login, device_name: `Cargo Rush Owners ${device}`,
      ...(replacement ? {
        current_password: password, password: replacement.password, password_confirmation: replacement.confirmation,
      } : { password }),
    }),
  });
  const { meta }: { meta?: { token?: string } } = await response.json();
  if (!meta?.token) throw new Error('The server did not return a mobile session.');

  return meta.token;
}

export async function signOut(token: string): Promise<void> {
  await request('logout', { method: 'POST', headers: { Authorization: `Bearer ${token}` } });
}

export async function getStatement(token: string): Promise<OwnerStatement> {
  return ownerData<OwnerStatement>(token, 'statement');
}

export function getTrips(token: string, view: TripView, page: number, cutoff: CutoffSelection | null): Promise<TripPage> {
  const query = new URLSearchParams({ view, page: String(page) });
  if (cutoff) query.set('cutoff', cutoff.start);
  if (cutoff?.end) query.set('cutoff_end', cutoff.end);
  return ownerData<TripPage>(token, `trips?${query}`);
}

export function getGps(token: string, page: number): Promise<GpsPage> {
  return ownerData<GpsPage>(token, `gps?page=${page}`);
}

async function ownerData<T>(token: string, path: string): Promise<T> {
  const response = await request(`owners/me/${path}`, { headers: { Authorization: `Bearer ${token}` } });
  const { data }: { data: T } = await response.json();
  return data;
}

export function getPushDevice(token: string): Promise<{ enabled: boolean }> {
  return ownerData(token, 'push-device');
}

export async function savePushDevice(token: string, pushToken: string | null): Promise<void> {
  await request('owners/me/push-device', {
    method: 'PUT',
    headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
    body: JSON.stringify({ token: pushToken }),
  });
}

export async function changePassword(token: string, current: string, password: string, confirmation: string): Promise<void> {
  await request('me/password', {
    method: 'POST',
    headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
    body: JSON.stringify({ current_password: current, password, password_confirmation: confirmation }),
  });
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
    const error: { message?: string; code?: string; errors?: Record<string, string[]> } | null = await response.json().catch(() => null);
    const validation = error?.errors && Object.values(error.errors).flat()[0];
    throw new OwnerApiError(response.status, validation ?? error?.message ?? 'The server refused the request.', error?.code);
  }

  return response;
}
