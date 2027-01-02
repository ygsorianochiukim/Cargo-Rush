import { useCallback, useEffect, useRef, useState } from 'react';
import {
  ActivityIndicator, AppState, Image, Keyboard, KeyboardAvoidingView, Platform, Pressable, RefreshControl,
  ScrollView, StatusBar, StyleSheet, Text, TextInput, View,
} from 'react-native';
import { SafeAreaProvider, SafeAreaView, useSafeAreaInsets } from 'react-native-safe-area-context';

import {
  clearSession, Cutoff, CutoffSelection, getStatement, OwnerApiError, OwnerStatement, readSession,
  saveSession, shareStatement, signIn, signOut,
} from './owner-api';
import { listenForTripReminders } from './owner-push';
import { FieldIcon, FleetIllustration, MenuIcon } from './owner-art';
import { Button, colors, date, GpsView, HistoryView, PasswordField, SettingsView, styles as ui, TripsView } from './owner-views';

type Screen =
  | { kind: 'loading' | 'login' | 'password-change' }
  | { kind: 'unavailable'; token: string | null; message: string }
  | { kind: 'statement'; token: string; statement: OwnerStatement };

const ownerAccessMessage = 'This login needs an active truck owner account. Contact your Cargo Rush office to link it.';
const cutoffLabels: Record<Cutoff['state'], string> = {
  open: 'Open', unpaid: 'Awaiting payment', processing: 'Processing', paid: 'Settled', nothing: 'No balance',
};

const pages = ['Trips', 'History', 'Billing', 'GPS', 'Settings'] as const;
type Page = typeof pages[number];
const initialPage: Page = 'History';
const initialCutoff: CutoffSelection = { start: '2026-12-06' };
const pageHeaders = {
  History: { title: 'Trip history', color: '#ffb535', ink: '#492800' },
  Billing: { title: 'Billing', color: '#007f61', ink: '#fff' },
  GPS: { title: 'GPS tracker', color: '#146ac1', ink: '#fff' },
  Settings: { title: 'Settings', color: '#5946ac', ink: '#fff' },
};

async function statementScreen(token: string): Promise<Screen> {
  try {
    return { kind: 'statement', token, statement: await getStatement(token) };
  } catch (error) {
    if (error instanceof OwnerApiError && error.status === 401) {
      await clearSession();
      return { kind: 'login' };
    }
    return {
      kind: 'unavailable', token,
      message: error instanceof OwnerApiError && error.status === 403
        ? ownerAccessMessage : 'Could not load your owner account. Try again.',
    };
  }
}

async function restoreScreen(): Promise<Screen> {
  try {
    const saved = await readSession();
    return saved ? await statementScreen(saved) : { kind: 'login' };
  } catch {
    return { kind: 'unavailable', token: null, message: 'Could not restore your session. Try again.' };
  }
}

export function App() {
  return (
    <SafeAreaProvider>
      <OwnerPortal />
    </SafeAreaProvider>
  );
}

