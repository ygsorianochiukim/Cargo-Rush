import {
  EMPTY,
  Observable,
  catchError,
  defer,
  distinctUntilChanged,
  fromEvent,
  map,
  merge,
  of,
  scan,
  startWith,
  switchMap,
  timer,
} from 'rxjs';

export const LEAD_REFRESH_SECONDS = 30;

export interface LeadMonitorState<T> {
  data: T | null;
  checkedAt: Date | null;
  failed: boolean;
}

export function monitorLeads<T>(
  document: Document,
  request: () => Observable<T>,
  refresh: Observable<void>,
): Observable<LeadMonitorState<T>> {
  const initial: LeadMonitorState<T> = { data: null, checkedAt: null, failed: false };
  const automatic = fromEvent(document, 'visibilitychange').pipe(
    startWith(null),
    map(() => document.visibilityState !== 'hidden'),
    distinctUntilChanged(),
    switchMap((visible) => (visible ? timer(0, LEAD_REFRESH_SECONDS * 1000) : EMPTY)),
  );

  return merge(automatic, refresh).pipe(
    switchMap(() =>
      defer(request).pipe(
        map((data) => ({ data, checkedAt: new Date(), failed: false })),
        catchError(() => of({ failed: true })),
      ),
    ),
    scan((state, update) => ({ ...state, ...update }), initial),
    startWith(initial),
  );
}
