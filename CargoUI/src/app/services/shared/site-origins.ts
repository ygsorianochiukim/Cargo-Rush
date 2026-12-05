import { environment } from '../../../environments/environment';

export function marketingOrigin(): string {
  return document.querySelector<HTMLMetaElement>('meta[name="cargo-marketing-origin"]')?.content
    || (environment.production ? '' : 'http://localhost:4201');
}
