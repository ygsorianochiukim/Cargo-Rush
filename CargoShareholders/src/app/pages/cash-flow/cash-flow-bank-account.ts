export interface CashFlowBankOption {
  id: string;
  name: string;
  provider: string | null;
  last_four: string | null;
}

export interface CashFlowBankAccount extends CashFlowBankOption {
  remaining_balance_cents: number | null;
  balance_recorded_at: string | null;
}
