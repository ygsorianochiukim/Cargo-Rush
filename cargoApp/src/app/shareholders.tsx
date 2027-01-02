import { dashboardStyles } from '@/hooks/use-dashboard-theme';
import { DashboardSummary } from '@/components/dashboard-summary';
import { Redirect } from 'expo-router';
import { openBrowserAsync } from 'expo-web-browser';
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';

import { Screen } from '@/components/screen';
import { Card, ErrorState, PrimaryButton, SkeletonRows } from '@/components/ui/primitives';
import { fmt } from '@/constants/format';
import { Spacing } from '@/constants/theme';
import { useApi } from '@/hooks/use-api';
import { useRefreshOnFocus } from '@/hooks/use-refresh-on-focus';
import { useSession } from '@/services/identity/session';
import { api, apiBaseUrl } from '@/services/shared/api.service';

type Holding = { name: string; shares: number };

interface Dashboard {
  portal_url?: string | null;
  cash_flow_account?: {
    checking_balance_cents?: number | null;
    cash_on_hand_cents?: number | null;
    savings_balance_cents?: number | null;
    coop_balance_cents?: number | null;
  } | null;
  income: {
    range: { from: string; to: string };
    revenue: { total_cents: number };
    expenses: { total_cents: number };
    net_income_cents: number;
  };
  share_register: { total_shares: number; holdings: Holding[]; purchased_holdings?: Holding[] };
}

function resolvePortal(configured?: string | null) {
  const address = process.env.EXPO_PUBLIC_SHAREHOLDER_URL || configured ||
    (apiBaseUrl === 'https://api.cargorush-logistics.com' ? 'https://elink-shareholders.cargorush-logistics.com' : null);
  if (!address) return null;
  try {
    const url = new URL(address);
    if (__DEV__ && ['localhost', '127.0.0.1'].includes(url.hostname)) {
      url.hostname = new URL(apiBaseUrl).hostname;
    }
    return url.protocol === 'https:' || (__DEV__ && url.protocol === 'http:') ? url.href : null;
  } catch {
    return null;
  }
}

export default function Shareholders() {
  const { me } = useSession();
  if (me?.portal_access?.shareholders !== true) return <Redirect href="/" />;
  return <ShareholderDashboard key={me.id} company={me.company_name} />;
}

function ShareholderDashboard({ company }: { company: string | null }) {
  const styles = useStyles();
  const report = useApi(() => api.get<Dashboard>('shareholders/dashboard'));
  useRefreshOnFocus(report.reload);
  const [portalError, setPortalError] = useState(false);
  const data = report.data;
  const funds = [
    { label: 'Checking', value: data?.cash_flow_account?.checking_balance_cents },
    { label: 'Cash on hand', value: data?.cash_flow_account?.cash_on_hand_cents },
    { label: 'Savings', value: data?.cash_flow_account?.savings_balance_cents },
    { label: 'COOP', value: data?.cash_flow_account?.coop_balance_cents },
  ].flatMap(row => row.value == null ? [] : [{ label: row.label, value: row.value }]);
  const portalUrl = resolvePortal(data?.portal_url);

  async function openPortal() {
    if (!portalUrl) return;
    setPortalError(false);
    try {
      await openBrowserAsync(portalUrl);
    } catch {
      setPortalError(true);
    }
  }

  return (
    <Screen title="Shareholders" subtitle={company ?? undefined} onRefresh={report.reload}>
      {report.loading ? <SkeletonRows /> : report.error ? (
        <ErrorState message={report.error.message} onRetry={report.reload} />
      ) : data ? (
        <>
          <DashboardSummary heading="Current company funds" rows={funds} money />
          <Card heading="Financial overview" icon="billing">
            <Text style={styles.period}>{fmt.date(data.income.range.from)} – {fmt.date(data.income.range.to)}</Text>
            <Figure label="Revenue" value={fmt.pesos(data.income.revenue.total_cents)} />
            <Figure label="Expenses" value={fmt.pesos(data.income.expenses.total_cents)} />
            <Figure label="Net income" value={fmt.pesos(data.income.net_income_cents)} />
          </Card>
          <Card heading="Share register" icon="clipboard">
            <Figure label="Total shares" value={data.share_register.total_shares.toLocaleString()} />
            {[...data.share_register.holdings, ...(data.share_register.purchased_holdings ?? [])].map((holder, index) => (
              <Figure key={index} label={holder.name} value={holder.shares.toLocaleString()} />
            ))}
          </Card>
          {portalUrl ? <PrimaryButton label="Open full shareholder portal" onPress={openPortal} /> : null}
          {portalError ? <ErrorState message="Couldn’t open the shareholder portal." onRetry={openPortal} /> : null}
        </>
      ) : null}
    </Screen>
  );
}

function Figure({ label, value }: { label: string; value: string }) {
  const styles = useStyles();
  return <View style={styles.row}><Text style={styles.label}>{label}</Text><Text style={styles.value}>{value}</Text></View>;
}

const useStyles = dashboardStyles(Brand => StyleSheet.create({
  label: { color: Brand.ink },
  period: { color: Brand.inkMuted, marginBottom: Spacing.two },
  row: { flexDirection: 'row', justifyContent: 'space-between', flexWrap: 'wrap', gap: Spacing.two, paddingVertical: Spacing.one },
  value: { color: Brand.ink, fontWeight: '700' },
}));
