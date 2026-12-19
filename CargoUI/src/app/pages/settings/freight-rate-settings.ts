import { CurrencyPipe, DecimalPipe, DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, effect, inject, input } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { firstValueFrom, map } from 'rxjs';
import { FreightCard, FreightMode, FreightRateEditor, FreightRateRow } from '../../../../../shared/quotations/freight-rate-editor';
import { ApiService } from '../../services/shared/api.service';

@Component({
  selector: 'app-freight-rate-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [CurrencyPipe, DecimalPipe, FormsModule],
  templateUrl: '../../../../../shared/quotations/freight-rate-editor.html',
  styleUrl: '../../../../../shared/quotations/freight-rate-editor.css',
})
export class FreightRateSettings {
  readonly mode = input.required<FreightMode>();

  private readonly api = inject(ApiService);
  private readonly changes = inject(ChangeDetectorRef);
  protected readonly editor = new FreightRateEditor({
    load: (mode, query) => firstValueFrom(this.api.get<FreightCard>(freightPath(mode), query)),
    save: (mode, id, rate) => firstValueFrom(id
      ? this.api.put<FreightRateRow>(`${freightPath(mode)}/rates/${id}`, rate)
      : this.api.post<FreightRateRow>(`${freightPath(mode)}/rates`, rate)),
    sheet: (mode) => firstValueFrom(this.api.blob(`${freightPath(mode)}/rate-card.pdf`)),
    quote: (mode, id, quantityMilli, customer) => firstValueFrom(this.api.postBlobResponse(
      `${freightPath(mode)}/rates/${id}/quote.pdf`, { quantity_milli: quantityMilli, customer },
    ).pipe(map((response) => response.body ?? new Blob()))),
  }, inject(DOCUMENT), () => this.changes.markForCheck());

  constructor() {
    effect(() => void this.editor.load(this.mode()));
    inject(DestroyRef).onDestroy(() => this.editor.dispose());
  }
}

function freightPath(mode: FreightMode): string {
  return `pricing/freight-cards/${mode}`;
}
