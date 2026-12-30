import { DOCUMENT } from '@angular/common';
import { Injectable, inject, signal } from '@angular/core';

import { applyTheme, prefersDark } from '../../../../../shared/dashboard/theme';

@Injectable({ providedIn: 'root' })
export class ThemeService {
  private readonly document = inject(DOCUMENT);
  readonly dark = signal(prefersDark(this.document.defaultView));

  constructor() {
    applyTheme(this.document, this.dark());
  }

  toggle(): void {
    this.dark.update(value => !value);
    applyTheme(this.document, this.dark(), true);
  }
}
