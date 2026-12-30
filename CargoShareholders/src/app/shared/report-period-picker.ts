import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, input, model, output } from '@angular/core';
import { FormsModule } from '@angular/forms';

export interface ReportRange {
  from: string;
  to: string;
}

@Component({
  selector: 'app-report-period-picker',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, FormsModule],
  templateUrl: './report-period-picker.html',
  styleUrl: './report-controls.css',
})
export class ReportPeriodPicker {
  readonly heading = input.required<string>();
  readonly preserveHeadingCase = input(false);
  readonly currencyNote = input('Philippine pesos (PHP)');
  readonly period = input<ReportRange | null>(null);
  readonly today = input('');
  readonly disabled = input(false);
  readonly from = model('');
  readonly to = model('');
  readonly rangeSelected = output<ReportRange>();
  readonly refreshRequested = output<void>();

  protected applyDates(): void {
    if (!this.disabled() && this.from() && this.to()) {
      this.rangeSelected.emit({ from: this.from(), to: this.to() });
    }
  }

  protected toDate(preset: 'month' | 'year'): void {
    const today = this.today();
    if (!today || this.disabled()) return;
    const from = preset === 'year' ? `${today.slice(0, 4)}-01-01` : `${today.slice(0, 7)}-01`;
    this.rangeSelected.emit({ from, to: today });
  }
}
