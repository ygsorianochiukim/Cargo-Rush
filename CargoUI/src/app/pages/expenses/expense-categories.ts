import { ExpenseLine } from '../../models/finance/finance.model';

export function expenseCategoryName(line: ExpenseLine): string {
  return line.category ?? line.kind;
}

export function expenseCategoryTotals(lines: readonly ExpenseLine[]) {
  const categories = new Map<string, number>();
  for (const line of lines) {
    const name = expenseCategoryName(line);
    categories.set(name, (categories.get(name) ?? 0) + line.amount_cents);
  }

  return [...categories].map(([name, cents]) => ({ name, cents })).sort((a, b) => b.cents - a.cents);
}
