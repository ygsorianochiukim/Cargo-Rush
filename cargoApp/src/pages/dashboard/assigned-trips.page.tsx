import { DashboardTheme, dashboardStyles } from '@/hooks/use-dashboard-theme';
import { TripSummary } from '@/components/dashboard-summary';
import { useFocusEffect } from 'expo-router';
import { useContext, useCallback, useState } from 'react';
import { AppState, Pressable, StyleSheet, Text, View } from 'react-native';

import { Screen } from '@/components/screen';
import { Icon } from '@/components/ui/icon';
import { Card, EmptyState, ErrorState, SkeletonRows, StatusPill } from '@/components/ui/primitives';
import { fmt } from '@/constants/format';
import { Spacing } from '@/constants/theme';
import { useApi } from '@/hooks/use-api';
import { useRefreshOnFocus } from '@/hooks/use-refresh-on-focus';
import type { AssignedTrip } from '@/models/trip/trip.model';
import { tripService } from '@/services/trip/trip.service';

export function AssignedTripsPage({ helper }: { helper: boolean }) {
  const { data, loading, error, reload } = useApi(
    helper ? tripService.helperAssignments : tripService.driverAssignments, [helper],
  );
  useRefreshOnFocus(reload);
  useFocusEffect(useCallback(() => {
    const subscription = AppState.addEventListener('change', state => {
      if (state === 'active') reload();
    });
    const timer = setInterval(() => {
      if (AppState.currentState === 'active') reload();
    }, 60_000);
    return () => {
      subscription.remove();
      clearInterval(timer);
    };
  }, [reload]));

  return (
    <Screen title="Assigned trips" onRefresh={reload}>
      {error ? (
        <ErrorState message={error.message} onRetry={reload} />
      ) : loading && !data ? (
        <SkeletonRows count={2} />
      ) : data?.length ? (
        <>
          <TripSummary trips={data} />
          {data.map(trip => <Assignment key={trip.id} trip={trip} />)}
        </>
      ) : (
        <EmptyState icon="route" title="No assigned trips" body="Your next dispatch will appear here. Pull down to refresh." />
      )}
    </Screen>
  );
}

function Assignment({ trip }: { trip: AssignedTrip }) {
  const styles = useStyles();
  const { palette } = useContext(DashboardTheme);
  const [expanded, setExpanded] = useState(false);
  const load = [
    trip.cargo,
    trip.pieces > 0 && `${trip.pieces} ${trip.pieces === 1 ? 'piece' : 'pieces'}`,
    trip.weight_kg > 0 && fmt.kg(trip.weight_kg),
  ].filter(Boolean).join(' · ');

  return (
    <Card padded={false}>
      <Pressable
        accessibilityRole="button"
        accessibilityState={{ expanded }}
        onPress={() => setExpanded(open => !open)}
        style={({ pressed }) => [styles.summary, pressed && styles.pressed]}>
        <View style={styles.row}>
          <Text style={styles.reference}>{trip.reference}</Text>
          <StatusPill status={trip.status} />
        </View>
        <Text style={styles.route}>{trip.origin} → {trip.destination}</Text>
        <View style={styles.row}>
          <Icon name="calendar" size={16} color={palette.inkMuted} />
          <Text style={styles.schedule}>{fmt.dateTime(trip.scheduled_at)} · {trip.assignment_role === 'driver' ? 'Driver' : 'Helper'}</Text>
        </View>
        <View style={styles.row}>
          <Text style={styles.action}>{expanded ? 'Hide details' : 'View details'}</Text>
          <View style={{ transform: [{ rotate: expanded ? '270deg' : '90deg' }] }}>
            <Icon name="chevron-right" size={16} color={palette.blue} />
          </View>
        </View>
      </Pressable>
      {expanded && (
        <View style={styles.details}>
          <Detail label="Driver" value={trip.driver_name || 'Awaiting assignment'} />
          <Detail label="Truck" value={trip.vehicle_plate || 'Awaiting assignment'} />
          <Detail label="Helpers" value={trip.helper_names.join(', ')} />
          <Detail label="Customer" value={trip.customer} />
          <Detail label="Warehouse" value={trip.warehouse_name} />
          <Detail label="Pickup" value={trip.pickup_place || trip.origin} />
          <Detail label="Drop-off" value={trip.dropoff_place || trip.destination} />
          <Detail label="Store" value={trip.store_description} />
          {trip.delivery_stops.map((stop, index) => (
            <Detail
              key={index}
              label={`Stop ${index + 1}`}
              value={[stop.name, stop.store_number && stop.store_number !== stop.name && `#${stop.store_number}`, stop.address].filter(Boolean).join(' · ')}
            />
          ))}
          {trip.eta && <Detail label="ETA" value={fmt.dateTime(trip.eta)} />}
          <Detail label="Cargo" value={load} />
          <Detail label="Handling" value={trip.handling} />
        </View>
      )}
    </Card>
  );
}

function Detail({ label, value }: { label: string; value: string | null }) {
  const styles = useStyles();
  if (!value) return null;
  return (
    <View style={styles.detail}>
      <Text style={styles.label}>{label}</Text>
      <Text selectable style={styles.value}>{value}</Text>
    </View>
  );
}

const useStyles = dashboardStyles(Brand => StyleSheet.create({
  summary: { padding: Spacing.three, gap: Spacing.two },
  pressed: { backgroundColor: Brand.tint },
  row: { flexDirection: 'row', alignItems: 'center', gap: Spacing.two },
  reference: { flex: 1, color: Brand.blue, fontSize: 14, fontWeight: '700' },
  route: { color: Brand.ink, fontSize: 18, fontWeight: '700' },
  schedule: { flex: 1, color: Brand.inkMuted, fontSize: 14 },
  action: { color: Brand.blue, fontSize: 15, fontWeight: '700' },
  details: { marginHorizontal: Spacing.three, paddingVertical: Spacing.three, gap: 12, borderTopWidth: 1, borderColor: Brand.line },
  detail: { flexDirection: 'row', gap: Spacing.two },
  label: { width: '32%', fontSize: 14, lineHeight: 21, color: Brand.inkMuted },
  value: { flex: 1, fontSize: 15, lineHeight: 21, fontWeight: '500', color: Brand.ink },
}));
