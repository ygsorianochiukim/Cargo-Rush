import { useEffect, useState } from 'react';
import {
  ActivityIndicator, Image, KeyboardAvoidingView, Platform, Pressable, RefreshControl,
  ScrollView, StatusBar, StyleSheet, Text, TextInput, View,
} from 'react-native';
import { SafeAreaProvider, SafeAreaView } from 'react-native-safe-area-context';

import {
  clearSession, Cutoff, getStatement, OwnerApiError, OwnerStatement, readSession,
  saveSession, shareStatement, signIn, signOut,
} from './owner-api';

type Screen =
  | { kind: 'loading' | 'login' }
  | { kind: 'unavailable'; token: string | null; message: string }
  | { kind: 'statement'; token: string; statement: OwnerStatement };

const ownerAccessMessage = 'This login needs an active truck owner account. Contact your Cargo Rush office to link it.';
const dateFormat = new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeZone: 'UTC' });
const cutoffLabels: Record<Cutoff['state'], string> = {
  open: 'Open', unpaid: 'Awaiting payment', processing: 'Processing', paid: 'Settled', nothing: 'No balance',
};

function date(value: string): string {
  return dateFormat.format(new Date(`${value}T00:00:00Z`));
}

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
        ? ownerAccessMessage : 'Could not load your statements. Try again.',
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
      <StatusBar barStyle="dark-content" />
      <OwnerPortal />
    </SafeAreaProvider>
  );
}

