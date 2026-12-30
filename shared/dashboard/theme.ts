const preference = 'cargo-ui-theme';

export function prefersDark(view: Window | null): boolean {
  try {
    const saved = view?.localStorage?.getItem(preference);
    if (saved === 'dark' || saved === 'light') return saved === 'dark';
  } catch { /* Storage may be disabled. */ }
  return !!view?.matchMedia?.('(prefers-color-scheme: dark)').matches;
}

export function applyTheme(doc: Document, dark: boolean, save = false): void {
  doc.documentElement.classList.toggle('cr-dark', dark);
  doc.querySelector('meta[name="theme-color"]')?.setAttribute('content', dark ? '#10121e' : '#dff0ff');
  if (save) {
    try {
      doc.defaultView?.localStorage?.setItem(preference, dark ? 'dark' : 'light');
    } catch { /* Keep the selected theme for this session. */ }
  }
}
