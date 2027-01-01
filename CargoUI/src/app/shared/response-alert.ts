import { afterRenderEffect, ChangeDetectionStrategy, Component, ElementRef, inject, input, output, viewChild } from '@angular/core';
import { ResponseAlerts } from '../services/shared/response-alert.service';
import { Icon } from './icon';

@Component({
  selector: 'app-response-alert',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon],
  template: `
    @if (alerts.visibleIn(dialogId()) && alerts.message(); as message) {
      @let title = alerts.warningTitle();
      @let id = dialogId() ?? 'cr-page';
      @let copy = popupCopy(message, title);
      <dialog #popup role="alertdialog" aria-modal="true"
        [attr.aria-labelledby]="id + '-alert-title'"
        [attr.aria-describedby]="id + '-alert-message'"
        class="cr-no-print m-auto w-[min(20rem,calc(100vw-2rem))] rounded-panel border border-cr-line bg-cr-surface px-5 py-5 text-center text-cr-ink shadow-xl"
        (cancel)="$event.preventDefault(); dismissPopup()"
        (keydown.escape)="$event.preventDefault(); $event.stopPropagation(); dismissPopup()"
        (keydown.tab)="$event.preventDefault(); $event.stopPropagation()">
        <span class="mx-auto grid size-10 place-items-center rounded-full"
          [class]="title ? 'bg-cr-warning-bg text-cr-warning' : 'bg-cr-red-bg text-cr-red'">
          <app-icon name="incident" [size]="21" />
        </span>
        <h3 [id]="id + '-alert-title'" class="mt-3 text-[16px] font-semibold normal-case [overflow-wrap:anywhere]">
          {{ copy.heading }}
        </h3>
        <p [id]="id + '-alert-message'" class="mt-1 max-h-[35dvh] overflow-y-auto text-[13px] leading-5 text-cr-ink-muted [overflow-wrap:anywhere]">
          {{ copy.detail }}
        </p>
        <button type="button" autofocus (click)="dismissPopup()"
          class="mt-4 min-h-9 min-w-24 rounded-control bg-cr-blue px-5 text-sm font-semibold text-white hover:bg-cr-blue-hover">
          OK
        </button>
      </dialog>
    }
  `,
  styles: `
    dialog::backdrop { background: rgb(6 11 24 / 55%); }
    @media (prefers-reduced-motion: no-preference) {
      dialog[open] { animation: pop-in 140ms ease-out; }
      @keyframes pop-in { from { opacity: 0; transform: translateY(4px) scale(.98); } }
    }
  `,
})
export class ResponseAlert {
  readonly dialogId = input<string>();
  readonly popupDismissed = output<void>();
  protected readonly alerts = inject(ResponseAlerts);
  private readonly popup = viewChild<ElementRef<HTMLDialogElement>>('popup');

  constructor() {
    afterRenderEffect(() => {
      const dialog = this.popup()?.nativeElement;
      if (dialog && !dialog.open) {
        // The native top layer keeps the form inert without moving or resetting it.
        dialog.showModal();
      }
    });
  }

  protected popupCopy(message: string, title: string | null) {
    const sentences = !title && message.match(/^([^.!?\n]{1,48})\.\s+(.+)$/s);
    return sentences
      ? { heading: sentences[1], detail: sentences[2] }
      : { heading: title ?? 'Unable to continue', detail: message };
  }

  protected dismissPopup(): void {
    this.popup()?.nativeElement.close();
    this.alerts.dismiss();
    this.popupDismissed.emit();
  }
}
