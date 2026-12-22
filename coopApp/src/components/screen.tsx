import type { ReactNode } from 'react';
import { Pressable, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Brand, MaxContentWidth, Spacing } from '@/constants/theme';
import { useSession } from '@/services/identity/session';
import { Wordmark } from './ui/wordmark';

type Props = {
  title: string;
  subtitle?: string;
  onRefresh?: () => void;
  children: ReactNode;
};

export function Screen({ title, subtitle, onRefresh, children }: Props) {
  const { me, signOut } = useSession();
  return (
    <SafeAreaView style={styles.root}>
      <View style={styles.header}>
        <Wordmark variant="mark" size={20} />
        <View style={styles.identity}>
          <Text accessibilityRole="header" style={styles.title}>Coop · {title}</Text>
          <Text numberOfLines={1} style={styles.subtitle}>{me?.name || subtitle}</Text>
        </View>
        <Pressable accessibilityRole="button" hitSlop={10} onPress={signOut}>
          <Text style={styles.action}>Sign out</Text>
        </Pressable>
      </View>
      <ScrollView
        keyboardShouldPersistTaps="handled"
        contentContainerStyle={styles.content}
        refreshControl={onRefresh ? <RefreshControl refreshing={false} onRefresh={onRefresh} /> : undefined}>
        {children}
      </ScrollView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  root: { flex: 1, backgroundColor: Brand.tint },
  header: { flexDirection: 'row', alignItems: 'center', gap: Spacing.three, padding: Spacing.three, backgroundColor: '#fff' },
  identity: { flex: 1 },
  title: { fontSize: 19, fontWeight: '700', color: Brand.ink },
  subtitle: { fontSize: 13, color: Brand.inkMuted },
  action: { fontWeight: '600', color: Brand.blue, paddingVertical: 12 },
  content: { width: '100%', maxWidth: MaxContentWidth, alignSelf: 'center', padding: Spacing.three, gap: Spacing.three },
});