function OwnerPortal() {
  const insets = useSafeAreaInsets();
  const [screen, setScreen] = useState<Screen>({ kind: 'loading' });
  const [identifier, setIdentifier] = useState('');
  const [usernameFocused, setUsernameFocused] = useState(false);
  const [password, setPassword] = useState('');
  const usernameInput = useRef<TextInput>(null);
  const passwordInput = useRef<TextInput>(null);
  const authenticating = screen.kind === 'login' || screen.kind === 'password-change';
  const [keyboardOpen, setKeyboardOpen] = useState(false);
  useEffect(() => {
    if (!authenticating) return;
    setKeyboardOpen(Keyboard.isVisible());
    const show = Keyboard.addListener('keyboardDidShow', () => setKeyboardOpen(true));
    const hide = Keyboard.addListener('keyboardDidHide', () => setKeyboardOpen(false));
    return () => { show.remove(); hide.remove(); };
  }, [authenticating]);
  const [newPassword, setNewPassword] = useState('');
  const [confirmation, setConfirmation] = useState('');
  const [busy, setBusy] = useState(false);
  const [downloading, setDownloading] = useState<string | null>(null);
  const [failure, setFailure] = useState<string | null>(null);
  const [page, setPage] = useState<Page>(initialPage);
  const [tripView, setTripView] = useState<'today' | 'upcoming'>('today');
  const [cutoff, setCutoff] = useState<CutoffSelection>(initialCutoff);
  const [reload, setReload] = useState(0);
  const token = 'token' in screen ? screen.token : null;
  const locked = busy || downloading !== null;

  useEffect(() => {
    let active = true;
    void restoreScreen().then((next) => { if (active) setScreen(next); });
    return () => { active = false; };
  }, []);

  useEffect(() => {
    const subscription = AppState.addEventListener('change', (state) => {
      if (state === 'active') setReload((value) => value + 1);
    });
    return () => subscription.remove();
  }, []);

  useEffect(() => listenForTripReminders((view) => {
    setPage('Trips');
    setTripView(view);
    setReload((value) => value + 1);
  }), []);

  const accessError = useCallback((error: unknown) => {
    if (!(error instanceof OwnerApiError)) return false;
    if (error.status === 401) {
      void clearSession().catch(() => undefined);
      setPage(initialPage);
      setTripView('today');
      setCutoff(initialCutoff);
      setScreen({ kind: 'login' });
      return true;
    }
    if (error.status === 403) {
      setScreen({ kind: 'unavailable', token, message: ownerAccessMessage });
      return true;
    }
    return false;
  }, [token]);

  async function login() {
    if (locked) return;
    if (!identifier.trim() || !password) {
      setFailure(!identifier.trim() ? 'Enter your username or email.' : 'Enter your password.');
      (!identifier.trim() ? usernameInput : passwordInput).current?.focus();
      return;
    }
    const changing = screen.kind === 'password-change';
    if (changing && newPassword !== confirmation) {
      setFailure('The new passwords must match.');
      return;
    }
    setBusy(true);
    setFailure(null);
    try {
      const nextToken = await signIn(identifier.trim(), password, changing ? { password: newPassword, confirmation } : undefined);
      await saveSession(nextToken);
      setPassword('');
      setNewPassword('');
      setConfirmation('');
      setScreen(await statementScreen(nextToken));
    } catch (error) {
      if (error instanceof OwnerApiError && error.code === 'password_change_required') {
        setScreen({ kind: 'password-change' });
      } else {
        setFailure(error instanceof OwnerApiError ? error.message : 'Could not sign in. Try again.');
      }
    } finally {
      setBusy(false);
    }
  }

  async function logout() {
    if (!token || locked) return;
    setBusy(true);
    setFailure(null);
    try {
      await clearSession();
      setIdentifier('');
      setPassword('');
      setPage(initialPage);
      setTripView('today');
      setCutoff(initialCutoff);
      setScreen({ kind: 'login' });
      void signOut(token).catch(() => undefined);
    } catch {
      setFailure('Could not sign out. Try again.');
    } finally {
      setBusy(false);
    }
  }

  async function refresh() {
    if (locked) return;
    if (screen.kind === 'statement' && page !== 'Billing') {
      setReload((value) => value + 1);
      return;
    }
    setBusy(true);
    setFailure(null);
    try {
      setScreen(token ? await statementScreen(token) : await restoreScreen());
    } catch {
      setFailure('Could not load your statements. Try again.');
    } finally {
      setBusy(false);
    }
  }

  async function download(cutoff: Cutoff) {
    if (!token || locked) return;
    setDownloading(cutoff.start);
    setFailure(null);
    try {
      await shareStatement(token, cutoff);
    } catch (error) {
      if (!accessError(error)) {
        setFailure('Could not open the statement PDF. Try again.');
      }
    } finally {
      setDownloading(null);
    }
  }

  function viewHistory({ start, end }: Cutoff) {
    setCutoff({ start, end });
    setPage('History');
  }

  const banner = screen.kind === 'statement' && page !== 'Trips' ? pageHeaders[page] : null;
  return (
    <SafeAreaView edges={banner ? ['left', 'right', 'bottom'] : ['top', 'left', 'right', 'bottom']}
      style={[styles.safe, authenticating && styles.authPage]}>
      <StatusBar barStyle={banner?.ink === '#fff' ? 'light-content' : 'dark-content'} />
      {screen.kind === 'statement' ? banner ? (
        <View style={[styles.banner, { backgroundColor: banner.color, paddingTop: insets.top + 8 }]}>
          <View style={styles.bannerCircle} />
          <Pressable accessibilityRole="button" accessibilityLabel="Back to trips" onPress={() => setPage('Trips')} style={styles.back}>
            <Text style={{ fontSize: 29, color: banner.ink }}>‹</Text>
          </Pressable>
          <Text accessibilityRole="header" style={[ui.title, styles.flex, { color: banner.ink }]}>{banner.title}</Text>
          <MenuIcon name={page} color={banner.ink} />
        </View>
      ) : (
        <View style={styles.header}>
          <Pressable accessibilityRole="button" accessibilityHint="Opens settings" onPress={() => setPage('Settings')} style={styles.brand}>
            <View style={styles.avatar}><Text style={styles.initials}>{screen.statement.name.trim().split(/\s+/).slice(0, 2).map(word => word[0]).join('').toUpperCase()}</Text></View>
            <View style={styles.flex}>
              <Text style={ui.strong} numberOfLines={1}>{screen.statement.name}</Text>
              <Text style={styles.role}>Truck owner</Text>
            </View>
          </Pressable>
          <Image source={require('../assets/logo-mark.png')} accessibilityLabel="Cargo Rush Owners" style={styles.mark} />
        </View>
      ) : !authenticating && <View style={styles.header}>
        <View style={styles.brand}>
          <Image source={require('../assets/logo-mark.png')} style={styles.mark} />
          <View style={styles.flex}><Text style={ui.strong}>Cargo Rush Owners</Text>
            <Text style={ui.muted}>Truck owner portal</Text></View>
        </View>
        {screen.kind === 'unavailable' && token && <Button label="Sign out" onPress={logout} disabled={locked} secondary />}
      </View>}

      <KeyboardAvoidingView key={authenticating ? 'auth' : 'portal'} style={styles.body}
        behavior={Platform.OS === 'ios' ? 'padding' : authenticating ? 'height' : undefined}>
        <ScrollView
          key={page}
          keyboardShouldPersistTaps="handled"
          contentContainerStyle={[styles.content, authenticating && styles.authContent, authenticating && keyboardOpen && styles.compactContent]}
          refreshControl={screen.kind === 'statement' ? <RefreshControl refreshing={busy} onRefresh={refresh} /> : undefined}
        >
          {authenticating && !keyboardOpen && <View style={styles.authBrand}>
            <Text style={styles.wordmark}>Cargo Rush <Text style={styles.owners}>Owners</Text></Text>
            {screen.kind === 'login' && <View style={styles.illustration}><FleetIllustration /></View>}
          </View>}
          {failure && !authenticating && <Text accessibilityRole="alert" style={ui.error}>{failure}</Text>}

          {screen.kind === 'loading' && <ActivityIndicator accessibilityLabel="Loading your owner account" color={colors.blue} />}

          {screen.kind === 'login' && (
            <View style={[ui.panel, styles.authCard]}>
              <View style={ui.field}>
                <Text accessibilityRole="header" style={styles.welcome}>Welcome back</Text>
                <Text style={ui.muted}>Sign in to view your trips and earnings.</Text>
              </View>
              <View style={ui.field}>
                <Text style={ui.strong}>Username or email</Text>
                <View style={[ui.inputFrame, ui.withIcon, usernameFocused && ui.focused]}>
                  <FieldIcon name="user" color={usernameFocused ? colors.blue : colors.muted} />
                  <TextInput ref={usernameInput} accessibilityLabel="Username or email" style={ui.input} value={identifier}
                    placeholder="Enter username or email" placeholderTextColor="#6b7b90"
                    onChangeText={value => { setIdentifier(value); setFailure(null); }}
                    returnKeyType="next" submitBehavior="submit" onSubmitEditing={() => passwordInput.current?.focus()}
                    onFocus={() => setUsernameFocused(true)} onBlur={() => setUsernameFocused(false)}
                    autoCapitalize="none" autoCorrect={false} autoComplete="username" keyboardType="email-address" />
                </View>
              </View>
              <PasswordField label="Password" value={password} inputRef={passwordInput}
                update={value => { setPassword(value); setFailure(null); }} current onSubmit={login} />
              {failure && <Text accessibilityRole="alert" style={ui.error}>{failure}</Text>}
              <Pressable accessibilityRole="button" accessibilityLabel="Sign in" accessibilityState={{ disabled: locked, busy }}
                onPress={login} disabled={locked} style={({ pressed }) => [styles.signIn, pressed && styles.pressed]}>
                {busy && <ActivityIndicator color="#fff" />}
                <Text style={styles.signInText}>{busy ? 'Signing in…' : 'Sign in'}</Text>
              </Pressable>
            </View>
          )}

          {screen.kind === 'password-change' && (
            <View style={[ui.panel, styles.authCard]}>
              <Text accessibilityRole="header" style={ui.title}>Choose a new password</Text>
              <Text style={ui.muted}>Change your temporary password to finish signing in as {identifier.trim()}.</Text>
              <PasswordField label="New password" value={newPassword} update={setNewPassword} />
              <PasswordField label="Confirm new password" value={confirmation} update={setConfirmation} />
              {failure && <Text accessibilityRole="alert" style={ui.error}>{failure}</Text>}
              <Button label={busy ? 'Saving…' : 'Change password and sign in'} onPress={login}
                disabled={locked || !newPassword || !confirmation} />
              <Button label="Back to sign-in" onPress={() => {
                setPassword('');
                setNewPassword('');
                setConfirmation('');
                setFailure(null);
                setScreen({ kind: 'login' });
              }} disabled={locked} secondary />
            </View>
          )}

          {screen.kind === 'unavailable' && (
            <View style={ui.panel}>
              <Text accessibilityRole="header" style={ui.title}>Owner account unavailable</Text>
              <Text accessibilityRole="alert" style={ui.muted}>{screen.message}</Text>
              <Button label={busy ? 'Loading…' : 'Try again'} onPress={refresh} disabled={locked} />
            </View>
          )}

          {screen.kind === 'statement' && (
            <>
              {page === 'Trips' && <TripsView token={screen.token} refresh={reload} accessError={accessError}
                account={screen.statement} navigate={setPage} view={tripView} setView={setTripView} />}
              {page === 'History' && <HistoryView token={screen.token} refresh={reload} accessError={accessError}
                cutoff={cutoff} selectCutoff={setCutoff} />}
              {page === 'Billing' && <Statement account={screen.statement} download={download} downloading={downloading}
                locked={locked} viewHistory={viewHistory} />}
              {page === 'GPS' && <GpsView token={screen.token} refresh={reload} accessError={accessError} />}
              {page === 'Settings' && <SettingsView token={screen.token} refresh={reload} accessError={accessError}
                account={screen.statement} logout={logout} locked={locked} />}
            </>
          )}
        </ScrollView>
      </KeyboardAvoidingView>
      {screen.kind === 'statement' && (
        <View accessibilityRole="tablist" style={styles.navigation}>
          {pages.map((item) => (
            <Pressable key={item} accessibilityRole="tab" accessibilityLabel={item} accessibilityState={{ selected: page === item }}
              onPress={() => { Keyboard.dismiss(); setFailure(null); setPage(item); }}
              style={({ pressed }) => [styles.tab, (pressed || page === item) && styles.selectedTab]}>
              <MenuIcon name={item} color={page === item ? '#105eb6' : colors.muted} />
              <Text style={[styles.tabLabel, page === item && styles.selectedTabLabel]}>{item}</Text>
            </Pressable>
          ))}
        </View>
      )}
    </SafeAreaView>
  );
}

