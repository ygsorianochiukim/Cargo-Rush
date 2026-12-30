export type CashFlowView = 'overview' | 'monthly' | 'outlook';

export const budgetFundingSources = {
  cash_on_hand: 'Cash on hand',
  savings: 'Savings',
  shareholder_funds: 'Additional shareholder funds',
  linked_bank: 'Linked bank account',
  net_income: 'Net income',
} as const;

export interface BudgetCashOutflow {
  on: string;
  source: keyof typeof budgetFundingSources;
  amount_cents: number;
}

export const monthlyFields = {
  opening: 'Cash at start',
  customer_receipts: 'Cash collected from customers',
  other_receipts: 'Other operating receipts',
  fuel_tolls: 'Fuel and tolls',
  crew_pay: 'Driver and helper pay',
  subcontractors: 'Truck-owner and subcontractor payouts',
  repairs: 'Repairs and maintenance',
  overhead: 'Overhead, tax and interest paid',
  equipment_purchases: 'Fleet and equipment purchases',
  asset_sales: 'Cash from asset sales',
  contributions: 'Shareholder cash contributions',
  new_loans: 'New loans received',
  principal_paid: 'Loan principal paid',
  dividends: 'Dividends paid',
  book_cash: 'Reconciled cash per books',
  invoices_issued: 'Invoices issued',
  customer_unpaid: 'Unpaid customer invoices',
  customer_overdue: 'Overdue customer invoices',
  supplier_unpaid: 'Unpaid supplier and truck-owner bills',
  supplier_overdue: 'Overdue supplier and truck-owner bills',
};

export const weeklyFields = {
  customer_receipts: 'Expected customer payments',
  other_receipts: 'Other cash receipts',
  fuel_tolls_crew: 'Fuel, tolls and crew pay',
  subcontractors: 'Truck-owner and subcontractor payouts',
  other_payments: 'Repairs, overhead and other payments',
  principal_equipment: 'Loan principal and fleet purchases',
};

export type MonthField = keyof typeof monthlyFields;
export type WeekField = keyof typeof weeklyFields;
type Month<T> = Record<MonthField, T> & { month: string };
type Week<T> = Record<WeekField, T>;

interface CashReportInputs<T> {
  version: number;
  reserve: T;
  delayed_receipt: T;
  first_week_ending: string;
  months: Month<T>[];
  weeks: Week<T>[];
}

export interface CashReport extends CashReportInputs<number> {
  published_at: string;
}

export type CashReportDraft = CashReportInputs<number | null>;

export function summarizeCash(report: CashReport, budgetDisbursements: readonly BudgetCashOutflow[] = []) {
  const months = report.months.map((month) => {
    const operations =
      month.customer_receipts +
      month.other_receipts -
      month.fuel_tolls -
      month.crew_pay -
      month.subcontractors -
      month.repairs -
      month.overhead;
    const equipment = month.asset_sales - month.equipment_purchases;
    const funding = month.contributions + month.new_loans - month.principal_paid - month.dividends;
    const change = operations + equipment + funding;
    const closing = month.opening + change;
    return {
      ...month,
      operations,
      equipment,
      funding,
      change,
      closing,
      difference: closing - month.book_cash,
    };
  });

  let closing = months[1].closing;
  const forecastDisbursements = budgetDisbursements.filter(({ on }) => on.slice(0, 7) > months[1].month);
  let previousWeekEnd = '';
  const weeks = report.weeks.map((week, index) => {
    const ending = new Date(report.first_week_ending + 'T00:00:00Z');
    ending.setUTCDate(ending.getUTCDate() + index * 7);
    const weekEnd = ending.toISOString().slice(0, 10);
    const budgetOutflow = forecastDisbursements.reduce((amount, entry) =>
      entry.on > previousWeekEnd && entry.on <= weekEnd ? amount + entry.amount_cents : amount, 0);
    previousWeekEnd = weekEnd;
    const change =
      week.customer_receipts +
      week.other_receipts -
      week.fuel_tolls_crew -
      week.subcontractors -
      week.other_payments -
      week.principal_equipment - budgetOutflow;
    closing += change;
    return {
      ...week,
      ending,
      budgetOutflow,
      change,
      onSchedule: closing,
      delayed: closing - (index < 2 ? report.delayed_receipt : 0),
    };
  });
  const onScheduleLow = Math.min(...weeks.map((week) => week.onSchedule));
  const delayedLow = Math.min(...weeks.map((week) => week.delayed));
  return {
    months,
    weeks,
    onScheduleLow,
    delayedLow,
    onScheduleShortfall: Math.max(0, report.reserve - onScheduleLow),
    delayedShortfall: Math.max(0, report.reserve - delayedLow),
  };
}

const pesos = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
const amount = (cents: number) => pesos.format(cents / 100);

function direction(change: number) {
  if (!change) return 'was unchanged';
  return (change > 0 ? 'rose by ' : 'fell by ') + amount(Math.abs(change));
}

export function cashExplanations(cash: ReturnType<typeof summarizeCash>, reserve: number) {
  const months = cash.months.map((month, i) => {
    const prior = cash.months[i - 1];
    const base = prior?.closing ?? month.opening;
    const gap = month.opening - base;
    const context = prior ? 'from the previous close' : 'from the opening balance';
    const causes = [
      ['Operations', month.operations],
      ['Fleet and equipment', month.equipment],
      ['Funding and repayments', month.funding],
      ['Opening balance adjustment', gap],
    ] as const;
    const parts = causes.filter(([, value]) => value !== 0).map(([name, value]) =>
      name + (value > 0 ? ' added ' : ' reduced cash by ') + amount(Math.abs(value)) + '.');
    return {
      summary: 'Cash ' + direction(month.closing - base),
      detail: ['Cash ' + direction(month.closing - base) + ' ' + context + '.', ...parts].join(' '),
    };
  });
  const weeks = cash.weeks.map((week, i) => {
    const receipts = week.customer_receipts + week.other_receipts;
    const difference = week.onSchedule - week.delayed;
    const prior = cash.weeks[i - 1];
    const lines = [
      'If paid on time, we expect ' + amount(receipts) + ' in and ' + amount(receipts - week.change) + ' out.',
    ];
    if (week.budgetOutflow) lines.push('That includes ' + amount(week.budgetOutflow) + ' in budget releases.');
    if (difference > 0) {
      lines.push('A delay leaves ' + amount(difference) + ' less cash this week.');
    } else if (prior && prior.onSchedule > prior.delayed) {
      lines.push('The late payment of ' + amount(prior.onSchedule - prior.delayed) + ' is forecast to arrive this week.');
    }
    if (week.onSchedule < reserve) {
      lines.push('Even on schedule, cash is ' + amount(reserve - week.onSchedule) + ' below the reserve target.');
    } else if (week.delayed < reserve) {
      lines.push('The delay puts cash ' + amount(reserve - week.delayed) + ' below the reserve target.');
    }
    return {
      summary: 'If paid on time · ' + (week.change === 0 ? 'No change' :
        (week.change > 0 ? 'Up\u00a0' : 'Down\u00a0') + amount(Math.abs(week.change))),
      detail: lines.join(' '),
    };
  });
  return { months, weeks };
}
