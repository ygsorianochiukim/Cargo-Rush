import { ChangeDetectionStrategy, Component, signal } from '@angular/core';
import { RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';

@Component({
  selector: 'app-quotations-root',
  imports: [RouterLink, RouterLinkActive, RouterOutlet],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <a class="skip-link" href="#main-content">Skip to content</a>
    <div class="shell" [class.nav-hidden]="!expanded()">
      <aside class="sidebar" id="portal-navigation" [attr.inert]="expanded() ? null : ''">
        <a class="brand" routerLink="/quotations">
          <img src="brand/logo-mark.png" alt="" width="38" height="25">
          <span><span class="wordmark">Cargo<span>Rush</span></span><small>Quotations</small></span>
        </a>
        <nav aria-label="Quotations">
          @for (item of links; track item.path) {
            <a [routerLink]="item.path" routerLinkActive="active" ariaCurrentWhenActive="page">
              @if (item.icon) {
                <img [src]="'brand/icons/' + item.icon + '.svg'" alt="">
              } @else {
                <span class="settings-icon" aria-hidden="true">⚙</span>
              }
              {{ item.label }}
            </a>
          }
        </nav>
        @if (backOffice) {
          <div class="sidebar-footer"><a [href]="backOffice">Back to Cargo Rush <span aria-hidden="true">↗</span></a></div>
        }
      </aside>

      <main id="main-content" tabindex="-1">
        <header class="topbar card">
          <button type="button" class="icon-button" aria-label="Toggle navigation" aria-controls="portal-navigation"
            [attr.aria-expanded]="expanded()" (click)="toggleNavigation()">
            <span aria-hidden="true">☰</span>
          </button>
          <span class="page-title">Quotations</span>
          <a class="button subtle" routerLink="/rate-cards">Published rates</a>
        </header>
        <div class="content"><router-outlet /></div>
      </main>
    </div>
  `,
})
export class App {
  protected readonly expanded = signal(!matchMedia('(max-width: 720px)').matches);
  protected readonly backOffice = document.querySelector<HTMLMetaElement>('meta[name="cargo-app-origin"]')?.content;
  protected readonly links = [
    { path: '/quotations', label: 'New quotation', icon: 'plus' },
    { path: '/rate-cards', label: 'Rate cards', icon: 'billing' },
    { path: '/saved', label: 'Saved quotations', icon: 'clipboard' },
    { path: '/settings', label: 'Settings' },
  ];

  protected toggleNavigation(): void {
    this.expanded.update((value) => !value);
  }
}
