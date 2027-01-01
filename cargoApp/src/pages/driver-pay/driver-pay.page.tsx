import { ReactNode, useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import { Screen } from '@/components/screen';
import { LinkAdministratorButton } from '@/components/link-administrator-button';
import { Icon } from '@/components/ui/icon';
import { Card, EmptyState, ErrorState, SkeletonRows } from '@/components/ui/primitives';
import { fmt } from '@/constants/format';
import { Brand, Hit, Radius, Spacing } from '@/constants/theme';
import { useApi } from '@/hooks/use-api';
import { useRefreshOnFocus } from '@/hooks/use-refresh-on-focus';
import { DriverLoanEntry, DriverPay, DriverPayslip, DriverTripCutoff } from '@/models/payroll/driver-pay.model';
import { driverPayService } from '@/services/payroll/driver-pay.service';
import { tripService } from '@/services/trip/trip.service';
import { useSession } from '@/services/identity/session';

const PAY_TITLES = {
  payslip: 'Payslip',
  loans: 'Loans',
  history: 'Pay history',
} as const;
type PayView = keyof typeof PAY_TITLES;

const pesos = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
const money = (cents: number) => pesos.format(cents / 100);
const monthFormat = new Intl.DateTimeFormat('en-PH', { month: 'long', year: 'numeric' });

function monthKey(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
}

function monthDate(month: string): Date {
  return new Date(`${month}-01T12:00:00`);
}

export function DriverPayPage({ view, fleetDriver }: { view: PayView; fleetDriver: boolean }) {
  return (
    <PayrollMonthScreen title={PAY_TITLES[view]}>
      {(data) => <PaySection view={view} data={data} fleetDriver={fleetDriver} />}
    </PayrollMonthScreen>
  );
}

export function PayrollLinkRequired({ view }: { view: PayView }) {
  const { me } = useSession();
  const admin = me?.role === 'administrator';

  return (
    <Screen title={PAY_TITLES[view]}>
      <Card>
        <EmptyState
          icon="clipboard"
          title="Employee payroll link required"
          body={admin
            ? 'Use your administrator sign-in email on your employee record to view payroll here.'
            : 'Ask the office to link your account to your employee payroll record.'}
        />
        {admin ? <LinkAdministratorButton /> : null}
      </Card>
    </Screen>
  );
}

export function TripCutoffsPage({ navigation }: { navigation: ReactNode }) {
  const [month, setMonth] = useState<string | null>(null);
  const { data, error, loading, reload } = useApi(() => tripService.tripCutoffs(month), [month]);
  useRefreshOnFocus(reload);
  const current = month === null || month === data?.month ? data : null;

  return (
    <Screen title="Trips" onRefresh={reload}>
      {navigation}
      {error ? <Card><ErrorState message={error.message} onRetry={reload} /></Card> : null}
      {current ? (
        <>
          <MonthNavigator month={current.month}
            previous={current.previous_month && !loading ? () => setMonth(current.previous_month) : undefined}
            next={current.next_month && !loading ? () => setMonth(current.next_month) : undefined} />
          {current.cutoffs.length ? current.cutoffs.map(cutoff => <TripCutoff key={cutoff.end} cutoff={cutoff} />) : (
            <Card><EmptyState title="No completed trips this month"
              body="Trips you completed as a driver or helper appear here by payroll cutoff." /></Card>
          )}
        </>
      ) : !error ? <Card><SkeletonRows count={3} /></Card> : null}
    </Screen>
  );
}

function PayrollMonthScreen({ title, children }: {
  title: string;
  children: (data: DriverPay) => ReactNode;
}) {
  const [month, setMonth] = useState(() => monthKey(new Date()));
  const { data, error, loading, reload } = useApi(() => driverPayService.month(month), [month]);
  useRefreshOnFocus(reload);
  const latest = month >= monthKey(new Date());

  function moveMonth(offset: number) {
    setMonth((value) => {
      const date = monthDate(value);
      date.setMonth(date.getMonth() + offset);
      return monthKey(date);
    });
  }

  return (
    <Screen title={title} onRefresh={reload}>
      <MonthNavigator month={month} previous={() => moveMonth(-1)} next={latest ? undefined : () => moveMonth(1)} />

      {loading ? (
        <Card><SkeletonRows count={3} /></Card>
      ) : error ? (
        <Card><ErrorState message={error.message} onRetry={reload} /></Card>
      ) : data?.month === month ? (
        children(data)
      ) : (
        <Card><SkeletonRows count={3} /></Card>
      )}
    </Screen>
  );
}

function MonthNavigator({ month, previous, next }: { month: string; previous?: () => void; next?: () => void }) {
  return (
    <View style={styles.month}>
      <MonthButton direction="left" label="Previous month" onPress={previous} />
      <View style={styles.monthLabel}>
        <Icon name="calendar" color={Brand.blue} size={17} />
        <Text style={styles.monthText}>{monthFormat.format(monthDate(month))}</Text>
      </View>
      <MonthButton direction="right" label="Next month" onPress={next} />
    </View>
  );
}

function MonthButton({ direction, label, onPress }: {
  direction: 'left' | 'right';
  label: string;
  onPress?: () => void;
}) {
  const disabled = !onPress;
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      accessibilityState={{ disabled }}
      disabled={disabled}
      onPress={onPress}
      style={({ pressed }) => [styles.monthButton, (disabled || pressed) && styles.dim]}>
      <Icon name={`chevron-${direction}`} color={Brand.blue} size={17} />
    </Pressable>
  );
}