function OwnerPortal() {
  const [screen, setScreen] = useState<Screen>({ kind: 'loading' });
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [downloading, setDownloading] = useState<string | null>(null);
  const [failure, setFailure] = useState<string | null>(null);
  const token = 'token' in screen ? screen.token : null;
  const locked = busy || downloading !== null;

  useEffect(() => {
    let active = true;
    void restoreScreen().then((next) => { if (active) setScreen(next); });
    return () => { active = false; };
  }, []);

  async function login() {
    if (locked || !email.trim() || !password) return;
    setBusy(true);
    setFailure(null);
    try {
      const nextToken = await signIn(email.trim(), password);
      await saveSession(nextToken);
      setPassword('');
      setScreen(await statementScreen(nextToken));
    } catch (error) {
      setFailure(error instanceof OwnerApiError ? error.message : 'Could not sign in. Try again.');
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
      setEmail('');
      setPassword('');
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
      if (error instanceof OwnerApiError && error.status === 401) {
        await clearSession().catch(() => undefined);
        setScreen({ kind: 'login' });
      } else if (error instanceof OwnerApiError && error.status === 403) {
        setScreen({ kind: 'unavailable', token, message: ownerAccessMessage });
      } else {
        setFailure('Could not open the statement PDF. Try again.');
      }
    } finally {
      setDownloading(null);
    }
  }

  return (
    <SafeAreaView style={styles.safe}>
      <View style={styles.header}>
        <View style={styles.brand}>
          <Image source={require('../assets/logo-mark.png')} style={styles.mark} />
          <View><Text style={styles.strong}>Cargo Rush</Text><Text style={styles.muted}>Truck Owners</Text></View>
        </View>
        {token && <Button label="Sign out" onPress={logout} disabled={locked} secondary />}
      </View>

      <KeyboardAvoidingView style={styles.flex} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView
          keyboardShouldPersistTaps="handled"
          contentContainerStyle={styles.content}
          refreshControl={screen.kind === 'statement' ? <RefreshControl refreshing={busy} onRefresh={refresh} /> : undefined}
        >
          {failure && <Text accessibilityRole="alert" style={styles.error}>{failure}</Text>}

          {screen.kind === 'loading' && <ActivityIndicator accessibilityLabel="Loading your statements" color={colors.blue} />}

          {screen.kind === 'login' && (
            <View style={styles.panel}>
              <Text accessibilityRole="header" style={styles.title}>Truck owner sign-in</Text>
              <Text style={styles.muted}>Sign in with your linked Cargo Rush account.</Text>
              <Text style={styles.strong}>Email</Text>
              <TextInput accessibilityLabel="Email" style={styles.input} value={email} onChangeText={setEmail}
                autoCapitalize="none" autoCorrect={false} autoComplete="email" keyboardType="email-address" />
              <Text style={styles.strong}>Password</Text>
              <TextInput accessibilityLabel="Password" style={styles.input} value={password} onChangeText={setPassword}
                autoCapitalize="none" autoComplete="current-password" secureTextEntry onSubmitEditing={login} />
              <Button label={busy ? 'Signing in…' : 'Sign in'} onPress={login}
                disabled={locked || !email.trim() || !password} />
            </View>
          )}

          {screen.kind === 'unavailable' && (
            <View style={styles.panel}>
              <Text accessibilityRole="header" style={styles.title}>Statements unavailable</Text>
              <Text accessibilityRole="alert" style={styles.muted}>{screen.message}</Text>
              <Button label={busy ? 'Loading…' : 'Try again'} onPress={refresh} disabled={locked} />
            </View>
          )}

          {screen.kind === 'statement' && (
            <Statement account={screen.statement} download={download} downloading={downloading} locked={locked} />
          )}
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

function Statement({ account, download, downloading, locked }: {
  account: OwnerStatement;
  download: (cutoff: Cutoff) => void;
  downloading: string | null;
  locked: boolean;
}) {
  const formatter = new Intl.NumberFormat('en-PH', { style: 'currency', currency: account.currency });
  const money = (cents: number) => formatter.format(cents / 100);

  return (
    <>
      <View style={styles.overview}>
        {account.company && <Text style={styles.muted}>{account.company}</Text>}
        <Text accessibilityRole="header" style={styles.title}>{account.name}</Text>
        <Text style={styles.muted}>{date(account.from)} – {date(account.to)}</Text>
        <View style={styles.balance}>
          <Text style={styles.muted}>Awaiting payment</Text>
          <Text style={styles.title}>{money(account.unpaid_cents)}</Text>
        </View>
      </View>

      <View style={styles.panel}>
        <Text accessibilityRole="header" style={styles.heading}>Your trucks</Text>
        {account.trucks.length === 0 && <Text style={styles.muted}>No trucks are linked to this account yet.</Text>}
        {account.trucks.map((truck) => (
          <View key={truck.id} style={styles.truck}>
            <Text style={styles.strong}>{truck.plate}</Text>
            <Text style={styles.muted}>{truck.arrangement_label} · {truck.owner_keeps_bp / 100}% owner share</Text>
          </View>
        ))}
      </View>

      <Text accessibilityRole="header" style={styles.heading}>Billing cutoffs</Text>
      {account.cutoffs.length === 0 && <Text style={styles.muted}>No billing cutoffs are available yet.</Text>}
      {account.cutoffs.map((cutoff) => (
        <View key={cutoff.start} style={styles.panel}>
          <View style={styles.cutoffHeader}>
            <Text style={styles.strong}>{date(cutoff.start)} – {date(cutoff.end)}</Text>
            <Text style={styles.tag}>{cutoffLabels[cutoff.state]}</Text>
          </View>
          <Text style={styles.muted}>Billing {date(cutoff.due_on)} · {cutoff.runs_count} {cutoff.runs_count === 1 ? 'run' : 'runs'}</Text>
          <View style={styles.amounts}>
            <Amount label="Owner share" value={money(cutoff.share_cents)} />
            <Amount label="Deductions" value={money(cutoff.costs_cents)} />
            <Amount label="Net amount" value={money(cutoff.net_cents)} />
          </View>
          <Button label={downloading === cutoff.start ? 'Opening…' : 'Open statement PDF'}
            onPress={() => download(cutoff)} disabled={locked} secondary />
        </View>
      ))}
    </>
  );
}

function Amount({ label, value }: { label: string; value: string }) {
  return <View style={styles.amount}><Text style={styles.muted}>{label}</Text><Text style={styles.strong}>{value}</Text></View>;
}

function Button({ label, onPress, disabled, secondary }: {
  label: string; onPress: () => void; disabled?: boolean; secondary?: boolean;
}) {
  return (
    <Pressable accessibilityRole="button" accessibilityState={{ disabled }} disabled={disabled} onPress={onPress}
      style={({ pressed }) => [styles.button, secondary && styles.secondary, (disabled || pressed) && styles.dim]}>
      <Text style={[styles.buttonLabel, secondary && styles.secondaryLabel]}>{label}</Text>
    </Pressable>
  );
}

const colors = { surface: '#ffffff', page: '#f1f5fa', text: '#16263c', muted: '#4f6076', blue: '#174d88', line: '#dbe4ef' };

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: colors.page },
  flex: { flex: 1 },
  header: {
    flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 12,
    paddingHorizontal: 18, paddingVertical: 10, borderBottomWidth: 1, borderColor: colors.line,
    backgroundColor: colors.surface,
  },
  brand: { flexDirection: 'row', alignItems: 'center', gap: 10, flexShrink: 1 },
  mark: { width: 38, height: 38, resizeMode: 'contain' },
  content: { width: '100%', maxWidth: 740, alignSelf: 'center', padding: 18, paddingBottom: 36, gap: 14 },
  panel: { padding: 16, gap: 10, borderRadius: 14, borderWidth: 1, borderColor: colors.line, backgroundColor: colors.surface },
  overview: { gap: 5, paddingVertical: 4 },
  balance: { backgroundColor: '#e5effa', borderRadius: 12, padding: 14, marginTop: 7, gap: 3 },
  truck: { borderTopWidth: 1, borderColor: colors.line, paddingTop: 10, gap: 3 },
  cutoffHeader: { flexDirection: 'row', alignItems: 'center', flexWrap: 'wrap', justifyContent: 'space-between', gap: 7 },
  amounts: { flexDirection: 'row', flexWrap: 'wrap', gap: 12, paddingVertical: 4 },
  amount: { flexGrow: 1, minWidth: 90, gap: 3 },
  title: { color: colors.text, fontSize: 24, fontWeight: '700' },
  heading: { color: colors.text, fontSize: 18, fontWeight: '700' },
  strong: { color: colors.text, fontSize: 15, fontWeight: '600' },
  muted: { color: colors.muted, fontSize: 14 },
  tag: { color: colors.blue, fontSize: 12, fontWeight: '600', backgroundColor: '#eaf2fc', borderRadius: 12, paddingHorizontal: 8, paddingVertical: 4 },
  error: { color: '#842334', backgroundColor: '#fcebf0', borderRadius: 8, padding: 12 },
  input: { minHeight: 46, paddingHorizontal: 10, borderWidth: 1, borderColor: '#a7b8cc', borderRadius: 8, color: colors.text, fontSize: 16 },
  button: { minHeight: 44, justifyContent: 'center', alignItems: 'center', borderRadius: 8, paddingHorizontal: 12, backgroundColor: colors.blue },
  secondary: { backgroundColor: colors.surface, borderWidth: 1, borderColor: colors.line },
  buttonLabel: { color: colors.surface, fontWeight: '700', fontSize: 14 },
  secondaryLabel: { color: colors.blue },
  dim: { opacity: 0.6 },
});
