import { router } from 'expo-router';
import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import { Screen } from '@/components/screen';
import { Icon } from '@/components/ui/icon';
import { Card, EmptyState, ErrorState, SkeletonRows } from '@/components/ui/primitives';
import { fmt } from '@/constants/format';
import { Brand, Hit, Radius, Spacing } from '@/constants/theme';
import { useApi } from '@/hooks/use-api';
import { useRefreshOnFocus } from '@/hooks/use-refresh-on-focus';
import { DriverLoanEntry, DriverPay, DriverPayslip, DriverTripCutoff } from '@/models/payroll/driver-pay.model';
import { driverPayService } from '@/services/payroll/driver-pay.service';

const SECTIONS = ['Salary', 'Trips', 'Loans', 'Store'] as const;
type Section = (typeof SECTIONS)[number];

const pesos = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
const money = (cents: number) => pesos.format(cents / 100);
const monthFormat = new Intl.DateTimeFormat('en-PH', { month: 'long', year: 'numeric' });

function monthKey(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
}

function monthDate(month: string): Date {
  return new Date(`${month}-01T12:00:00`);
}

export function DriverPayPage({ overview = false }: { overview?: boolean }) {
  const [month, setMonth] = useState(() => monthKey(new Date()));
  const [section, setSection] = useState<Section>('Salary');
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
    <Screen
      title={overview ? 'Dashboard' : 'My pay'}
      subtitle={overview ? 'Salary and loans' : 'Payroll cutoffs and balances'}
      onRefresh={reload}>
      <View style={styles.month}>
        <MonthButton direction="left" label="Previous month" onPress={() => moveMonth(-1)} />
        <View style={styles.monthLabel}>
          <Icon name="calendar" color={Brand.blue} size={17} />
          <Text style={styles.monthText}>{monthFormat.format(monthDate(month))}</Text>
        </View>
        <MonthButton direction="right" label="Next month" disabled={latest} onPress={() => moveMonth(1)} />
      </View>

      {overview ? null : <View style={styles.sections}>
        {SECTIONS.map((label) => (
          <Pressable
            key={label}
            accessibilityRole="tab"
            accessibilityState={{ selected: section === label }}
            onPress={() => setSection(label)}
            style={[styles.section, section === label && styles.sectionActive]}>
            <Text style={[styles.sectionText, section === label && styles.sectionTextActive]}>{label}</Text>
          </Pressable>
        ))}
      </View>}

      {loading ? (
        <Card><SkeletonRows count={3} /></Card>
      ) : error ? (
        <Card><ErrorState message={error.message} onRetry={reload} /></Card>
      ) : data?.month === month ? (
        overview ? <PayOverview data={data} /> : <PaySection section={section} data={data} />
      ) : (
        <Card><SkeletonRows count={3} /></Card>
      )}
    </Screen>
  );
}

function PayOverview({ data }: { data: DriverPay }) {
  const slip = data.payslips[0];

  return (
    <>
      <View style={styles.hero}>
        <View style={styles.summaryHeader}>
          <Text style={styles.heroLabel}>Latest salary cutoff</Text>
          {slip ? (
            <Text style={styles.summaryStatus}>{slip.status === 'paid' ? 'Paid' : 'Approved'}</Text>
          ) : null}
        </View>
        {slip ? (
          <>
            <Text style={styles.heroValue}>{money(slip.net_cents)}</Text>
            <Text style={styles.heroCopy}>Take-home pay · {slip.cutoff}</Text>
            <View style={styles.summaryTotals}>
              <View style={styles.flex}>
                <Text style={styles.heroCopy}>Gross pay</Text>
                <Text style={styles.heroLabel}>{money(slip.gross_cents)}</Text>
              </View>
              <View style={styles.flex}>
                <Text style={styles.heroCopy}>Deductions</Text>
                <Text style={styles.heroLabel}>{money(slip.deductions_cents)}</Text>
              </View>
            </View>
          </>
        ) : (
          <Text style={styles.heroCopy}>No approved payslip for this month.</Text>
        )}
      </View>
      <LoanRecords loans={data.loans} />
      <Pressable accessibilityRole="button" onPress={() => router.navigate('/pay')} style={styles.link}>
        <Text style={styles.linkText}>Open pay history</Text>
        <Icon name="chevron-right" color={Brand.blue} size={15} />
      </Pressable>
    </>
  );
}

