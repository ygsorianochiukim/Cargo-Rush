import { groupAmount, parseAmount, ungroupAmount } from './money-amount';

export class MoneyField {
  private onChange: (value: number | null) => void = () => {};
  private onTouched: () => void = () => {};
  private onValidatorChange: () => void = () => {};
  private readonly limits: Partial<Record<'min' | 'max', number>> = {};

  constructor(private readonly element: HTMLInputElement) {}

  get raw(): string {
    return ungroupAmount(this.element.value);
  }

  get valueAsNumber(): number {
    return parseAmount(this.raw) ?? NaN;
  }

  writeValue(value: string | number | null): void {
    const next = groupAmount(value);
    if (this.element.value !== next) this.element.value = next;
  }

  registerOnChange(callback: (value: number | null) => void): void {
    this.onChange = callback;
  }

  registerOnTouched(callback: () => void): void {
    this.onTouched = callback;
  }

  setDisabledState(disabled: boolean): void {
    this.element.disabled = disabled;
  }

  setLimit(limit: 'min' | 'max', value: string | number | null): void {
    this.limits[limit] = value === null || value === '' ? undefined : Number(value);
    this.onValidatorChange();
  }

  registerOnValidatorChange(callback: () => void): void {
    this.onValidatorChange = callback;
  }

  update(event: Event): void {
    const { value, selectionStart } = this.element;
    const grouped = groupAmount(value);
    if (value !== grouped) {
      const before = ungroupAmount(value.slice(0, selectionStart ?? value.length)).length;
      this.element.value = grouped;
      let caret = 0;
      let digits = 0;
      while (caret < grouped.length && digits < before) {
        if (grouped[caret++] !== ',') digits++;
      }
      if ((event as InputEvent).inputType === 'deleteContentForward' && grouped[caret] === ',') caret++;
      this.element.setSelectionRange(caret, caret);
    }
    this.onChange(parseAmount(this.raw));
  }

  touch(): void {
    this.onTouched();
  }

  validate(control: { value: unknown }): Record<string, unknown> | null {
    if (control.value == null || control.value === '') return this.raw ? { money: true } : null;

    const amount = Number(control.value);
    for (const limit of ['min', 'max'] as const) {
      const boundary = this.limits[limit];
      if (boundary !== undefined && (limit === 'min' ? amount < boundary : amount > boundary)) {
        return { [limit]: { [limit]: boundary, actual: amount } };
      }
    }
    return null;
  }
}
