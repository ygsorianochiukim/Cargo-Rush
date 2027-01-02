import { StatusValue } from '../shared/status.model';
import { Timestamped } from '../shared/envelope.model';

import { BillingCutoff } from '../billing/billing.model';

export interface DeliveryLog extends Timestamped {
  billing_cutoff?: BillingCutoff | null;
  id: string;
  trip_id: string;
  reference: string | null;
  customer: string | null;
  destination: string | null;
  driver_name: string | null;
  helper_names: string[];
  delivered_at: string | null;
  dispatch_slip_number?: string | null;
  demurrage_minutes?: number | null;
  drop_count?: number | null;
  stripping_box_count?: number | null;
  stripping_rate_cents?: number | null;
  end_odometer_km: number | null;
  end_odometer_from_photo: boolean;
  pod_ref: string | null;
  receiver_name: string | null;
  fuel_litres: number | null;
  toll_cents?: number | null;
  toll_receipt_no?: string | null;
  fuel_cost_cents: number | null;
  fuel_paid_by_owner?: boolean;
  payment_source_id: string | null;
  payment_source_label: string | null;
  currency: string | null;
  status: StatusValue;
}

export interface DeliveryFuelPayload {
  filled_on: string;
  litres: number | null;
  amount_cents: number | null;
  paid_by_owner: boolean;
  receipt_no?: string | null;
  payment_source_id: string | null;
  note: string | null;
}

export interface DeliveryFuelEntry extends DeliveryFuelPayload {
  id: string | null;
  payment_source_label: string | null;
  recorded_as_expense: boolean;
}

export interface DeliveryReport {
  pending: number;
  active: number;
  complete: number;
  cancelled: number;
}
