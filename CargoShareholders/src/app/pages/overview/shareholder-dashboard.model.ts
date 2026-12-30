import type { ReportRange } from '../../shared/report-period-picker';
import type { CashFlowBankAccount } from '../cash-flow/cash-flow-bank-account';

export interface AccountGroup {
  group: string;
  total_cents: number;
  accounts: { id: string; code: string; name: string; balance_cents: number }[];
}

export interface AccountSection {
  groups: AccountGroup[];
  total_cents: number;
}

export interface Shareholding {
  name: string;
  shares: number;
}

export interface ShareRegister {
  version: number;
  holdings: Shareholding[];
  purchased_holdings?: Shareholding[];
  updated_at: string | null;
  total_shares: number;
}

export interface BillingTotals {
  billed_cents: number;
  collected_cents: number;
  supplier_payments_cents: number;
}

export interface AssetTotals {
  count: number;
  cost_cents: number;
  missing_cost_count: number;
}

export interface InvoiceSummary {
  issued_cents: number;
  applied_cents: number;
  outstanding_cents: number;
  open_count: number;
  overdue_cents: number;
}

export interface ShareholderDashboard {
  invoices?: InvoiceSummary;
  asset_register: AssetTotals;
  today: string;
  cutoff: ReportRange | null;
  recent_cutoffs: ReportRange[];
  receivables_cents: number;
  income: {
    range: ReportRange;
    revenue: AccountSection;
    expenses: AccountSection;
    cost_of_services_cents: number | null;
    gross_profit_cents: number | null;
    net_income_cents: number;
    gross_margin_pct: number | null;
    net_margin_pct: number | null;
  };
  previous: {
    invoices?: InvoiceSummary;
    revenue?: AccountSection;
    expenses?: AccountSection;
    range: ReportRange;
    revenue_cents: number;
    expenses_cents: number;
    gross_profit_cents: number | null;
    receivables_cents: number;
    net_income_cents: number;
  };
  balance_sheet: {
    as_of: string;
    assets: AccountSection;
    liabilities: AccountSection;
    equity: AccountSection & { earnings_not_closed_cents: number };
    balanced: boolean;
  };
  billing: BillingTotals;
  share_register: ShareRegister;
  cash_flow_account: CashFlowBankAccount | null;
  can_edit_cash_flow_account: boolean;
}
