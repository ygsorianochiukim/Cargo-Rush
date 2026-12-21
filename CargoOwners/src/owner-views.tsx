import { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, AppState, Linking, Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import {
  changePassword, CutoffSelection, getGps, getPushDevice, getTrips, GpsUnit, OwnerApiError, OwnerStatement, OwnerTrip,
  savePushDevice, TripView,
} from './owner-api';
import { getPushToken, pushUnavailable } from './owner-push';
import { FieldIcon, FleetIllustration, MenuIcon } from './owner-art';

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

const shortcuts = [
  { page: 'History', label: 'Trip history', background: '#ffb535', ink: '#492800' },
  { page: 'Billing', label: 'Billing', background: '#007f61', ink: '#ffffff' },
  { page: 'GPS', label: 'GPS tracker', background: '#146ac1', ink: '#ffffff' },
] as const;

export function TripsView({ view, setView, account, navigate, ...props }: OwnerViewProps & {
  view: 'today' | 'upcoming';
  setView: (view: 'today' | 'upcoming') => void;
  account: OwnerStatement;
  navigate: (page: typeof shortcuts[number]['page']) => void;
}) {
  return (
    <>
      <Text accessibilityRole="header" style={styles.greeting}>Welcome back!</Text>
      <TripList key={view} {...props} view={view} cutoff={null} setView={setView} />
      <Text accessibilityRole="header" style={styles.section}>Quick access</Text>
      <View style={styles.shortcuts}>
        {shortcuts.map(({ page, label, background, ink }) => (
          <Pressable key={page} accessibilityRole="button" onPress={() => navigate(page)}
            style={({ pressed }) => [styles.shortcut, { backgroundColor: background }, pressed && styles.dim]}>
            <View style={styles.bubble} />
            <MenuIcon name={page} color={ink} />
            <Text style={[styles.shortcutLabel, { color: ink }]}>{label}</Text>
          </Pressable>
        ))}
      </View>
      <Text accessibilityRole="header" style={styles.section}>Your trucks</Text>
      {account.trucks.length === 0 && <Text style={styles.muted}>No trucks linked yet.</Text>}
      {account.trucks.map(truck => (
        <Pressable key={truck.id} accessibilityRole="button" accessibilityHint="Opens billing and truck details"
          onPress={() => navigate('Billing')} style={({ pressed }) => [styles.panel, styles.truckRow, pressed && styles.dim]}>
          <View style={styles.truckIcon}><MenuIcon name="Trips" color={colors.blue} /></View>
          <View style={{ flex: 1, gap: 3 }}>
            <Text style={styles.strong}>{truck.plate}</Text>
            <Text style={styles.muted}>{truck.arrangement_label}</Text>
          </View>
          <Text style={styles.chevron}>›</Text>
        </Pressable>
      ))}
    </>
  );
}

export function HistoryView({ cutoff, selectCutoff, ...props }: OwnerViewProps & {
  cutoff: CutoffSelection | null;
  selectCutoff: (cutoff: CutoffSelection) => void;
}) {
  return (
    <>
      <TripList key={cutoff ? `${cutoff.start}:${cutoff.end ?? ''}` : 'current'}
        {...props} view="history" cutoff={cutoff} selectCutoff={selectCutoff} />
    </>
  );
}

function TripList({ token, view, setView, cutoff, selectCutoff, refresh, accessError }: OwnerViewProps & {
  view: TripView;
  setView?: (view: 'today' | 'upcoming') => void;
  cutoff: CutoffSelection | null;
  selectCutoff?: (cutoff: CutoffSelection) => void;
}) {
  const [page, setPage] = useState(1);
  const load = useCallback(() => getTrips(token, view, page, cutoff), [token, view, page, cutoff]);
  const { data, error, retry } = useOwnerData(load, 'Could not load your trips.', accessError, refresh);
  const period = data?.cutoff;

  return (
    <>
      {setView && (
        <View style={[styles.panel, styles.hero]}>
          <View style={styles.mint} />
          <View style={styles.art}><FleetIllustration /></View>
          <View accessibilityRole="tablist" style={styles.switcher}>
            {(['today', 'upcoming'] as const).map(item => (
              <Pressable key={item} accessibilityRole="tab" accessibilityState={{ selected: item === view }}
                style={[styles.period, item === view && styles.activePeriod]} onPress={() => setView(item)}>
                <Text style={[styles.periodLabel, item === view && styles.activeLabel]}>{item === 'today' ? 'Today' : 'Upcoming'}</Text>
              </Pressable>
            ))}
          </View>
          <View style={styles.tripSummary}>
            {data ? <>
              <Text style={styles.summaryTitle}>{data.trips.length ? (view === 'today' ? 'Today’s trips' : 'Upcoming trips')
                : (view === 'today' ? 'No trips today' : 'No upcoming trips')}</Text>
              <Text style={styles.summaryDate}>{view === 'upcoming' ? 'After ' : ''}{date(data.today)}</Text>
              <Text style={styles.clock}>Manila time</Text>
            </> : error ? <Text style={styles.strong}>Trips unavailable</Text> : <ActivityIndicator color={colors.blue} />}
          </View>
        </View>
      )}
      {!data ? (error || !setView ? <Loading error={error} retry={retry} /> : null) : <>
        {period && selectCutoff && (
          <View style={styles.panel}>
            <Text accessibilityRole="header" style={styles.heading}>{date(period.start)} – {date(period.end)}</Text>
            <View style={styles.spread}>
              <Button label="Previous cutoff" onPress={() => { if (period.previous) selectCutoff({ start: period.previous }); }}
                disabled={!period.previous} secondary />
              <Button label="Next cutoff" onPress={() => { if (period.next) selectCutoff({ start: period.next }); }} disabled={!period.next} secondary />
            </View>
          </View>
        )}
        {view === 'history' && data.trips.length === 0 && (
          <View style={styles.panel}><Text style={styles.muted}>No delivered trips in this cutoff.</Text></View>
        )}
        {data.trips.map((trip) => <TripCard key={trip.id} trip={trip} />)}
        <Pager page={page} nextPage={data.next_page} change={setPage} />
      </>}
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

export function PasswordField({ label, value, update, current, onSubmit, inputRef }: {
  label: string; value: string; update: (value: string) => void; current?: boolean;
  inputRef?: React.Ref<TextInput>;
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
    <View style={[styles.inputFrame, styles.withIcon, focused && styles.focused]}>
      <FieldIcon name="lock" color={focused ? colors.blue : colors.muted} />
      <TextInput ref={inputRef} accessibilityLabel={label} style={styles.input} value={value} onChangeText={update}
        placeholder="Enter password" placeholderTextColor="#6b7b90" returnKeyType={onSubmit ? 'go' : 'done'}
        onFocus={() => setFocused(true)} onBlur={() => setFocused(false)}
        autoCapitalize="none" autoCorrect={false} autoComplete={current ? 'current-password' : 'new-password'}
        secureTextEntry={!visible} onSubmitEditing={onSubmit} />
      <Pressable accessibilityRole="button" accessibilityLabel={`${action} ${label.toLowerCase()}`}
        onPress={() => setVisible(shown => !shown)} style={styles.toggle}>
        {({ pressed }) => <FieldIcon name={visible ? 'hide' : 'show'} color={pressed || visible ? colors.blue : colors.muted} />}
      </Pressable>
    </View>
  </View>;
}

export const colors = { surface: '#ffffff', page: '#f8f8fc', text: '#1f2037', muted: '#5e6276', blue: '#155eaf', line: '#e3e5ed' };

export const styles = StyleSheet.create({
  panel: { padding: 16, gap: 10, borderRadius: 16, backgroundColor: colors.surface, boxShadow: '0 4px 12px rgba(59, 47, 119, 0.09)' },
  greeting: { color: colors.text, fontSize: 29, fontWeight: '700', letterSpacing: -0.8, marginBottom: 4 },
  hero: { overflow: 'hidden', padding: 18, minHeight: 202, gap: 18 },
  mint: { position: 'absolute', width: 235, height: 235, top: -32, right: -75, borderRadius: 120, backgroundColor: '#aff2d9' },
  art: { position: 'absolute', width: '58%', aspectRatio: 360 / 136, right: -5, top: 83 },
  switcher: { flexDirection: 'row', alignSelf: 'flex-start', padding: 3, backgroundColor: '#eff3fa', borderRadius: 24 },
  period: { paddingHorizontal: 14, minHeight: 38, justifyContent: 'center', borderRadius: 22 },
  activePeriod: { backgroundColor: '#1769bb' },
  periodLabel: { fontWeight: '600', color: colors.muted, fontSize: 13 },
  activeLabel: { color: '#fff' },
  tripSummary: { width: '48%', gap: 4, minHeight: 108, justifyContent: 'center' },
  summaryTitle: { fontSize: 22, color: colors.text, fontWeight: '600', letterSpacing: -0.5, marginBottom: 6 },
  summaryDate: { fontSize: 14, color: colors.blue, fontWeight: '600' },
  clock: { fontSize: 12, color: colors.muted },
  section: { color: colors.text, fontSize: 18, fontWeight: '600', marginTop: 11 },
  shortcuts: { flexDirection: 'row', gap: 11 },
  shortcut: { flex: 1, minHeight: 106, borderRadius: 16, overflow: 'hidden', padding: 12, gap: 14,
    justifyContent: 'space-between', boxShadow: '0 4px 9px rgba(59, 47, 119, 0.12)' },
  bubble: { position: 'absolute', right: -22, top: -26, width: 86, height: 86, borderRadius: 43, backgroundColor: '#ffffff22' },
  shortcutLabel: { fontSize: 14, fontWeight: '700' },
  truckRow: { flexDirection: 'row', alignItems: 'center', gap: 14, padding: 14 },
  truckIcon: { backgroundColor: '#edf5ff', padding: 11, borderRadius: 15 },
  chevron: { fontSize: 28, color: colors.muted },
  reminder: { borderWidth: 1, borderColor: '#8aadd6', backgroundColor: '#f8fbff' },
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
  withIcon: { paddingLeft: 14 },
  toggle: { minHeight: 48, minWidth: 48, alignItems: 'center', justifyContent: 'center' },
  button: { minHeight: 44, justifyContent: 'center', alignItems: 'center', borderRadius: 8, paddingHorizontal: 12, backgroundColor: colors.blue },
  secondary: { backgroundColor: colors.surface, borderWidth: 1, borderColor: colors.line },
  buttonLabel: { color: colors.surface, fontWeight: '700', fontSize: 14 },
  secondaryLabel: { color: colors.blue },
  dim: { opacity: 0.6 },
});
