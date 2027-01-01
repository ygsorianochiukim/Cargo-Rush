import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import { Brand, Hit, Radius, Spacing } from '@/constants/theme';
import { DashboardPage } from '@/pages/dashboard/dashboard.page';
import { AssignedTripsPage } from '@/pages/dashboard/assigned-trips.page';
import { TripCutoffsPage } from '@/pages/driver-pay/driver-pay.page';
import { hasFleetTrips } from '@/services/identity/mobile-access';
import { useSession } from '@/services/identity/session';

const TRIP_VIEWS = ['Assigned', 'Completed', 'By cutoff'] as const;

export default function DriverTrips() {
  const { me } = useSession();
  const [active, setView] = useState<(typeof TRIP_VIEWS)[number]>('Assigned');
  const helper = !!me?.can_view_helper_trips;
  if (!helper && !hasFleetTrips(me)) return null;

  const navigation = (
    <View style={styles.tabs}>
      {TRIP_VIEWS.map((label) => (
        <Pressable
          key={label}
          accessibilityRole="tab"
          accessibilityState={{ selected: label === active }}
          onPress={() => setView(label)}
          style={({ pressed }) => [styles.tab, label === active && styles.active, pressed && styles.pressed]}>
          <Text numberOfLines={1} adjustsFontSizeToFit style={[styles.label, label === active && styles.activeLabel]}>{label}</Text>
        </Pressable>
      ))}
    </View>
  );

  if (active === 'By cutoff') return <TripCutoffsPage key={me?.id} navigation={navigation} />;
  if (active === 'Assigned' && !helper) return <DashboardPage tripsView tripNavigation={navigation} />;
  return <AssignedTripsPage helper={helper} view={active} navigation={navigation} />;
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
