import type { Mode } from './rates';

export type FreightMode = Exclude<Mode, 'truck'>;

export function isFreightMode(mode: Mode): mode is FreightMode {
  return mode !== 'truck';
}

export interface FreightServiceOption {
  id: string;
  label: string;
  unit: 'kg' | 'CBM';
}

export interface FreightRateInput {
  service: string;
  origin: string;
  destination: string;
  included_milli: number | null;
  base_cents: number | null;
  excess_cents: number | null;
  bulk_excess_cents?: number | null;
  lead_time: string | null;
  listed: boolean;
}

export interface FreightRateRow extends FreightRateInput {
  id: string;
}

export interface FreightCard {
  services: FreightServiceOption[];
  rates: FreightRateRow[];
  pagination?: { page: number; per_page: number; total: number; last_page: number };
}

interface FreightRouteFilters {
  origin: string;
  destination: string;
  service: string;
}

export interface FreightRateQuery extends FreightRouteFilters {
  page: number;
  per_page: number;
}

const emptyFilters: FreightRouteFilters = { origin: '', destination: '', service: '' };

export interface FreightRateTransport {
  load(mode: FreightMode, query: FreightRateQuery): Promise<FreightCard>;
  save(mode: FreightMode, id: string | null, input: FreightRateInput): Promise<FreightRateRow>;
  sheet(mode: FreightMode): Promise<Blob>;
  quote(mode: FreightMode, id: string, quantityMilli: number, customer: string): Promise<Blob>;
  signIn?(email: string, password: string): Promise<unknown>;
}

function scaled(value: number | null, scale: number, minimum: number, maximum: number): number | null {
  if (value === null || !Number.isFinite(value)) return null;
  const amount = value * scale;
  const rounded = Math.round(amount);
  return rounded >= minimum && rounded <= maximum && Math.abs(amount - rounded) < 0.000001 ? rounded : null;
}

function requestError(error: unknown, fallback: string): string {
  const response = error as { status?: number; error?: { message?: string } };
  return response?.status === 422 ? response.error?.message ?? fallback : fallback;
}

export class FreightRateEditor {
  mode: FreightMode = 'air';
  card: FreightCard | null = null;
  draft = this.emptyRate();
  editing = false;
  rateId: string | null = null;
  quoteRate: FreightRateRow | null = null;
  customer = '';
  quantity: number | null = null;
  email = '';
  password = '';
  busy = false;
  loadingPage = false;
  filters = { ...emptyFilters };
  readonly pageSizes = [10, 25, 50, 100];
  status: 'loading' | 'ready' | 'sign-in' | 'forbidden' | 'error' = 'loading';
  feedback = '';
  error = '';
  private generation = 0;
  private query: FreightRateQuery = { ...emptyFilters, page: 1, per_page: 25 };

  constructor(readonly transport: FreightRateTransport, private readonly document: Document, private readonly render: () => void) {}

  dispose(): void {
    this.generation++;
  }

  async load(mode: FreightMode = this.mode): Promise<void> {
    const generation = ++this.generation;
    if (this.mode !== mode) {
      this.filters = { ...emptyFilters };
      this.query = { ...this.query, ...emptyFilters, page: 1 };
    }
    this.mode = mode;
    this.card = null;
    this.status = 'loading';
    this.close();
    this.busy = false;
    this.loadingPage = false;
    this.feedback = this.error = '';
    try {
      const card = await this.transport.load(mode, this.query);
      if (generation !== this.generation) return;
      this.card = card;
      this.status = 'ready';
    } catch (error) {
      if (generation !== this.generation) return;
      if (!this.accessError(error)) this.status = 'error';
    }
    this.render();
  }

  get page(): number {
    return this.card?.pagination?.page ?? 1;
  }

  get pageSize(): number {
    return this.card?.pagination?.per_page ?? this.query.per_page;
  }

  get lastPage(): number {
    return this.card?.pagination?.last_page ?? 1;
  }

  get total(): number {
    return this.card?.pagination?.total ?? this.card?.rates.length ?? 0;
  }

  get hasFilters(): boolean {
    return !!(this.query.origin || this.query.destination || this.query.service);
  }

  applyFilters(): void {
    const { origin, destination, service } = this.filters;
    void this.refreshPage({ ...this.query, origin: origin.trim(), destination: destination.trim(), service, page: 1 });
  }

  clearFilters(): void {
    this.filters = { ...emptyFilters };
    this.applyFilters();
  }

  changePage(page: number): void {
    if (page >= 1 && page <= this.lastPage) void this.refreshPage({ ...this.query, page });
  }

  changePageSize(perPage: number): void {
    void this.refreshPage({ ...this.query, page: 1, per_page: perPage });
  }

  async signIn(): Promise<void> {
    if (!this.transport.signIn || this.busy) return;
    await this.run(async (current) => {
      await this.transport.signIn!(this.email.trim(), this.password);
      if (current()) await this.load();
    }, 'Could not sign in. Check your email and password and try again.', false);
    this.password = '';
    this.render();
  }

  edit(rate?: FreightRateRow): void {
    this.close();
    this.error = this.feedback = '';
    this.editing = true;
    if (!rate) {
      this.draft = {
        ...this.emptyRate(),
        service: this.query.service || this.card?.services[0]?.id || '',
      };
      return;
    }
    this.rateId = rate.id;
    this.draft = {
      service: rate.service, origin: rate.origin, destination: rate.destination,
      included: rate.included_milli === null ? null : rate.included_milli / 1000,
      base: rate.base_cents === null ? null : rate.base_cents / 100,
      excess: rate.excess_cents === null ? null : rate.excess_cents / 100,
      bulkExcess: rate.bulk_excess_cents == null ? null : rate.bulk_excess_cents / 100,
      leadTime: rate.lead_time ?? '', listed: rate.listed,
    };
  }

