import { DashboardTheme, useDashboardAppearance } from '@/hooks/use-dashboard-theme';
import { TabList, TabSlot, TabTrigger, Tabs } from 'expo-router/ui';
import { usePathname } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import { useEffect, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { Icon, isIconName } from '@/components/ui/icon';
import { NavigationLink } from '@/components/navigation-link';
import { Brand, Hit, Radius, Spacing } from '@/constants/theme';
import { bottomLinks, MobileTabs, tabTone } from '@/layout/mobile-tabs';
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

const HOME_TAB: TabDef = { name: 'index', key: 'home', href: '/', label: 'Home', icon: 'home' };
const PAYSLIP_TAB: TabDef = { name: 'payslip', key: 'payslip', href: '/payslip', label: 'Payslip', icon: 'clipboard' };
const PAY_HISTORY_TAB: TabDef = { name: 'pay', key: 'pay-history', href: '/pay', label: 'Pay history', icon: 'clock' };
const LOANS_TAB: TabDef = { name: 'loans', key: 'loans', href: '/loans', label: 'Loans', icon: 'billing' };
const PAYROLL_TABS: TabDef[] = [LOANS_TAB, PAY_HISTORY_TAB];
const PAYROLL_SETUP_TABS: TabDef[] = [PAYSLIP_TAB, PAY_HISTORY_TAB];
const MORE_TAB: TabDef = { name: 'more', key: 'more', href: '/more', label: 'More', icon: 'profile' };
const ACCOUNT_TAB: TabDef = { ...MORE_TAB, key: 'account', label: 'Account' };
const EMART_TAB: TabDef = { name: 'emart', key: 'emart', href: '/emart', label: 'eMart', icon: 'shipments' };
const STORES_TAB: TabDef = { name: 'stores', key: 'stores', href: '/stores', label: 'Stores', icon: 'map-pin' };

const EMPLOYEE_TABS: TabDef[] = [HOME_TAB, LOANS_TAB, PAY_HISTORY_TAB, PAYSLIP_TAB, ACCOUNT_TAB];
const TRIPS_TAB: TabDef = { name: 'driver-trips', key: 'driver-trips', href: '/driver-trips', label: 'Trips', icon: 'route' };
const HOME_TABS: TabDef[] = [HOME_TAB, ...PAYROLL_SETUP_TABS, ACCOUNT_TAB];
const FLEET_TRIPS_TABS: TabDef[] = [
  HOME_TAB,
  TRIPS_TAB,
  ...PAYROLL_SETUP_TABS,
  MORE_TAB,
  { name: 'cargo', key: 'cargo', href: '/cargo', label: 'Cargo', icon: 'shipments', hidden: true },
];

const FLEET_DRIVER_TABS: TabDef[] = [
  HOME_TAB,
  PAYSLIP_TAB,
  TRIPS_TAB,
  ...PAYROLL_TABS,
  MORE_TAB,
  { name: 'cargo', key: 'cargo', href: '/cargo', label: 'Cargo', icon: 'shipments', hidden: true },
];

const CUSTOMER_TABS: TabDef[] = [
  HOME_TAB,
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
  const appearance = useDashboardAppearance(path === '/' || path === '/shareholders');
  const palette = appearance.palette;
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
            ? [...HOME_TABS, { ...LOANS_TAB, hidden: !payroll }]
            : me?.can_view_helper_trips
              ? [HOME_TAB, PAYSLIP_TAB, TRIPS_TAB, ...(payroll ? PAYROLL_TABS : [PAY_HISTORY_TAB]), ACCOUNT_TAB]
              : fleetDriver
                ? (payroll ? FLEET_DRIVER_TABS : FLEET_TRIPS_TABS)
                : (payroll ? EMPLOYEE_TABS : HOME_TABS);

  const [remoteItems, setRemoteItems] = useState<NavItem[]>([]);
  // The signed-in account determines routes. Navigation metadata can update labels, icons and badges.
  const available = [...local];
  if (isCompanyAccount(me)) {
    available.push({ name: 'cash-advances', key: 'cash-advances', href: '/cash-advances', label: 'Cash advance', icon: 'wallet' });
  }
  if (me?.portal_access?.coop === true) available.push(EMART_TAB);
  if (me?.portal_access?.shareholders === true) {
    available.push({ name: 'shareholders', key: 'shareholders', href: '/shareholders', label: 'Shareholders', icon: 'billing' });
  }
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
    <DashboardTheme.Provider value={appearance}>
    <MobileTabs.Provider value={visibleTabs}>
      <StatusBar style={appearance.dark ? 'light' : path === '/' || tabTone(path.slice(1), visibleTabs).darkText ? 'dark' : 'light'} />
      <Tabs key={me?.id} options={{ backBehavior: 'history' }} style={[styles.root, { backgroundColor: palette.tint, paddingBottom: insets.bottom }]}>
        <TabSlot style={styles.slot} />
        <View style={[styles.bottom, { backgroundColor: palette.surface, borderColor: palette.line }]} accessibilityRole="tablist" accessibilityLabel="Quick navigation">
          {bottomLinks(visibleTabs).map(tab => {
            const selected = path === (tab.name === 'index' ? '/' : '/' + tab.name);
            const color = selected ? palette.blue : palette.inkMuted;
            return (
              <NavigationLink key={tab.name} name={tab.name} accessibilityRole="tab" accessibilityLabel={tab.label}
                aria-selected={selected} accessibilityState={{ selected }} style={[styles.shortcut, selected && { backgroundColor: palette.tint }]}>
                <Icon name={tab.icon} color={color} size={22} />
                <Text numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.85}
                  style={[styles.caption, selected && styles.selectedCaption, { color }]}>{tab.label}</Text>
              </NavigationLink>
            );
          })}
        </View>
        <TabList style={styles.hidden}>
          {tabs.map(tab => <TabTrigger key={tab.name} name={tab.name} href={tab.href as never} />)}
        </TabList>
      </Tabs>
    </MobileTabs.Provider>
    </DashboardTheme.Provider>
  );
}

const styles = StyleSheet.create({
  hidden: { display: 'none' },
  root: { flex: 1, backgroundColor: Brand.tint },
  slot: { flex: 1, minHeight: 0 },
  bottom: {
    alignSelf: 'center',
    width: '96%',
    maxWidth: 560,
    flexDirection: 'row',
    gap: Spacing.one,
    marginVertical: Spacing.two,
    padding: Spacing.one,
    borderRadius: Radius.panel,
    overflow: 'hidden',
    borderWidth: StyleSheet.hairlineWidth,
    borderColor: Brand.line,
    backgroundColor: Brand.surface,
  },
  shortcut: {
    flex: 1,
    minWidth: 0,
    minHeight: Hit.row,
    paddingVertical: Spacing.two,
    alignItems: 'center',
    justifyContent: 'center',
    gap: Spacing.one,
    borderRadius: Radius.card,
  },
  caption: { fontSize: 12, lineHeight: 16, fontWeight: '500', color: Brand.inkMuted },
  selectedCaption: { fontWeight: '700', color: Brand.blue },
});
