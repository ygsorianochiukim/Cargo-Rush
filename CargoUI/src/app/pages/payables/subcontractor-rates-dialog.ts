import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { finalize } from 'rxjs';

import { SubcontractorRate } from '../../models/finance/payables.model';
import { FinanceService } from '../../services/finance/finance.service';
import { IdentityService } from '../../services/identity/identity.service';
import { Modal } from '../../shared/modal';

@Component({
  selector: 'app-subcontractor-rates-dialog',
  imports: [Modal],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <app-modal [open]="true" title="Subcontractor rates" icon="fleet" size="lg" [locked]="saving() !== null"
      (closed)="closed.emit()">
      <p class="mb-3 text-sm text-cr-ink-muted">Set the percentage the fleet keeps from newly posted trips for each truck.</p>
      @if (error(); as message) {
        <p role="alert" class="mb-3 text-sm text-cr-red">{{ message }}</p>
      }
      @if (notice(); as message) {
        <p role="status" class="mb-3 text-sm font-medium text-cr-success">{{ message }}</p>
      }
      @if (rates(); as trucks) {
        @if (trucks.length) {
          <label class="mb-3 grid max-w-md gap-1 text-sm font-semibold">
            Truck owner
            <select class="h-9 rounded-control border border-cr-line px-2 text-sm font-normal"
              [value]="selectedOwner()" [disabled]="saving() !== null"
              (change)="selectedOwner.set($any($event.target).value)">
              <option value="">All owners</option>
              @for (owner of ownerOptions(); track owner.id) {
                <option [value]="owner.id">{{ owner.label }}</option>
              }
            </select>
          </label>
          <div class="overflow-x-auto">
            <table class="w-full min-w-[380px] text-left text-sm" aria-label="Subcontractor rates by truck">
              <thead class="border-y border-cr-line bg-cr-tint text-cr-ink-muted">
                <tr>
                  <th scope="col" class="px-3 py-2">Truck</th>
                  <th scope="col" class="px-3 py-2">Fleet keeps</th>
                  @if (canEdit()) { <th scope="col" class="px-3 py-2"><span class="sr-only">Actions</span></th> }
                </tr>
              </thead>
              <tbody class="divide-y divide-cr-line">
                @for (truck of filteredTrucks(); track truck.id) {
                  <tr>
                    <th scope="row" class="px-3 py-3 font-semibold">
                      {{ truck.plate }}
                      <span class="block text-xs font-normal text-cr-ink-muted">{{ truck.owner ?? truck.model }}</span>
                      @if (truck.owner_business_name || truck.owner_phone) {
                        <span class="block text-xs font-normal text-cr-ink-muted">
                          {{ truck.owner_business_name }}{{ truck.owner_business_name && truck.owner_phone ? ' · ' : '' }}{{ truck.owner_phone }}
                        </span>
                      }
                    </th>
                    <td class="px-3 py-3">
                      @if (canEdit()) {
                        <input type="number" min="0" max="50" step="0.01" inputmode="decimal"
                          [attr.aria-label]="'Fleet keeps percentage for ' + truck.plate"
                          class="cr-num h-9 w-24 rounded-control border border-cr-line px-2"
                          [disabled]="saving() !== null" [value]="drafts()[truck.id] ?? truck.share_bp / 100"
                          (input)="setRate(truck.id, $any($event.target).value)" />
                        <span class="ml-1 text-cr-ink-muted">%</span>
                      } @else {
                        {{ truck.share_bp / 100 }}%
                      }
                    </td>
                    @if (canEdit()) {
                      <td class="px-3 py-3 text-right">
                        <button type="button" class="rounded-control border border-cr-line px-3 py-2 font-semibold hover:bg-cr-tint disabled:opacity-50"
                          [disabled]="saving() !== null || !canSave(truck)"
                          [attr.aria-label]="'Save rate for ' + truck.plate" (click)="save(truck)">
                          {{ saving() === truck.id ? 'Saving…' : 'Save' }}
                        </button>
                      </td>
                    }
                  </tr>
                }
              </tbody>
            </table>
          </div>
        } @else {
          <p class="text-sm text-cr-ink-muted">No subcontracted trucks with an assigned owner.</p>
        }
      } @else if (!error()) {
        <p class="text-sm text-cr-ink-muted" role="status">Loading trucks…</p>
      }
    </app-modal>
  `,
})
export class SubcontractorRatesDialog {
  private readonly finance = inject(FinanceService);
  private readonly identity = inject(IdentityService);
  private readonly destroyRef = inject(DestroyRef);
  readonly changed = output<void>();
  readonly closed = output<void>();

  protected readonly rates = signal<SubcontractorRate[] | null>(null);
  protected readonly selectedOwner = signal('');
  protected readonly ownerOptions = computed(() => {
    const owners = new Map<string, { id: string; label: string }>();
    for (const truck of this.rates() ?? []) {
      if (truck.owner_id && truck.owner && !owners.has(truck.owner_id)) {
        const label = [truck.owner, truck.owner_business_name, truck.owner_phone].filter(Boolean).join(' · ');
        owners.set(truck.owner_id, { id: truck.owner_id, label });
      }
    }
    return [...owners.values()].sort((a, b) => a.label.localeCompare(b.label));
  });
  protected readonly filteredTrucks = computed(() => {
    const trucks = this.rates() ?? [];
    const owner = this.selectedOwner();
    return owner ? trucks.filter((truck) => truck.owner_id === owner) : trucks;
  });
  protected readonly drafts = signal<Partial<Record<string, string>>>({});
  protected readonly saving = signal<string | null>(null);
  protected readonly error = signal('');
  protected readonly notice = signal('');
  protected readonly canEdit = () => this.identity.can('vehicles.manage');

  constructor() {
    this.finance.subcontractorRates().pipe(takeUntilDestroyed()).subscribe({
      next: (rates) => this.rates.set(rates),
      error: () => this.error.set('Could not load subcontractor rates. Reopen this window to try again.'),
    });
  }

  protected setRate(id: string, value: string): void {
    this.drafts.update((drafts) => ({ ...drafts, [id]: value }));
  }

  protected canSave(truck: SubcontractorRate): boolean {
    const rate = this.basisPoints(truck.id);
    return rate !== null && rate !== truck.share_bp;
  }

  protected save(truck: SubcontractorRate): void {
    const rate = this.basisPoints(truck.id);
    if (rate === null || this.saving() !== null || !this.canEdit() || rate === truck.share_bp) return;

    this.saving.set(truck.id);
    this.error.set('');
    this.notice.set('');
    this.finance.updateSubcontractorRate(truck.id, rate)
      .pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.saving.set(null)))
      .subscribe({
        next: (updated) => {
          this.rates.update((rates) => rates?.map((row) => row.id === updated.id ? updated : row) ?? null);
          this.setRate(updated.id, String(updated.share_bp / 100));
          this.notice.set(`Saved the rate for ${updated.plate}.`);
          this.changed.emit();
        },
        error: (error: HttpErrorResponse) => this.error.set(error.error?.message ?? 'Could not save the rate. Try again.'),
      });
  }

  private basisPoints(id: string): number | null {
    const value = this.drafts()[id]?.trim();
    if (!value || !/^\d+(?:\.\d{1,2})?$/.test(value) || Number(value) > 50) return null;
    return Math.round(Number(value) * 100);
  }
}
