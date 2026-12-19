import { CurrencyPipe, DecimalPipe, DOCUMENT } from '@angular/common';
import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, effect, inject, input } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { firstValueFrom } from 'rxjs';
import { FreightCard, FreightMode, FreightRateEditor, FreightRateRow } from '../../../shared/quotations/freight-rate-editor';
import { portalApiOrigin } from './portal-api-origin';

@Component({
  selector: 'app-freight-rate-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [CurrencyPipe, DecimalPipe, FormsModule],
  templateUrl: '../../../shared/quotations/freight-rate-editor.html',
  styleUrl: '../../../shared/quotations/freight-rate-editor.css',
})
export class FreightRateSettings {
  readonly mode = input.required<FreightMode>();

  private readonly http = inject(HttpClient);
  private readonly document = inject(DOCUMENT);
  private readonly origin = portalApiOrigin(this.document);
  private readonly changes = inject(ChangeDetectorRef);
  private readonly credentials = { withCredentials: true, headers: { Accept: 'application/json' } } as const;
  protected readonly editor = new FreightRateEditor({
    load: async (mode, query) => (await firstValueFrom(this.http.get<{ data: FreightCard }>(this.path(mode), {
      ...this.credentials, params: { ...query },
    }))).data,
    save: async (mode, id, input) => (await firstValueFrom(this.http.request<{ data: FreightRateRow }>(
      id ? 'PUT' : 'POST', `${this.path(mode)}/rates${id ? `/${id}` : ''}`,
      { ...await this.csrf(), body: input },
    ))).data,
    sheet: (mode) => firstValueFrom(this.http.get(`${this.path(mode)}/rate-card.pdf`, {
      ...this.credentials, responseType: 'blob',
    })),
    quote: async (mode, id, quantityMilli, customer) => firstValueFrom(this.http.post(
      `${this.path(mode)}/rates/${id}/quote.pdf`, { quantity_milli: quantityMilli, customer },
      { ...await this.csrf(), responseType: 'blob' },
    )),
    signIn: async (email, password) => firstValueFrom(this.http.post(
      `${this.origin}/api/v1/login`, { email, password }, await this.csrf(),
    )),
  }, this.document, () => this.changes.markForCheck());

  constructor() {
    effect(() => void this.editor.load(this.mode()));
    inject(DestroyRef).onDestroy(() => this.editor.dispose());
  }

  private path(mode: FreightMode): string {
    return `${this.origin}/api/v1/pricing/freight-cards/${mode}`;
  }

  private async csrf() {
    await firstValueFrom(this.http.get(`${this.origin}/sanctum/csrf-cookie`, this.credentials));
    const token = this.document.cookie.split(';').map((entry) => entry.trim()).find((entry) => entry.startsWith('XSRF-TOKEN='));
    if (!token) throw new HttpErrorResponse({ status: 419 });
    return { ...this.credentials, headers: { ...this.credentials.headers, 'X-XSRF-TOKEN': decodeURIComponent(token.slice('XSRF-TOKEN='.length)) } };
  }
}