function PaySection({ view, data, fleetDriver }: { view: PayView; data: DriverPay; fleetDriver: boolean }) {
  switch (view) {
    case 'payslip':
      return data.payslips.length ? (
        <>{data.payslips.map((slip) => <Payslip key={slip.id} slip={slip} />)}</>
      ) : (
        <Card><EmptyState title="No payslips for this month" body="Payslips appear once the office approves payroll." /></Card>
      );
    case 'loans':
      return (
        <>
          <LoanRecords loans={data.loans} />
          {fleetDriver ? <StoreActivity store={data.store} /> : null}
        </>
      );
    case 'history':
      return <PayHistory payslips={data.payslips} />;
  }
}

function PayHistory({ payslips }: { payslips: DriverPayslip[] }) {
  const paid = payslips.filter((slip) => slip.status === 'paid');

  return (
    <Card heading="Payments" icon="clock">
      {paid.length ? (
        <>
          <View style={styles.takeHome}>
            <Text style={styles.caption}>Total paid for these cutoffs</Text>
            <Text style={styles.takeHomeValue}>{money(paid.reduce((total, slip) => total + slip.net_cents, 0))}</Text>
          </View>
          {paid.map((slip) => (
            <Record
              key={slip.id}
              title={slip.pay_date ? `Paid ${fmt.date(slip.pay_date)}` : slip.reference}
              detail={slip.cutoff}
              value={money(slip.net_cents)}
            />
          ))}
        </>
      ) : (
        <EmptyState title="No payments for these cutoffs" body="Payments appear here once payroll marks them as paid." />
      )}
    </Card>
  );
}

function StoreActivity({ store }: { store: DriverPay['store'] }) {
  return (
    <Card heading="Office store" icon="shipments">
      <View style={styles.takeHome}>
        <Text style={styles.caption}>Current store balance</Text>
        <Text style={styles.takeHomeValue}>{money(store.balance_cents)}</Text>
      </View>
      {store.entries.length ? store.entries.map((entry) => (
        <Record key={entry.id}
          title={entry.from_payroll ? 'Payroll deduction' : entry.description || entry.kind_label}
          detail={[entry.on && fmt.date(entry.on), entry.outlet].filter(Boolean).join(' · ')}
          value={`${entry.signed_cents < 0 ? '−' : '+'}${money(Math.abs(entry.signed_cents))}`}
          credit={entry.signed_cents < 0} />
      )) : <Text style={styles.caption}>No store activity for this month.</Text>}
    </Card>
  );
}

