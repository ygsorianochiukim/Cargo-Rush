import { HttpClient, HttpContext } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, map } from 'rxjs';

import { Envelope, ListQuery } from '../../models/shared/envelope.model';
import { environment } from '../../../environments/environment';

@Injectable({ providedIn: 'root' })
export class ApiService {
  private readonly http = inject(HttpClient);
  private readonly base = `${environment.apiUrl}/api/v1`;
  private readonly options = { withCredentials: true } as const;

  csrfCookie(): Observable<void> {
    return this.http.get<void>(`${environment.apiUrl}/sanctum/csrf-cookie`, this.options);
  }

  envelope<T>(path: string, query?: ListQuery, context?: HttpContext): Observable<Envelope<T>> {
    return this.http.get<Envelope<T>>(`${this.base}/${path}`, {
      ...this.options,
      params: query ? { ...query } : {},
      context,
    });
  }

  get<T>(path: string, query?: ListQuery, context?: HttpContext): Observable<T> {
    return this.envelope<T>(path, query, context).pipe(map(response => response.data));
  }

  post<T>(path: string, body: unknown): Observable<T> {
    return this.http.post<Envelope<T>>(`${this.base}/${path}`, body, this.options).pipe(map(response => response.data));
  }

  put<T>(path: string, body: unknown): Observable<T> {
    return this.http.put<Envelope<T>>(`${this.base}/${path}`, body, this.options).pipe(map(response => response.data));
  }

  postVoid(path: string): Observable<void> {
    return this.http.post<void>(`${this.base}/${path}`, {}, this.options);
  }
}
