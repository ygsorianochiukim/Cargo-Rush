import { TestBed } from '@angular/core/testing';
import { expect, it } from 'vitest';
import { ThemeService } from './theme.service';

it('restores the chosen color scheme and can switch back to light mode', () => {
  const view = document.defaultView!;
  const original = Object.getOwnPropertyDescriptor(view, 'localStorage');
  const items = new Map([['cargo-ui-theme', 'light']]);
  const storage = {
    getItem: (key: string) => items.get(key) ?? null,
    setItem: (key: string, value: string) => items.set(key, value),
  };
  Object.defineProperty(view, 'localStorage', { configurable: true, value: storage });
  try {
    const theme = TestBed.inject(ThemeService);
    expect(theme.dark()).toBe(false);
    theme.toggle();
    expect(document.documentElement.classList.contains('cr-dark')).toBe(true);
    TestBed.resetTestingModule();
    const restored = TestBed.inject(ThemeService);
    expect(restored.dark()).toBe(true);
    restored.toggle();
    expect(document.documentElement.classList.contains('cr-dark')).toBe(false);
    expect(storage.getItem('cargo-ui-theme')).toBe('light');
  } finally {
    if (original) Object.defineProperty(view, 'localStorage', original);
    else Reflect.deleteProperty(view, 'localStorage');
    document.documentElement.classList.remove('cr-dark');
  }
});
