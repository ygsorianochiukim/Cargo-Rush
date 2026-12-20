import { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, AppState, Linking, Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import {
  changePassword, CutoffSelection, getGps, getPushDevice, getTrips, GpsUnit, OwnerApiError, OwnerStatement, OwnerTrip,
  savePushDevice, TripView,
} from './owner-api';
import { getPushToken, pushUnavailable } from './owner-push';

type AccessError = (error: unknown) => boolean;

const dateFormat = new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeZone: 'UTC' });
const timeFormat = new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Manila' });
const statuses: Record<string, string> = {
  pending: 'Pending', assigned: 'Assigned', scheduled: 'Scheduled', in_transit: 'In transit',
  overdue: 'Overdue', delivered: 'Delivered', cancelled: 'Cancelled',
};

export function date(value: string): string {
  return dateFormat.format(new Date(`${value}T00:00:00Z`));
}

function time(value: string): string {
  return timeFormat.format(new Date(value));
}

export function Button({ label, onPress, disabled, secondary, selected }: {
  label: string; onPress: () => void; disabled?: boolean; secondary?: boolean; selected?: boolean;
}) {
  return (
    <Pressable accessibilityRole={selected === undefined ? 'button' : 'tab'} accessibilityState={{ disabled, selected }}
      disabled={disabled} onPress={onPress}
      style={({ pressed }) => [styles.button, secondary && styles.secondary, (disabled || pressed) && styles.dim]}>
      <Text style={[styles.buttonLabel, secondary && styles.secondaryLabel]}>{label}</Text>
    </Pressable>
  );
}

function useOwnerData<T>(load: () => Promise<T>, message: string, accessError: AccessError, refresh: number) {
  const [state, setState] = useState<{ data?: T; error?: string }>({});
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let active = true;
    setState({});
    void load().then(
      (data) => { if (active) setState({ data }); },
      (error: unknown) => { if (active && !accessError(error)) setState({ error: message }); },
    );
    return () => { active = false; };
  }, [load, message, accessError, refresh, attempt]);

  return { ...state, retry: () => setAttempt((value) => value + 1) };
}

function Loading({ error, retry }: { error?: string; retry: () => void }) {
  return error ? (
    <View style={styles.panel}>
      <Text accessibilityRole="alert" style={styles.error}>{error}</Text>
      <Button label="Try again" onPress={retry} secondary />
    </View>
  ) : <ActivityIndicator accessibilityLabel="Loading" color={colors.blue} />;
}

interface OwnerViewProps {
  token: string;
  refresh: number;
  accessError: AccessError;
}

function Pager({ page, nextPage, change }: { page: number; nextPage: number | null; change: (page: number) => void }) {
  if (page === 1 && nextPage === null) return null;

  return (
    <View style={styles.spread}>
      <Button label="Previous page" onPress={() => change(page - 1)} disabled={page === 1} secondary />
      <Text style={styles.muted}>Page {page}</Text>
      <Button label="Next page" onPress={() => change(nextPage ?? page)} disabled={nextPage === null} secondary />
    </View>
  );
}

export function TripsView({ view, setView, ...props }: OwnerViewProps & {
  view: 'today' | 'upcoming';
  setView: (view: 'today' | 'upcoming') => void;
}) {
  return (
    <>
      <Text accessibilityRole="header" style={styles.title}>Trips</Text>
      <View accessibilityRole="tablist" style={styles.row}>
        <Button label="Today" onPress={() => setView('today')} selected={view === 'today'} secondary={view !== 'today'} />
        <Button label="Upcoming" onPress={() => setView('upcoming')} selected={view === 'upcoming'} secondary={view !== 'upcoming'} />
      </View>
      <TripList key={view} {...props} view={view} cutoff={null} />
    </>
  );
}

export function HistoryView({ cutoff, selectCutoff, ...props }: OwnerViewProps & {
  cutoff: CutoffSelection | null;
  selectCutoff: (cutoff: CutoffSelection) => void;
}) {
  return (
    <>
      <Text accessibilityRole="header" style={styles.title}>Trip history</Text>
      <TripList key={cutoff ? `${cutoff.start}:${cutoff.end ?? ''}` : 'current'}
        {...props} view="history" cutoff={cutoff} selectCutoff={selectCutoff} />
    </>
  );
}

