import { Timestamped } from '../shared/envelope.model';
import type { FundRelease } from '../finance/cash-flow-source.model';

export type PayRunStatus = 'draft' | 'approved' | 'paid';

export type PayrollScope = 'office' | 'crew';

export interface PayslipHiredOut {
  plate: string | null;
  arrangement: string;
  arrangement_label: string;
  from: string;
  to: string;
}

export interface CrewPayRosterRow {
  employee_id: string;
  driver_id: string;
  employee_no: string | null;
  name: string;
  role: 'driver' | 'helper';
  role_label: string;
  status: string | null;
  pay_basis: 'monthly' | 'daily' | 'per_trip';
  pay_basis_label: string;
  rate_cents: number;
  holding_plate: string | null;
  holding_arrangement_label: string | null;
  holding_since: string | null;
  last_cutoff: { label: string; trips: number; days: number };
}

export interface CrewPayTripRow {
  id: string;
  reference: string;
  on: string;
  origin: string;
  destination: string;
  plate: string | null;
  seat: 'driver' | 'helper';
  salary_cents: number | null;
  pay_cents: number | null;
  driver_allowance_cents: number;
  helper_allowance_cents: number;
  counted: boolean;
  withheld_reason: string | null;
  paid_on_run: string | null;
  paid_on_run_status: PayRunStatus | null;
}

export interface CrewPaySheetDay {
  on: string;
  truck: string | null;
  salary_cents: number;
  seat: 'driver' | 'helper';
  counted: boolean;
}

export interface CrewPayCutoff {
  label: string;
  short: string;
  start: string;
  end: string;
  pay_basis: 'monthly' | 'daily' | 'per_trip';
  pay_basis_label: string;
  rate_cents: number;
  trips: CrewPayTripRow[];
  sheet_days: CrewPaySheetDay[];
  counted_trips: number;
  withheld_trips: number;
  counted_days: number;
  expected_cents: number;
  trip_salary_cents: number;
  held_whole_cutoff: boolean;
  hired_out: PayslipHiredOut[];
  run: {
    id: string;
    reference: string;
    status: PayRunStatus;
    on_run: boolean;
    basic_cents: number | null;
    gross_cents: number | null;
    deductions_cents: number | null;
    deductions: { label: string; amount_cents: number }[];
    net_cents: number | null;
    trips: number | null;
    days_worked: number | null;
    agrees: boolean | null;
  } | null;
}

export interface CrewPayReport {
  employee: {
    employee_id: string;
    driver_id: string | null;
    employee_no: string | null;
    name: string;
    role_label: string;
    pay_basis: 'monthly' | 'daily' | 'per_trip';
    pay_basis_label: string;
    rate_cents: number;
  };
  from: string;
  to: string;
  cutoffs: CrewPayCutoff[];
  historical_runs: (NonNullable<CrewPayCutoff['run']> & { start: string; end: string; label: string })[];
  totals: { trips: number; withheld_trips: number; days: number; expected_cents: number; trip_salary_cents: number };
}

export interface CrewTripRecord {
  pay_basis_label: string | null;
  recorded_cents: number | null;
  id: string;
  reference: string;
  period: string;
  status: string;
  basic_cents: number;
  trips: PayslipTrip[];
}

export interface PayslipTrip {
  id: string;
  reference: string;
  origin: string;
  destination: string;
  plate: string | null;
  seat: 'driver' | 'helper';
  salary_cents?: number | null;
  on: string | null;
}

export interface CrewCutoffSalary {
  active_employee?: boolean;
  crew_roles?: ('driver' | 'helper')[];
  employee_id: string;
  driver_id: string;
  employee_no: string | null;
  name: string;
  role_label: string;
  pay_basis_label: string;
  trips: CrewPayTripRow[];
  recorded_cents: number | null;
  trip_pay_cents: number | null;
  scheduled_debt_due_cents?: number;
  run: { reference: string; status: PayRunStatus; basic_cents?: number; net_cents: number } | null;
  mart?: {
    cutoff_balance_cents: number;
    later_balance_cents: number;
    deduction_cents: number;
    pending_transfer_cents: number;
    transferred_cents: number;
  };
}

