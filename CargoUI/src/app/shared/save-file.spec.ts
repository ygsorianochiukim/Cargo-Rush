import { expect, it, vi } from 'vitest';

import { printFile } from './save-file';

it('reports a print request once, after invoking the browser print dialog', () => {
  vi.useFakeTimers();
  vi.spyOn(URL, 'createObjectURL').mockReturnValue('about:blank');
  vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});

  try {
    const requested = vi.fn();
    printFile(new Blob(), requested);
    expect(requested).not.toHaveBeenCalled();

    const frame = document.body.querySelector('iframe')!;
    vi.spyOn(frame.contentWindow!, 'focus').mockImplementation(() => {});
    const print = vi.spyOn(frame.contentWindow!, 'print').mockImplementation(() => {
      expect(requested).not.toHaveBeenCalled();
    });

    frame.dispatchEvent(new Event('load'));
    frame.dispatchEvent(new Event('load'));
    expect(print).toHaveBeenCalledOnce();
    expect(requested).toHaveBeenCalledOnce();
  } finally {
    vi.runOnlyPendingTimers();
    vi.useRealTimers();
    vi.restoreAllMocks();
  }
});
