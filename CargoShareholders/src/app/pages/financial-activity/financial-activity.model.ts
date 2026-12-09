import type { ReportRange } from '../../shared/report-period-picker';

export type FinancialRecordType = 'receivables' | 'payables' | 'expenses' | 'payments';

export interface FinancialRecord {
  key: string;
  reference: string;
  invoice_references?: string[];
  category: string;
  date: string | null;
  due_date?: string | null;
  amount_cents: number;
  currency: string;
  status: string;
  processing_cents?: number;
}

export interface FinancialActivity {
  today: string;
  range: ReportRange;
  updated_at: string;
  records: FinancialRecord[];
  page: number;
  per_page: number;
  total: number;
  last_page: number;
  has_more: boolean;
}
