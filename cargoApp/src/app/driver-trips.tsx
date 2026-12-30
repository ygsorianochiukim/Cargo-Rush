import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import { Icon } from '@/components/ui/icon';
import { Brand, Hit, Radius, Spacing } from '@/constants/theme';
import { DashboardPage } from '@/pages/dashboard/dashboard.page';
import { AssignedTripsPage } from '@/pages/dashboard/assigned-trips.page';
import { CompletedTripsPage } from '@/pages/driver-pay/driver-pay.page';
import { hasFleetTrips, usesEmployeePayroll } from '@/services/identity/mobile-access';
import { useSession } from '@/services/identity/session';

const TRIP_VIEWS = ['Assigned', 'Completed'] as const;

export default function DriverTrips() {
  const { me } = useSession();
  const [view, setView] = useState<(typeof TRIP_VIEWS)[number]>('Assigned');
  if (me?.can_view_helper_trips) return <AssignedTripsPage helper />;
  if (!hasFleetTrips(me)) return null;
  if (!usesEmployeePayroll(me)) return <DashboardPage tripsView />;

  const navigation = (
    <View style={styles.tabs}>
      {TRIP_VIEWS.map((label) => (
        <Pressable
          key={label}
          accessibilityRole="tab"
          accessibilityState={{ selected: label === view }}
          onPress={() => setView(label)}
          style={({ pressed }) => [styles.tab, label === view && styles.active, pressed && styles.pressed]}>
          <Icon name={label === 'Assigned' ? 'calendar' : 'check'} size={17}
            color={label === view ? Brand.surface : Brand.blue} />
          <Text style={[styles.label, label === view && styles.activeLabel]}>{label}</Text>
        </Pressable>
      ))}
    </View>
  );

  return view === 'Assigned'
    ? <DashboardPage tripsView tripNavigation={navigation} />
    : <CompletedTripsPage navigation={navigation} />;
}

const styles = StyleSheet.create({
  tabs: { flexDirection: 'row', gap: Spacing.one, padding: Spacing.one, backgroundColor: Brand.surface, borderRadius: Radius.card },
  tab: {
    flex: 1, minHeight: Hit.min + Spacing.one, flexDirection: 'row', gap: Spacing.two,
    alignItems: 'center', justifyContent: 'center', borderRadius: Radius.control, paddingHorizontal: Spacing.one,
  },
  active: { backgroundColor: Brand.blue },
  pressed: { opacity: 0.8 },
  label: { color: Brand.inkMuted, fontSize: 14, fontWeight: '700' },
  activeLabel: { color: Brand.surface },
});
