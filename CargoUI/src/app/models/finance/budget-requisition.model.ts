export type BudgetRequisitionStatus = 'pending' | 'approved' | 'declined';
export type BudgetDecision = Exclude<BudgetRequisitionStatus, 'pending'>;
export type BudgetFundingSource = 'cash_on_hand' | 'savings' | 'linked_bank' | 'shareholder_funds' | 'net_income';
export type FundTransferDestination = 'checking' | 'cash_on_hand' | 'coop';

export interface BudgetRequisitionPayload {
  title: string;
  purpose: string;
  amount_cents: number;
  needed_on: string | null;
  transfer_destination?: FundTransferDestination | null;
  budget_subcategory?: string | null;
}

export interface BudgetRequisition extends BudgetRequisitionPayload {
  id: string;
  status: BudgetRequisitionStatus;
  requested_by: number | null;
  requester_name: string | null;
  reviewer_name: string | null;
  decided_at: string | null;
  decision_note: string | null;
  discord_posted: boolean;
  reapplied_from_id: string | null;
  can_reapply: boolean;
  disbursed_at: string | null;
  disbursement_cancelled_at: string | null;
  funding_source: BudgetFundingSource | null;
  payment_reference: string | null;
  received_at: string | null;
  can_receive: boolean;
  can_add_receipt_reference: boolean;
  can_approve: boolean;
  can_decline: boolean;
  can_link_employee: boolean;
  created_at: string;
}
