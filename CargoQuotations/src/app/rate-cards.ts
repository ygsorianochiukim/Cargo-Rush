import { CATALOG } from './rate-catalog';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { money } from '../../../shared/quotations/estimate';
import { FreightChargeSchedule } from './freight-charge-schedule';
import { SERVICES, SOURCES, TERMS } from '../../../shared/quotations/rates';

const PAGE_SIZE = 15;

@Component({
  selector: 'app-rate-cards',
  imports: [RouterLink, FreightChargeSchedule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="page-heading">
      <div><h1>Rate cards</h1><p>Road2Go published freight rates for 2026 · PHP before VAT and additional charges</p></div>
      <div class="freight-service-actions">
        <a routerLink="/rate-cards/trucking" class="button secondary">Cargo Rush trucking rates</a>
        <a routerLink="/quotations" class="button primary">New quotation</a>
      </div>
    </div>
    <section class="card panel catalog" aria-labelledby="rate-title">
      <h2 id="rate-title">{{ service().label }}</h2>
      <p class="muted">Manila {{ service().inbound ? 'vice versa' : 'outbound' }} · {{ source() }}</p>
      <div class="fields catalog-filters">
        <label>Service
          <select (change)="selectService($any($event.target).value)">
            @for (option of services; track option.id) {
              <option [value]="option.id" [selected]="service().id === option.id">{{ option.label }}</option>
            }
          </select>
        </label>
        <label>Search routes
          <input type="search" placeholder="City, branch, port or area" [value]="search()"
            (input)="filter($any($event.target).value)">
        </label>
      </div>
      <div class="table-scroll">
        <table aria-label="Published lane rates">
          <thead><tr>
            <th scope="col">Route</th><th scope="col">Area</th>
            @if (service().mode === 'land') { <th scope="col" class="number">Distance</th> }
            <th scope="col" class="number">{{ minimumLabel() }}</th>
            @if (service().basis !== 'trip') {
              <th scope="col" class="number">{{ unitLabel() }}</th>
            }
            @if (service().id === 'general') { <th scope="col" class="number">Excess/kg at 1 t+</th> }
            <th scope="col" class="number">Action</th>
          </tr></thead>
          <tbody>
            @for (lane of visible(); track lane.id) {
              <tr>
                <th scope="row">{{ lane.place }}</th><td>{{ lane.area }}</td>
                @if (service().mode === 'land') { <td class="number">{{ lane.km }} km</td> }
                <td class="number">{{ currency.format(lane.minimum) }}</td>
                @if (service().basis !== 'trip') { <td class="number">{{ currency.format(lane.unitRate) }}</td> }
                @if (lane.bulkRate !== undefined) { <td class="number">{{ currency.format(lane.bulkRate) }}</td> }
                <td class="number"><a class="table-action" routerLink="/quotations"
                  [attr.aria-label]="'Quote ' + lane.place"
                  [queryParams]="{ service: service().id, lane: lane.id }">Quote</a></td>
              </tr>
            }
          </tbody>
        </table>
      </div>
      @if (!matches().length) { <p class="empty" role="status">No routes match your search.</p> }
      <div class="table-footer">
        <span role="status">{{ matches().length }} {{ matches().length === 1 ? 'route' : 'routes' }}</span>
        @if (pages() > 1) {
          <div class="pager">
            <button type="button" class="button secondary" [disabled]="page() === 1" (click)="page.set(page() - 1)">Previous</button>
            <span>{{ page() }} / {{ pages() }}</span>
            <button type="button" class="button secondary" [disabled]="page() >= pages()" (click)="page.set(page() + 1)">Next</button>
          </div>
        }
      </div>
    </section>
    <section class="card panel">
      <app-freight-charge-schedule [mode]="service().mode" />
    </section>
    <details class="card panel rate-terms">
      <summary>Published rate terms</summary>
      <ul>@for (term of terms(); track term) { <li>{{ term }}</li> }</ul>
    </details>
  `,
})
export class RateCards {
  protected readonly currency = money;
  protected readonly services = SERVICES;
  protected readonly service = signal(SERVICES.find(({ id }) =>
    id === inject(ActivatedRoute).snapshot.queryParamMap.get('service')) ?? SERVICES[0]);
  protected readonly search = signal('');
  protected readonly page = signal(1);
  protected readonly terms = computed(() => TERMS[this.service().mode]);
  protected readonly source = computed(() => SOURCES[this.service().mode]);
  protected readonly matches = computed(() => {
    const query = this.search().trim().toLowerCase();
    return CATALOG[this.service().id].filter(({ place, area }) => `${place} ${area}`.toLowerCase().includes(query));
  });
  protected readonly pages = computed(() => Math.ceil(this.matches().length / PAGE_SIZE));
  protected readonly visible = computed(() => this.matches().slice((this.page() - 1) * PAGE_SIZE, this.page() * PAGE_SIZE));
  protected readonly minimumLabel = computed(() => ({
    trip: 'Per trip', volume: '0.5 m³', weight: 'First 5 kg', 'roro-weight': '250 kg minimum',
  })[this.service().basis]);
  protected readonly unitLabel = computed(() => ({
    trip: '', volume: 'Per m³', weight: 'Excess per kg', 'roro-weight': 'Per kg',
  })[this.service().basis]);

  protected selectService(id: string): void {
    const service = SERVICES.find((option) => option.id === id);
    if (service) this.service.set(service);
    this.filter('');
  }

  protected filter(search: string): void {
    this.search.set(search);
    this.page.set(1);
  }
}
