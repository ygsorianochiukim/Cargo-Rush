import { Directive, ElementRef, Input, forwardRef, inject } from '@angular/core';
import { NG_VALIDATORS, NG_VALUE_ACCESSOR } from '@angular/forms';

import { MoneyField } from '../../../../shared/forms/money-field';

@Directive({
  selector: 'input[moneyInput]',
  providers: [
    { provide: NG_VALUE_ACCESSOR, useExisting: forwardRef(() => MoneyInput), multi: true },
    { provide: NG_VALIDATORS, useExisting: forwardRef(() => MoneyInput), multi: true },
  ],
  host: { inputmode: 'decimal', '(input)': 'update($event)', '(blur)': 'touch()' },
})
export class MoneyInput extends MoneyField {
  constructor() {
    super(inject<ElementRef<HTMLInputElement>>(ElementRef).nativeElement);
  }

  @Input() set min(value: number | string | null) {
    this.setLimit('min', value);
  }

  @Input() set max(value: number | string | null) {
    this.setLimit('max', value);
  }
}
