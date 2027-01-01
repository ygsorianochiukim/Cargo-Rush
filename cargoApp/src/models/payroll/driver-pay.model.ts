export type DriverPay = {
  month: string;
  payslips: DriverPayslip[];
  cutoffs: DriverTripCutoff[];
  loans: DriverLoanEntry[];
  store: {
    balance_cents: number;
    entries: DriverStoreEntry[];
  };
};

export type DriverPayslip = {
  id: string;
  reference: string;
  cutoff: string;
  status: 'approved' | 'paid';
  pay_date: string | null;
  gross_cents: number;
  deductions_cents: number;
  net_cents: number;
  deductions: { label: string; amount_cents: number }[];
};

export type TripCutoffMonth = {
  month: string;
  previous_month: string | null;
  next_month: string | null;
  cutoffs: DriverTripCutoff[];
};

export type DriverTripCutoff = {
  label: string;
  end: string;
  trips: {
    id: string;
    reference: string;
    on: string;
    origin: string;
    destination: string;
    plate: string | null;
    assignment_role?: 'driver' | 'helper';
    counted: boolean | null;
    pay_cents: number | null;
    paid_on_run: string | null;
    paid_on_run_status: string | null;
    start_odometer_km?: number | null;
    end_odometer_km?: number | null;
  }[];
};

export type DriverLoanEntry = {
  id: string;
  kind: 'loan' | 'cash_advance';
  amount_cents: number;
  note: string | null;
  cutoff: string;
};

export type DriverStoreEntry = {
  id: string;
  kind_label: string;
  signed_cents: number;
  description: string | null;
  outlet: string | null;
  on: string | null;
  from_payroll: boolean;
};