function LoanRecords({ loans }: { loans: DriverLoanEntry[] }) {
  return (
    <Card heading="Loans and cash advances" icon="billing">
      {loans.length ? (
        <>
          <Text style={styles.caption}>Amounts recorded for each cutoff. Applied deductions appear on your payslip.</Text>
          {loans.map((loan) => (
            <Record
              key={loan.id}
              title={loan.kind === 'loan' ? 'Loan' : 'Cash advance'}
              detail={[loan.cutoff, loan.note].filter(Boolean).join(' · ')}
              value={money(loan.amount_cents)}
            />
          ))}
        </>
      ) : <Text style={styles.caption}>No loan entries for this month.</Text>}
    </Card>
  );
}

function Payslip({ slip }: { slip: DriverPayslip }) {
  const [expanded, setExpanded] = useState(false);

  return (
    <Card>
      <View style={styles.slipHeading}>
        <View style={styles.flex}>
          <Text style={styles.recordTitle}>{slip.cutoff}</Text>
          <Text style={styles.caption}>{slip.reference}{slip.pay_date ? ` · Pay date ${fmt.date(slip.pay_date)}` : ''}</Text>
        </View>
        <Text style={[styles.status, slip.status === 'paid' && styles.paid]}>
          {slip.status === 'paid' ? 'Paid' : 'Approved'}
        </Text>
      </View>
      <View style={styles.takeHome}>
        <Text style={styles.caption}>Take-home pay</Text>
        <Text style={styles.takeHomeValue}>{money(slip.net_cents)}</Text>
      </View>
      <Record title="Gross pay" value={money(slip.gross_cents)} />
      <Record title="Total deductions" value={money(slip.deductions_cents)} />
      {slip.deductions.length ? (
        <>
          <Pressable accessibilityRole="button" accessibilityState={{ expanded }}
            onPress={() => setExpanded((value) => !value)} style={styles.breakdown}>
            <Text style={styles.linkText}>{expanded ? 'Hide deduction breakdown' : 'View deduction breakdown'}</Text>
          </Pressable>
          {expanded ? slip.deductions.map((deduction, index) => (
            <Record key={`${deduction.label}-${index}`} title={deduction.label} value={money(deduction.amount_cents)} />
          )) : null}
        </>
      ) : null}
    </Card>
  );
}

function TripCutoff({ cutoff }: { cutoff: DriverTripCutoff }) {
  return (
    <Card heading={cutoff.label} icon="route" hint={`${cutoff.trips.length} ${cutoff.trips.length === 1 ? 'trip' : 'trips'}`} padded={false}>
      {cutoff.trips.length ? cutoff.trips.map((trip) => (
        <View key={trip.id} style={styles.completedTrip}>
          <View style={styles.recordHeading}>
            <Text style={styles.recordTitle}>{trip.reference}</Text>
            {trip.assignment_role ? (
              <Text style={styles.role}>{trip.assignment_role === 'driver' ? 'Driver' : 'Helper'}</Text>
            ) : null}
            {trip.pay_cents !== null ? <Text style={[styles.recordValue, styles.tripPay]}>{money(trip.pay_cents)}</Text> : null}
          </View>
          <Text style={styles.route}>{trip.origin} → {trip.destination}</Text>
          <Text style={styles.caption}>{[fmt.date(trip.on), trip.plate,
            trip.counted === false && 'Excluded from this cutoff',
            trip.paid_on_run && `${trip.paid_on_run_status === 'paid' ? 'Paid on' : 'Payroll'} ${trip.paid_on_run}`,
          ].filter(Boolean).join(' · ')}</Text>
          {trip.start_odometer_km != null || trip.end_odometer_km != null ? (
            <View style={styles.readings}>
              <View style={styles.readingTitle}>
                <Icon name="gauge" size={16} color={Brand.blue} />
                <Text style={styles.recordTitle}>Odometer</Text>
              </View>
              <View style={styles.readingRow}>
                {trip.start_odometer_km != null ? (
                  <View style={styles.reading}>
                    <Text style={styles.caption}>Start</Text>
                    <Text style={styles.readingValue}>{fmt.km(trip.start_odometer_km)}</Text>
                  </View>
                ) : null}
                {trip.end_odometer_km != null ? (
                  <View style={styles.reading}>
                    <Text style={styles.caption}>End</Text>
                    <Text style={styles.readingValue}>{fmt.km(trip.end_odometer_km)}</Text>
                  </View>
                ) : null}
              </View>
            </View>
          ) : null}
        </View>
      )) : <Text style={styles.caption}>No completed trips in this cutoff.</Text>}
    </Card>
  );
}

