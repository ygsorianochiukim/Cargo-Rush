import { useContext, useState } from 'react';
import { Modal, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { NavigationLink } from './navigation-link';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { Brand, Hit, Radius, Spacing } from '@/constants/theme';
import { menuSections, MobileTabs } from '@/layout/mobile-tabs';
import { useSession } from '@/services/identity/session';
import { Icon } from './ui/icon';

export function NavigationMenu({ route, color }: { route: string; color: string }) {
  const tabs = useContext(MobileTabs);
  const { refreshIdentity } = useSession();
  const [open, setOpen] = useState(false);
  const insets = useSafeAreaInsets();
  const close = () => setOpen(false);

  return (
    <>
      <Pressable accessibilityRole="button" accessibilityLabel="Open navigation menu"
        accessibilityState={{ expanded: open }} onPress={() => {
          setOpen(true);
          void refreshIdentity();
        }} style={styles.toggle}>
        {[0, 1, 2].map(line => <View key={line} style={[styles.line, { backgroundColor: color }]} />)}
      </Pressable>
      {open && <Modal transparent animationType="fade" visible onRequestClose={close} statusBarTranslucent>
        <View style={styles.overlay} accessibilityViewIsModal>
          <Pressable accessible={false} onPress={close} style={StyleSheet.absoluteFill} />
          <View style={[styles.drawer, { paddingTop: insets.top + Spacing.two, paddingBottom: insets.bottom }]}>
            <View style={styles.header}>
              <Text accessibilityRole="header" style={styles.title}>Menu</Text>
              <Pressable accessibilityRole="button" accessibilityLabel="Close navigation menu" onPress={close} style={styles.toggle}>
                <Icon name="close" />
              </Pressable>
            </View>
            <ScrollView contentContainerStyle={styles.list}>
              {menuSections(tabs).map(section => (
                <View key={section.title} style={styles.section}>
                  <Text accessibilityRole="header" style={styles.sectionTitle}>{section.title}</Text>
                  <View style={styles.card}>
                    {section.tabs.map(tab => (
                      <NavigationLink key={tab.name} name={tab.name} onPress={close} accessibilityRole="button"
                        aria-current={route === tab.name ? 'page' : undefined}
                        accessibilityState={{ selected: route === tab.name }}
                        style={[styles.row, route === tab.name && styles.active]}>
                        <View style={[styles.iconTile, route === tab.name && styles.activeIcon]}>
                          <Icon name={tab.icon} size={18} color={route === tab.name ? Brand.surface : Brand.blue} />
                        </View>
                        <Text style={[styles.label, route === tab.name && styles.activeLabel]}>{tab.key === 'shareholders' ? 'Shareholder dashboard' : tab.label}</Text>
                        {!!tab.badge && <Text style={styles.badge}>{tab.badge}</Text>}
                        <Icon name={route === tab.name ? 'check' : 'chevron-right'} size={16} color={route === tab.name ? Brand.blue : Brand.inkMuted} />
                      </NavigationLink>
                    ))}
                  </View>
                </View>
              ))}
            </ScrollView>
          </View>
        </View>
      </Modal>}
    </>
  );
}

const styles = StyleSheet.create({
  toggle: { minHeight: Hit.min, minWidth: Hit.min, alignItems: 'center', justifyContent: 'center', gap: 4 },
  line: { height: 2, width: 22, borderRadius: 1 },
  overlay: { flex: 1, backgroundColor: 'rgba(0,0,0,0.4)' },
  drawer: { flex: 1, width: '86%', maxWidth: 360, backgroundColor: '#f8f8fc' },
  header: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingHorizontal: Spacing.three,
    borderBottomWidth: StyleSheet.hairlineWidth, borderColor: Brand.line, paddingBottom: Spacing.two },
  title: { color: Brand.ink, fontSize: 22, fontWeight: '700' },
  list: { padding: Spacing.three, paddingBottom: Spacing.four, gap: Spacing.three },
  section: { gap: Spacing.two },
  sectionTitle: { color: Brand.inkMuted, fontSize: 12, fontWeight: '700', letterSpacing: 0.8, textTransform: 'uppercase' },
  card: { backgroundColor: Brand.surface, borderColor: Brand.line, borderWidth: StyleSheet.hairlineWidth, borderRadius: Radius.card, padding: 3 },
  iconTile: { width: 32, height: 32, backgroundColor: Brand.tint, borderRadius: Radius.control, alignItems: 'center', justifyContent: 'center' },
  row: { flexDirection: 'row', alignItems: 'center', paddingHorizontal: Spacing.three, minHeight: Hit.row, gap: Spacing.three, borderRadius: Radius.card },
  active: { backgroundColor: Brand.tint },
  activeIcon: { backgroundColor: Brand.blue },
  activeLabel: { color: Brand.blue, fontWeight: '700' },
  label: { flex: 1, color: Brand.ink, fontSize: 16, fontWeight: '600' },
  badge: { color: Brand.red, fontWeight: '700' },
});
