import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';

import { ApiService } from '../shared/api.service';
import {
  Expense,
  ExpenseCategory,
  ExpenseCategoryPayload,
  ExpensePayload,
  ExpenseReport,
  ScheduledExpense,
  ScheduledExpenseDetails,
} from '../../models/expense/expense.model';
import { Envelope, ListQuery } from '../../models/shared/envelope.model';
import { DateRange, ExpenseOverview } from '../../models/finance/finance.model';
import { CashFlowSource } from '../../models/finance/cash-flow-source.model';

@Injectable({ providedIn: 'root' })
export class ExpenseService {
  private readonly api = inject(ApiService);

  list(query?: ListQuery): Observable<Envelope<Expense[]>> {
    return this.api.envelope<Expense[]>('expenses', query);
  }

  find(id: string): Observable<Expense> {
    return this.api.get<Expense>(`expenses/${id}`);
  }

  create(payload: ExpensePayload): Observable<Expense> {
    return this.api.post<Expense>('expenses', payload);
  }

  update(id: string, payload: Partial<ExpensePayload>): Observable<Expense> {
    return this.api.patch<Expense>(`expenses/${id}`, payload);
  }

  settle(id: string, source: CashFlowSource, subcategory: string, cardId?: string): Observable<Expense> {
    return this.api.post<Expense>(`expenses/${id}/settle`, {
      funding_source: source, budget_subcategory: subcategory, ...(cardId ? { payment_source_id: cardId } : {}),
    });
  }

  remove(id: string, version?: string): Observable<void> {
    const query = version ? '?version=' + encodeURIComponent(version) : '';
    return this.api.delete('expenses/' + id + query);
  }

  report(range?: { from: string; to: string }): Observable<ExpenseReport> {
    return this.api.get<ExpenseReport>('expenses/report', range);
  }

  overview(range?: DateRange): Observable<ExpenseOverview> {
    return this.api.get<ExpenseOverview>('expenses/overview', range ? { ...range } : undefined);
  }

  categories(activeOnly = false): Observable<ExpenseCategory[]> {
    return this.api.get<ExpenseCategory[]>(
      'expenses/categories',
      activeOnly ? { active: 1 } : undefined,
    );
  }

  createCategory(payload: ExpenseCategoryPayload): Observable<ExpenseCategory> {
    return this.api.post<ExpenseCategory>('expenses/categories', payload);
  }

  updateCategory(
    id: string,
    payload: Partial<ExpenseCategoryPayload>,
  ): Observable<ExpenseCategory> {
    return this.api.patch<ExpenseCategory>(`expenses/categories/${id}`, payload);
  }

  removeCategory(id: string): Observable<void> {
    return this.api.delete(`expenses/categories/${id}`);
  }

  scheduled(): Observable<ScheduledExpense[]> {
    return this.api.get<ScheduledExpense[]>('expenses/scheduled');
  }

  createScheduled(details: ScheduledExpenseDetails): Observable<ScheduledExpense> {
    return this.api.post<ScheduledExpense>('expenses/scheduled', details);
  }

  updateScheduled(id: string, changes: Partial<ScheduledExpenseDetails & { active: boolean }>): Observable<ScheduledExpense> {
    return this.api.patch<ScheduledExpense>(`expenses/scheduled/${id}`, changes);
  }
}
