export function ungroupAmount(value: string): string {
  const amount = value.trim();
  return /\.[^,]*,/.test(amount) ? amount : amount.replace(/,/g, '');
}

export function groupAmount(value: string | number | null | undefined): string {
  const raw = ungroupAmount(String(value ?? ''));
  return raw.replace(/^[+-]?\d+/, (whole) => whole.replace(/\B(?=(\d{3})+(?!\d))/g, ','));
}

export function parseAmount(value: string): number | null {
  const raw = ungroupAmount(value);
  if (!/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/.test(raw)) return null;

  const amount = Number(raw);
  return Number.isFinite(amount) ? amount : null;
}
