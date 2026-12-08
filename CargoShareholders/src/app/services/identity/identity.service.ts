import { HttpContext } from '@angular/common/http';
import { Injectable, inject, signal } from '@angular/core';
import { Observable, finalize, shareReplay, switchMap, tap } from 'rxjs';

import { Credentials, Me } from '../../models/identity/identity.model';
import { ApiService } from '../shared/api.service';
import { AUTH_PROBE } from '../shared/http-context';

@Injectable({ providedIn: 'root' })
export class IdentityService {
  private readonly api = inject(ApiService);
  private readonly meSignal = signal<Me | null>(null);
  private inFlight: Observable<Me> | null = null;

  readonly me = this.meSignal.asReadonly();

  load(): Observable<Me> {
    if (this.inFlight !== null) return this.inFlight;

    this.inFlight = this.api.get<Me>('me', undefined, new HttpContext().set(AUTH_PROBE, true)).pipe(
      tap((me) => this.meSignal.set(me)),
      finalize(() => {
        this.inFlight = null;
      }),
      shareReplay({ bufferSize: 1, refCount: false }),
    );

    return this.inFlight;
  }

  login(credentials: Credentials): Observable<Me> {
    return this.api.csrfCookie().pipe(
      switchMap(() => this.api.post<Me>('login', credentials)),
      tap((me) => this.meSignal.set(me)),
    );
  }

  can(permission: string): boolean {
    const held = this.meSignal()?.permissions ?? [];
    return held.includes('*') || held.includes(permission);
  }

  canViewShareholders(): boolean {
    return this.meSignal()?.portal_access?.shareholders === true;
  }

  logout(): Observable<void> {
    return this.api.postVoid('logout').pipe(
      finalize(() => {
        this.meSignal.set(null);
        this.inFlight = null;
      }),
    );
  }
}