function Statement({ account, download, downloading, locked, viewHistory }: {
  account: OwnerStatement;
  download: (cutoff: Cutoff) => void;
  downloading: string | null;
  locked: boolean;
  viewHistory: (cutoff: Cutoff) => void;
}) {
  const formatter = new Intl.NumberFormat('en-PH', { style: 'currency', currency: account.currency });
  const money = (cents: number) => formatter.format(cents / 100);

  return (
    <>
      <View style={styles.overview}>
        {account.company && <Text style={ui.muted}>{account.company}</Text>}
        <Text style={ui.muted}>{date(account.from)} – {date(account.to)}</Text>
        <View style={styles.balance}>
          <Text style={ui.muted}>Awaiting payment</Text>
          <Text style={ui.title}>{money(account.unpaid_cents)}</Text>
        </View>
      </View>

      <View style={ui.panel}>
        <Text accessibilityRole="header" style={ui.heading}>Your trucks</Text>
        {account.trucks.length === 0 && <Text style={ui.muted}>No trucks are linked to this account yet.</Text>}
        {account.trucks.map((truck) => (
          <View key={truck.id} style={styles.truck}>
            <Text style={ui.strong}>{truck.plate}</Text>
            <Text style={ui.muted}>{truck.arrangement_label} · {truck.owner_keeps_bp / 100}% owner share</Text>
          </View>
        ))}
      </View>

      <Text accessibilityRole="header" style={ui.heading}>Billing cutoffs</Text>
      {account.cutoffs.length === 0 && <Text style={ui.muted}>No billing cutoffs are available yet.</Text>}
      {account.cutoffs.map((cutoff) => (
        <View key={`${cutoff.start}:${cutoff.end}`} style={ui.panel}>
          <View style={styles.cutoffHeader}>
            <Text style={ui.strong}>{date(cutoff.start)} – {date(cutoff.end)}</Text>
            <Text style={ui.tag}>{cutoffLabels[cutoff.state]}</Text>
          </View>
          <Text style={ui.muted}>Billing {date(cutoff.due_on)} · {cutoff.runs_count} {cutoff.runs_count === 1 ? 'run' : 'runs'}</Text>
          <View style={styles.amounts}>
            <Amount label="Owner share" value={money(cutoff.share_cents)} />
            <Amount label="Deductions" value={money(cutoff.costs_cents)} />
            <Amount label="Net amount" value={money(cutoff.net_cents)} />
          </View>
          {!!cutoff.fuel_charges?.length && (
            <View style={styles.fuel}>
              <Text style={ui.strong}>Fuel included in deductions · {money(cutoff.fuel_cents ?? 0)}</Text>
              {cutoff.fuel_charges.map((charge, index) => (
                <View key={index} style={styles.fuelRow}>
                  <View style={styles.flex}>
                    <Text style={ui.strong}>{date(charge.on)} · {charge.plate}</Text>
                    <Text style={ui.muted}>{charge.source}{charge.litres != null ? ` · ${charge.litres} L` : ''}</Text>
                    <Text style={ui.muted}>Receipt {charge.receipt_no ?? 'not recorded'}</Text>
                  </View>
                  <Text style={ui.strong}>{money(charge.cents)}</Text>
                </View>
              ))}
            </View>
          )}
          <Button label={downloading === cutoff.start ? 'Opening…' : 'Open statement PDF'}
            onPress={() => download(cutoff)} disabled={locked} secondary />
          <Button label="View trips in this cutoff" onPress={() => viewHistory(cutoff)} secondary />
        </View>
      ))}
    </>
  );
}

