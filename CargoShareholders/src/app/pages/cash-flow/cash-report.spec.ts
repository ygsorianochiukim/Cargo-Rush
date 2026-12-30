import { describe, expect, it } from 'vitest';
import { CashReport, MonthField, monthlyFields, summarizeCash, cashExplanations } from './cash-report';

describe('shareholder cash report', () => {
  it('reconciles the monthly cash figures and returns the delayed receipt in Week 3', () => {
    const blankMonth = Object.fromEntries(
      Object.keys(monthlyFields).map((key) => [key, 0]),
    ) as Record<MonthField, number>;
    const cents = 100;
    const report: CashReport = {
      version: 1,
      published_at: '2026-12-01T00:00:00Z',
      reserve: 500_000 * cents,
      delayed_receipt: 180_000 * cents,
      first_week_ending: '2026-12-07',
      months: [
        { ...blankMonth, month: '2026-10', opening: 964_000 * cents, book_cash: 964_000 * cents },
        {
          ...blankMonth,
          month: '2026-11',
          opening: 964_000 * cents,
          customer_receipts: 1_510_000 * cents,
          other_receipts: 18_000 * cents,
          fuel_tolls: 498_000 * cents,
          crew_pay: 254_000 * cents,
          subcontractors: 451_000 * cents,
          repairs: 128_000 * cents,
          overhead: 137_000 * cents,
          equipment_purchases: 190_000 * cents,
          principal_paid: 69_000 * cents,
          book_cash: 765_000 * cents,
        },
      ],
      weeks: [
        [290_000, 185_000, 180_000, 55_000, 0],
        [490_000, 210_000, 90_000, 66_000, 85_000],
        [325_000, 195_000, 220_000, 54_000, 0],
        [465_000, 225_000, 120_000, 70_000, 95_000],
      ].map(([receipts, fuel, subcontractors, other, principal]) => ({
        customer_receipts: receipts * cents,
        other_receipts: 0,
        fuel_tolls_crew: fuel * cents,
        subcontractors: subcontractors * cents,
        other_payments: other * cents,
        principal_equipment: principal * cents,
      })),
    };

    const cash = summarizeCash(report);
    const notes = cashExplanations(cash, report.reserve);
    expect(notes.months[1].summary).toContain('fell by ₱199,000.00');
    expect(notes.months[1].detail).toContain('Operations added ₱60,000.00');
    expect(notes.weeks[0].summary).toContain('Down\u00a0₱130,000.00');
    expect(notes.weeks[0].detail).toContain('₱45,000.00 below the reserve');
    expect(notes.weeks[2].detail).toContain('₱180,000.00 is forecast to arrive');
    expect(notes.weeks[3].detail).toContain('₱15,000.00 below the reserve');
    expect(cash.months[1]).toMatchObject({
      operations: 6_000_000,
      closing: 76_500_000,
      difference: 0,
    });
    expect(cash.weeks.map((week) => week.onSchedule / cents)).toEqual([
      635_000, 674_000, 530_000, 485_000,
    ]);
    expect(cash.weeks.map((week) => week.delayed / cents)).toEqual([
      455_000, 494_000, 530_000, 485_000,
    ]);
    expect(cash.weeks[3].ending.toISOString().slice(0, 10)).toBe('2026-12-28');
    expect(cash.onScheduleShortfall).toBe(1_500_000);
    expect(cash.delayedShortfall).toBe(4_500_000);
    expect(summarizeCash({ ...report, delayed_receipt: 0 }).delayedShortfall).toBe(
      cash.onScheduleShortfall,
    );

    const withDisbursements = summarizeCash(report, [
      { on: '2026-11-30', source: 'net_income', amount_cents: 1_000 * cents },
      { on: '2026-12-07', source: 'linked_bank', amount_cents: 20_000 * cents },
      { on: '2026-12-08', source: 'shareholder_funds', amount_cents: 30_000 * cents },
      { on: '2026-12-29', source: 'net_income', amount_cents: 2_000 * cents },
    ]);
    expect(withDisbursements.months).toEqual(cash.months);
    expect(withDisbursements.weeks.map((week) => week.budgetOutflow / cents)).toEqual([
      20_000, 30_000, 0, 0,
    ]);
    expect(withDisbursements.weeks.map((week) => week.onSchedule / cents)).toEqual([
      615_000, 624_000, 480_000, 435_000,
    ]);
    expect(withDisbursements.weeks.map((week) => week.delayed / cents)).toEqual([
      435_000, 444_000, 480_000, 435_000,
    ]);
  });
});
