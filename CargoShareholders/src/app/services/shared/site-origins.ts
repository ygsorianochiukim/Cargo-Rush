export function cargoAppOrigin(): string {
  return document.querySelector<HTMLMetaElement>('meta[name="cargo-app-origin"]')?.content
    || 'http://localhost:4200';
}