function Amount({ label, value }: { label: string; value: string }) {
  return <View style={styles.amount}><Text style={ui.muted}>{label}</Text><Text style={ui.strong}>{value}</Text></View>;
}

const styles = StyleSheet.create({
  fuel: { gap: 8, paddingVertical: 6 },
  fuelRow: { flexDirection: 'row', alignItems: 'flex-start', gap: 12 },
  safe: { flex: 1, backgroundColor: colors.page },
  flex: { flex: 1 },
  body: { flex: 1, minHeight: 0, flexShrink: 1 },
  header: {
    flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 12,
    paddingHorizontal: 18, paddingVertical: 10,
  },
  brand: { flexDirection: 'row', alignItems: 'center', gap: 12, flex: 1 },
  avatar: { width: 46, height: 46, borderRadius: 23, alignItems: 'center', justifyContent: 'center', backgroundColor: '#e4ddff' },
  initials: { fontSize: 17, fontWeight: '700', color: '#5946ac' },
  role: { color: colors.muted, fontSize: 13, marginTop: 3 },
  banner: { flexDirection: 'row', alignItems: 'center', gap: 5, paddingLeft: 6, paddingRight: 24, paddingVertical: 18,
    borderBottomLeftRadius: 30, borderBottomRightRadius: 30, overflow: 'hidden' },
  bannerCircle: { position: 'absolute', height: 165, width: 165, borderRadius: 84, backgroundColor: '#ffffff19', right: -49, top: -54 },
  back: { minWidth: 44, minHeight: 44, alignItems: 'center', justifyContent: 'center' },
  mark: { width: 38, height: 38, resizeMode: 'contain' },
  authPage: { backgroundColor: '#eef5fe' },
  authContent: { flexGrow: 1, justifyContent: 'center', gap: 8, paddingVertical: 24, paddingBottom: 32 },
  compactContent: { paddingVertical: 12, paddingBottom: 12 },
  authBrand: { width: '100%', maxWidth: 400, alignSelf: 'center', alignItems: 'center', gap: 14, paddingBottom: 6 },
  wordmark: { color: '#102d53', fontSize: 25, fontWeight: '800', letterSpacing: -0.7, textAlign: 'center' },
  owners: { color: '#1263bb' },
  illustration: { width: '100%', aspectRatio: 360 / 136 },
  authCard: { width: '100%', maxWidth: 440, alignSelf: 'center', padding: 22, gap: 20, borderRadius: 22,
    boxShadow: '0 8px 24px rgba(28, 70, 118, 0.08)' },
  welcome: { fontSize: 26, fontWeight: '700', color: colors.text, letterSpacing: -0.5 },
  signIn: { flexDirection: 'row', gap: 10, alignItems: 'center', justifyContent: 'center', minHeight: 52,
    borderRadius: 12, backgroundColor: '#105eb6', marginTop: 2 },
  pressed: { backgroundColor: '#104981' },
  signInText: { color: '#fff', fontSize: 16, fontWeight: '700' },
  content: { width: '100%', maxWidth: 740, alignSelf: 'center', padding: 18, paddingBottom: 36, gap: 14 },
  overview: { gap: 5, paddingVertical: 4 },
  balance: { backgroundColor: '#d6f6ea', borderRadius: 16, padding: 16, marginTop: 7, gap: 5 },
  truck: { borderTopWidth: 1, borderColor: colors.line, paddingTop: 10, gap: 3 },
  cutoffHeader: { flexDirection: 'row', alignItems: 'center', flexWrap: 'wrap', justifyContent: 'space-between', gap: 7 },
  amounts: { flexDirection: 'row', flexWrap: 'wrap', gap: 12, paddingVertical: 4 },
  amount: { flexGrow: 1, minWidth: 90, gap: 3 },
  navigation: { flexDirection: 'row', flexShrink: 0, minHeight: 70, padding: 6, gap: 3, borderTopWidth: 1, borderColor: colors.line, backgroundColor: colors.surface },
  tab: { flex: 1, minHeight: 56, gap: 4, alignItems: 'center', justifyContent: 'center', borderRadius: 12 },
  selectedTab: { backgroundColor: '#e5effa' },
  tabLabel: { color: colors.muted, fontSize: 12, fontWeight: '600', textAlign: 'center' },
  selectedTabLabel: { color: colors.blue, fontWeight: '700' },
});
