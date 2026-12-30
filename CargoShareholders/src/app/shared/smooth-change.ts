import { afterNextRender, Directive, ElementRef, inject, Injector, input, OnChanges, SimpleChanges } from '@angular/core';

// Interpolate between two content heights, then return the panel to normal document flow.
@Directive({ selector: '[appSmoothChange]' })
export class SmoothChange implements OnChanges {
  readonly appSmoothChange = input<unknown>();
  private readonly element = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly injector = inject(Injector);
  private animation?: Animation;

  ngOnChanges(changes: SimpleChanges) {
    if (!changes['appSmoothChange'].firstChange) this.start();
  }

  start() {
    const el = this.element;
    const view = el.ownerDocument.defaultView;
    if (!el.animate || !view?.matchMedia?.('(prefers-reduced-motion: no-preference)').matches) return;

    const from = el.getBoundingClientRect().height;
    this.animation?.cancel();
    afterNextRender(() => {
      if (!el.isConnected) return;
      const to = el.getBoundingClientRect().height;
      this.animation = el.animate([
        { height: from + 'px', opacity: 0.65, overflow: 'clip' },
        { height: to + 'px', opacity: 1, overflow: 'clip' },
      ], { duration: 210, easing: 'cubic-bezier(0.2, 0, 0, 1)' });
    }, { injector: this.injector });
  }
}
