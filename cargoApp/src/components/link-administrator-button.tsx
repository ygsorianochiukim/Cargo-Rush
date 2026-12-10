import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';

import { PrimaryButton } from '@/components/ui/primitives';
import { Brand, Spacing } from '@/constants/theme';
import { useSession } from '@/services/identity/session';

export function LinkAdministratorButton() {
  const { linkAdministrator } = useSession();
  const [pending, setPending] = useState(false);
  const [error, setError] = useState('');

  async function link() {
    setPending(true);
    setError('');
    try {
      await linkAdministrator();
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'Could not link your administrator login. Try again.');
    } finally {
      setPending(false);
    }
  }

  return (
    <View style={styles.actions}>
      <PrimaryButton label={pending ? 'Linking…' : 'Link my administrator login'} disabled={pending} onPress={link} />
      {error ? <Text accessibilityRole="alert" style={styles.error}>{error}</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  actions: { gap: Spacing.two },
  error: { color: Brand.red, fontSize: 14, lineHeight: 20 },
});
