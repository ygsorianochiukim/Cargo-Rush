import { StatusValue } from '../shared/status.model';
import { CashFlowSource } from '../finance/cash-flow-source.model';
import { Timestamped } from '../shared/envelope.model';

export type InvoiceDirection = 'receivable' | 'payable';
export type TripBillingStatus = 'pending' | 'billed' | 'paid';

export interface BillingCutoff {
  start: string;
  end: string;
  billing_from: string;
  billing_to: string;
  payment_target: string;
}

export interface AwaitingDeliveryTrip {
  id: string;
  reference: string;
  customer_id: string;
  customer: string;
  origin: string;
  destination: string;
  status: StatusValue;
  scheduled_at: string | null;
  scheduled_cutoff: BillingCutoff | null;
  price_cents: number | null;
  currency: string;
}

export interface Invoice extends Timestamped {
  id: string;
  number: string;
  billing_number?: string | null;
  customer: string;
  customer_id: string | null;
  payee: string | null;
  issued_at: string;
  due_at: string;

  net_amount_cents: number;
  vat_cents: number;
  amount_cents: number;
  withholding_cents: number;
  due_cents: number;

  taxable_base_cents: number;

  paid_cents: number;
  balance_cents: number;

  vat_rate_bp: number;
  withholding_rate_bp: number;
  vat_treatment: VatTreatment | null;
  vat_label: string | null;

  currency: string;
  direction: InvoiceDirection;
  status: StatusValue;
  trip_id: string | null;
  dispatch_slip_number?: string | null;
  drop_count?: number | null;
  drop_fee_cents?: number;
  stripping_box_count?: number | null;
  stripping_rate_cents?: number | null;
  stripping_fee_cents?: number;
  trip_reference: string | null;
  trip_zone?: { code: string; name: string } | null;
  trip_diesel_price_cents?: number | null;
  trip_fuel_paid_by_owner?: boolean;
  billing_cutoff: BillingCutoff | null;
  billing_status: TripBillingStatus | null;
  paid_at: string | null;
}

export type VatTreatment = 'vatable' | 'zero_rated' | 'exempt';

export interface Payment extends Timestamped {
  id: string;
  customer_id: string | null;
  customer_name: string | null;
  direction: InvoiceDirection;
  amount_cents: number;
  currency: string;
  paid_on: string;
  method: string;
  reference: string | null;
  notes: string | null;
  allocated_cents: number;
  unallocated_cents: number;
  allocations?: { invoice_id: string; invoice_number: string | null; amount_cents: number }[];
  recorded_by: string | null;
}

export interface PaymentPayload {
  currency?: string;
  funding_source?: CashFlowSource;
  budget_subcategory?: string;
  customer_id?: string | null;
  direction?: InvoiceDirection;
  amount_cents: number;
  paid_on: string;
  method?: string;
  reference?: string | null;
  notes?: string | null;
  allocations?: { invoice_id: string; amount_cents: number }[];
}

export interface AgingBuckets {
  current: number;
  '1_30': number;
  '31_60': number;
  '61_90': number;
  over_90: number;
}

export interface Aging {
  buckets: AgingBuckets;
  total_cents: number;
  by_counterparty: (AgingBuckets & { counterparty: string; total_cents: number })[];
  currency: string;
}

export interface InvoicePayload {
  number: string;
  customer_id?: string | null;
  payee?: string | null;
  issued_at: string;
  due_at: string;
  amount_cents: number;
  currency?: string;
  direction: InvoiceDirection;
  status?: StatusValue;
}

export interface BillingTotals {
  receivable_cents: number;
  payable_cents: number;
  net_position_cents: number;
  collected_cents: number;
  currency: string;
}
