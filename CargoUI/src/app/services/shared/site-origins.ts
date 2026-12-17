import { environment } from '../../../environments/environment';

export function marketingOrigin(): string {
  return document.querySelector<HTMLMetaElement>('meta[name="cargo-marketing-origin"]')?.content
    || (environment.production ? '' : 'http://localhost:4201');
}

export function quotationsOrigin(): string {
  return document.querySelector<HTMLMetaElement>('meta[name="cargo-quotations-origin"]')?.content
    || (environment.production ? '' : 'http://localhost:4204');
}
