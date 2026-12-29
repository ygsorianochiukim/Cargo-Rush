import { useEffect, useRef, useState } from 'react';
import {
  ActivityIndicator,
  AppState,
  Keyboard,
  KeyboardAvoidingView,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  TextInput,
  View,
} from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { FieldIcon, FleetIllustration } from '@/components/ui/fleet-art';
import { Icon } from '@/components/ui/icon';
import { Wordmark } from '@/components/ui/wordmark';
import { Brand, Hit, Radius, Spacing } from '@/constants/theme';
import { apiBaseUrl, ApiRequestError } from '@/services/shared/api.service';
import { useSession } from '@/services/identity/session';

/**
 * Sign in.
 *
 * Shown instead of the tabs when there is no session, rather than as a screen
 * inside them: a driver who is not signed in has no dashboard to go back to,
 * and a tab bar over a locked app is a set of dead ends.
 */
export function SignInPage() {
  const insets = useSafeAreaInsets();
  const { signIn } = useSession();

  const [useContact, setUseContact] = useState(true);
  const [email, setEmail] = useState('');
  const [contact, setContact] = useState('');
  const [setup, setSetup] = useState(false);
  const [nextPassword, setNextPassword] = useState('');
  const [confirmation, setConfirmation] = useState('');
  const confirmInput = useRef<TextInput>(null);
  const [secret, setSecret] = useState('');
  const [visible, setVisible] = useState(false);
  const [typing, setTyping] = useState(false);
  const password = useRef<TextInput>(null);
  useEffect(() => {
    const show = Keyboard.addListener('keyboardDidShow', () => setTyping(true));
    const hide = Keyboard.addListener('keyboardDidHide', () => setTyping(false));
    const state = AppState.addEventListener('change', value => { if (value !== 'active') setVisible(false); });
    return () => { show.remove(); hide.remove(); state.remove(); };
  }, []);
  const [busy, setBusy] = useState(false);
  const [failure, setFailure] = useState<string | null>(null);

  /**
   * Stay signed in after the app is closed.
   *
   * Ticked by default, and that default is the point: a driver signs in once
   * and the app opens on their work every morning after, because a password
   * prompt at the start of a shift, in a cab, is exactly the friction that
   * gets an app put down. Unticking it is for the handset that gets passed
   * around a yard — that session ends with the app, and the token with it.
   */
  const [remember, setRemember] = useState(true);

  const ready = setup ? !!nextPassword && !!confirmation : !!(useContact ? contact : email).trim() && !!secret;

  const cancelSetup = () => {
    setSetup(false);
    setNextPassword('');
    setConfirmation('');
    setSecret('');
    setFailure(null);
    setVisible(false);
  };

  const submit = async () => {
    if (!ready || busy) return;

    if (setup && (nextPassword.length < 8 || nextPassword !== confirmation || nextPassword === secret)) {
      setFailure(nextPassword !== confirmation ? 'Passwords do not match.' : 'Use a different password with at least 8 characters.');
      return;
    }
    setBusy(true);
    setFailure(null);

    try {
      await signIn({
        ...(useContact ? { contact: contact.trim() } : { email: email.trim() }),
        password: secret,
        ...(setup ? { new_password: nextPassword, new_password_confirmation: confirmation } : {}),
      }, remember);
    } catch (error) {
      if (error instanceof ApiRequestError && error.status === 409 && error.body.code === 'password_change_required') {
        setVisible(false);
        setSetup(true);
      } else {
        setFailure(messageFor(error));
      }
      setBusy(false);
    }
    // No `setBusy(false)` on success: the tabs replace this screen, and
    // re-enabling a button on an unmounting form is a warning for nothing.
  };

  return (
    <KeyboardAvoidingView
      style={styles.root}
      behavior={Platform.OS === 'ios' ? 'padding' : 'height'}>
      <ScrollView
        contentContainerStyle={[
          styles.scroll,
          { paddingTop: insets.top + 12, paddingBottom: insets.bottom + 16 },
        ]}
        keyboardShouldPersistTaps="handled">
        {!typing && <View style={styles.brand}>
          <Wordmark size={22} tagline={false} />
          <View style={styles.art}><FleetIllustration /></View>
        </View>}

        <View style={styles.card}>
          <Text accessibilityRole="header" style={styles.heading}>{setup ? 'Create your password' : 'Welcome back'}</Text>
          <Text style={styles.sub}>{setup ? 'Choose a personal password with at least 8 characters.' : useContact ? 'Use your contact number or employee number.' : 'Sign in with your Cargo Rush account.'}</Text>
          {!setup && <View accessibilityRole="tablist" style={styles.methods}>
            {['Driver / Helper', 'Email'].map((label, index) => {
              const selected = useContact === (index === 0);
              return <Pressable key={label} accessibilityRole="tab" accessibilityState={{ selected }}
                disabled={busy} onPress={() => {
                  if (selected) return;
                  setUseContact(index === 0);
                  setSecret('');
                  setVisible(false);
                  setFailure(null);
                }} style={[styles.method, selected && styles.selected]}>
                <Text style={[styles.methodText, selected && styles.selectedText]}>{label}</Text>
              </Pressable>;
            })}
          </View>}

          {failure ? (
            <Text style={styles.failure} accessibilityLiveRegion="polite" accessibilityRole="alert">
              {failure}
            </Text>
          ) : null}

          {setup ? (
            <>
              <Text style={styles.label}>New password</Text>
              <TextInput value={nextPassword} onChangeText={setNextPassword} secureTextEntry
                autoCapitalize="none" autoCorrect={false} autoComplete="new-password" maxLength={72}
                accessibilityLabel="New password" style={styles.input} returnKeyType="next"
                onSubmitEditing={() => confirmInput.current?.focus()} />
              <Text style={styles.label}>Confirm new password</Text>
              <TextInput ref={confirmInput} value={confirmation} onChangeText={setConfirmation} secureTextEntry
                autoCapitalize="none" autoCorrect={false} autoComplete="new-password" maxLength={72}
                accessibilityLabel="Confirm new password" style={styles.input} returnKeyType="go" onSubmitEditing={submit} />
              <Pressable accessibilityRole="button" disabled={busy} onPress={cancelSetup} style={styles.toggleLink}>
                <Text style={styles.methodText}>Back to sign in</Text>
              </Pressable>
            </>
          ) : (
            <>
              {useContact ? (
                <>
                  <Text style={styles.label}>Contact or employee number</Text>
                  <TextInput
                    placeholder="Mobile number or EMP-0001"
                    placeholderTextColor={Brand.inkMuted}
                    value={contact}
                    onChangeText={setContact}
                    autoCapitalize="characters"
                    autoCorrect={false}
                    autoComplete="username"
                    returnKeyType="next" submitBehavior="submit" onSubmitEditing={() => password.current?.focus()}
                    maxLength={40}
                    accessibilityLabel="Contact or employee number"
                    style={styles.input}
                  />
                </>
              ) : (
                <>
                  <Text style={styles.label}>Email address</Text>
                  <View style={styles.frame}>
                    <FieldIcon name="user" color={Brand.inkMuted} />
                    <TextInput value={email} onChangeText={setEmail} autoCapitalize="none" autoCorrect={false}
                      keyboardType="email-address" textContentType="username" placeholder="Enter email address"
                      placeholderTextColor={Brand.inkMuted} accessibilityLabel="Email address" style={styles.inner}
                      returnKeyType="next" submitBehavior="submit" onSubmitEditing={() => password.current?.focus()} />
                  </View>
                </>
              )}
              <Text style={styles.label}>Password</Text>
              <View style={styles.frame}>
                <FieldIcon name="lock" color={Brand.inkMuted} />
                <TextInput ref={password} value={secret} onChangeText={setSecret} secureTextEntry={!visible}
                  textContentType="password" placeholder="Enter password" autoCapitalize="none" autoCorrect={false}
                  placeholderTextColor={Brand.inkMuted} accessibilityLabel="Password" returnKeyType="go"
                  onSubmitEditing={submit} style={styles.inner} />
                <Pressable accessibilityRole="button" accessibilityLabel={visible ? 'Hide password' : 'Show password'}
                  onPress={() => setVisible(value => !value)} style={styles.toggle}>
                  <FieldIcon name={visible ? 'hide' : 'show'} color={visible ? Brand.blue : Brand.inkMuted} />
                </Pressable>
              </View>
              {useContact && <Text style={styles.sub}>First sign-in or forgot your password? Ask HR for a temporary password.</Text>}
            </>
          )}

          <Pressable
            accessibilityRole="checkbox"
            accessibilityLabel="Remember me"
            accessibilityHint="Stay signed in on this phone after closing the app"
            accessibilityState={{ checked: remember }}
            onPress={() => setRemember((on) => !on)}
            hitSlop={Spacing.two}
            style={styles.remember}>
            <View style={[styles.box, remember && styles.boxOn]}>
              {remember ? <Icon name="check" size={13} color={Brand.surface} /> : null}
            </View>
            <View style={styles.rememberCopy}>
              <Text style={styles.rememberLabel}>Remember me</Text>
              <Text style={styles.rememberHint}>
                Turn off on shared phones.
              </Text>
            </View>
          </Pressable>

          <Pressable
            accessibilityRole="button"
            accessibilityLabel={setup ? 'Save password and sign in' : 'Sign in'}
            accessibilityState={{ disabled: !ready || busy }}
            disabled={!ready || busy}
            onPress={submit}
            style={({ pressed }) => [
              styles.submit,
              pressed && { backgroundColor: Brand.blueHover },
              (!ready || busy) && { opacity: 0.72 },
            ]}>
            {busy ? (
              <ActivityIndicator color={Brand.surface} />
            ) : (
              <Text style={styles.submitText}>{setup ? 'Save password and sign in' : 'Sign in'}</Text>
            )}
          </Pressable>
        </View>
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

/**
 * A rejected password and an unreachable server are different problems, and
 * telling a driver "wrong password" when they are simply out of signal sends
 * them down the wrong path entirely.
 *
 * The unreachable case names the address it tried. On a handset that address
 * is derived from whichever machine served the bundle, and seeing it is the
 * quickest way to spot that the API is bound to `127.0.0.1` and the phone was
 * never going to reach it.
 */
function messageFor(error: unknown): string {
  if (error instanceof ApiRequestError) {
    if (error.status === 422) {
      return (
        error.fieldErrors['email']?.[0] ??
        error.fieldErrors['contact']?.[0] ??
        error.fieldErrors['new_password']?.[0] ?? error.fieldErrors['password']?.[0] ??
        error.body.message ??
        'These credentials do not match our records.'
      );
    }

    if (error.status >= 500) {
      return 'The server hit an error handling that. Ask the office to check the log.';
    }

    return error.body.message || `The server refused that request (${error.status}).`;
  }

  return `Cannot reach ${apiBaseUrl}. Check your signal, and that the server is running.`;
}

const styles = StyleSheet.create({
  root: { flex: 1, backgroundColor: '#eef5fe' },
  scroll: { flexGrow: 1, justifyContent: 'center', alignItems: 'center', paddingHorizontal: 18 },
  brand: { alignItems: 'center', width: '100%', gap: 12, marginBottom: 12 },
  art: { width: '100%', maxWidth: 255, aspectRatio: 360 / 136 },
  card: { backgroundColor: Brand.surface, width: '100%', maxWidth: 440, borderRadius: 22, padding: 22,
    boxShadow: '0 8px 24px rgba(28,70,118,0.08)' },
  heading: { fontSize: 26, fontWeight: '700', color: Brand.ink, letterSpacing: -0.5 },
  sub: { marginTop: 6, fontSize: 14, color: Brand.inkMuted },
  methods: { flexDirection: 'row', marginTop: 16, padding: 3, borderRadius: 24, backgroundColor: '#eff3fa' },
  method: { minHeight: Hit.min, flex: 1, alignItems: 'center', justifyContent: 'center', borderRadius: 22 },
  selected: { backgroundColor: '#1769bb' },
  methodText: { color: Brand.blue, fontSize: 14, fontWeight: '600' },
  selectedText: { color: Brand.surface },
  frame: { flexDirection: 'row', alignItems: 'center', borderWidth: 1, borderRadius: 12, paddingLeft: 14,
    backgroundColor: '#f8fafd', borderColor: '#b8c8dc', marginTop: 7 },
  inner: { flex: 1, minHeight: 50, paddingHorizontal: 12, fontSize: 16, color: Brand.ink },
  toggleLink: { minHeight: Hit.min, justifyContent: 'center', alignItems: 'center' },
  toggle: { width: 48, minHeight: 48, alignItems: 'center', justifyContent: 'center' },

  failure: {
    marginTop: Spacing.three,
    padding: Spacing.two + 2,
    borderRadius: Radius.control,
    backgroundColor: Brand.redBg,
    color: Brand.red,
    fontSize: 13,
    fontWeight: '500',
  },

  label: { marginTop: 16, fontSize: 15, fontWeight: '600', color: Brand.ink },
  input: { marginTop: 7, minHeight: 52, borderWidth: 1, borderColor: '#b8c8dc', borderRadius: 12,
    paddingHorizontal: 14, fontSize: 16, color: Brand.ink, backgroundColor: '#f8fafd' },

  remember: {
    marginTop: Spacing.three,
    flexDirection: 'row',
    alignItems: 'flex-start',
    gap: Spacing.two + 2,
    minHeight: Hit.min,
    paddingVertical: Spacing.one,
  },
  box: {
    width: 20,
    height: 20,
    marginTop: 1,
    borderRadius: Radius.control - 3,
    borderWidth: 1.5,
    borderColor: Brand.line,
    backgroundColor: Brand.surface,
    alignItems: 'center',
    justifyContent: 'center',
  },
  boxOn: { backgroundColor: Brand.blue, borderColor: Brand.blue },
  rememberCopy: { flex: 1, minWidth: 0 },
  rememberLabel: { fontSize: 14, fontWeight: '600', color: Brand.ink },
  rememberHint: { marginTop: 2, fontSize: 12, color: Brand.inkMuted },

  submit: {
    marginTop: Spacing.three,
    minHeight: 52,
    borderRadius: 12,
    backgroundColor: '#105eb6',
    alignItems: 'center',
    justifyContent: 'center',
  },
  submitText: { color: Brand.surface, fontSize: 15, fontWeight: '600' },
});
