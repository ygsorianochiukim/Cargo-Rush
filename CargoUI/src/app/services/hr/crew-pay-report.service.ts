import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';

import { ApiService } from '../shared/api.service';
import { CrewCutoffDeduction, CrewCutoffSalary, CrewCutoffTrip, CrewPayReport, CrewPayRosterRow } from '../../models/hr/payroll.model';

@Injectable({ providedIn: 'root' })
export class CrewPayReportService {
  private readonly api = inject(ApiService);

  roster(): Observable<CrewPayRosterRow[]> {
    return this.api.get<CrewPayRosterRow[]>('payroll/crew-report');
  }

  salaries(from: string, to: string): Observable<CrewCutoffSalary[]> {
    return this.api.get<CrewCutoffSalary[]>('payroll/crew-report/salaries', { from, to });
  }

  trips(from: string, to: string): Observable<CrewCutoffTrip[]> {
    return this.api.get<CrewCutoffTrip[]>('payroll/crew-report/trips', { from, to });
  }

  deductions(from: string, to: string): Observable<CrewCutoffDeduction[]> {
    return this.api.get<CrewCutoffDeduction[]>('payroll/crew-report/deductions', { from, to });
  }

  addDeduction(employeeId: string, data: Pick<CrewCutoffDeduction, 'kind' | 'amount_cents' | 'note' | 'loan_term'> & { from: string; to: string; expected_rate_bp?: number }): Observable<CrewCutoffDeduction> {
    return this.api.post<CrewCutoffDeduction>(`payroll/crew-report/${employeeId}/deductions`, data);
  }

  forEmployee(employeeId: string, from: string, to: string): Observable<CrewPayReport> {
    return this.api.get<CrewPayReport>(`payroll/crew-report/${employeeId}`, { from, to } as never);
  }
}