function TripList({ token, view, cutoff, selectCutoff, refresh, accessError }: OwnerViewProps & {
  view: TripView;
  cutoff: CutoffSelection | null;
  selectCutoff?: (cutoff: CutoffSelection) => void;
}) {
  const [page, setPage] = useState(1);
  const load = useCallback(() => getTrips(token, view, page, cutoff), [token, view, page, cutoff]);
  const { data, error, retry } = useOwnerData(load, 'Could not load your trips.', accessError, refresh);
  if (!data) return <Loading error={error} retry={retry} />;

  const period = data.cutoff;
  const empty = view === 'history' ? 'No delivered trips in this cutoff.'
    : view === 'upcoming' ? 'No trips are scheduled after today.' : 'No trips today.';

  return (
    <>
      {period && selectCutoff && (
        <View style={styles.panel}>
          <Text accessibilityRole="header" style={styles.heading}>{date(period.start)} – {date(period.end)}</Text>
          <View style={styles.spread}>
            <Button label="Previous cutoff" onPress={() => selectCutoff({ start: period.previous })} secondary />
            <Button label="Next cutoff" onPress={() => { if (period.next) selectCutoff({ start: period.next }); }} disabled={!period.next} secondary />
          </View>
        </View>
      )}
      {view === 'today' && <Text style={styles.muted}>{date(data.today)} · Manila time</Text>}
      {view === 'upcoming' && <Text style={styles.muted}>Scheduled after {date(data.today)} · Manila time</Text>}
      {data.trips.length === 0 && <View style={styles.panel}><Text style={styles.muted}>{empty}</Text></View>}
      {data.trips.map((trip) => <TripCard key={trip.id} trip={trip} />)}
      <Pager page={page} nextPage={data.next_page} change={setPage} />
    </>
  );
}

function TripCard({ trip }: { trip: OwnerTrip }) {
  return (
    <View style={[styles.panel, trip.reminder_due && styles.reminder]}>
      <View style={styles.spread}>
        <Text style={styles.strong}>{trip.reference}</Text>
        <Text style={styles.tag}>{trip.reminder_due ? 'Starts within 1 hour' : statuses[trip.status] ?? trip.status}</Text>
      </View>
      <Text style={styles.heading}>{trip.origin} → {trip.destination}</Text>
      <Text style={styles.muted}>{trip.plate ?? 'Truck to be confirmed'}</Text>
      {trip.delivered_at ? <Text style={styles.muted}>Delivered {time(trip.delivered_at)}</Text>
        : trip.scheduled_at && <Text style={styles.muted}>Scheduled {time(trip.scheduled_at)}</Text>}
    </View>
  );
}

export function GpsView({ token, accessError, refresh }: OwnerViewProps) {
  const [page, setPage] = useState(1);
  const load = useCallback(() => getGps(token, page), [token, page]);
  const { data, error, retry } = useOwnerData(load, 'Could not load your truck locations.', accessError, refresh);

  return (
    <>
      <Text accessibilityRole="header" style={styles.title}>GPS tracker</Text>
      <Text style={styles.muted}>Latest reports from Cargo Rush on active trips.</Text>
      {!data ? <Loading error={error} retry={retry} /> : <>
        {data.units.length === 0 && <View style={styles.panel}><Text style={styles.muted}>No trucks are on an active trip.</Text></View>}
        {data.units.map((unit) => <GpsCard key={unit.id} unit={unit} />)}
        <Pager page={page} nextPage={data.next_page} change={setPage} />
      </>}
      <Text style={styles.muted}>GPS device provider integration is coming later.</Text>
    </>
  );
}

