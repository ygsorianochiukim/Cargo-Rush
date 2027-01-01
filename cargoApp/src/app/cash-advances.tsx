import { useState } from 'react';
import { Button, StyleSheet, Text, TextInput, View } from 'react-native';

import { Screen } from '@/components/screen';
import { Card, ErrorState, SkeletonRows, StatusPill } from '@/components/ui/primitives';
import { Brand, Spacing } from '@/constants/theme';
import { useApi } from '@/hooks/use-api';
import { dashboardStyles } from '@/hooks/use-dashboard-theme';
import { useRefreshOnFocus } from '@/hooks/use-refresh-on-focus';
import { api } from '@/services/shared/api.service';

interface FundRequest {
  id: string;
  kind: 'loan' | 'cash_advance';
  amount_cents: number;
  status: 'pending' | 'approved' | 'declined' | 'disbursed';
  note: string | null;
  employee?: { first_name: string; last_name: string } | null;
  requester?: { name: string };
  loan_term: number | null;
  rate_bp: number | null;
  payment_reference: string | null;
}

interface AdvancePage {
  mine: FundRequest[];
  pending: FundRequest[];
}

const path = 'me/cash-advances';
const currency = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });

export default function CashAdvances() {
  const history = useHistoryStyles();
  const { data, error, loading, reload } = useApi(() => api.get<AdvancePage>(path), []);
  useRefreshOnFocus(reload);
  const [amount, setAmount] = useState('');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [feedback, setFeedback] = useState('');
  const [pesos, centavos = ''] = amount.split('.');
  const cents = Number(pesos + centavos.padEnd(2, '0'));
  const valid = !amount.endsWith('.') && Number.isSafeInteger(cents) && cents > 0;
  const displayAmount = pesos.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + amount.slice(pesos.length);

  function changeAmount(text: string) {
    const numeric = text.replace(/,/g, '');
    if (/^\d*(?:\.\d{0,2})?$/.test(numeric)) {
      setAmount(numeric.replace(/^0+(?=\d)/, '').replace(/^\./, '0.'));
    }
  }

  async function submit(row?: FundRequest, status?: 'approved' | 'declined') {
    if (busy || (!row && !valid)) return;
    setBusy(true);
    setFeedback('');
    try {
      if (row) {
        await api.post(path + '/' + row.id + '/decision', { status });
        setFeedback('Decision saved.');
      } else {
        await api.post(path, { amount_cents: cents, note: note.trim() || null });
        setAmount('');
        setNote('');
        setFeedback('Cash advance sent to the OIC.');
      }
      reload();
    } catch (e) {
      setFeedback(e instanceof Error ? e.message : 'Could not save. Please try again.');
    } finally {
      setBusy(false);
    }
  }

  return <Screen title="Cash advance" onRefresh={reload}>
    {feedback ? <Text accessibilityLiveRegion="polite">{feedback}</Text> : null}
    {loading ? <SkeletonRows count={3} /> : error ? <ErrorState message={error.message} onRetry={reload} /> : data && <>
      <Card heading="Request cash advance" icon="wallet">
        <View style={styles.form}>
          <Text>Amount (₱)</Text>
          <TextInput accessibilityLabel="Amount in pesos" keyboardType="decimal-pad" style={styles.input}
            value={displayAmount} onChangeText={changeAmount} placeholder="0.00" editable={!busy} />
          <Text>Reason (optional)</Text>
          <TextInput accessibilityLabel="Reason" style={styles.input} value={note} onChangeText={setNote}
            maxLength={500} editable={!busy} />
          <Button title="Submit for OIC approval" color={Brand.blue} disabled={busy || !valid} onPress={() => void submit()} />
        </View>
      </Card>
      {data.pending.length > 0 && <Card heading="Awaiting your approval" icon="clipboard">
        {data.pending.map(row => <View key={row.id} style={styles.row}>
          <Text style={styles.title}>{row.employee ? row.employee.first_name + ' ' + row.employee.last_name : row.requester?.name}</Text>
          <Text>{row.kind === 'loan' ? 'Loan' : 'Cash advance'} · {currency.format(row.amount_cents / 100)}</Text>
          {row.loan_term ? <Text>{row.loan_term} cutoffs · {(row.rate_bp ?? 0) / 100}% per cutoff</Text> : null}
          {row.note ? <Text>{row.note}</Text> : null}
          <View style={styles.actions}>
            <Button title="Approve" color={Brand.blue} disabled={busy} onPress={() => void submit(row, 'approved')} />
            <Button title="Decline" color={Brand.red} disabled={busy} onPress={() => void submit(row, 'declined')} />
          </View>
        </View>)}
      </Card>}
      <Card heading="My requests" icon="clock" padded={false}>
        <View style={history.list}>
          {data.mine.length ? data.mine.map((row, index) => (
            <View key={row.id} style={[history.item, index > 0 && history.divider]}>
              <View style={history.line}>
                <Text style={history.amount}>{currency.format(row.amount_cents / 100)}</Text>
                <View><StatusPill status={row.status} /></View>
              </View>
              <View style={history.line}>
                <Text style={history.detail}>
                  {row.kind === 'loan' ? 'Loan' : 'Cash advance'}{row.note ? ' · ' + row.note : ''}
                </Text>
                {row.payment_reference ? <Text selectable style={history.detail}>Ref {row.payment_reference}</Text> : null}
              </View>
              {row.status === 'approved' && <Text style={history.detail}>Awaiting disbursement</Text>}
            </View>
          )) : <Text style={history.detail}>No requests yet.</Text>}
        </View>
      </Card>
    </>}
  </Screen>;
}

const useHistoryStyles = dashboardStyles(palette => StyleSheet.create({
  list: { paddingHorizontal: Spacing.three, paddingTop: Spacing.two, paddingBottom: Spacing.three, gap: Spacing.three },
  item: { gap: Spacing.one },
  divider: { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: palette.line, paddingTop: Spacing.three },
  line: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', columnGap: Spacing.two, rowGap: Spacing.one },
  amount: { color: palette.ink, fontSize: 20, fontWeight: '700', fontVariant: ['tabular-nums'] },
  detail: { maxWidth: '100%', color: palette.inkMuted, fontSize: 13, lineHeight: 18 },
}));

const styles = StyleSheet.create({
  form: { gap: 8 },
  input: { borderWidth: 1, borderColor: Brand.line, borderRadius: 8, minHeight: 44, paddingHorizontal: 12, color: Brand.ink },
  row: { paddingVertical: 12, gap: 4, borderBottomColor: Brand.line, borderBottomWidth: StyleSheet.hairlineWidth },
  actions: { flexDirection: 'row', gap: 12, marginTop: 8 },
  title: { fontWeight: '600', color: Brand.ink },
});
