import { DashboardTheme, dashboardStyles } from '@/hooks/use-dashboard-theme';
import { TripSummary } from '@/components/dashboard-summary';
import { useFocusEffect } from 'expo-router';
import { type ReactNode, useContext, useCallback, useEffect, useState } from 'react';
import { AppState, Pressable, StyleSheet, Text, View } from 'react-native';

import { Screen } from '@/components/screen';
import { Icon } from '@/components/ui/icon';
import { Card, EmptyState, ErrorState, SkeletonRows, StatusPill } from '@/components/ui/primitives';
import { fmt } from '@/constants/format';
import { Hit, Spacing } from '@/constants/theme';
import { useApi } from '@/hooks/use-api';
import { useRefreshOnFocus } from '@/hooks/use-refresh-on-focus';
import type { AssignedTrip } from '@/models/trip/trip.model';
import { tripService } from '@/services/trip/trip.service';

export function AssignedTripsPage({ helper, view = 'Home', navigation }: {
  helper: boolean;
  view?: 'Home' | 'Assigned' | 'Completed';
  navigation?: ReactNode;
}) {
  const [refresh, setRefresh] = useState(0);
  const reload = useCallback(() => setRefresh(value => value + 1), []);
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
    <Screen title={view === 'Home' ? 'Assigned trips' : 'Trips'} onRefresh={reload}>
      {navigation}
      {view !== 'Completed' && <OpenTrips helper={helper} refresh={refresh} />}
      {view !== 'Assigned' && <CompletedTrips helper={helper} refresh={refresh} perPage={view === 'Home' ? 3 : 8} />}
    </Screen>
  );
}

function OpenTrips({ helper, refresh }: { helper: boolean; refresh: number }) {
  const { data, loading, error, reload } = useApi(
    helper ? tripService.helperAssignments : tripService.driverAssignments, [helper, refresh],
  );
  if (error) return <ErrorState message={error.message} onRetry={reload} />;
  if (loading && !data) return <SkeletonRows count={2} />;
  if (!data?.length) {
    return <EmptyState icon="route" title="No assigned trips" body="Your next dispatch will appear here. Pull down to refresh." />;
  }
  return (
    <>
      <TripSummary trips={data} />
      {data.map(trip => <Assignment key={trip.id} trip={trip} />)}
    </>
  );
}

function CompletedTrips({ helper, refresh, perPage }: { helper: boolean; refresh: number; perPage: number }) {
  const styles = useStyles();
  const { palette } = useContext(DashboardTheme);
  const [page, setPage] = useState(1);
  const { data, error, loading, reload } = useApi(
    () => tripService.completedTrips(helper, page, perPage), [helper, page, perPage, refresh],
  );
  useEffect(() => {
    if (data?.page === page && page > data.pages) setPage(data.pages);
  }, [data, page]);

  return (
    <>
      <View style={styles.row}>
        <Text accessibilityRole="header" style={styles.historyTitle}>Completed trips</Text>
        {data && data.pages > 1 && (
          <View style={styles.pager}>
            <Pressable accessibilityRole="button" accessibilityLabel="Newer trips" style={styles.pageButton}
              disabled={loading || page <= 1} onPress={() => setPage(page - 1)}>
              <Icon name="chevron-left" size={18} color={page <= 1 ? palette.line : palette.blue} />
            </Pressable>
            <Text style={styles.pageNumber}>{page} / {data.pages}</Text>
            <Pressable accessibilityRole="button" accessibilityLabel="Older trips" style={styles.pageButton}
              disabled={loading || page >= data.pages} onPress={() => setPage(page + 1)}>
              <Icon name="chevron-right" size={18} color={page >= data.pages ? palette.line : palette.blue} />
            </Pressable>
          </View>
        )}
      </View>
      {error ? <ErrorState message={error.message} onRetry={reload} />
        : data?.page !== page ? <SkeletonRows count={2} />
        : data.trips.length ? data.trips.map(trip => <Assignment key={trip.id} trip={trip} />)
        : <Card><Text style={styles.pageNumber}>No completed trips are linked to this account.</Text></Card>}
    </>
  );
}

function Assignment({ trip }: { trip: AssignedTrip }) {
  const styles = useStyles();
  const { palette } = useContext(DashboardTheme);
  const [expanded, setExpanded] = useState(false);
  const completed = trip.status === 'delivered';
  const designation = trip.assignment_role === 'driver' ? 'Driver' : 'Helper';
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
          <Text style={styles.meta}>
            {completed
              ? [!trip.delivered_at && 'Scheduled', fmt.date(trip.delivered_at ?? trip.scheduled_at)].filter(Boolean).join(' ')
              : fmt.dateTime(trip.scheduled_at)}
          </Text>
          {completed && <Text style={styles.designation}>{designation}</Text>}
        </View>
        {!completed && <View style={styles.row}>
          <Icon name="profile" size={16} color={palette.inkMuted} />
          <Text style={styles.meta}>
            Your designation: <Text style={styles.designation}>{designation}</Text>
          </Text>
        </View>}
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
          {trip.delivered_at && <Detail label="Delivered" value={fmt.dateTime(trip.delivered_at)} />}
          {!completed && trip.eta && <Detail label="ETA" value={fmt.dateTime(trip.eta)} />}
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
  historyTitle: { flex: 1, fontSize: 18, fontWeight: '700', color: Brand.ink },
  pager: { flexDirection: 'row', alignItems: 'center' },
  pageButton: { width: Hit.min, height: Hit.min, alignItems: 'center', justifyContent: 'center' },
  pageNumber: { fontSize: 14, color: Brand.inkMuted },
  summary: { padding: Spacing.three, gap: Spacing.two },
  pressed: { backgroundColor: Brand.tint },
  row: { flexDirection: 'row', alignItems: 'center', gap: Spacing.two },
  reference: { flex: 1, color: Brand.blue, fontSize: 14, fontWeight: '700' },
  route: { color: Brand.ink, fontSize: 18, fontWeight: '700' },
  meta: { flex: 1, color: Brand.inkMuted, fontSize: 14 },
  designation: { color: Brand.ink, fontWeight: '700' },
  action: { color: Brand.blue, fontSize: 15, fontWeight: '700' },
  details: { marginHorizontal: Spacing.three, paddingVertical: Spacing.three, gap: 12, borderTopWidth: 1, borderColor: Brand.line },
  detail: { flexDirection: 'row', gap: Spacing.two },
  label: { width: '32%', fontSize: 14, lineHeight: 21, color: Brand.inkMuted },
  value: { flex: 1, fontSize: 15, lineHeight: 21, fontWeight: '500', color: Brand.ink },
}));