export interface PayRunStatutory {
  sss: number;
  philhealth: number;
  pagibig: number;
  withholding_tax: number;
  other: number;
}

export interface PayRunEmployerContributions {
  sss: number;
  ec: number;
  philhealth: number;
  pagibig: number;
  total: number;
}

export type DebtKind = 'cash_advance' | 'loan' | 'other';

export interface DeductionPlan {
  mart_cents: number;
  payments: { id: string; amount_cents: number }[];
}

export interface DeductionOptions {
  manual: boolean;
  limit_cents: number;
  mart_cents: number;
  items: {
    id: string;
    kind: DebtKind;
    label: string;
    due: string;
    balance_cents: number;
    interest_cents: number;
    selected_cents: number;
  }[];
}

export interface PayRunLine {
  deduction_options?: DeductionOptions | null;
  id: string;
  employee_id: string;
  employee_no: string | null;
  name: string;
  position: string | null;

  crew: boolean;
  crew_role?: 'driver' | 'helper' | null;

  pay_basis: 'monthly' | 'daily' | 'per_trip';
  pay_basis_label: string;
  days_worked: number;
  sheet_days: number;
  trips: number;
  trip_details: PayslipTrip[] | null;
  hired_out: PayslipHiredOut[];

  basic_cents: number;
  allowance_cents: number;
  overtime_cents: number;
  adjustments_cents: number;
  adjustment_note: string | null;

  component_earnings_cents: number;
  component_deductions_cents: number;
  components: PayslipComponent[];

  sss_cents: number;
  philhealth_cents: number;
  pagibig_cents: number;

  sss_enrolled: boolean;
  philhealth_enrolled: boolean;
  pagibig_enrolled: boolean;

  withholding_tax_cents: number;
  withholding_tax_enabled?: boolean;

  employer_sss_cents: number;
  employer_ec_cents: number;
  employer_philhealth_cents: number;
  employer_pagibig_cents: number;
  employer_contributions_cents: number;
  other_deductions_cents: number;
  store_deduction_cents: number;
  debt_carried_forward_cents?: number;
  crew_loan?: {
    request_status?: 'pending' | 'configured';
    issued_at_setup?: boolean;
    mart_through?: string;
    principal_cents: number; mart_cents: number; interest_cents: number; total_cents: number;
    term: number; rate_bp: number; payments: { amount_cents: number; interest_cents: number }[];
  } | null;
  mart_pending_transfer_cents?: number;
  mart_transferred_cents?: number;
  debt_limit_exceeded?: boolean;
  store_outstanding_cents?: number | null;
  store_available_cents?: number | null;
  store_reserved_cents?: number | null;
  store_carry_forward_cents?: number | null;
  deduction_note: string | null;

  zero_explanation: string | null;

  gross_cents: number;
  deductions_cents: number;
  net_cents: number;
}

export interface StoreCredit {
  id: string;
  employee_id: string;
  kind: 'charge' | 'payment' | 'loan_transfer';
  kind_label: string;
  sign: number;
  amount_cents: number;
  signed_cents: number;
  description: string | null;
  outlet: string | null;
  charged_on: string;
  pay_run_line_id: string | null;
  mart_loan_transition_id?: string | null;
  from_payroll: boolean;
  from_emart?: boolean;
  emart_receipt?: {
    items: { name: string; barcode: string | null; price_cents: number; quantity: number }[];
    authorization: string;
    authorized_at: string;
    authorized_by: string;
  } | null;
  recorded_by: string | null;
  notes: string | null;
}

export interface StoreCreditEmployee {
  id: string;
  employee_no: string;
  full_name: string;
  balance_cents: number;
}

