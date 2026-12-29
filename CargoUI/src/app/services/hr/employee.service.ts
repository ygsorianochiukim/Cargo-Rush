import { Injectable, inject } from '@angular/core';
import { Observable, map } from 'rxjs';

import { ApiService } from '../shared/api.service';
import { Employee, ModuleState, RosterOverview, StaffCredentials, UnlinkedEmployeeLogin } from '../../models/hr/hr.model';
import { Envelope, ListQuery } from '../../models/shared/envelope.model';

@Injectable({ providedIn: 'root' })
export class EmployeeService {
  private readonly api = inject(ApiService);

  // Keep one-time credentials out of roster records and consume them on save.
  private readonly issued = new WeakMap<Employee, StaffCredentials>();

  takeCredentials(employee: Employee): StaffCredentials | undefined {
    const credentials = this.issued.get(employee);
    this.issued.delete(employee);
    return credentials;
  }

  list(query?: ListQuery): Observable<Envelope<Employee[]>> {
    return this.api.envelope<Employee[]>('employees', query);
  }

  unlinkedLogins(query: ListQuery): Observable<Envelope<UnlinkedEmployeeLogin[]>> {
    return this.api.envelope<UnlinkedEmployeeLogin[]>('employees/unlinked-logins', query);
  }

  get(id: string): Observable<Employee> {
    return this.api.get<Employee>(`employees/${id}`);
  }

  save(form: FormData, id?: string): Observable<Employee> {
    return id
      ? this.api.postForm<Employee>(`employees/${id}`, form)
      : this.api.postEnvelope<Employee>('employees', form).pipe(
          map(({ data, meta }) => {
            const credentials = meta?.['credentials'] as StaffCredentials | undefined;
            if (credentials) this.issued.set(data, credentials);
            return data;
          }),
        );
  }

  remove(id: string): Observable<void> {
    return this.api.delete(`employees/${id}`);
  }

  overview(): Observable<RosterOverview> {
    return this.api.get<RosterOverview>('employees/overview');
  }

  createAccount(
    id: string,
    payload: { email: string; role: string },
  ): Observable<{ employee: Employee; credentials: StaffCredentials | null }> {
    return this.api.postEnvelope<Employee>(`employees/${id}/account`, payload).pipe(
      map((envelope) => ({
        employee: envelope.data,
        credentials: (envelope.meta?.['credentials'] as StaffCredentials | undefined) ?? null,
      })),
    );
  }

  assignRole(id: string, role: string): Observable<Employee> {
    return this.api.post<Employee>(`employees/${id}/role`, { role });
  }

  linkAdministrator(id: string): Observable<Employee> {
    return this.api.post<Employee>(`employees/${id}/admin-login`, {});
  }

  issuePassword(id: string, reset: boolean) {
    const action = reset ? 'temporary-password' : 'driver-login';
    return this.api.postEnvelope<Employee>('employees/' + id + '/' + action, {}).pipe(
      map(({ data, meta }) => ({
        employee: data,
        credentials: meta?.['credentials'] as StaffCredentials,
      })),
    );
  }

  modules(id: string): Observable<ModuleState> {
    return this.api.get<ModuleState>(`employees/${id}/modules`);
  }

  assignModules(
    id: string,
    modules: string[],
  ): Observable<{ state: ModuleState; rejected: string[] }> {
    return this.api.putEnvelope<ModuleState>(`employees/${id}/modules`, { modules }).pipe(
      map((envelope) => ({
        state: envelope.data,
        rejected: (envelope.meta?.['rejected'] as string[] | undefined) ?? [],
      })),
    );
  }
}
