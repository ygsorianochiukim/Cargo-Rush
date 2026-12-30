export interface Envelope<T> {
  data: T;
  meta?: Record<string, unknown>;
}

export interface ListMeta {
  page: number;
  per_page: number;
  total: number;
}

export interface ApiError {
  message: string;
  errors?: Record<string, string[]>;
}

export interface ListQuery {
  document_company?: string;
  number?: string;
  before?: number;
  page?: number;
  type?: string;
  per_page?: number;
  channel?: string;
  attribution?: string;
  draft_id?: string;
  status?: string | string[];
  search?: string;
  sort?: string;
  from?: string;
  to?: string;
  driver_id?: string;
  role?: string;
  vehicle_id?: string;
  customer_id?: string;
  truck_id?: string;
  direction?: string;
  days?: number;
  category_id?: string;
  trip_id?: string;
  supplier_id?: string;
  costed?: boolean | number;
  position?: string;
  department?: string;
  employment_type?: string;
  has_account?: boolean | number;
  stage?: string | string[];
  open?: boolean | number;
  active?: boolean | number;
  granularity?: 'daily' | 'weekly' | 'monthly';
  category?: string;
  account_id?: string;
  as_of?: string;
  month?: string;
  year?: number;
  period?: string;
  date?: string;
  cutoff?: string;
  basis?: 'owner' | 'payroll';
  kind?: string;
  payment_source_id?: string;
  vatable?: boolean | number;
}

export interface Timestamped {
  created_at?: string | null;
  updated_at?: string | null;
}
