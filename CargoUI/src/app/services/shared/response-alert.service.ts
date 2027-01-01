import { Injectable, signal } from '@angular/core';

@Injectable({ providedIn: 'root' })
export class ResponseAlerts {
  private readonly current = signal<string | null>(null);
  readonly message = this.current.asReadonly();
  private readonly title = signal<string | null>(null);
  readonly warningTitle = this.title.asReadonly();
  private readonly dialogs = signal<string[]>([]);
  private keepOnClose = false;

  // Only the frontmost dialog should announce the error and own its close button.
  registerDialog(id: string): () => void {
    this.dismiss();
    this.dialogs.update(ids => [...ids, id]);
    return () => {
      const active = this.visibleIn(id);
      if (active && !this.keepOnClose) this.dismiss();
      this.dialogs.update(ids => ids.filter(item => item !== id));
    };
  }

  visibleIn(id?: string): boolean {
    return this.dialogs().at(-1) === id;
  }

  show(message: string, keepOnClose = false): void {
    this.title.set(null);
    this.keepOnClose = keepOnClose;
    this.current.set(message);
  }

  warn(title: string, message: string): void {
    this.show(message);
    this.title.set(title);
  }

  dismissWarning(): void {
    if (this.title()) this.dismiss();
  }

  dismiss(): void {
    this.title.set(null);
    this.keepOnClose = false;
    this.current.set(null);
  }
}
