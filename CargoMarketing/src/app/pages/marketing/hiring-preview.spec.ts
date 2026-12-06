import { TestBed } from '@angular/core/testing';
import { expect, it } from 'vitest';

import { HiringPreview } from './hiring-preview';

it('updates the hiring graphic and caption details as the form changes', () => {
  const fixture = TestBed.createComponent(HiringPreview);
  const details = {
    urgent: false, location: 'Iponan, Cagayan de Oro City', schedule: '',
    apply: 'Message this page with TRUCK HELPER.',
    pay_basis: 'per_trip', pay_amount: null, allowance_offered: true,
    allowance_amount: null, allowance_basis: '', responsibilities: '', benefits: '',
  };
  fixture.componentRef.setInput('company', 'Cargorush Trucking Services');
  fixture.componentRef.setInput('position', 'Truck Helper');
  fixture.componentRef.setInput('qualifications', ['Handles cargo safely.']);
  fixture.componentRef.setInput('details', details);
  fixture.detectChanges();

  const preview = fixture.nativeElement as HTMLElement;
  expect(preview.querySelector('h2')?.textContent).toContain('Truck Helper');
  expect(preview.textContent).toContain('Per-trip pay + Allowance');
  expect(preview.textContent).toContain('Iponan, Cagayan de Oro City');

  fixture.componentRef.setInput('details', {
    ...details, urgent: true, pay_amount: 550.5, allowance_offered: false, benefits: 'Paid training',
  });
  fixture.detectChanges();

  expect(preview.textContent).toContain('Urgent hiring');
  expect(preview.textContent).toContain('₱550.50 a trip');
  expect(preview.textContent).not.toContain('Allowance');
  expect(preview.querySelector('.caption')?.textContent).toContain('Paid training');
});
