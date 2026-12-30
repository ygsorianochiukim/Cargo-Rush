import { DatePipe, DecimalPipe, PercentPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, input, signal } from '@angular/core';

import { Card } from '../../shared/card';

const postTypes = [
  { key: 'campaign_posts', label: 'Campaign posts' },
  { key: 'single_posts', label: 'Single posts' },
  { key: 'reels', label: 'Reels' },
] as const;

type PostType = (typeof postTypes)[number]['key'];
type PostingDay = Record<PostType, number> & { date: string };

export interface PostingActivity {
  current: PostingDay[];
  previous: PostingDay[];
  estimated_posts: number;
  undated_posts: number;
}

function total(days: PostingDay[]): number {
  return days.reduce((sum, day) => sum + day.campaign_posts + day.single_posts + day.reels, 0);
}

@Component({
  selector: 'app-posting-activity',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DatePipe, DecimalPipe, PercentPipe],
  templateUrl: './posting-activity.html',
  styleUrl: './posting-activity.css',
})
export class PostingActivityChart {
  readonly activity = input.required<PostingActivity>();
  protected readonly hover = signal<number | null>(null);
  protected readonly selectedDate = signal<string | null>(null);
  protected readonly summary = computed(() => {
    const { current, previous } = this.activity();
    const currentTotal = total(current);
    const previousTotal = total(previous);
    const difference = currentTotal - previousTotal;
    return {
      current: currentTotal,
      previous: previousTotal,
      difference,
      percentChange: previousTotal > 0 ? difference / previousTotal : null,
      byType: postTypes.map(({ key, label }) => ({
        key,
        label,
        current: current.reduce((sum, day) => sum + day[key], 0),
        previous: previous.reduce((sum, day) => sum + day[key], 0),
      })),
    };
  });
  protected readonly bucketSize = computed(() => (this.activity().current.length > 7 ? 7 : 1));
  protected readonly buckets = computed(() => {
    const { current, previous } = this.activity();
    const step = this.bucketSize();
    return current
      .filter((_, index) => index % step === 0)
      .map((day, index) => {
        const offset = index * step;
        const currentDays = current.slice(offset, offset + step);
        const previousDays = previous.slice(offset, offset + step);
        return {
          start: day.date,
          end: currentDays[currentDays.length - 1].date,
          previousStart: previousDays[0].date,
          previousEnd: previousDays[previousDays.length - 1].date,
          current: total(currentDays),
          previous: total(previousDays),
        };
      });
  });
  protected readonly maximum = computed(() =>
    Math.max(1, ...this.buckets().map((bucket) => Math.max(bucket.current, bucket.previous))),
  );
  protected readonly axisLabels = computed(() => {
    const last = this.buckets().length - 1;
    if (last < 6) return new Set(this.buckets().map((_, index) => index));
    return new Set([0, Math.round(last / 3), Math.round((last * 2) / 3), last]);
  });
  protected readonly selected = computed(() =>
    this.buckets().find((bucket) => bucket.start === this.selectedDate()),
  );
}
