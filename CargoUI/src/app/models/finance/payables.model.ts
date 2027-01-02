import { CashFlowSource } from './cash-flow-source.model';

export interface PayableHistoryRow {
  document_id?: string | null;
  id: string;
  date: string;
  category: string;
  reference: string;
  detail: string | null;
  source: string;
  budget_subcategory?: string | null;
  status: 'Paid' | 'Reversal' | 'In transit';
  amount_cents: number;
  currency: string;
}

export interface Payables {
  total_cents: number;

  in_flight_cents: number;

  groups: PayableGroup[];
  payroll_drafts?: {
    id: string;
    reference: string;
    label: string;
    period: string;
    planned_pay_date: string | null;
    net_cents: number;
    route: string;
  }[];
}

export interface TruckPayablesCutoff {
  start: string;
  end: string;
  label: string;
  minimum: string | null;
  previous: string | null;
  next: string;
  billing_on: string | null;
  open: boolean;
  total_cents: number;
  owner_payments: OwnerPaymentRow[];
  trucks: {
    id: string;
    plate: string | null;
    label: string | null;
    arrangement: 'owned' | 'rented' | 'rented_share' | 'subcontracted' | null;
    owner_cents: number;
    expense_cents: number;
    supplier_cents: number;
    total_cents: number;
  }[];
}

export interface SubcontractorRate {
  id: string;
  plate: string;
  model: string;
  owner: string | null;
  owner_id: string;
  owner_business_name: string | null;
  owner_phone: string | null;
  share_bp: number;
}

export interface PayableGroup {
  key: 'truckers' | 'truck_owners' | 'rented_trucks' | 'supplier_bills' | 'payroll' | 'other';
  label: string;
  icon: string;
  count: number;
  total_cents: number;
  in_flight_cents: number;
  overdue_count: number;
  lines: PayableLine[];
}

export interface PayableLine {
  id: string;
  name: string;
  detail: string;
  amount_cents: number;
  in_flight_cents: number;
  due_on: string | null;
  overdue: boolean;
  settle_at: string;
  truck_scope?: OwnerTruckScope;
  scheduled?: boolean;
  recorded_on?: string | null;
  is_credit_card_charge?: boolean;
  credit_card_id?: string | null;
  credit_card_label?: string | null;

  trucker_id?: string;
  period_start?: string;
  period_end?: string;
  period_label?: string;
}

export type OwnerCutoffState = 'unpaid' | 'processing' | 'paid' | 'open' | 'nothing';
export type OwnerTruckScope = 'rented_share' | 'subcontracted' | 'mixed';

export interface OwnerRun {
  id: string;
  trip_id: string;
  reference: string | null;
  on: string | null;
  origin: string | null;
  destination: string | null;
  zone: string | null;
  customer: string | null;
  plate: string | null;
  price_cents: number;
  vat_treatment_label: string | null;
  vat_in_price_cents: number;
  gross_cents: number;
  fleet_keeps_bp: number;
  commission_cents: number;
  share_cents: number;
  state: 'unpaid' | 'processing' | 'paid';
  counted: boolean;
  paid_elsewhere: string | null;
  fuel_paid_by_owner?: boolean;
}

export type OwnerCostKind = 'fuel' | 'allowance' | 'wages' | 'maintenance';

export interface OwnerCost {
  kind: OwnerCostKind;
  receipt_no?: string | null;
  source: 'fill' | 'run' | 'job' | 'ledger';
  on: string | null;
  plate: string | null;
  label: string;
  detail: string | null;
  litres: number | null;
  paid_with: string | null;
  cents: number;
}

export interface OwnerSettlement {
  id: string;
  kind: 'payout' | 'adjustment';
  amount_cents: number;
  reference: string | null;
  method: string | null;
  occurred_on: string | null;
  status: string;
}

export interface OwnerPaymentRow {
  id: string;
  name: string;
  plates: string;
  truck_scope: OwnerTruckScope;
  due_on: string;
  state: OwnerCutoffState;
  net_cents: number;
  settlement: OwnerSettlement | null;
}

export interface OwnerCutoff {
  start: string;
  end: string;
  label: string;
  short: string;
  due_on: string;
  state: OwnerCutoffState;
  runs: OwnerRun[];
  runs_count: number;
  costs: OwnerCost[];
  gross_cents: number;
  commission_cents: number;
  share_cents: number;
  paid_elsewhere_cents: number;
  fuel_cents: number;
  allowance_cents: number;
  wages_cents: number;
  maintenance_cents: number;
  costs_cents: number;
  net_cents: number;
  settlement: OwnerSettlement | null;
}

export interface OwnerStatementTruck {
  id: string;
  plate: string;
  arrangement: string;
  arrangement_label: string;
  fleet_keeps_bp: number;
  owner_keeps_bp: number;
}

export interface OwnerStatementOwner {
  id: string;
  name: string;
  business_name: string | null;
  phone: string | null;
  trip_ticket_email?: string | null;
  trip_ticket_cc_email?: string | null;
  billing_email?: string | null;
  billing_cc_email?: string | null;
  plates: string[];
  trucks: OwnerStatementTruck[];
  cutoffs: OwnerCutoff[];
  totals: {
    runs: number;
    gross_cents: number;
    commission_cents: number;
    share_cents: number;
    fuel_cents: number;
    allowance_cents: number;
    wages_cents: number;
    maintenance_cents: number;
    costs_cents: number;
    net_cents: number;
    unpaid_cents: number;
  };
}

export interface OwnerTransaction {
  id: string;
  kind: 'payout' | 'remittance' | 'adjustment';
  kind_label: string;
  description: string;
  amount_cents: number;
  status: string;
  state: 'paid' | 'processing' | 'charged' | 'credited';
  method: string | null;
  reference: string | null;
  note: string | null;
  occurred_on: string | null;
  period_start: string | null;
  period_end: string | null;
  period_label: string | null;
  runs_count: number;
}

export interface OwnerStatement {
  from: string;
  to: string;
  calendar: string;
  owners: OwnerStatementOwner[];
}

export interface OwnerCutoffSettlePayload {
  funding_source?: CashFlowSource;
  budget_subcategory?: string;
  start: string;
  end: string;
  method?: string;
  cleared?: boolean;
  reference?: string | null;
  note?: string | null;
  occurred_on?: string | null;
}
