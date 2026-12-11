export interface ShareAvailability {
  authorized_shares: number | null;
  available_shares: number;
  issued_shares: number;
  unit_price_cents: number | null;
}

export interface SharePurchase {
  id: string;
  buyer_name: string;
  company_name: string;
  shares: number;
  unit_price_cents: number;
  total_cents: number;
  status: 'pending' | 'completed' | 'rejected';
  payment_reference: string | null;
  requested_at: string;
  decided_at: string | null;
  certificate_number: string | null;
}

export interface SharesReport {
  availability: ShareAvailability;
  purchases: SharePurchase[];
  page: number;
  per_page: number;
  total: number;
}
