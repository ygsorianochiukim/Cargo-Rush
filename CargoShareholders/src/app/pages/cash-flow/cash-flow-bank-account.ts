export interface CashFlowBankOption {
  id: string;
  name: string;
  provider: string | null;
  last_four: string | null;
}

export interface CashFlowBankAccount extends Omit<CashFlowBankOption, 'id' | 'name'> {
  id: string | null;
  name: string | null;
  remaining_balance_cents: number | null;
  cash_on_hand_cents?: number | null;
  checking_balance_cents?: number | null;
  coop_balance_cents?: number | null;
  savings_balance_cents?: number | null;
  company_fund_cents?: number;
  fund_version?: number;
  balance_recorded_at: string | null;
}
