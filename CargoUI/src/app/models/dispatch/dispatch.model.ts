import { StatusValue } from '../shared/status.model';
import { Timestamped } from '../shared/envelope.model';

import { BillingCutoff } from '../billing/billing.model';

export interface DispatchRecord extends Timestamped {
  billing_cutoff?: BillingCutoff | null;
  id: string;
  trip_id: string;
  reference: string | null;
  vehicle_id: string | null;
  vehicle_plate: string | null;
  dispatched_at: string;
  location: string;
  arrived_at: string | null;
  status: StatusValue;
}
