import { ChangeDetectionStrategy, Component, DestroyRef, ElementRef, inject, input, model, signal, viewChild } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';

import { Modal } from '../../shared/modal';
import { TicketService } from './ticket.service';

interface SnipPoint {
  x: number;
  y: number;
}

@Component({
  selector: 'app-report-issue',
  standalone: true,
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FormsModule, Modal, RouterLink],
  templateUrl: './report-issue.html',
})
export class ReportIssue {
  readonly open = model(false);
  readonly page = input.required<string>();
  private readonly tickets = inject(TicketService);
  private readonly destroy = inject(DestroyRef);
  protected readonly pending = signal(false);
  protected readonly capturing = signal(false);
  protected readonly error = signal('');
  protected readonly submitted = signal(false);
  protected readonly preview = signal('');
  protected readonly start = signal<SnipPoint | null>(null);
  protected readonly end = signal<SnipPoint | null>(null);
  private readonly image = viewChild<ElementRef<HTMLImageElement>>('previewImage');
  protected title = '';
  protected description = '';
  private screenshot: Blob | null = null;
  private stream: MediaStream | null = null;

  constructor() {
    this.destroy.onDestroy(() => {
      this.stream?.getTracks().forEach((track) => track.stop());
      this.removeScreenshot();
    });
  }

  protected async capture(): Promise<void> {
    if (!navigator.mediaDevices?.getDisplayMedia) {
      this.error.set('Screen capture is unavailable in this browser. Upload a screenshot instead.');
      return;
    }

    this.error.set('');
    this.capturing.set(true);
    const video = document.createElement('video');
    video.muted = true;
    try {
      this.stream = await navigator.mediaDevices.getDisplayMedia({
        video: { displaySurface: 'browser' },
        audio: false,
        preferCurrentTab: true,
        monitorTypeSurfaces: 'exclude',
      } as DisplayMediaStreamOptions);
      if (this.destroy.destroyed) return;
      const surface = this.stream.getVideoTracks()[0]?.getSettings().displaySurface;
      if (surface && surface !== 'browser') {
        this.error.set('Choose the Cargo Rush browser tab, or upload a screenshot.');
        return;
      }
      video.srcObject = this.stream;
      await video.play();
      await new Promise<void>((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve())));
      const canvas = this.canvas(video.videoWidth, video.videoHeight);
      canvas.getContext('2d')!.drawImage(video, 0, 0, canvas.width, canvas.height);
      const screenshot = await this.encode(canvas);
      if (!this.destroy.destroyed) this.useScreenshot(screenshot);
    } catch (error) {
      if (!(error instanceof DOMException && error.name === 'NotAllowedError')) {
        this.error.set('Could not capture the page. Upload a screenshot instead.');
      }
    } finally {
      video.pause();
      video.srcObject = null;
      this.stream?.getTracks().forEach((track) => track.stop());
      this.stream = null;
      this.capturing.set(false);
    }
  }

  protected upload(input: HTMLInputElement): void {
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type) || file.size > 4 * 1024 * 1024) {
      this.error.set('Choose a PNG, JPEG, or WebP image up to 4 MB.');
      return;
    }
    this.error.set('');
    this.useScreenshot(file);
  }

  protected removeScreenshot(): void {
    if (this.preview()) URL.revokeObjectURL(this.preview());
    this.preview.set('');
    this.screenshot = null;
    this.clearSelection();
  }

  protected select(event: PointerEvent, image: HTMLImageElement): void {
    if (event.button !== 0 || this.pending()) return;
    event.preventDefault();
    image.setPointerCapture(event.pointerId);
    this.start.set(this.point(event, image));
    this.end.set(this.start());
  }

  protected move(event: PointerEvent, image: HTMLImageElement): void {
    if (image.hasPointerCapture(event.pointerId)) this.end.set(this.point(event, image));
  }

  protected selection(): { x: number; y: number; width: number; height: number } | null {
    const start = this.start();
    const end = this.end();
    if (!start || !end) return null;
    return {
      x: Math.min(start.x, end.x),
      y: Math.min(start.y, end.y),
      width: Math.abs(start.x - end.x),
      height: Math.abs(start.y - end.y),
    };
  }

  protected clearSelection(): void {
    this.start.set(null);
    this.end.set(null);
  }

  protected async submit(): Promise<void> {
    if (this.pending() || !this.title.trim() || !this.description.trim()) return;
    this.pending.set(true);
    this.error.set('');
    const body = new FormData();
    body.set('title', this.title.trim());
    body.set('description', this.description.trim());
    body.set('page', this.page());
    try {
      const area = this.selection();
      const image = this.image()?.nativeElement;
      let screenshot = this.screenshot;
      if (area) {
        if (area.width < 0.01 || area.height < 0.01 || !image?.complete || !image.naturalWidth) {
          throw new Error('Select a larger area or clear the selection.');
        }
        const width = area.width * image.naturalWidth;
        const height = area.height * image.naturalHeight;
        const canvas = this.canvas(width, height);
        canvas.getContext('2d')!.drawImage(image, area.x * image.naturalWidth, area.y * image.naturalHeight,
          width, height, 0, 0, canvas.width, canvas.height);
        screenshot = await this.encode(canvas);
      }
      if (screenshot) body.set('screenshot', screenshot, 'issue-screenshot');
      this.tickets.report(body).subscribe({
        next: () => {
          this.pending.set(false);
          this.submitted.set(true);
          this.removeScreenshot();
        },
        error: (response) => {
          this.pending.set(false);
          this.error.set(Object.values(response.error?.errors ?? {}).flat().join(' ')
            || 'Could not submit the issue. Please try again.');
        },
      });
    } catch {
      this.pending.set(false);
      this.error.set('Could not crop the screenshot. Clear the selection or upload another image.');
    }
  }

  protected reset(): void {
    this.open.set(false);
    this.title = '';
    this.description = '';
    this.error.set('');
    this.submitted.set(false);
    this.removeScreenshot();
  }

  private useScreenshot(image: Blob): void {
    this.removeScreenshot();
    this.screenshot = image;
    this.preview.set(URL.createObjectURL(image));
  }

  private point(event: PointerEvent, image: HTMLImageElement): SnipPoint {
    const box = image.getBoundingClientRect();
    return {
      x: Math.max(0, Math.min(1, (event.clientX - box.left) / box.width)),
      y: Math.max(0, Math.min(1, (event.clientY - box.top) / box.height)),
    };
  }

  private canvas(width: number, height: number): HTMLCanvasElement {
    const canvas = document.createElement('canvas');
    const scale = Math.min(1, 2200 / Math.max(width, height));
    canvas.width = Math.max(1, Math.round(width * scale));
    canvas.height = Math.max(1, Math.round(height * scale));
    return canvas;
  }

  private encode(canvas: HTMLCanvasElement): Promise<Blob> {
    return new Promise((resolve, reject) => canvas.toBlob(
      (blob) => blob ? resolve(blob) : reject(new Error('Screenshot unavailable')),
      'image/jpeg',
      0.9,
    ));
  }
}
