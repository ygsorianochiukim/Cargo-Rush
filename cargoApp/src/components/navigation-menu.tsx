import { useContext, useState } from 'react';
import { Modal, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { fmt } from '@/constants/format';
import { Brand, DashboardDark, DrawerColors, Hit, Radius, Spacing } from '@/constants/theme';
import { APP_VERSION } from '@/constants/version';
import { menuSections, type MobileTab, MobileTabs } from '@/layout/mobile-tabs';
import { isCompanyAccount } from '@/services/identity/mobile-access';
import { useSession } from '@/services/identity/session';
import { NavigationLink } from './navigation-link';
import { Icon, type IconName } from './ui/icon';

const menuItems: Record<string, { label?: string; icon?: IconName }> = {
  home: { label: 'Overview', icon: 'dashboard' },
  'driver-trips': { label: 'My trips', icon: 'route' },
  payslip: { label: 'Payslips', icon: 'billing' },
  'pay-history': { icon: 'clock' },
  'cash-advances': { icon: 'wallet' },
  loans: { icon: 'bank' },
  stores: { icon: 'storefront' },
  shareholders: { label: 'Shareholder dashboard' },
  account: { label: 'Account settings', icon: 'settings' },
};

function MenuRow({ tab, selected, onClose }: { tab: MobileTab; selected: boolean; onClose: () => void }) {
  const item = menuItems[tab.key];
  const icon = tab.key === 'stores' && tab.icon === 'camera' ? tab.icon : item?.icon ?? tab.icon;
  return (
    <NavigationLink name={tab.name} onPress={onClose} accessibilityRole="button"
      aria-current={selected ? 'page' : undefined} accessibilityState={{ selected }}
      style={[styles.row, selected && styles.active]}>
      <Icon name={icon} size={17} color={selected ? Brand.blue : DrawerColors.muted} />
      <Text style={[styles.label, selected && styles.activeLabel]}>{item?.label ?? tab.label}</Text>
      {!!tab.badge && <Text style={styles.badge}>{tab.badge}</Text>}
      {selected ? <View style={styles.indicator} /> : <Icon name="chevron-right" size={14} color={Brand.inkMuted} />}
    </NavigationLink>
  );
}

export function NavigationMenu({ route, color }: { route: string; color: string }) {
  const tabs = useContext(MobileTabs);
  const account = tabs.find(tab => tab.key === 'account');
  const { me, refreshIdentity } = useSession();
  const name = fmt.profileName(me?.name) || 'Account';
  const parts = name.split(/\s+/);
  const initials = (parts[0][0] + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
  const position = me?.primary_position?.trim() || (me?.can_view_helper_trips ? 'Helper' : me?.role_label);
  const details = [position, me?.company_name].filter(Boolean).join(' · ');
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
        {[0, 1, 2].map(index => <View key={index} style={[styles.line, { backgroundColor: color }]} />)}
      </Pressable>
      {open && <Modal transparent animationType="fade" visible onRequestClose={close} statusBarTranslucent>
        <View style={styles.overlay} accessibilityViewIsModal>
          <Pressable accessible={false} onPress={close} style={StyleSheet.absoluteFill} />
          <View style={[styles.drawer, { paddingBottom: insets.bottom }]}>
            <View style={[styles.header, { paddingTop: insets.top + Spacing.one }]}>
              <View style={styles.brandRow}>
                <Text style={styles.brand}>CARGORUSH</Text>
                <Pressable accessibilityRole="button" accessibilityLabel="Close navigation menu" onPress={close} style={styles.toggle}>
                  <Icon name="close" size={18} color={Brand.surface} />
                </Pressable>
              </View>
              <View style={styles.profile}>
                <View style={styles.avatar} accessible={false}>
                  <Text style={styles.initials}>{initials}</Text>
                </View>
                <View style={styles.heading}>
                  <Text accessibilityRole="header" numberOfLines={1} ellipsizeMode="tail" adjustsFontSizeToFit
                    minimumFontScale={0.8} style={styles.title}>{name}</Text>
                  {!!details && <Text numberOfLines={2} style={styles.details}>{details}</Text>}
                  {me?.is_active_employee && (
                    <View style={styles.status}>
                      <View style={styles.dot} />
                      <Text style={styles.statusLabel}>Active employee</Text>
                    </View>
                  )}
                </View>
              </View>
            </View>
            <ScrollView style={styles.scroll} contentContainerStyle={styles.list}>
              {menuSections(tabs).map((section, index) => (
                <View key={section.title} style={[styles.section, index > 0 && styles.divider]}>
                  <Text accessibilityRole="header" style={styles.sectionTitle}>{section.title}</Text>
                  {section.tabs.map(tab => (
                    <MenuRow key={tab.name} tab={tab} selected={route === tab.name} onClose={close} />
                  ))}
                </View>
              ))}
            </ScrollView>
            <View style={[styles.footer, styles.divider]}>
              {account && <MenuRow tab={account} selected={route === account.name} onClose={close} />}
              <Text style={styles.version}>
                Cargorush{isCompanyAccount(me) ? ' · Employee Portal' : ''} · v{APP_VERSION}
              </Text>
            </View>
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
    borderTopRightRadius: 20, borderBottomRightRadius: 20 },
  header: { backgroundColor: DrawerColors.navy, paddingBottom: Spacing.three },
  brandRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between',
    paddingLeft: Spacing.three, paddingRight: Spacing.one },
  brand: { color: Brand.surface, fontWeight: '800', fontSize: 14, letterSpacing: -0.3 },
  profile: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingHorizontal: Spacing.three, marginTop: Spacing.two },
  avatar: { width: 46, height: 46, borderRadius: Radius.full, alignItems: 'center', justifyContent: 'center',
    backgroundColor: 'rgba(160,211,255,0.22)' },
  initials: { color: Brand.surface, fontSize: 17, fontWeight: '700' },
  heading: { flex: 1, minWidth: 0, gap: Spacing.one },
  title: { color: Brand.surface, fontSize: 16, fontWeight: '700', letterSpacing: -0.2 },
  details: { color: Brand.tint, fontSize: 13, lineHeight: 17 },
  status: { flexDirection: 'row', alignItems: 'center', gap: 5 },
  dot: { width: 6, height: 6, borderRadius: Radius.full, backgroundColor: DashboardDark.success },
  statusLabel: { color: Brand.surface, fontSize: 12 },
  scroll: { flex: 1 },
  list: { paddingHorizontal: 12 },
  section: { paddingVertical: 12, gap: Spacing.one },
  divider: { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: Brand.line },
  sectionTitle: { color: DrawerColors.muted, fontSize: 12, fontWeight: '500', letterSpacing: 0.3,
    textTransform: 'uppercase', marginBottom: Spacing.one },
  row: { flexDirection: 'row', alignItems: 'center', paddingHorizontal: 12, paddingVertical: Spacing.two,
    minHeight: 48, gap: Spacing.two, borderRadius: Radius.card },
  active: { backgroundColor: DrawerColors.selected },
  indicator: { width: 4, height: 18, borderRadius: Radius.full, backgroundColor: Brand.blue },
  label: { flex: 1, color: DrawerColors.navy, fontSize: 15 },
  activeLabel: { color: Brand.blue, fontWeight: '600' },
  badge: { color: Brand.red, fontWeight: '700' },
  footer: { marginHorizontal: 12, paddingTop: Spacing.two },
  version: { textAlign: 'center', fontSize: 12, color: DrawerColors.muted, paddingTop: Spacing.two, paddingBottom: 12 },
});
