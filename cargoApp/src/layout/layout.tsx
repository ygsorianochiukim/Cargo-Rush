import { TabList, TabSlot, TabTrigger, TabTriggerSlotProps, Tabs } from 'expo-router/ui';
import { usePathname } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import { Ref, useEffect, useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { Icon, isIconName } from '@/components/ui/icon';
import { MobileTabs, tabTone } from '@/layout/mobile-tabs';
import { Brand, Hit, Radius, Spacing, TabBarHeight } from '@/constants/theme';
import { NavItem } from '@/models/identity/identity.model';
import { trackingService } from '@/services/gps/tracking.service';
import { identityService } from '@/services/identity/identity.service';
import { hasFleetTrips, isCompanyAccount, usesEmployeePayroll } from '@/services/identity/mobile-access';
import { useSession } from '@/services/identity/session';

type TabDef = {
  /** The route file name expo-router binds to. */
  name: string;
  /** The `key` the API returns for this module. */
  key: string;
  href: string;
  label: string;
  icon: string;
  badge?: number | null;
  hidden?: boolean;
};

const PAYSLIP_TAB: TabDef = { name: 'index', key: 'payslip', href: '/', label: 'Payslip', icon: 'clipboard' };
const PAY_HISTORY_TAB: TabDef = { name: 'pay', key: 'pay-history', href: '/pay', label: 'Pay history', icon: 'clock' };
const LOANS_TAB: TabDef = { name: 'loans', key: 'loans', href: '/loans', label: 'Loans', icon: 'billing' };
const PAYROLL_TABS: TabDef[] = [LOANS_TAB, PAY_HISTORY_TAB];
const PAYROLL_SETUP_TABS: TabDef[] = [
  { ...PAYSLIP_TAB, name: 'payslip', href: '/payslip' },
  PAY_HISTORY_TAB,
];
const MORE_TAB: TabDef = { name: 'more', key: 'more', href: '/more', label: 'More', icon: 'profile' };
const EMART_TAB: TabDef = { name: 'emart', key: 'emart', href: '/emart', label: 'eMart', icon: 'shipments' };
const STORES_TAB: TabDef = { name: 'stores', key: 'stores', href: '/stores', label: 'Stores', icon: 'map-pin' };

const EMPLOYEE_TABS: TabDef[] = [PAYSLIP_TAB, ...PAYROLL_TABS, { ...MORE_TAB, hidden: true }];
const ACCOUNT_TABS: TabDef[] = [
  { name: 'index', key: 'account', href: '/', label: 'Account', icon: 'profile' },
  ...PAYROLL_SETUP_TABS,
];
const FLEET_TRIPS_TABS: TabDef[] = [
  { name: 'index', key: 'driver-trips', href: '/', label: 'Trips', icon: 'route' },
  ...PAYROLL_SETUP_TABS,
  MORE_TAB,
  { name: 'cargo', key: 'cargo', href: '/cargo', label: 'Cargo', icon: 'shipments', hidden: true },
];

const FLEET_DRIVER_TABS: TabDef[] = [
  PAYSLIP_TAB,
  { name: 'driver-trips', key: 'driver-trips', href: '/driver-trips', label: 'Trips', icon: 'route' },
  ...PAYROLL_TABS,
  MORE_TAB,
  { name: 'cargo', key: 'cargo', href: '/cargo', label: 'Cargo', icon: 'shipments', hidden: true },
];

const CUSTOMER_TABS: TabDef[] = [
  { name: 'index', key: 'home', href: '/', label: 'Home', icon: 'dashboard' },
  { name: 'request', key: 'request', href: '/request', label: 'Request', icon: 'plus' },
  { name: 'orders', key: 'requests', href: '/orders', label: 'Deliveries', icon: 'shipments' },
  { name: 'invoices', key: 'invoices', href: '/invoices', label: 'Invoices', icon: 'billing' },
  { name: 'more', key: 'more', href: '/more', label: 'More', icon: 'profile' },
];

/**
 * The partner trucker's five.
 *
 * Jobs first after the dashboard, because it is what they opened the app for,
 * and it is the one tab here that carries a badge — work sitting on the board
 * is work somebody else will take. Tracking is shared with the driver's set:
 * reporting position on a run is the same act whoever is in the cab.
 */
const TRUCKER_TABS: TabDef[] = [
  { name: 'index', key: 'dashboard', href: '/', label: 'Dashboard', icon: 'dashboard' },
  { name: 'jobs', key: 'jobs', href: '/jobs', label: 'Jobs', icon: 'shipments' },
  { name: 'my-trips', key: 'my-trips', href: '/my-trips', label: 'My Trips', icon: 'route' },
  { name: 'wallet', key: 'wallet', href: '/wallet', label: 'Wallet', icon: 'wallet' },
  { name: 'more', key: 'more', href: '/more', label: 'More', icon: 'profile' },
];

/**
 * A trucker's driver: the working screens a Cargo Rush driver has.
 *
 * Their runs (with Start and Mark delivered), the map, and the pre-trip
 * checklist — the same Tracking and Inspect screens, reading `crew/*` rather
 * than the fleet's driver endpoints. Not the board, the wallet or the trucks:
 * those are the owner's. The home tab *is* their trip list; see
 * `app/index.tsx`.
 */
const CREW_TABS: TabDef[] = [
  { name: 'index', key: 'crew-trips', href: '/', label: 'My Trips', icon: 'route' },
  { name: 'tracking', key: 'tracking', href: '/tracking', label: 'Tracking', icon: 'map-pin' },
  { name: 'inspect', key: 'inspect', href: '/inspect', label: 'Inspect', icon: 'clipboard' },
  { name: 'more', key: 'more', href: '/more', label: 'More', icon: 'profile' },
];

export function AppLayout() {
  const path = usePathname();
  const insets = useSafeAreaInsets();
  const { me } = useSession();

  const fleetDriver = hasFleetTrips(me);
  const payroll = usesEmployeePayroll(me);
  const local =
    me?.role === 'customer'
      ? CUSTOMER_TABS
      : me?.role === 'trucker'
        ? TRUCKER_TABS
        : me?.role === 'trucker_driver'
          ? CREW_TABS
          : me?.role === 'administrator'
            ? [...ACCOUNT_TABS, { ...LOANS_TAB, hidden: !payroll }]
            : fleetDriver
              ? (payroll ? FLEET_DRIVER_TABS : FLEET_TRIPS_TABS)
              : (payroll ? EMPLOYEE_TABS : ACCOUNT_TABS);

  const [remoteItems, setRemoteItems] = useState<NavItem[]>([]);
  // The signed-in account determines routes. Navigation metadata can update labels, icons and badges.
  const available = isCompanyAccount(me) ? [...local, EMART_TAB] : [...local];
  if (me?.can_manage_delivery_stores) available.push({ ...STORES_TAB, hidden: fleetDriver });
  else if (me?.can_capture_delivery_branches) available.push({ ...STORES_TAB, label: 'Branch capture', icon: 'camera' });
  const tabs = available.map((tab) => {
    const remote = remoteItems.find((item) => item.key === tab.key);
    return remote ? {
      ...tab,
      label: remote.label,
      icon: isIconName(remote.icon) ? remote.icon : tab.icon,
      badge: remote.badge,
    } : tab;
  });

  useEffect(() => {
    if (me?.role !== 'driver') return;

    trackingService.isTracking()
      .then((active) => active ? trackingService.stop() : undefined)
      .catch(() => undefined);
  }, [me?.role]);

  useEffect(() => {
    let active = true;
    identityService
      .navigation()
      .then((items) => {
        if (active) setRemoteItems(items);
      })
      // A tab bar that fails to render is worse than one with stale labels.
      .catch(() => undefined);
    return () => { active = false; };
  }, [me?.id]);

  const visibleTabs = tabs.filter(tab => !tab.hidden);
  return (
    <MobileTabs.Provider value={visibleTabs}>
      <StatusBar style={path === '/' || tabTone(path.slice(1), visibleTabs).darkText ? 'dark' : 'light'} />
      <Tabs key={tabs.map((tab) => tab.name).join(',')} style={styles.root}>
        <TabSlot style={styles.slot} />
        <TabList asChild>
          {/* Slot children must receive a single flattened style object, not an array. */}
          <View
            style={StyleSheet.flatten([
              styles.bar,
              { minHeight: TabBarHeight + insets.bottom, paddingBottom: Spacing.two + insets.bottom },
            ])}>
            {tabs.map((tab) => (
              <TabTrigger key={tab.name} name={tab.name} href={tab.href as never} asChild>
                {tab.hidden ? <View style={styles.hidden} /> : (
                  <TabButton label={tab.label} icon={tab.icon} badge={tab.badge ?? undefined} />
                )}
              </TabTrigger>
            ))}
          </View>
        </TabList>
      </Tabs>
    </MobileTabs.Provider>
  );
}

type TabButtonProps = TabTriggerSlotProps & {
  label: string;
  icon: string;
  badge?: number;
  ref?: Ref<View>;
};

function TabButton({ label, icon, badge, isFocused, ...props }: TabButtonProps) {
  const color = isFocused ? Brand.blue : Brand.inkMuted;

  return (
    <Pressable
      {...props}
      accessibilityRole="tab"
      accessibilityState={{ selected: !!isFocused }}
      accessibilityLabel={badge ? `${label}, ${badge} pending` : label}
      style={({ pressed }) => StyleSheet.flatten([
        styles.tab,
        isFocused && styles.tabActive,
        pressed && styles.pressed,
      ])}>
      <View style={styles.iconWrap}>
        <Icon name={icon} size={22} color={color} />
        {badge ? (
          <View style={styles.badge}>
            <Text style={styles.badgeText}>{badge > 9 ? '9+' : badge}</Text>
          </View>
        ) : null}
      </View>
      <Text style={[styles.label, { color }, isFocused && styles.labelActive]} numberOfLines={2}>
        {label}
      </Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  hidden: { display: 'none' },
  root: { flex: 1 },
  slot: { flex: 1, minHeight: 0 },
  bar: {
    flexShrink: 0,
    flexDirection: 'row',
    alignItems: 'stretch',
    gap: Spacing.one,
    backgroundColor: Brand.surface,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: Brand.line,
    paddingTop: Spacing.two,
    paddingHorizontal: Spacing.two,
  },
  tab: {
    flex: 1,
    minWidth: 0,
    alignItems: 'center',
    justifyContent: 'center',
    gap: Spacing.half,
    minHeight: Hit.row,
    paddingHorizontal: Spacing.half,
    paddingVertical: Spacing.one,
    borderRadius: Radius.card,
  },
  tabActive: { backgroundColor: '#e5effa' },
  pressed: { opacity: 0.7 },
  iconWrap: {
    width: 28,
    height: 22,
    alignItems: 'center',
    justifyContent: 'center',
  },
  label: { fontSize: 11, fontWeight: '500', textAlign: 'center' },
  labelActive: { fontWeight: '700' },
  badge: {
    position: 'absolute',
    top: -2,
    right: -4,
    minWidth: 15,
    height: 15,
    paddingHorizontal: 3,
    borderRadius: Radius.full,
    backgroundColor: Brand.red,
    alignItems: 'center',
    justifyContent: 'center',
    borderWidth: 1.5,
    borderColor: Brand.surface,
  },
  badgeText: { color: Brand.surface, fontSize: 9, fontWeight: '700' },
});
