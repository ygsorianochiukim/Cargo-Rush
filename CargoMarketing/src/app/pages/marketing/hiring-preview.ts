import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';

type PayBasis = 'per_trip' | 'daily' | 'monthly';

interface HiringDetails {
  urgent: boolean;
  location: string;
  schedule: string;
  apply: string;
  pay_basis: string;
  pay_amount: number | null;
  allowance_offered: boolean;
  allowance_amount: number | null;
  allowance_basis: string;
  responsibilities: string;
  benefits: string;
}

const PAY_LABELS: Record<PayBasis, string> = {
  per_trip: 'Per-trip pay', daily: 'Daily rate', monthly: 'Monthly salary',
};
const PAY_UNITS: Record<PayBasis, string> = {
  per_trip: 'a trip', daily: 'a day', monthly: 'a month',
};

function unit(basis: string): string {
  return PAY_UNITS[basis as PayBasis] ?? '';
}

function pesos(amount: number): string {
  return '₱' + amount.toLocaleString('en-PH', {
    minimumFractionDigits: Number.isInteger(amount) ? 0 : 2,
    maximumFractionDigits: 2,
  });
}

@Component({
  selector: 'app-hiring-preview',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <article class="poster" aria-label="Hiring graphic preview">
      <header class="brand-strip">
        @if (logo(); as src) {
          <img class="logo" [src]="src" [alt]="company()" />
        } @else {
          <p class="brand">{{ company() }}</p>
        }
      </header>
      <div class="heading">
        <p class="eyebrow">{{ details().urgent ? 'Urgent hiring' : 'We’re hiring' }}</p>
        <h2 [class.long-title]="position().length > 24">{{ position() || 'Position title' }}</h2>
        @if (compensation(); as pay) {
          <div class="banner"><p>{{ pay }}</p></div>
        }
        @if (details().location.trim(); as location) {
          <p class="location"><span class="location-pin" aria-hidden="true"></span>{{ location }}</p>
        }
      </div>
      @if (photo(); as src) {
        <div class="photo">
          <img [src]="src" [alt]="photoAlt()" />
        </div>
      }
      <footer>
        <div class="banner"><p [class.long-banner]="applicationBanner().length > 38">{{ applicationBanner() }}</p></div>
      </footer>
    </article>
    @if (roles().length || qualifications().length || details().responsibilities.trim() || details().benefits.trim()
      || details().schedule.trim() || details().apply.trim()) {
      <div class="caption">
        <h3>Caption details</h3>
        @for (role of roles(); track role.id) {
          <h4><strong>{{ role.name }}</strong></h4>
          @if (role.job_description) {
            <p>{{ role.job_description }}</p>
          }
          @if (role.qualifications.length) {
            <ul>
              @for (qualification of role.qualifications; track $index) {
                <li>{{ qualification }}</li>
              }
            </ul>
          }
        }
        @if (!roles().length && details().responsibilities.trim()) {
          <p>{{ details().responsibilities }}</p>
        }
        @if (details().benefits.trim(); as benefits) {
          <p><strong>Additional benefits</strong> {{ benefits }}</p>
        }
        @if (details().schedule.trim(); as schedule) {
          <p><strong>Hiring schedule</strong> {{ schedule }}</p>
        }
        @if (!roles().length && qualifications().length) {
          <p><strong>Qualifications</strong></p>
          <ul>
            @for (qualification of qualifications(); track $index) {
              <li>{{ qualification }}</li>
            }
          </ul>
        }
        @if (details().apply.trim(); as apply) {
          <p><strong>How to apply</strong> {{ apply }}</p>
        }
      </div>
    }
  `,
  styles: `
    .poster { container-type: inline-size; overflow: hidden; border-radius: .5rem; background: #08264c; color: white; overflow-wrap: anywhere; text-align: center; }
    .brand-strip { display: grid; place-items: center; padding: 1cqw 6cqw; background: #f8fcff; color: #103f70; }
    .heading { position: relative; padding: 1.6cqw 6cqw 2cqw; }
    .heading::before, .heading::after { content: ''; position: absolute; top: 0; height: 8.5cqw; transform: skewX(-36deg); }
    .heading::before { left: -2.7cqw; width: 7.2cqw; background: #e22b1c; }
    .heading::after { left: 5.2cqw; width: 1.7cqw; background: #bd2519; }
    .logo { width: 80cqw; max-height: 13cqw; object-fit: contain; }
    .brand { font-size: max(.8rem, 2.5cqw); font-weight: 800; }
    .eyebrow { display: flex; justify-content: center; align-items: center; gap: 2cqw; font-size: max(.8rem, 4.5cqw); font-weight: 900; line-height: 1.15; letter-spacing: .025em; text-transform: uppercase; }
    .eyebrow::before, .eyebrow::after { content: ''; width: 13.5cqw; height: max(3px, .72cqw); background: #e22b1c; clip-path: polygon(0 50%, 100% 0, 100% 100%); }
    .eyebrow::after { transform: scaleX(-1); }
    h2 { margin: .8cqw 0 1.1cqw; font-size: max(1.25rem, 10cqw); font-weight: 900; line-height: 1.03; text-transform: uppercase; }
    h2.long-title { font-size: max(1.1rem, 6.1cqw); }
    .banner { padding: .9cqw 1.8cqw; background: #b51d10; transform: skewX(-13deg); }
    .banner p { transform: skewX(13deg); font-size: max(.8rem, 4.2cqw); line-height: 1.15; font-weight: 900; text-transform: uppercase; }
    .banner p.long-banner { font-size: max(.7rem, 2.8cqw); }
    .location { color: #e3f0ff; margin-top: .8cqw; font-size: max(.8rem, 3.8cqw); line-height: 1.15; font-weight: 800; font-style: italic; }
    .location-pin { display: inline-block; box-sizing: border-box; width: .75em; height: .75em; margin-right: .35em; border: .21em solid #f34737; border-radius: 50% 50% 50% 0; transform: rotate(-45deg); vertical-align: .02em; }
    .photo { aspect-ratio: 1.8; overflow: hidden; background: #092c50; }
    .photo img { width: 100%; height: 100%; object-fit: cover; object-position: center; }
    h3 { margin-bottom: .375rem; font-weight: 800; }
    footer { display: grid; align-content: center; min-height: 11cqw; padding: 1.5cqw 6cqw; }
    .caption { margin-top: .75rem; font-size: .875rem; overflow-wrap: anywhere; }
    .caption p + p { margin-top: .4rem; }
    .caption ul { list-style: disc; padding-left: 1.2em; margin-bottom: .4rem; }
  `,
})
export class HiringPreview {
  readonly details = input.required<HiringDetails>();
  readonly position = input.required<string>();
  readonly qualifications = input.required<string[]>();
  readonly roles = input<{ id: string; name: string; job_description: string | null; qualifications: string[] }[]>([]);
  readonly company = input.required<string>();
  readonly logo = input<string | null>(null);
  readonly photo = input<string | null>(null);
  readonly photoAlt = input('');
  protected readonly applicationBanner = computed(() => {
    const instructions = this.details().apply.trim();
    return instructions && Array.from(instructions).length <= 72 ? instructions : 'Apply now';
  });
  protected readonly compensation = computed(() => {
    const details = this.details();
    const pay = details.pay_basis && details.pay_amount !== null && details.pay_amount > 0
      ? `${pesos(details.pay_amount)} ${unit(details.pay_basis)}`
      : PAY_LABELS[details.pay_basis as PayBasis];
    const allowance = details.allowance_offered
      ? [
          details.allowance_amount !== null && details.allowance_amount > 0
            ? `${pesos(details.allowance_amount)} allowance` : 'Allowance',
          unit(details.allowance_basis),
        ].filter(Boolean).join(' ')
      : '';
    return [pay, allowance].filter(Boolean).join(' + ');
  });
}
