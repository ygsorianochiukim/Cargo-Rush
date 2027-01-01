import { fmt } from '@/constants/format';
import { useContext } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import Svg, { Path } from 'react-native-svg';

import { Icon, type IconName } from '@/components/ui/icon';
import { Card } from '@/components/ui/primitives';
import { DashboardPalette, Radius, Spacing } from '@/constants/theme';
import { statusLabel, StatusValue } from '@/constants/status';
import { DashboardTheme, dashboardStyles } from '@/hooks/use-dashboard-theme';

type Segment = { label: string; value: number };

const tripAccents: Partial<Record<StatusValue, [IconName, keyof DashboardPalette]>> = {
  assigned: ['clipboard', 'blue'],
  in_transit: ['fleet', 'mint'],
  scheduled: ['calendar', 'violet'],
  pending: ['clock', 'warning'],
  overdue: ['incident', 'red'],
  delivered: ['check', 'success'],
  cancelled: ['close', 'red'],
};

export function TripSummary({ trips }: { trips: { status: StatusValue }[] }) {
  const { palette } = useContext(DashboardTheme);
  const tripStyles = useTripStyles();
  const counts = new Map<StatusValue, number>();
  for (const trip of trips) counts.set(trip.status, (counts.get(trip.status) ?? 0) + 1);
  if (!counts.size) return null;

  return (
    <Card>
      <View style={tripStyles.list}>
        {counts.size > 1 && (
          <View style={tripStyles.line}>
            <Text style={tripStyles.title}>Trips by status</Text>
            <Text style={tripStyles.count}>{trips.length} trips</Text>
          </View>
        )}
        {Array.from(counts, ([status, count]) => {
          const [icon, accent] = tripAccents[status] ?? ['route', 'blue'];
          const color = palette[accent];
          const share = count / trips.length;
          const label = statusLabel(status);
          const quantity = count === 1 ? '1 trip' : `${count} trips`;
          const percent = `${Math.round(share * 100)}%`;
          return (
            <View key={status} style={tripStyles.line} accessible accessibilityLabel={`${label}, ${quantity}, ${percent}`}>
              <View style={[tripStyles.icon, { backgroundColor: color + '18' }]}>
                <Icon name={icon} size={20} color={color} />
              </View>
              <View style={tripStyles.metric}>
                <View style={tripStyles.line}>
                  <Text style={tripStyles.title}>{label}</Text>
                  <Text style={tripStyles.count}>{quantity}</Text>
                  <Text style={tripStyles.share}>{percent}</Text>
                </View>
                <View style={tripStyles.track}>
                  <View style={[tripStyles.fill, { width: `${share * 100}%`, backgroundColor: color }]} />
                </View>
              </View>
            </View>
          );
        })}
      </View>
    </Card>
  );
}

const useTripStyles = dashboardStyles(palette => StyleSheet.create({
  list: { gap: Spacing.three },
  line: { flexDirection: 'row', alignItems: 'center', gap: Spacing.two },
  icon: { width: 40, height: 40, borderRadius: Radius.card, alignItems: 'center', justifyContent: 'center' },
  metric: { flex: 1, gap: Spacing.two },
  title: { flex: 1, color: palette.ink, fontWeight: '600', fontSize: 15 },
  count: { color: palette.ink, fontWeight: '600', fontVariant: ['tabular-nums'] },
  share: { minWidth: Spacing.five, textAlign: 'right', color: palette.inkMuted, fontSize: 13, fontVariant: ['tabular-nums'] },
  track: { height: 6, backgroundColor: palette.line, borderRadius: Radius.full },
  fill: { height: '100%', borderRadius: Radius.full },
}));

export function DashboardSummary({ heading, rows, money = false }: {
  heading: string; rows: Segment[]; money?: boolean;
}) {
  const { palette } = useContext(DashboardTheme);
  const accents = [palette.mint, palette.violet, palette.sky, palette.warning, palette.red];
  const total = rows.reduce((sum, row) => sum + row.value, 0);
  const valid = total > 0 && rows.every(row => row.value >= 0);
  const format = (value: number) => money
    ? fmt.pesos(value)
    : value.toLocaleString();
  const visible = rows.length <= 5 ? rows : [...rows.slice(0, 4),
    { label: 'Other', value: rows.slice(4).reduce((sum, row) => sum + row.value, 0) }];
  if (!visible.length) return null;
  return (
    <View style={[styles.panel, { backgroundColor: palette.surface, borderColor: palette.line }]}>
      <Text style={[styles.title, { color: palette.ink }]}>{heading}</Text>
      <Text style={[styles.total, { color: palette.ink }]}>{format(total)}</Text>
      <View style={styles.row}>
        <Svg width="30%" height={156} viewBox="0 -5 105 210" accessible={false}>
          {visible.map(({ value }, i) => {
            const r = 94 - i * 17;
            const d = 'M 0 ' + (100 - r) + ' a ' + r + ' ' + r + ' 0 0 1 0 ' + 2 * r;
            return [
              <Path key={'track' + i} d={d} stroke={palette.line} strokeWidth={10} fill="none" />,
              valid && value > 0 ? <Path key={'ring' + i} d={d} stroke={accents[i]} strokeWidth={10}
                fill="none" strokeLinecap="round" strokeDasharray={[Math.PI * r * value / total, Math.PI * r]} /> : null,
            ];
          })}
        </Svg>
        <View style={styles.legend}>
          {visible.map(({ label, value }, i) => (
            <View key={label}>
              <View style={styles.row}>
                <View style={[styles.dot, { backgroundColor: accents[i] }]} />
                <Text style={{ color: palette.inkMuted, flex: 1 }}>{label}</Text>
                {valid && <Text style={{ color: palette.inkMuted }}>{Math.round(100 * value / total)}%</Text>}
              </View>
              <Text style={[styles.amount, { color: palette.ink }]}>{format(value)}</Text>
            </View>
          ))}
        </View>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  panel: { borderRadius: Radius.panel, borderWidth: 1, paddingVertical: Spacing.three, paddingRight: Spacing.three },
  title: { paddingLeft: Spacing.three, fontSize: 14, fontWeight: '600' },
  total: { paddingLeft: Spacing.three, fontSize: 26, fontWeight: '700', marginBottom: Spacing.two },
  row: { flexDirection: 'row', alignItems: 'center', gap: Spacing.two },
  legend: { flex: 1, gap: Spacing.two },
  dot: { width: 8, height: 8, borderRadius: Radius.full },
  amount: { marginLeft: Spacing.three, fontWeight: '600', fontVariant: ['tabular-nums'] },
});
