import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { ResponseAlerts } from '../services/shared/response-alert.service';
import { observePageAlerts } from './page-alerts';

describe('Page alerts', () => {
  let root: HTMLElement;
  let alerts: ResponseAlerts;
  let stop: () => void;

  beforeEach(() => {
    root = document.createElement('main');
    document.body.append(root);
    alerts = new ResponseAlerts();
    stop = observePageAlerts(root, alerts);
  });

  afterEach(() => {
    stop();
    root.remove();
  });

  it('presents new errors without copying retry controls or reopening on identical text', async () => {
    root.innerHTML = '<section><p role="alert">Cannot load trips. <button>Retry</button></p></section>';
    await Promise.resolve();
    expect(alerts.message()).toBe('Cannot load trips.');
    expect(root.querySelector('button')?.textContent).toBe('Retry');
    alerts.dismiss();
    const node = root.querySelector('p')!.firstChild!;
    node.textContent = 'Cannot load trips.';
    await Promise.resolve();
    expect(alerts.message()).toBeNull();
    node.textContent = 'Connection lost.';
    await Promise.resolve();
    expect(alerts.message()).toBe('Connection lost.');
  });

  it('shows warnings only for the active dialog and preserves a specific API failure', async () => {
    const close = alerts.registerDialog('review');
    root.innerHTML = `
      <p role="alert">Background error</p>
      <app-modal><div role="dialog" aria-labelledby="review">
        <p data-warning="Deduction limit">Choose a smaller amount.</p>
      </div></app-modal>`;
    await Promise.resolve();
    expect(alerts.warningTitle()).toBe('Deduction limit');
    expect(alerts.message()).toBe('Choose a smaller amount.');
    alerts.show('Insufficient cash.');
    root.querySelector('[data-warning]')!.textContent = 'Other message';
    await Promise.resolve();
    expect(alerts.message()).toBe('Insufficient cash.');
    close();
    expect(alerts.message()).toBeNull();
  });

  it('skips field hints, hidden alerts and success notices, and handles a change to error', async () => {
    root.innerHTML = `
      <app-field><span role="alert">Required</span></app-field>
      <p role="alert" data-field-error>Missing amount</p>
      <div hidden><p role="alert">Hidden error</p></div>
      <p role="status">Saved</p>`;
    await Promise.resolve();
    expect(alerts.message()).toBeNull();
    const notice = root.querySelector('[role=status]')!;
    notice.textContent = 'Could not save.';
    notice.setAttribute('role', 'alert');
    await Promise.resolve();
    expect(alerts.message()).toBe('Could not save.');
    alerts.dismiss();
    stop();
    notice.textContent = 'No longer mounted';
    await Promise.resolve();
    expect(alerts.message()).toBeNull();
  });
});
