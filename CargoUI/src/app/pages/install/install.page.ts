import { ChangeDetectionStrategy, Component, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { renderSVG } from 'uqr';
import { Wordmark } from '../../shared/wordmark';

@Component({
  selector: 'app-install',
  imports: [RouterLink, Wordmark],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './install.page.html',
})
export class InstallPage {
  protected readonly release = signal<{ url: string; qr: string; version: string } | null>(null);
  protected readonly status = signal('Checking for an Android release…');
  protected readonly failed = signal(false);
  protected readonly copyStatus = signal('Copy link');

  constructor() {
    void this.load();
  }

  protected async load() {
    this.failed.set(false);
    this.status.set('Checking for an Android release…');
    try {
      const response = await fetch('/install.json', {
        cache: 'no-store',
        signal: AbortSignal.timeout(10000),
      });
      if (!response.ok) throw new Error('Release configuration unavailable');
      const { androidUrl, version } = await response.json();
      if (androidUrl === null) {
        this.status.set('The Owners app is not available for download yet.');
        return;
      }
      const link = new URL(androidUrl);
      if (link.protocol !== 'https:' || !link.pathname.endsWith('.apk')) {
        throw new Error('Invalid APK URL');
      }
      const svg = renderSVG(link.href, { ecc: 'M', border: 4 });
      this.release.set({
        url: link.href,
        qr: 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg),
        version,
      });
    } catch {
      this.status.set('Couldn’t load the installation link.');
      this.failed.set(true);
    }
  }

  protected async copy(link: string) {
    try {
      await navigator.clipboard.writeText(link);
      this.copyStatus.set('Link copied');
    } catch {
      this.copyStatus.set('Select link below');
    }
  }
}
