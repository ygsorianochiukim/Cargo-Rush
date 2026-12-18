import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { expect, it } from 'vitest';

import { MoneyInput } from './money-input';

@Component({
  imports: [MoneyInput, ReactiveFormsModule],
  template: `
    <input type="text" moneyInput [formControl]="amount" min="-5000" max="20000" />
    <input type="text" moneyInput [moneyValue]="existing" (moneyCommit)="committed = $event" />
  `,
})
class MoneyInputHost {
  readonly amount = new FormControl<number | null>(12500.25);
  readonly existing = '11500.00';
  committed = '';
}

it('groups monetary values while keeping numeric form values and enforcing bounds', () => {
  const fixture = TestBed.createComponent(MoneyInputHost);
  fixture.detectChanges();
  const input = fixture.nativeElement.querySelector('input') as HTMLInputElement;
  const amount = fixture.componentInstance.amount;
  expect(input.value).toBe('12,500.25');

  const enter = (value: string) => {
    input.value = value;
    input.dispatchEvent(new Event('input'));
  };
  enter('12345.50');
  expect(input.value).toBe('12,345.50');
  expect(amount.value).toBe(12345.5);

  enter('-2,500.00');
  expect(amount.value).toBe(-2500);
  expect(amount.valid).toBe(true);
  enter('20,001.00');
  expect(amount.hasError('max')).toBe(true);
  enter('1,200x');
  expect(amount.hasError('money')).toBe(true);
  enter('1.234,50');
  expect(amount.hasError('money')).toBe(true);
  expect(amount.value).toBeNull();

  amount.reset();
  expect(input.value).toBe('');
  expect(amount.valid).toBe(true);
});

it('preserves decimals in editable rows and emits the amount without separators', () => {
  const fixture = TestBed.createComponent(MoneyInputHost);
  fixture.detectChanges();
  const input = fixture.nativeElement.querySelectorAll('input')[1] as HTMLInputElement;
  expect(input.value).toBe('11,500.00');
  input.value = '12850.25';
  input.dispatchEvent(new Event('input'));
  input.dispatchEvent(new Event('change'));
  expect(input.value).toBe('12,850.25');
  expect(fixture.componentInstance.committed).toBe('12850.25');
});
