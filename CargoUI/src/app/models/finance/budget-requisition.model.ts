export type BudgetRequisitionStatus = 'pending' | 'approved' | 'declined';
export type BudgetDecision = Exclude<BudgetRequisitionStatus, 'pending'>;

export interface BudgetRequisitionPayload {
  title: string;
  purpose: string;
  amount_cents: number;
  needed_on: string | null;
}

export interface BudgetRequisition extends BudgetRequisitionPayload {
  id: string;
  status: BudgetRequisitionStatus;
  requested_by: number | null;
  requester_name: string | null;
  reviewer_name: string | null;
  decided_at: string | null;
  decision_note: string | null;
  can_approve: boolean;
  can_decline: boolean;
  can_link_employee: boolean;
  created_at: string;
}
