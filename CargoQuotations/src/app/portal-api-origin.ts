export function portalApiOrigin(document: Document): string {
  const configured = document.querySelector<HTMLMetaElement>('meta[name="cargo-api-origin"]')?.content;
  if (configured) return configured.replace(/\/$/, '');

  const host = document.location.hostname;
  return host === 'localhost' || host === '127.0.0.1' ? `http://${host}:8000` : '';
}