export interface StoreCreditState {
  crew_loan_term?: number | null;
  rows: StoreCredit[];
  balance_cents: number;
  mart_loan_term?: number | null;
  debt_transactions?: PayrollDebtTransaction[];
  mart_loan_transitions?: MartLoanTransition[];
}

export interface PayrollDebtTransaction {
  id: string;
  kind: 'loan' | 'cash_advance';
  amount_cents: number;
  period_end: string;
  note: string | null;
  loan_interest_cents: number | null;
  payroll_status: string | null;
  payroll_reference: string | null;
  collected_cents?: number;
  converted_cents?: number;
}

export interface MartLoanTransition {
  combined_principal_cents?: number | null;
  id: string;
  created_at: string;
  recorded_by: string | null;
  source_reference: string;
  cutoff_end: string;
  principal_cents: number;
  deduction_limit_cents: number;
  scheduled_debt_cents: number;
  loan_term: number;
  loan_rate_bp: number;
  first_cutoff_end: string;
  total_repayment_cents: number;
}

export interface StoreCreditPayload {
  kind?: 'charge' | 'payment';
  amount_cents: number;
  description?: string | null;
  outlet?: string | null;
  charged_on?: string;
  notes?: string | null;
}

export interface PayslipComponent {
  id: string;
  pay_component_id: string | null;
  name: string;
  kind: PayComponentKind;
  sign: string;
  taxable: boolean;
  amount_cents: number;
  added_by_hand: boolean;
  scheduled_debt?: boolean;
  loan_interest_cents?: number;
  debt_kind?: DebtKind | null;
  cutoff_deduction_id?: string | null;
}

export interface PayRun extends Timestamped {
  id: string;
  reference: string;
  scope: PayrollScope;
  scope_label: string;

  period_start: string;
  period_end: string;
  period_label: string;
  pay_date: string;

  status: PayRunStatus;
  approved_at: string | null;
  approved_by_name: string | null;
  paid_at: string | null;

  owed_to_agencies_cents: number;
  remittance_due_on: string;
  remitted_on: string | null;
  remittance_no: string | null;
  remittance_reference: string | null;

  journal_entry_id: string | null;
  journal_reference: string | null;

  is_first_cutoff: boolean;
  deduct_on: 'split' | 'first' | 'second';
  deduct_on_label: string;
  deduct_on_detail: string;
  carries_contributions: boolean;

  staff_count: number;
  gross_cents: number;
  deductions_cents: number;
  net_cents: number;
  statutory: PayRunStatutory;
  employer_contributions: PayRunEmployerContributions;
  currency: string;

  can_edit: boolean;
  can_approve: boolean;
  can_pay: boolean;
  mart_conversion_enabled?: boolean;
  crew_loan_term?: number | null;

  notes: string | null;

  lines: PayRunLine[];
}

export interface PayPeriodOption {
  half: 'first' | 'second' | 'month';
  index: number;
  start: string;
  end: string;
  label: string;
  release: string;
  fixed_pay_date?: boolean;
  short: string;
  cutoff: string;
  days: number;
  suggested: boolean;
}

export interface CrewTripMember {
  id: string;
  name: string;
  salary_cents: number | null;
}

export interface CrewCutoffTrip {
  id: string;
  reference: string;
  on: string;
  origin: string | null;
  destination: string | null;
  plate: string | null;
  driver: CrewTripMember | null;
  helpers: CrewTripMember[];
}

export type CrewDeductionKind = 'loan' | 'cash_advance' | 'other';

export interface PayrollDeductionSettings {
  crew_loan_term?: number | null;
  loan_max_cutoffs: number;
  loan_max_amount_cents: number;
  loan_rates: { term: number; rate_bp: number }[];
  cash_advance_max_amount_cents: number;
  apply_crew_cash_advances: boolean;
  mart_loan_term?: number | null;
}

