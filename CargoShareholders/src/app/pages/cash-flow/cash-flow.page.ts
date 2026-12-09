import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  computed,
  inject,
  signal,
} from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { finalize } from 'rxjs';

import { IdentityService } from '../../services/identity/identity.service';
import { ApiService } from '../../services/shared/api.service';
import { CashReport } from './cash-report';
import { CashReportPanel } from './cash-report-panel';

@Component({
  selector: 'app-cash-flow',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [CashReportPanel, RouterLink],
  templateUrl: './cash-flow.page.html',
  styleUrl: '../../shared/report-controls.css',
})
export class CashFlowPage {
  private readonly api = inject(ApiService);
  private readonly identity = inject(IdentityService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly params = toSignal(inject(ActivatedRoute).queryParamMap, { requireSync: true });

  protected readonly views = [
    { id: 'overview', label: 'Shareholder View' },
    { id: 'monthly', label: 'Monthly Cash' },
    { id: 'outlook', label: '4-Week Outlook' },
  ] as const;
  protected readonly view = computed(
    () => this.views.find(({ id }) => id === this.params().get('view'))?.id ?? 'overview',
  );
  protected readonly canPublish = computed(() => this.identity.can('company.manage'));
  protected readonly report = signal<CashReport | null>(null);
  protected readonly loading = signal(false);
  protected readonly loadFailed = signal(false);

  constructor() {
    this.load();
  }

  protected load(): void {
    this.loadFailed.set(false);
    this.loading.set(true);
    this.api
      .get<{ report: CashReport | null }>('shareholders/cash-report')
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.loading.set(false)),
      )
      .subscribe({
        next: ({ report }) => this.report.set(report),
        error: () => this.loadFailed.set(true),
      });
  }
}
