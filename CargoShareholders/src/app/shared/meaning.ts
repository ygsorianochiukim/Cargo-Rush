import { ChangeDetectionStrategy, Component, input } from '@angular/core';

@Component({
  selector: 'app-meaning',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <button type="button" class="help" aria-haspopup="dialog"
      [attr.aria-label]="'Explain ' + topic()" (click)="popup.showModal()">
      <span aria-hidden="true">?</span>
    </button>
    <dialog #popup [attr.aria-label]="topic()" (click)="$event.target === popup && popup.close()">
      <div class="body">
        <header>
          <strong>{{ topic() }}</strong>
          <button type="button" class="close" aria-label="Close" (click)="popup.close()">×</button>
        </header>
        <p>{{ message() }}</p>
        @if (detail()) { <p class="detail">{{ detail() }}</p> }
      </div>
    </dialog>
  `,
  styles: `
    :host { display: inline-flex; vertical-align: middle; flex: none; }
    button { display: grid; place-items: center; cursor: pointer; border-radius: 50%; }
    .help { width: 30px; height: 30px; color: var(--color-cr-violet); }
    .help span {
      display: grid; place-items: center; width: 19px; height: 19px;
      border-radius: 50%; font-family: var(--font-sans);
      font-size: 13px; line-height: 1; font-weight: 600;
      background: var(--color-cr-tint); border: 1px solid currentColor;
    }
    .help:hover span, .help:focus-visible span {
      background: var(--color-cr-violet); color: var(--color-cr-surface);
    }
    dialog {
      margin: auto; padding: 0; border-radius: 16px; width: min(360px, 90vw);
      max-height: 85dvh; background: var(--color-cr-surface); color: var(--color-cr-ink);
      box-shadow: var(--shadow-panel); border: 1px solid var(--color-cr-line);
      font: 400 14px/1.55 var(--font-sans); text-align: left; text-transform: none;
      letter-spacing: normal; white-space: normal; overflow-wrap: anywhere;
    }
    dialog::backdrop { background: rgb(10 12 30 / 45%); }
    .body { padding: 18px 20px 20px; }
    header { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
    strong { font-size: 17px; font-weight: 600; }
    .close {
      flex-shrink: 0; width: 32px; height: 32px; font-size: 22px; line-height: 1;
      background: var(--color-cr-tint); color: var(--color-cr-ink);
    }
    .close:hover { color: var(--color-cr-violet); }
    p { margin-top: 10px; }
    .detail { padding: 10px 12px; border-radius: 10px; background: var(--color-cr-tint); }
  `,
})
export class Meaning {
  readonly topic = input.required<string>();
  readonly message = input.required<string>();
  readonly detail = input('');
}