export interface CrewCutoffDeduction {
  disbursement?: Pick<FundRelease, 'funding_source' | 'budget_subcategory'> | null;
  committed_cents?: number | null;
  converted_cents?: number;
  id: string;
  employee_id: string;
  kind: CrewDeductionKind;
  amount_cents: number;
  note: string | null;
  loan_term?: number | null;
  loan_rate_bp?: number | null;
  loan_interest_cents?: number | null;
  installment_number?: number | null;
  employee?: { driver_id: string | null; first_name: string; last_name: string; position?: string | null } | null;
}

export interface PayRunPayload {
  scope?: PayrollScope;
  period_start: string;
  period_end: string;
  pay_date: string;
}

export interface PayRunLinePayload {
  deduction_plan?: DeductionPlan | null;
  allowance_cents?: number;
  overtime_cents?: number;
  adjustments_cents?: number;
  adjustment_note?: string | null;
  sss_cents?: number;
  philhealth_cents?: number;
  pagibig_cents?: number;
  withholding_tax_cents?: number;
  withholding_tax_enabled?: boolean;
  other_deductions_cents?: number;
  deduction_note?: string | null;
}

export interface PayrollCalendar {
  cutoff_days: number[];
  runs_per_month: number;
  description: string;
  day_labels: string[];
  release_lag_days: number;
  example_periods: (Omit<PayPeriodOption, 'suggested'> & {
    release_on: string;
  })[];
}

export type PayComponentKind = 'earning' | 'deduction';

export type PayComponentBasis = 'fixed' | 'percent_of_basic';

export type PayComponentSchedule = 'each_run' | 'monthly_split' | 'first_cutoff' | 'second_cutoff';

export interface PayComponent extends Timestamped {
  id: string;
  name: string;

  kind: PayComponentKind;
  kind_label: string;
  sign: string;

  basis: PayComponentBasis;
  basis_label: string;
  amount_cents: number;
  rate_bp: number;

  schedule: PayComponentSchedule;
  schedule_label: string;
  schedule_detail: string;
  is_monthly: boolean;

  taxable: boolean;

  status: string;
  position: number;
  notes: string | null;
  currency: string;

  assignment_count?: number;
}

export interface EmployeePayComponent extends Timestamped {
  id: string;
  employee_id: string;
  pay_component_id: string;
  component: PayComponent | null;

  amount_cents: number | null;
  rate_bp: number | null;

  effective_amount_cents: number | null;
  effective_rate_bp: number | null;
  overrides_amount: boolean;

  effective_from: string;
  effective_to: string | null;

  status: string;
  notes: string | null;
  currency: string;
}

export interface PayComponentPayload {
  name?: string;
  kind?: PayComponentKind;
  basis?: PayComponentBasis;
  amount_cents?: number;
  rate_bp?: number;
  schedule?: PayComponentSchedule;
  taxable?: boolean;
  status?: string;
  position?: number;
  notes?: string | null;
}

export interface EmployeePayComponentPayload {
  employee_id?: string;
  pay_component_id?: string;
  amount_cents?: number | null;
  rate_bp?: number | null;
  effective_from?: string;
  effective_to?: string | null;
  status?: string;
  notes?: string | null;
}

export type CutoffRequestStatus = 'pending' | 'approved' | 'declined' | 'withdrawn';

export interface PayrollCutoffRequest extends Timestamped {
  id: string;

  cutoff_days: number[];
  calendar: PayrollCalendar;
  summary: string;

  payroll_deduct_on: 'split' | 'first' | 'second' | null;
  payroll_deduct_on_label: string | null;

  reason: string;

  status: CutoffRequestStatus;
  requested_by_name: string | null;
  decided_by_name: string | null;
  decided_at: string | null;
  decision_note: string | null;

  previous_cutoff_days: number[] | null;

  current_calendar?: PayrollCalendar;
  already_in_force?: boolean;
  blocked_reason?: string | null;
}

export interface PayrollCutoffRequestPayload {
  cutoff_days: number[];
  payroll_deduct_on?: 'split' | 'first' | 'second' | null;
  reason: string;
}
