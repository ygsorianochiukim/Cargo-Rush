import { inject } from '@angular/core';

import { Expense, PAY_SCHEDULES } from '../../models/expense/expense.model';
import { accountLabels, CashFlowSource } from '../../models/finance/cash-flow-source.model';
import { fmt } from '../../shared/format';
import { RecordSpec, statusOptions } from '../../shared/record-form-spec';
import { SupplierService } from '../supplier/supplier.service';
import { TripService } from '../trip/trip.service';
import { ExpenseService } from './expense.service';

const paymentOptions: { value: CashFlowSource | 'credit_card'; label: string }[] = [
  ...(Object.keys(accountLabels) as CashFlowSource[]).map(value => ({ value, label: accountLabels[value] })),
  { value: 'credit_card', label: 'Charge to credit card' },
];

const chargedToCard = (values: Record<string, unknown>) => values['cash_flow_payment_source'] === 'credit_card';

export function expenseSpec(): RecordSpec<Expense> {
  const expenses = inject(ExpenseService);
  const suppliers = inject(SupplierService);
  const trips = inject(TripService);

  const categories: { value: string; label: string }[] = [];
  const shops: { value: string; label: string }[] = [];
  const runs: { value: string; label: string }[] = [];

  expenses.categories(true).subscribe((rows) => {
    categories.length = 0;
    categories.push(...rows.map((c) => ({ value: c.id, label: c.name })));
  });

  suppliers.options().subscribe((rows) => {
    shops.length = 0;
    shops.push(...rows);
  });

  trips.list({ per_page: 100 }).subscribe((res) => {
    runs.length = 0;
    runs.push(
      ...res.data.map((t) => ({ value: t.id, label: `${t.reference} · ${t.origin} → ${t.destination}` })),
    );
  });

  return {
    noun: 'expense',
    archiveOnRemove: (record) => {
      const amount = fmt.pesos(record.amount_cents, record.currency);
      const source = record.cash_flow_payment_source;
      const details = [fmt.date(record.date), record.supplier_name ?? record.payee, record.reference].filter(Boolean).join(' · ');
      return [
        details + ' — ' + amount + (record.currency !== 'PHP' ? ' ' + record.currency : '') + '.',
        'This removes the expense from active records and totals. A copy stays in Expense archive.',
        record.cash_flow_payment_id && source ? 'Treasury will reverse the payment and credit ' + amount + ' back to ' + accountLabels[source] + '.' : '',
        record.scheduled_due_on ? 'Future bills will continue as scheduled.' : '',
      ].filter(Boolean).join(' ');
    },
    icon: 'wallet',

    fields: [
      {
        key: 'category_id',
        label: 'Category',
        kind: 'select',
        required: true,
        options: () => categories,
      },
      { key: 'amount', label: 'Amount (₱)', kind: 'money', required: true },
      { key: 'date', label: 'Date', kind: 'date', required: true },
      {
        key: 'cash_flow_payment_source',
        label: 'Paid With',
        required: (values, initial) => !['pending', 'cancelled'].includes(String(values['status']))
          && !(initial?.['status'] === 'active' && !initial['cash_flow_payment_source'] && initial['amount'] === values['amount']),
        kind: 'select',
        options: () => paymentOptions,
        hint: (values) => chargedToCard(values)
          ? 'This charge goes to Payables. Cash is deducted when you settle it.'
          : values['status'] === 'pending'
          ? 'The balance is deducted when the expense is paid.'
          : values['cash_flow_payment_source'] && values['status'] !== 'cancelled'
            ? 'Saving an active expense deducts it from this balance.'
            : '',
      },
      {
        key: 'payment_source_id',
        label: 'Credit Card',
        kind: 'credit-card',
        dependsOn: 'cash_flow_payment_source',
        required: true,
        showWhen: chargedToCard,
      },
      {
        key: 'budget_subcategory',
        label: 'Budget Subcategory',
        kind: 'budget-subcategory',
        dependsOn: 'cash_flow_payment_source',
        required: true,
        showWhen: values => !!values['cash_flow_payment_source'] && !chargedToCard(values),
      },
      {
        key: 'pay_schedule',
        label: 'Paid',
        kind: 'select',
        required: true,
        blank: 'on_receipt',
        options: () => PAY_SCHEDULES,
        showWhen: (values) => !chargedToCard(values),
      },
      {
        key: 'is_vatable',
        label: 'VAT',
        kind: 'checkbox',
        placeholder: 'VAT receipt (VAT-able)',
      },
      {
        key: 'supplier_id',
        label: 'Supplier / biller',
        kind: 'select',
        options: () => shops,
      },
      {
        key: 'payee',
        label: 'Or paid to',
        kind: 'text',
        placeholder: 'Aling Nena, Tagum',
      },
      { key: 'reference', label: 'Reference', kind: 'text', placeholder: 'OR-88214' },
      { key: 'trip_id', label: 'Trip', kind: 'select', options: () => runs },
      {
        key: 'status',
        label: 'Status',
        kind: 'select',
        options: statusOptions(['active', 'pending', 'cancelled']),
        showWhen: (values) => !chargedToCard(values),
      },
      { key: 'note', label: 'Note', kind: 'textarea', wide: true },
    ],

    title: (record) => `${record.category_name ?? 'Expense'} · ${record.payee ?? record.date}`,

    toForm: (record) => {
      if (record.trip_id && !runs.some((r) => r.value === record.trip_id)) {
        runs.push({ value: record.trip_id, label: record.trip_reference ?? record.trip_id });
      }

      return {
        category_id: record.category_id,
        amount: record.amount_cents / 100,
        date: record.date,
        cash_flow_payment_source: record.is_credit_card_charge ? 'credit_card' : record.cash_flow_payment_source ?? '',
        payment_source_id: record.is_credit_card_charge ? record.payment_source_id ?? '' : '',
        budget_subcategory: record.is_credit_card_charge ? '' : record.budget_subcategory ?? '',
        pay_schedule: record.pay_schedule,
        is_vatable: record.is_vatable,
        supplier_id: record.supplier_id ?? '',
        payee: record.payee ?? '',
        reference: record.reference ?? '',
        trip_id: record.trip_id ?? '',
        status: record.status,
        note: record.note ?? '',
      };
    },

    toPayload: (values) => ({
      category_id: values['category_id'],
      amount_cents: Math.round(Number(values['amount'] ?? 0) * 100),
      currency: 'PHP',
      date: values['date'],
      ...(chargedToCard(values)
        ? { is_credit_card_charge: true, payment_source_id: values['payment_source_id'] }
        : {
            is_credit_card_charge: false,
            cash_flow_payment_source: values['cash_flow_payment_source'] || null,
            budget_subcategory: values['cash_flow_payment_source'] ? values['budget_subcategory'] || null : null,
            pay_schedule: values['pay_schedule'] || 'on_receipt',
            status: values['status'] || 'active',
          }),
      is_vatable: values['is_vatable'] === true,
      supplier_id: values['supplier_id'] || null,
      payee: values['payee'] || null,
      reference: values['reference'] || null,
      trip_id: values['trip_id'] || null,
      note: values['note'] || null,
    }),

    save: (payload, id) =>
      id ? expenses.update(id, payload as never) : expenses.create(payload as never),

    remove: (id, record) => expenses.remove(id, record.archive_version),
  };
}
