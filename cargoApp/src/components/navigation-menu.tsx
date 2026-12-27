import { useContext, useState } from 'react';
import { Modal, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { NavigationLink } from './navigation-link';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { Brand, Hit, Radius, Spacing } from '@/constants/theme';
import { Wordmark } from './ui/wordmark';
import { menuSections, MobileTabs } from '@/layout/mobile-tabs';
import { useSession } from '@/services/identity/session';
import { Icon } from './ui/icon';

export function NavigationMenu({ route, color }: { route: string; color: string }) {
  const tabs = useContext(MobileTabs);
  const { me, refreshIdentity } = useSession();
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
        {[20, 14, 20].map((width, index) => <View key={index} style={[styles.line, { width, backgroundColor: color }]} />)}
      </Pressable>
      {open && <Modal transparent animationType="fade" visible onRequestClose={close} statusBarTranslucent>
        <View style={styles.overlay} accessibilityViewIsModal>
          <Pressable accessible={false} onPress={close} style={StyleSheet.absoluteFill} />
          <View style={[styles.drawer, { paddingBottom: insets.bottom }]}>
            <View style={[styles.header, { paddingTop: insets.top + Spacing.three }]}>
              <View style={styles.mark}><Wordmark variant="mark" size={17} /></View>
              <View style={styles.heading}>
                <Text accessibilityRole="header" style={styles.title}>Menu</Text>
                {!!me?.company_name && <Text numberOfLines={1} style={styles.company}>{me.company_name}</Text>}
              </View>
              <Pressable accessibilityRole="button" accessibilityLabel="Close navigation menu" onPress={close} style={styles.toggle}>
                <Icon name="close" color={Brand.surface} />
              </Pressable>
            </View>
            <ScrollView contentContainerStyle={styles.list}>
              {menuSections(tabs).map(section => (
                <View key={section.title} style={styles.section}>
                  <View style={styles.sectionHeading}>
                    <Text accessibilityRole="header" style={styles.sectionTitle}>{section.title}</Text>
                    <View style={styles.rule} />
                  </View>
                  <View style={styles.card}>
                    {section.tabs.map(tab => (
                      <NavigationLink key={tab.name} name={tab.name} onPress={close} accessibilityRole="button"
                        aria-current={route === tab.name ? 'page' : undefined}
                        accessibilityState={{ selected: route === tab.name }}
                        style={[styles.row, route === tab.name && styles.active]}>
                        <View style={[styles.iconTile, route === tab.name && styles.activeIcon]}>
                          <Icon name={tab.icon} size={20} color={route === tab.name ? Brand.blueHover : Brand.blue} />
                        </View>
                        <Text style={[styles.label, route === tab.name && styles.activeLabel]}>{tab.key === 'shareholders' ? 'Shareholder dashboard' : tab.label}</Text>
                        {!!tab.badge && <Text style={styles.badge}>{tab.badge}</Text>}
                        {route === tab.name && <Icon name="check" size={18} color={Brand.surface} />}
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
  overlay: { flex: 1, backgroundColor: 'rgba(16,33,54,0.52)' },
  drawer: { width: '86%', maxWidth: 360, flex: 1, overflow: 'hidden', backgroundColor: Brand.surface,
    borderTopRightRadius: 24, borderBottomRightRadius: 24 },
  header: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: Brand.blueHover,
    paddingHorizontal: Spacing.three, paddingBottom: 20, borderBottomWidth: 3, borderColor: Brand.blue },
  mark: { width: 46, height: 46, borderRadius: 14, alignItems: 'center', justifyContent: 'center', backgroundColor: Brand.surface },
  heading: { flex: 1, minWidth: 0 },
  company: { color: Brand.tint, fontSize: 12, marginTop: 2 },
  title: { color: Brand.surface, fontSize: 26, fontWeight: '800', letterSpacing: -0.8 },
  list: { padding: Spacing.three, paddingBottom: Spacing.four, gap: 20 },
  section: { gap: Spacing.two },
  sectionHeading: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  rule: { flex: 1, height: StyleSheet.hairlineWidth, backgroundColor: Brand.line },
  sectionTitle: { color: Brand.inkMuted, fontSize: 12, fontWeight: '700', letterSpacing: 0.8, textTransform: 'uppercase' },
  card: { gap: 2 },
  iconTile: { width: 32, height: 32, alignItems: 'center', justifyContent: 'center', borderRadius: Radius.control },
  row: { flexDirection: 'row', alignItems: 'center', paddingHorizontal: 12, paddingVertical: 5, minHeight: 46, gap: 12, borderRadius: Radius.card },
  active: { backgroundColor: Brand.blue },
  activeIcon: { backgroundColor: Brand.surface },
  activeLabel: { color: Brand.surface, fontWeight: '700' },
  label: { flex: 1, color: Brand.ink, fontSize: 16, fontWeight: '600' },
  badge: { color: Brand.red, fontWeight: '700' },
});
