import { fmt } from '@/constants/format';
import { useContext } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import Svg, { Path } from 'react-native-svg';

import { Radius, Spacing } from '@/constants/theme';
import { statusLabel, StatusValue } from '@/constants/status';
import { DashboardTheme } from '@/hooks/use-dashboard-theme';

type Segment = { label: string; value: number };

export function TripSummary({ trips }: { trips: { status: StatusValue }[] }) {
  const counts = new Map<StatusValue, number>();
  for (const trip of trips) counts.set(trip.status, (counts.get(trip.status) ?? 0) + 1);
  return <DashboardSummary heading="Trips by status"
    rows={Array.from(counts, ([status, value]) => ({ label: statusLabel(status), value }))} />;
}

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