function MonthButton({ direction, label, disabled, onPress }: {
  direction: 'left' | 'right';
  label: string;
  disabled?: boolean;
  onPress: () => void;
}) {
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

function PaySection({ section, data }: { section: Section; data: DriverPay }) {
  switch (section) {
    case 'Salary':
      return data.payslips.length ? (
        <>{data.payslips.map((slip) => <Payslip key={slip.id} slip={slip} />)}</>
      ) : (
        <Card><EmptyState title="No payslips for this month" body="Payslips appear once the office approves payroll." /></Card>
      );
    case 'Trips':
      return (
        <>
          <Pressable accessibilityRole="button" onPress={() => router.navigate('/driver-trips')} style={styles.link}>
            <Icon name="route" color={Brand.blue} size={17} />
            <Text style={styles.linkText}>Current and upcoming trips</Text>
            <Icon name="chevron-right" color={Brand.blue} size={15} />
          </Pressable>
          {data.cutoffs.map((cutoff) => <TripCutoff key={cutoff.end} cutoff={cutoff} />)}
        </>
      );
    case 'Loans':
      return <LoanRecords loans={data.loans} />;
    case 'Store':
      return (
        <>
          <View style={styles.hero}>
            <Text style={styles.heroLabel}>Office store balance</Text>
            <Text style={styles.heroValue}>{money(data.store.balance_cents)}</Text>
            <Text style={styles.heroCopy}>Payroll deducts what the cutoff can cover. Any unpaid balance carries forward.</Text>
          </View>
          <Card heading="Store activity" icon="shipments">
            {data.store.entries.length ? data.store.entries.map((entry) => (
              <Record key={entry.id}
                title={entry.from_payroll ? 'Payroll deduction' : entry.description || entry.kind_label}
                detail={[entry.on && fmt.date(entry.on), entry.outlet].filter(Boolean).join(' · ')}
                value={`${entry.signed_cents < 0 ? '−' : '+'}${money(Math.abs(entry.signed_cents))}`}
                credit={entry.signed_cents < 0} />
            )) : <Text style={styles.caption}>No store activity for this month.</Text>}
          </Card>
        </>
      );
  }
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
    <Card heading={cutoff.label} icon="route" hint={`${cutoff.trips.length} completed`}>
      {cutoff.trips.length ? cutoff.trips.map((trip) => (
        <Record key={trip.id} title={trip.reference}
          detail={[`${trip.origin} → ${trip.destination}`, fmt.date(trip.on), trip.plate,
            !trip.counted && 'Excluded from this cutoff',
            trip.paid_on_run && `${trip.paid_on_run_status === 'paid' ? 'Paid on' : 'Payroll'} ${trip.paid_on_run}`,
          ].filter(Boolean).join(' · ')}
          value={trip.pay_cents === null ? undefined : money(trip.pay_cents)} />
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
  sections: { flexDirection: 'row', gap: 3, backgroundColor: Brand.surface, padding: 4, borderRadius: Radius.control },
  section: { flex: 1, minHeight: Hit.min, borderRadius: Radius.control, justifyContent: 'center', alignItems: 'center', paddingHorizontal: 2 },
  sectionActive: { backgroundColor: Brand.blue },
  sectionText: { color: Brand.inkMuted, fontSize: 13, fontWeight: '700' },
  sectionTextActive: { color: Brand.surface },
  hero: { backgroundColor: Brand.blue, borderRadius: Radius.panel, padding: Spacing.four, gap: 4 },
  heroLabel: { fontSize: 14, fontWeight: '600', color: Brand.surface },
  heroCopy: { fontSize: 13, lineHeight: 19, color: Brand.surface },
  heroValue: { fontSize: 30, fontWeight: '700', color: Brand.surface, fontVariant: ['tabular-nums'] },
  summaryHeader: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: Spacing.two },
  summaryStatus: { borderRadius: Radius.full, backgroundColor: Brand.surface, paddingHorizontal: Spacing.two, paddingVertical: 4, color: Brand.blue, fontSize: 12, fontWeight: '700' },
  summaryTotals: { flexDirection: 'row', gap: Spacing.three, marginTop: Spacing.two, paddingTop: Spacing.two, borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: 'rgba(255,255,255,0.5)' },
  slipHeading: { flexDirection: 'row', alignItems: 'flex-start', gap: Spacing.two },
  status: { color: Brand.blue, backgroundColor: Brand.tint, paddingHorizontal: Spacing.two, paddingVertical: 4, borderRadius: Radius.full, fontSize: 12, fontWeight: '700' },
  paid: { color: Brand.success },
  takeHome: { borderRadius: Radius.control, backgroundColor: Brand.tint, padding: Spacing.three, marginVertical: Spacing.three },
  takeHomeValue: { fontSize: 26, fontWeight: '700', color: Brand.blue, fontVariant: ['tabular-nums'] },
  caption: { fontSize: 13, lineHeight: 19, color: Brand.inkMuted },
  record: { flexDirection: 'row', alignItems: 'flex-start', gap: Spacing.two, borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: Brand.line, paddingVertical: Spacing.three },
  flex: { flex: 1, minWidth: 0, gap: 2 },
  recordTitle: { color: Brand.ink, fontSize: 14, fontWeight: '600' },
  recordValue: { color: Brand.ink, fontSize: 14, fontWeight: '700', fontVariant: ['tabular-nums'] },
  credit: { color: Brand.success },
  breakdown: { minHeight: Hit.min, justifyContent: 'center' },
  link: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: Spacing.two, borderRadius: Radius.control, minHeight: Hit.min, paddingHorizontal: Spacing.two, backgroundColor: Brand.surface },
  linkText: { color: Brand.blue, fontSize: 14, fontWeight: '700' },
});