function Record({ title, detail, value, credit }: {
  title: string;
  detail?: string | null;
  value?: string;
  credit?: boolean;
}) {
  return (
    <View style={styles.record}>
      <View style={styles.flex}>
        <Text style={styles.recordTitle}>{title}</Text>
        {detail ? <Text style={styles.caption}>{detail}</Text> : null}
      </View>
      {value ? <Text style={[styles.recordValue, credit && styles.credit]}>{value}</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  month: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: Spacing.two },
  monthButton: { width: Hit.min, height: Hit.min, borderRadius: Radius.control, alignItems: 'center', justifyContent: 'center', backgroundColor: Brand.surface },
  dim: { opacity: 0.35 },
  monthLabel: { flexShrink: 1, flexDirection: 'row', alignItems: 'center', gap: Spacing.two },
  monthText: { fontSize: 16, fontWeight: '700', color: Brand.ink },
  slipHeading: { flexDirection: 'row', alignItems: 'flex-start', gap: Spacing.two },
  status: { color: Brand.blue, backgroundColor: Brand.tint, paddingHorizontal: Spacing.two, paddingVertical: 4, borderRadius: Radius.full, fontSize: 12, fontWeight: '700' },
  paid: { color: Brand.success },
  takeHome: { borderRadius: Radius.control, backgroundColor: Brand.tint, padding: Spacing.three, marginVertical: Spacing.three },
  takeHomeValue: { fontSize: 26, fontWeight: '700', color: Brand.blue, fontVariant: ['tabular-nums'] },
  caption: { fontSize: 13, lineHeight: 19, color: Brand.inkMuted },
  record: { flexDirection: 'row', alignItems: 'flex-start', gap: Spacing.two, borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: Brand.line, paddingVertical: Spacing.three },
  flex: { flex: 1, minWidth: 0, gap: 2 },
  recordTitle: { color: Brand.ink, fontSize: 14, fontWeight: '600' },
  recordHeading: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', gap: Spacing.two },
  role: { color: Brand.blue, backgroundColor: Brand.tint, fontSize: 11, fontWeight: '700', paddingHorizontal: 7, paddingVertical: 2, borderRadius: Radius.full },
  recordValue: { color: Brand.ink, fontSize: 14, fontWeight: '700', fontVariant: ['tabular-nums'] },
  completedTrip: { marginHorizontal: Spacing.three, paddingVertical: Spacing.three, gap: Spacing.one, borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: Brand.line },
  route: { color: Brand.ink, fontSize: 13, lineHeight: 19 },
  tripPay: { marginLeft: 'auto' },
  readings: { padding: Spacing.two + Spacing.one, gap: Spacing.two, borderRadius: Radius.card, backgroundColor: Brand.tint },
  readingTitle: { flexDirection: 'row', alignItems: 'center', gap: Spacing.two },
  readingRow: { flexDirection: 'row', flexWrap: 'wrap', gap: Spacing.two },
  reading: { flex: 1, minWidth: 92 },
  readingValue: { fontSize: 16, fontWeight: '700', color: Brand.blue, fontVariant: ['tabular-nums'] },
  credit: { color: Brand.success },
  breakdown: { minHeight: Hit.min, justifyContent: 'center' },
  linkText: { color: Brand.blue, fontSize: 14, fontWeight: '700' },
});
