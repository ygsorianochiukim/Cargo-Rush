import type { ReportRange } from '../../shared/report-period-picker';
import type { AccountSection, ShareholderDashboard } from './shareholder-dashboard.model';

export const measures = ['Revenue', 'Expenses', 'Receivables', 'Net income'] as const;
type Measure = typeof measures[number];
type Driver = {
  label: string;
  code?: string;
  section?: string;
  category?: string;
  previous: number;
  current: number;
  impact: number;
};

const currency = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
export const pesos = (cents: number) => currency.format(cents / 100);
const days = (range: ReportRange) => 1 + (Date.parse(range.to) - Date.parse(range.from)) / 86_400_000;

function movement(label: string, delta: number) {
  if (delta === 0) return label + ' stayed the same';
  return label + (delta > 0 ? ' rose by ' : ' fell by ') + pesos(Math.abs(delta));
}

function driver(label: string, current: number, previous: number, sign = 1): Driver {
  return { label, current, previous, impact: sign * (current - previous) };
}

// An account can disappear from a statement when its balance reaches zero.
function accountDrivers(section: AccountSection, prior: AccountSection | undefined,
                        priorTotal: number, label: string, sign: number) {
  const fallback = [driver(label, section.total_cents, priorTotal, sign)];
  if (!prior) return fallback;
  const balances = (s: AccountSection) =>
    new Map(s.groups.flatMap(({ group, accounts }) =>
      accounts.map(account => [account.id, { ...account, group }] as const),
    ));
  const current = balances(section);
  const previous = balances(prior);
  const changes = Array.from(new Set([...current.keys(), ...previous.keys()]), id => {
    const after = current.get(id);
    const before = previous.get(id);
    const account = (after ?? before)!;
    return {
      ...driver(account.name, after?.balance_cents ?? 0, before?.balance_cents ?? 0, sign),
      code: account.code,
      category: account.group.trim() || label,
      section: label,
    };
  });
  return changes.reduce((sum, row) => sum + row.impact, 0) === fallback[0].impact ? changes : fallback;
}

type ChangeCategory = {
  key: string;
  label: string;
  impact: number;
  rows: Driver[];
};

// The rows already run from largest to smallest effect. Keep that order inside each group.
function groupChanges(rows: Driver[], measure: Measure) {
  const groups = new Map<string, ChangeCategory>();
  for (const row of rows) {
    const label = row.category ?? row.label;
    const key = (row.section ?? '') + '/' + label;
    const group: ChangeCategory = groups.get(key) ?? { key, label, impact: 0, rows: [] };
    group.impact += row.impact;
    group.rows.push(row);
    groups.set(key, group);
  }
  // Custom charts of accounts may use the same group name for revenue and expenses.
  for (const group of groups.values()) {
    group.key = measure + '/' + group.key;
    if (groups.has('Revenue/' + group.label) && groups.has('Expenses/' + group.label)) {
      group.label += ' · ' + group.rows[0].section;
    }
  }
  return [...groups.values()].sort((a, b) => Math.abs(b.impact) - Math.abs(a.impact));
}

export function periodInsights(report: ShareholderDashboard, measure: Measure) {
  const { income, previous, invoices } = report;
  const revenue = income.revenue.total_cents - previous.revenue_cents;
  const expenses = income.expenses.total_cents - previous.expenses_cents;
  const [current, prior] = {
    'Revenue': [income.revenue.total_cents, previous.revenue_cents],
    'Expenses': [income.expenses.total_cents, previous.expenses_cents],
    'Receivables': [report.receivables_cents, previous.receivables_cents],
    'Net income': [income.net_income_cents, previous.net_income_cents],
  }[measure];
  const delta = current - prior;
  const currentDays = days(income.range);
  const priorDays = days(previous.range);
  const net = measure === 'Net income';
  const open = measure === 'Receivables';
  let rows: Driver[] = [];
  let explanation = '';
  let review = '';
  let detailAvailable = true;

  if (open) {
    const before = previous.invoices;
    if (invoices && before) {
      rows = [
        driver('New bills', invoices.issued_cents, before.issued_cents),
        driver('Payments', invoices.applied_cents, before.applied_cents, -1),
      ];
      explanation = movement('New bills', rows[0].impact) + '. ' +
        movement('Payments on them', -rows[1].impact) + '.';
      review = invoices.open_count === 0 ? 'No unpaid bills remained.'
        : invoices.open_count + (invoices.open_count === 1 ? ' unpaid bill' : ' unpaid bills') +
          (invoices.overdue_cents > 0 ? ' · ' + pesos(invoices.overdue_cents) + ' past due.' : ' · None overdue.');
    } else {
      detailAvailable = false;
      review = 'Review the outstanding invoices for each period.';
    }
  } else {
    if (net || measure === 'Revenue') {
      rows.push(...accountDrivers(income.revenue, previous.revenue, previous.revenue_cents, 'Revenue', 1));
    }
    if (net || measure === 'Expenses') {
      rows.push(...accountDrivers(income.expenses, previous.expenses, previous.expenses_cents, 'Expenses', net ? -1 : 1));
    }
    if (net) {
      explanation = movement('Revenue', revenue) + '. ' + movement('Expenses', expenses) + '.';
    }
  }

  const reconciled = rows.reduce((sum, row) => sum + row.impact, 0) === delta;
  const changes = rows.filter(row => row.impact !== 0).sort((a, b) => Math.abs(b.impact) - Math.abs(a.impact));
  const largest = changes[0];
  if (!detailAvailable || !reconciled) {
    explanation = 'Some details are missing. Check both periods.';
    review = open ? 'Review the invoices issued in each period.' : 'Check the posted accounts against the reported totals.';
  } else if (!open) {
    if (!net) {
      explanation = largest ? movement(largest.label, largest.current - largest.previous) + '.' :
        'Account balances were unchanged.';
    }
    review = !largest ? 'Check that both periods include all transactions.'
      : 'Check ' + largest.label + ' for one-time items.';
  }

  return {
    headline: movement(measure, delta),
    measure, current, prior, delta, currentDays, priorDays, explanation, review,
    percent: prior > 0 && current >= 0 && delta !== 0 ? Math.abs(delta / prior) : null,
    categories: reconciled && detailAvailable ? groupChanges(changes, measure) : [],
    overdue: open ? invoices?.overdue_cents : null,
    complete: reconciled && detailAvailable,
    daily: currentDays !== priorDays && !open
      ? { current: Math.round(current / currentDays), prior: Math.round(prior / priorDays) } : null,
  };
}