function GpsCard({ unit }: { unit: GpsUnit }) {
  const position = unit.position;
  const [failure, setFailure] = useState(false);

  async function openMap() {
    if (position?.lat == null || position.lng == null) return;
    const query = encodeURIComponent(`${position.lat},${position.lng}`);
    try {
      await Linking.openURL(`https://www.google.com/maps/search/?api=1&query=${query}`);
    } catch {
      setFailure(true);
    }
  }

  return (
    <View style={styles.panel}>
      <View style={styles.spread}>
        <Text style={styles.heading}>{unit.plate ?? 'Truck'}</Text>
        <Text style={styles.tag}>{unit.reference}</Text>
      </View>
      <Text style={styles.muted}>{unit.origin} → {unit.destination}</Text>
      {position ? <>
        {position.location && <Text style={styles.strong}>{position.location}</Text>}
        <Text style={styles.muted}>Reported {time(position.recorded_at)} · {position.speed_kph} km/h</Text>
        {position.lat !== null && position.lng !== null && <Button label="Open map" onPress={openMap} secondary />}
        {failure && <Text accessibilityRole="alert" style={styles.error}>Could not open the map.</Text>}
      </> : <Text style={styles.muted}>Waiting for the first location report.</Text>}
    </View>
  );
}

export function SettingsView({ token, account, refresh, accessError, logout, locked }: OwnerViewProps & {
  account: OwnerStatement;
  logout: () => void;
  locked: boolean;
}) {
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState<string | null>(null);
  const load = useCallback(() => getPushDevice(token), [token]);
  const { data, error, retry } = useOwnerData(load, 'Could not load your reminder settings.', accessError, refresh);

  async function toggleReminders() {
    if (busy || !data) return;
    setBusy(true);
    setNotice(null);
    try {
      const pushToken = data.enabled ? null : await getPushToken();
      await savePushDevice(token, pushToken);
      retry();
    } catch (error) {
      if (!accessError(error)) setNotice(error instanceof Error ? error.message : 'Could not save your reminder settings.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <Text accessibilityRole="header" style={styles.title}>Settings</Text>
      <View style={styles.panel}>
        <Text accessibilityRole="header" style={styles.heading}>Account</Text>
        <Text style={styles.strong}>{account.name}</Text>
        {(account.username || account.email) && <Text style={styles.muted}>{account.username || account.email}</Text>}
        {account.company && <Text style={styles.muted}>{account.company}</Text>}
        <Button label="Sign out" onPress={logout} disabled={locked || busy} secondary />
      </View>
      <View style={styles.panel}>
        <Text accessibilityRole="header" style={styles.heading}>Upcoming trip reminders</Text>
        <Text style={styles.muted}>Get a phone notification up to one hour before each scheduled trip.</Text>
        {pushUnavailable && <Text style={styles.muted}>{pushUnavailable}</Text>}
        {data ? <Button label={data.enabled ? 'Turn off reminders' : 'Enable phone reminders'} onPress={toggleReminders}
          disabled={busy || (!data.enabled && !!pushUnavailable)} secondary={data.enabled} />
          : <Loading error={error} retry={retry} />}
        {notice && <Text accessibilityRole="alert" style={styles.error}>{notice}</Text>}
      </View>
      <PasswordSettings token={token} accessError={accessError} />
    </>
  );
}

function PasswordSettings({ token, accessError }: { token: string; accessError: AccessError }) {
  const [editing, setEditing] = useState(false);
  const [current, setCurrent] = useState('');
  const [password, setPassword] = useState('');
  const [confirmation, setConfirmation] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);

  function close() {
    setCurrent('');
    setPassword('');
    setConfirmation('');
    setError(null);
    setEditing(false);
  }

  async function submit() {
    if (busy || !current || !password || !confirmation) return;
    if (password !== confirmation) {
      setError('The new passwords must match.');
      return;
    }
    setBusy(true);
    setError(null);
    try {
      await changePassword(token, current, password, confirmation);
      close();
      setSaved(true);
    } catch (error) {
      if (!accessError(error)) setError(error instanceof OwnerApiError ? error.message : 'Could not change your password.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <View style={styles.panel}>
      <Text accessibilityRole="header" style={styles.heading}>Password</Text>
      {saved && <Text accessibilityRole="alert" style={styles.strong}>Password changed.</Text>}
      {editing ? <>
        <PasswordField label="Current password" value={current} update={setCurrent} current />
        <PasswordField label="New password" value={password} update={setPassword} />
        <PasswordField label="Confirm new password" value={confirmation} update={setConfirmation} />
        {error && <Text accessibilityRole="alert" style={styles.error}>{error}</Text>}
        <Button label={busy ? 'Saving…' : 'Save password'} onPress={submit} disabled={busy || !current || !password || !confirmation} />
        <Button label="Cancel" onPress={close} disabled={busy} secondary />
      </> : <Button label="Change password" onPress={() => { setSaved(false); setEditing(true); }} secondary />}
    </View>
  );
}

export function PasswordField({ label, value, update, current, onSubmit }: {
  label: string; value: string; update: (value: string) => void; current?: boolean;
  onSubmit?: () => void;
}) {
  const [visible, setVisible] = useState(false);
  const [focused, setFocused] = useState(false);
  useEffect(() => {
    if (!visible) return;
    const listener = AppState.addEventListener('change', state => {
      if (state !== 'active') setVisible(false);
    });
    return () => listener.remove();
  }, [visible]);

  const action = visible ? 'Hide' : 'Show';
  return <View style={styles.field}>
    <Text style={styles.strong}>{label}</Text>
    <View style={[styles.inputFrame, focused && styles.focused]}>
      <TextInput accessibilityLabel={label} style={styles.input} value={value} onChangeText={update}
        onFocus={() => setFocused(true)} onBlur={() => setFocused(false)}
        autoCapitalize="none" autoCorrect={false} autoComplete={current ? 'current-password' : 'new-password'}
        secureTextEntry={!visible} onSubmitEditing={onSubmit} />
      <Pressable accessibilityRole="button" accessibilityLabel={`${action} ${label.toLowerCase()}`}
        onPress={() => setVisible(shown => !shown)} style={styles.toggle}>
        {({ pressed }) => <Text style={[styles.toggleLabel, visible && styles.revealed, pressed && styles.dim]}>{action}</Text>}
      </Pressable>
    </View>
  </View>;
}

export const colors = { surface: '#ffffff', page: '#f1f5fa', text: '#16263c', muted: '#4f6076', blue: '#174d88', line: '#dbe4ef' };

export const styles = StyleSheet.create({
  panel: { padding: 16, gap: 10, borderRadius: 14, borderWidth: 1, borderColor: colors.line, backgroundColor: colors.surface },
  reminder: { borderColor: '#8aadd6', backgroundColor: '#f8fbff' },
  row: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', gap: 8 },
  spread: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', gap: 8 },
  title: { color: colors.text, fontSize: 24, fontWeight: '700' },
  heading: { color: colors.text, fontSize: 18, fontWeight: '700' },
  strong: { color: colors.text, fontSize: 15, fontWeight: '600' },
  muted: { color: colors.muted, fontSize: 14 },
  tag: { color: colors.blue, fontSize: 12, fontWeight: '600', backgroundColor: '#eaf2fc', borderRadius: 12, paddingHorizontal: 8, paddingVertical: 4 },
  error: { color: '#842334', backgroundColor: '#fcebf0', borderRadius: 8, padding: 12 },
  field: { gap: 7 },
  inputFrame: { flexDirection: 'row', alignItems: 'center', borderWidth: 1, borderColor: '#b8c8dc', borderRadius: 12, backgroundColor: '#f8fafd' },
  focused: { borderColor: colors.blue, backgroundColor: colors.surface },
  input: { flex: 1, minHeight: 50, paddingHorizontal: 14, color: colors.text, fontSize: 16 },
  toggle: { minHeight: 48, justifyContent: 'center', paddingHorizontal: 9 },
  toggleLabel: { minWidth: 60, textAlign: 'center', fontSize: 14, fontWeight: '600', color: colors.blue, backgroundColor: '#e5effb', borderRadius: 9, padding: 7 },
  revealed: { backgroundColor: colors.blue, color: colors.surface },
  button: { minHeight: 44, justifyContent: 'center', alignItems: 'center', borderRadius: 8, paddingHorizontal: 12, backgroundColor: colors.blue },
  secondary: { backgroundColor: colors.surface, borderWidth: 1, borderColor: colors.line },
  buttonLabel: { color: colors.surface, fontWeight: '700', fontSize: 14 },
  secondaryLabel: { color: colors.blue },
  dim: { opacity: 0.6 },
});
