export interface Envelope<T> {
  data: T;
  meta?: Record<string, unknown>;
}

export interface ListQuery {
  page: number;
}
