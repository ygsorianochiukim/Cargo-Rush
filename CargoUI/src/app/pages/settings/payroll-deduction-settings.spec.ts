import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { PayrollDeductionSettings as Settings } from '../../models/hr/payroll.model';
import { PayrollService } from '../../services/hr/payroll.service';
import { PayrollDeductionSettings } from './payroll-deduction-settings';

it('saves a percentage for the selected term and the crew cash advance policy', async () => {
  const settings: Settings = {
    loan_max_cutoffs: 12, loan_max_amount_cents: 1_000_000, loan_rates: [],
    cash_advance_max_amount_cents: 50_000, apply_crew_cash_advances: false,
  };
  const save = vi.fn((value: Settings) => of(value));
  TestBed.configureTestingModule({ providers: [{ provide: PayrollService, useValue: {
    developerDeductionSettings: () => of(settings), saveDeductionSettings: save,
  } }] });
  const fixture = TestBed.createComponent(PayrollDeductionSettings);
  const page = fixture.nativeElement as HTMLElement;
  await fixture.whenStable();
  [...page.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Add term rate')!.click();
  await fixture.whenStable();

  const setNumber = (name: string, value: string) => {
    const input = page.querySelector<HTMLInputElement>(`input[name="${name}"]`)!;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  };
  setNumber('term0', '4');
  setNumber('rate0', '2.5');
  setNumber('advanceLimit', '1250');
  setNumber('crewLoanTerm', '3');
  page.querySelector<HTMLInputElement>('input[name="applyCrewAdvances"]')!.click();
  await fixture.whenStable();
  page.querySelector<HTMLButtonElement>('button[type="submit"]')!.click();
  await fixture.whenStable();

  expect(save).toHaveBeenCalledExactlyOnceWith({
    ...settings, cash_advance_max_amount_cents: 125_000, apply_crew_cash_advances: true, crew_loan_term: 3,
    loan_rates: [{ term: 4, rate_bp: 250 }],
  });
  expect(page.querySelector('[role="status"]')?.textContent).toContain('Payroll deduction settings saved.');
});
