import { ResponseAlerts } from '../services/shared/response-alert.service';

const selector = '[role="alert"], [data-warning]';

function messageText(element: Element): string {
  // Keep button captions such as "Retry" out of the popup copy.
  const controls = 'button, [aria-hidden="true"]';
  if (element.querySelector(controls)) {
    element = element.cloneNode(true) as Element;
    element.querySelectorAll(controls).forEach(item => item.remove());
  }
  return element.textContent?.trim().replace(/\s+/g, ' ') ?? '';
}

// Routed pages also render local failures (downloads, panel loads, validation).
// Observe only changes within the app, leaving field hints and retry actions in place.
export function observePageAlerts(root: HTMLElement, alerts: ResponseAlerts): () => void {
  const announced = new WeakMap<Element, string>();
  const pending = new Set<Element>();

  function collect(element: Element) {
    if (element.matches(selector)) pending.add(element);
    if (element.childElementCount) element.querySelectorAll(selector).forEach(item => pending.add(item));
  }

  function present() {
    for (const element of pending) {
      if (!root.contains(element) || element.closest(
        'app-response-alert, app-field, app-helper-picker, label, [data-field-error], [hidden], [aria-hidden="true"]',
      )) continue;
      const panel = element.closest('app-modal [role="dialog"]');
      if (!alerts.visibleIn(panel?.getAttribute('aria-labelledby') ?? undefined)) continue;
      if (element.checkVisibility && !element.checkVisibility()) continue;

      const message = messageText(element);
      if (message === announced.get(element)) continue;
      announced.set(element, message);
      // An API error or a more specific warning may already own the popup.
      if (!message || alerts.message()) continue;
      const title = element.getAttribute('data-warning');
      if (title !== null) alerts.warn(title || 'Warning', message);
      else alerts.show(message);
    }
    pending.clear();
  }

  const observer = new MutationObserver(changes => {
    for (const change of changes) {
      const target = change.target instanceof Element ? change.target : change.target.parentElement;
      const alert = target?.closest(selector);
      if (alert) pending.add(alert);
      else if (change.type === 'attributes' && target) announced.delete(target);
      change.addedNodes.forEach(node => {
        if (node instanceof Element) collect(node);
      });
    }
    present();
  });
  observer.observe(root, {
    childList: true, subtree: true, characterData: true, attributeFilter: ['role', 'data-warning'],
  });
  collect(root);
  present();
  return () => observer.disconnect();
}
