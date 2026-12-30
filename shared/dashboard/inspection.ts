// Line points sit at the endpoints. Bar groups occupy equal-width intervals.
export function indexAt(event: PointerEvent, count: number, bars = false): number {
  const { left, width } = (event.currentTarget as Element).getBoundingClientRect();
  if (!width || count < 2) return 0;
  const fraction = (event.clientX - left) / width;
  const index = bars ? Math.floor(fraction * count) : Math.round(fraction * (count - 1));
  return Math.max(0, Math.min(count - 1, index));
}
