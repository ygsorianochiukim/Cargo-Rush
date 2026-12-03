import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { describe, expect, it } from 'vitest';

import { Driver } from '../models/driver/driver.model';
import { HelperPicker } from './helper-picker';

const person = (id: string, name: string): Driver =>
  ({ id, name, status: 'available' }) as unknown as Driver;

const ROSTER = [person('d1', 'Marco Reyes'), person('h1', 'Ana Lim'), person('h2', 'Ben Cruz')];

@Component({
  imports: [HelperPicker],
  template: `<app-helper-picker [drivers]="roster" [driverId]="driver()" [(value)]="helpers" />`,
})
class Host {
  readonly roster = ROSTER;
  readonly driver = signal<string | null>('d1');
  readonly helpers = signal<string[]>([]);
}

function mount() {
  const fixture = TestBed.createComponent(Host);
  fixture.detectChanges();

  const el = fixture.nativeElement as HTMLElement;
  const search = (query: string) => {
    const input = el.querySelector<HTMLInputElement>('input[type="search"]')!;
    input.value = query;
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  };
  const results = () => el.querySelectorAll<HTMLButtonElement>('ul[aria-label="Matching helpers"] button');
  const offered = () =>
    Array.from(results(), (button) => button.textContent?.trim());
  const chips = () =>
    Array.from(el.querySelectorAll('ul[aria-label="Helpers on this run"] li'), (li) => li.textContent?.trim());

  const pick = (name: string) => {
    search(name);
    results()[0].click();
    fixture.detectChanges();
  };

  return { fixture, el, search, offered, chips, pick };
}

describe('HelperPicker', () => {
  it('does not offer the driver as a helper', () => {
    const { search, offered } = mount();

    search('marco');
    expect(offered()).toEqual([]);
    search('lim');
    expect(offered()).toEqual(['Ana Lim']);
  });

  it('adds several helpers in order, and stops offering the ones already on', () => {
    const { fixture, offered, chips, pick, search } = mount();

    pick('cruz');
    search('cruz');
    expect(offered()).toEqual([]);
    pick('lim');

    expect(fixture.componentInstance.helpers()).toEqual(['h2', 'h1']);
    expect(chips()).toEqual(['Ben Cruz', 'Ana Lim']);
  });

  it('takes a helper off with their remove button', () => {
    const { fixture, el, pick } = mount();

    pick('lim');
    pick('cruz');

    (el.querySelector('button[aria-label="Remove Ana Lim"]') as HTMLButtonElement).click();
    fixture.detectChanges();

    expect(fixture.componentInstance.helpers()).toEqual(['h2']);
  });
});
