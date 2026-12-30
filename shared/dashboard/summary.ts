export interface Breakdown {
  label: string;
  value: number;
}

export function ringRows(segments: Breakdown[]) {
  const total = segments.reduce((sum, row) => sum + row.value, 0);
  const valid = total > 0 && segments.every(row => row.value >= 0);
  const visible = segments.length <= 5 ? segments : [
    ...segments.slice(0, 4),
    { label: 'Other', value: segments.slice(4).reduce((sum, row) => sum + row.value, 0) },
  ];
  return visible.map((row, index) => {
    const radius = 96 - index * 17;
    return {
      ...row,
      path: 'M 0 ' + (100 - radius) + ' a ' + radius + ' ' + radius + ' 0 0 1 0 ' + radius * 2,
      percent: valid ? row.value / total * 100 : null,
    };
  });
}

export function sparkPoints(values: number[]) {
  const low = Math.min(...values);
  const range = Math.max(...values) - low;
  return values.map((value, i) => ({
    value,
    x: values.length === 1 ? 50 : 100 * i / (values.length - 1),
    y: range ? 55 - 48 * (value - low) / range : 32,
  }));
}

export function sparkPath(values: number[]) {
  if (values.length < 2) return '';
  return sparkPoints(values).map(({ x, y }, i) =>
    (i === 0 ? 'M' : 'L') + x.toFixed(2) + ' ' + y.toFixed(2)
  ).join(' ');
}

export type Layout = 'overview' | 'metrics' | 'compact';

export function savedLayout(key: string): Layout {
  try {
    const layout = window.localStorage?.getItem('dashboard-layout-' + key);
    if (layout === 'metrics' || layout === 'compact') return layout;
  } catch { /* The browser may block storage. */ }
  return 'overview';
}

export function saveLayout(key: string, layout: Layout) {
  try {
    window.localStorage?.setItem('dashboard-layout-' + key, layout);
  } catch { /* The in-memory choice still applies. */ }
}
