import { ChangeDetectionStrategy, Component, input } from '@angular/core';

export interface MarketingContact {
  email: string;
  mobile: string;
  address: string;
  website: string;
  caption: string;
}

export function postCaption(
  post: { hook: string; caption: string; cta: string },
  contact: MarketingContact | null,
): string {
  return [post.hook, post.caption, post.cta, contact?.caption].filter(Boolean).join('\n\n');
}

@Component({
  selector: 'app-post-contact',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (contact(); as details) {
      <div class="mt-3 space-y-1 border-t border-cr-line pt-3 text-sm">
        <p>
          Visit our website:
          <a
            [href]="details.website"
            target="_blank"
            rel="noopener noreferrer"
            class="break-all font-semibold text-cr-blue underline"
          >{{ details.website }}</a>
        </p>
        <p>Email: {{ details.email }}</p>
        <p>Mobile: {{ details.mobile }}</p>
        <p>Address: {{ details.address }}</p>
      </div>
    }
  `,
})
export class PostContact {
  readonly contact = input.required<MarketingContact | null>();
}
