export type CashFlowSource = 'checking' | 'cash_on_hand' | 'savings';

export const accountLabels: Record<CashFlowSource, string> = {
  checking: 'Checking', cash_on_hand: 'Cash on Hand', savings: 'Savings',
};

export type TreasuryAccount = CashFlowSource | 'coop';
export const treasuryLabels: Record<TreasuryAccount, string> = { ...accountLabels, coop: 'COOP' };

export type BudgetCategories = Record<CashFlowSource, string[]>;

export interface TreasuryDay {
  date: string;
  balance_cents: number;
  inflow_cents: number;
  outflow_cents: number;
  entries: number;
}

export interface TreasuryMovement {
  id: number;
  kind: string;
  category: string | null;
  posted_at: string;
  amount_cents: number;
  net_cents: number;
  accounts: TreasuryAccount[];
}

export interface TreasuryDashboard {
  total_cents: number;
  can_link_discord?: boolean;
  actions?: {
    label: string;
    path: string;
    count: number;
    tab?: string | null;
    cutoff?: string | null;
    overdue?: number;
    amount_cents?: number;
    currency?: string;
  }[];
  history: TreasuryDay[];
  periods: {
    days: number;
    inflow_cents: number;
    outflow_cents: number;
    previous_inflow_cents: number;
    previous_outflow_cents: number;
    change_cents: number;
  }[];
  recent: TreasuryMovement[];
  accounts: {
    source: TreasuryAccount;
    balance_cents: number;
    unallocated_cents: number;
    shortfall_cents: number;
    categories: {
      name: string;
      historical: boolean;
      funded_cents: number;
      spent_cents: number;
      available_cents: number;
      over_budget_cents: number;
    }[];
  }[];
}

export interface PaymentFunding {
  funding_source: CashFlowSource;
  budget_subcategory: string;
}

export interface FundRelease {
  funding_source: TreasuryAccount;
  budget_subcategory: string;
  payment_reference: string;
}
