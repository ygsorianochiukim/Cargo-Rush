import { afterNextRender, ChangeDetectionStrategy, Component, DestroyRef, ElementRef, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { NavigationStart, Router, RouterOutlet } from '@angular/router';
import { ResponseAlerts } from './services/shared/response-alert.service';
import { ThemeService } from './services/shared/theme.service';
import { ResponseAlert } from './shared/response-alert';
import { observePageAlerts } from './shared/page-alerts';

@Component({
  selector: 'app-root',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [RouterOutlet, ResponseAlert],
  templateUrl: './app.html',
  styleUrl: './app.css',
})
export class App {
  constructor() {
    inject(ThemeService);
    const alerts = inject(ResponseAlerts);
    const root = inject(ElementRef<HTMLElement>).nativeElement;
    const destroy = inject(DestroyRef);
    afterNextRender(() => destroy.onDestroy(observePageAlerts(root, alerts)));
    inject(Router).events.pipe(takeUntilDestroyed()).subscribe(event => {
      if (event instanceof NavigationStart) alerts.dismiss();
    });
  }
}