  changeService(service: string): void {
    if (this.unit(service) !== this.unit(this.draft.service)) {
      this.draft.included = this.draft.base = this.draft.excess = null;
    }
    if (service !== 'air-general') this.draft.bulkExcess = null;
    this.draft.service = service;
  }

  swapLocations(): void {
    [this.draft.origin, this.draft.destination] = [this.draft.destination, this.draft.origin];
  }

  async save(): Promise<void> {
    const { service, origin, destination, included, base, excess, bulkExcess, leadTime, listed } = this.draft;
    if (!origin.trim() || !destination.trim()) {
      this.error = 'Enter an origin and destination.';
      return;
    }
    const includedMilli = scaled(included, 1000, 1, 100_000_000);
    const baseCents = scaled(base, 100, 0, 99_999_999);
    const excessCents = scaled(excess, 100, 0, 99_999_999);
    const bulkExcessCents = scaled(bulkExcess, 100, 0, 99_999_999);
    if ([included, base, excess, bulkExcess].some((value) => value !== null) && [includedMilli, baseCents, excessCents].includes(null)) {
      this.error = 'Enter the included quantity, starting price, and price per extra unit together.';
      return;
    }
    if (bulkExcess !== null && bulkExcessCents === null) {
      this.error = 'Enter a valid excess price per kilogram for shipments of 1 tonne or more.';
      return;
    }

    await this.run(async (current) => {
      await this.transport.save(this.mode, this.rateId, {
        service, origin: origin.trim(), destination: destination.trim(), included_milli: includedMilli,
        base_cents: baseCents, excess_cents: excessCents, lead_time: leadTime.trim() || null, listed,
        ...(service === 'air-general' ? { bulk_excess_cents: bulkExcessCents } : {}),
      });
      if (!current()) return;
      this.close();
      this.feedback = 'Freight rate saved.';
      await this.refreshPage(this.query);
    }, 'Could not save the freight rate. Try again.');
  }

  openQuote(rate: FreightRateRow): void {
    this.close();
    this.feedback = this.error = '';
    this.quoteRate = rate;
    this.quantity = null;
    this.customer = '';
  }

  downloadSheet(): Promise<void> {
    const mode = this.mode;
    return this.run(async (current) => {
      const blob = await this.transport.sheet(mode);
      if (current()) this.download(blob, `${mode}-freight-rate-card.pdf`);
    }, 'Could not download the rate card. Try again.');
  }

  async downloadQuote(): Promise<void> {
    const quantity = scaled(this.quantity, 1000, 1, 100_000_000);
    const rate = this.quoteRate;
    if (!rate || quantity === null) {
      this.error = 'Enter the chargeable quantity with up to three decimal places.';
      return;
    }
    const mode = this.mode;
    await this.run(async (current) => {
      const blob = await this.transport.quote(mode, rate.id, quantity, this.customer.trim());
      if (current()) this.download(blob, `${mode}-freight-quotation.pdf`);
    }, 'Could not download the freight quotation. Try again.');
  }

  close(): void {
    this.editing = false;
    this.rateId = null;
    this.quoteRate = null;
    this.error = '';
  }

  unit(service: string): string {
    return this.card?.services.find(({ id }) => id === service)?.unit ?? '';
  }

  label(service: string): string {
    return this.card?.services.find(({ id }) => id === service)?.label ?? service;
  }

  private emptyRate() {
    return {
      service: this.card?.services[0]?.id ?? '', origin: '', destination: '', leadTime: '', listed: true,
      included: null as number | null, base: null as number | null, excess: null as number | null, bulkExcess: null as number | null,
    };
  }

  private async refreshPage(query: FreightRateQuery): Promise<void> {
    if (this.loadingPage) return;
    const generation = this.generation;
    const mode = this.mode;
    this.loadingPage = true;
    this.error = '';
    this.render();
    try {
      let card = await this.transport.load(mode, query);
      if (generation !== this.generation) return;
      const lastPage = card.pagination?.last_page ?? 1;
      if (query.page > lastPage) {
        query = { ...query, page: lastPage };
        card = await this.transport.load(mode, query);
      }
      if (generation !== this.generation) return;
      this.card = card;
      this.query = query;
    } catch (error) {
      if (generation === this.generation && !this.accessError(error)) {
        this.error = 'Could not refresh the freight rates. Try again.';
      }
    } finally {
      if (generation === this.generation) {
        this.loadingPage = false;
        this.render();
      }
    }
  }

  private async run(action: (current: () => boolean) => Promise<void>, fallback: string, checkAccess = true): Promise<void> {
    if (this.busy || this.loadingPage) return;
    const generation = this.generation;
    const current = () => generation === this.generation;
    this.busy = true;
    this.error = this.feedback = '';
    try {
      await action(current);
    } catch (error) {
      if (current() && (!checkAccess || !this.accessError(error))) this.error = requestError(error, fallback);
    } finally {
      if (current()) {
        this.busy = false;
        this.render();
      }
    }
  }

  private accessError(error: unknown): boolean {
    const status = (error as { status?: number })?.status;
    if ((status === 401 || status === 419) && this.transport.signIn) {
      this.status = 'sign-in';
      return true;
    }
    if (status === 403) {
      this.status = 'forbidden';
      return true;
    }
    return false;
  }

  private download(blob: Blob, filename: string): void {
    if (blob.type !== 'application/pdf') throw new Error('Missing PDF response');
    const url = URL.createObjectURL(blob);
    const link = this.document.createElement('a');
    link.href = url;
    link.download = filename;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }
}
