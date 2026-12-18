import { Directive, ElementRef, Input, forwardRef, inject, output } from '@angular/core';
import { NG_VALIDATORS, NG_VALUE_ACCESSOR } from '@angular/forms';

import { MoneyField } from '../../../../shared/forms/money-field';

@Directive({
  selector: 'input[moneyInput]',
  exportAs: 'moneyInput',
  providers: [
    { provide: NG_VALUE_ACCESSOR, useExisting: forwardRef(() => MoneyInput), multi: true },
    { provide: NG_VALIDATORS, useExisting: forwardRef(() => MoneyInput), multi: true },
  ],
  host: {
    inputmode: 'decimal',
    '(input)': 'handleInput($event)',
    '(change)': 'moneyCommit.emit(raw)',
    '(blur)': 'touch()',
  },
})
export class MoneyInput extends MoneyField {
  readonly moneyEdit = output<string>();
  readonly moneyCommit = output<string>();

  constructor() {
    super(inject<ElementRef<HTMLInputElement>>(ElementRef).nativeElement);
  }

  @Input() set moneyValue(value: number | string | null) {
    this.writeValue(value);
  }

  @Input() set min(value: number | string | null) {
    this.setLimit('min', value);
  }

  @Input() set max(value: number | string | null) {
    this.setLimit('max', value);
  }

  protected handleInput(event: Event): void {
    this.update(event);
    this.moneyEdit.emit(this.raw);
  }
}
