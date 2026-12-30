import { SmoothChange } from '../../shared/smooth-change';
import { Meaning } from '../../shared/meaning';
import { PercentPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, input, linkedSignal, model } from '@angular/core';
import { RouterLink } from '@angular/router';

import { Icon } from '../../shared/icon';
import { measures, periodInsights, pesos } from './period-insights';
import type { ShareholderDashboard } from './shareholder-dashboard.model';

@Component({
  selector: 'app-decision-support',
  imports: [SmoothChange, Meaning, Icon, PercentPipe, RouterLink],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './decision-support.html',
  styleUrl: './decision-support.css',
})
export class DecisionSupport {
  readonly report = input.required<ShareholderDashboard>();
  readonly selected = model(3);
  readonly breakdown = input.required<HTMLElement>();
  protected readonly meaning = {
    Revenue: 'Revenue is money earned. A plus means more earned than before.',
    Expenses: 'Expenses are business costs. A plus means costs went up.',
    Receivables: 'Customers owe more when new bills rise or payments fall. We count new bills after any tax withheld.',
    'Net income': 'Net income is revenue minus expenses. Higher costs reduce it. Lower costs increase it.',
  };
  protected readonly measures = measures;
  protected readonly pesos = pesos;
  protected readonly insight = computed(() => periodInsights(this.report(), measures[this.selected()]));
  protected readonly pageSize = 5;
  protected readonly expanded = linkedSignal({
    source: this.insight,
    computation: (): string | null => null,
  });
  protected readonly pages = linkedSignal({
    source: this.insight,
    computation: (): Partial<Record<string, number>> => ({}),
  });

  protected toggle(key: string) {
    this.expanded.update(current => current === key ? null : key);
  }

  protected showPage(key: string, start: number) {
    this.pages.update(pages => ({ ...pages, [key]: start }));
  }
}
