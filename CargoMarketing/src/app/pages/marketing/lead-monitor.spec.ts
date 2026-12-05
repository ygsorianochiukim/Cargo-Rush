import { of, Subject, throwError } from 'rxjs';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { LEAD_REFRESH_SECONDS, LeadMonitorState, monitorLeads } from './lead-monitor';

describe('automatic lead monitoring', () => {
  let visibility: DocumentVisibilityState;
  const tick = LEAD_REFRESH_SECONDS * 1000;

  beforeEach(() => {
    vi.useFakeTimers();
    visibility = 'visible';
    vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => visibility);
  });

  afterEach(() => {
    vi.restoreAllMocks();
    vi.useRealTimers();
  });

  it('refreshes while visible and checks immediately when the tab returns', () => {
    const read = vi.fn(() => of('leads'));
    const subscription = monitorLeads(document, read, new Subject<void>()).subscribe();
    try {
      vi.advanceTimersByTime(0);
      expect(read).toHaveBeenCalledTimes(1);
      vi.advanceTimersByTime(tick);
      expect(read).toHaveBeenCalledTimes(2);

      visibility = 'hidden';
      document.dispatchEvent(new Event('visibilitychange'));
      vi.advanceTimersByTime(2 * tick);
      expect(read).toHaveBeenCalledTimes(2);

      visibility = 'visible';
      document.dispatchEvent(new Event('visibilitychange'));
      vi.advanceTimersByTime(0);
      expect(read).toHaveBeenCalledTimes(3);
    } finally {
      subscription.unsubscribe();
    }
    vi.advanceTimersByTime(tick);
    expect(read).toHaveBeenCalledTimes(3);
  });

  it('keeps the last good result when a refresh fails and recovers on retry', () => {
    const refresh = new Subject<void>();
    let fail = false;
    let count = 3;
    const states: LeadMonitorState<number>[] = [];
    const subscription = monitorLeads(
      document,
      () => (fail ? throwError(() => new Error('Offline')) : of(count)),
      refresh,
    ).subscribe((state) => states.push(state));

    try {
      vi.advanceTimersByTime(0);
      const initial = states.at(-1);
      expect(initial).toMatchObject({ data: 3, failed: false });
      fail = true;
      vi.advanceTimersByTime(tick);
      expect(states.at(-1)).toEqual({ ...initial, failed: true });

      fail = false;
      count = 4;
      refresh.next();
      expect(states.at(-1)).toMatchObject({ data: 4, failed: false });
      expect(states.at(-1)?.checkedAt).not.toEqual(initial?.checkedAt);
    } finally {
      subscription.unsubscribe();
    }
  });
});
