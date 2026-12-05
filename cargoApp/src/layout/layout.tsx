import { TabList, TabSlot, TabTrigger, TabTriggerSlotProps, Tabs } from 'expo-router/ui';
import { Ref, useEffect, useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { Icon } from '@/components/ui/icon';
import { Brand, Hit, Radius, TabBarHeight } from '@/constants/theme';
import { NavItem } from '@/models/identity/identity.model';
import { trackingService } from '@/services/gps/tracking.service';
import { identityService } from '@/services/identity/identity.service';
import { hasFleetTrips } from '@/services/identity/mobile-access';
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
const PAYROLL_TABS: TabDef[] = [
  { name: 'loans', key: 'loans', href: '/loans', label: 'Loans', icon: 'billing' },
  { name: 'pay', key: 'pay-history', href: '/pay', label: 'Pay history', icon: 'clock' },
];
const MORE_TAB: TabDef = { name: 'more', key: 'more', href: '/more', label: 'More', icon: 'profile' };
const EMART_TAB: TabDef = { name: 'emart', key: 'emart', href: '/emart', label: 'eMart', icon: 'shipments' };

const EMPLOYEE_TABS: TabDef[] = [PAYSLIP_TAB, ...PAYROLL_TABS, { ...MORE_TAB, hidden: true }];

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
  const insets = useSafeAreaInsets();
  const { me } = useSession();

  const fleetDriver = hasFleetTrips(me);
  const local =
    me?.role === 'customer'
      ? CUSTOMER_TABS
      : me?.role === 'trucker'
        ? TRUCKER_TABS
        : me?.role === 'trucker_driver'
          ? CREW_TABS
          : fleetDriver
            ? FLEET_DRIVER_TABS
            : EMPLOYEE_TABS;

  const [remoteItems, setRemoteItems] = useState<NavItem[]>([]);
  // The signed-in account determines routes. Navigation metadata can update labels, icons and badges.
  const available = me?.can_access_emart ? [...local, { ...EMART_TAB, hidden: fleetDriver }] : local;
  const tabs = available.map((tab) => {
    const remote = remoteItems.find((item) => item.key === tab.key);
    return remote ? { ...tab, label: remote.label, icon: remote.icon, badge: remote.badge } : tab;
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

  return (
    <Tabs key={tabs.map((tab) => tab.name).join(',')} style={styles.root}>
      <TabSlot style={styles.slot} />
      <TabList asChild>
        {/* Slot children must receive a single flattened style object, not an array. */}
        <View
          style={StyleSheet.flatten([
            styles.bar,
            { height: TabBarHeight + insets.bottom, paddingBottom: insets.bottom },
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
      style={({ pressed }) => StyleSheet.flatten([styles.tab, pressed && styles.pressed])}>
      <View style={[styles.iconWrap, isFocused && styles.iconWrapActive]}>
        <Icon name={icon} size={22} color={color} />
        {badge ? (
          <View style={styles.badge}>
            <Text style={styles.badgeText}>{badge > 9 ? '9+' : badge}</Text>
          </View>
        ) : null}
      </View>
      <Text style={[styles.label, { color }, isFocused && styles.labelActive]} numberOfLines={1}>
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
    flexDirection: 'row',
    alignItems: 'flex-start',
    backgroundColor: Brand.surface,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: Brand.line,
    paddingTop: 6,
  },
  tab: {
    flex: 1,
    minWidth: 0,
    alignItems: 'center',
    justifyContent: 'flex-start',
    gap: 2,
    minHeight: Hit.min,
  },
  pressed: { opacity: 0.6 },
  iconWrap: {
    minWidth: 44,
    height: 26,
    alignItems: 'center',
    justifyContent: 'center',
    borderRadius: Radius.full,
  },
  iconWrapActive: { backgroundColor: Brand.tint },
  label: { fontSize: 11, fontWeight: '500' },
  labelActive: { fontWeight: '700' },
  badge: {
    position: 'absolute',
    top: -2,
    right: 6,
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
