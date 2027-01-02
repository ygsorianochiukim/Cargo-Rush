<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class DiscordDailyFunds
{
    /** @return list<string> */
    public function lines(array $report): array
    {
        $date = CarbonImmutable::parse($report['day'])->format('M j, Y');
        if (! $report['closing']) {
            return ["**{$date} · Balance unavailable**", 'Set up the company fund accounts in Cash Flow before reviewing the daily balance.'];
        }

        $opening = $report['opening']['cash_on_hand_cents'];
        $closing = $report['closing']['cash_on_hand_cents'];
        $sections = [];
        $totals = [];
        $entries = collect($report['entries'])->filter(fn ($entry) => $entry['changes']['cash_on_hand_cents'] !== 0);
        $cancelled = $entries->groupBy('key')->filter(fn ($group) => $group->contains('reversal', true)
            && $group->sum('changes.cash_on_hand_cents') === 0);

        foreach ($entries as $entry) {
            $amount = $entry['changes']['cash_on_hand_cents'];
            $internal = array_sum($entry['changes']) === 0;
            if ($cancelled->has($entry['key'])) {
                // Show a same-day offset only once. Neither side affects the amount spent.
                if ($entry['reversal']) {
                    continue;
                }
                $group = 'Cancelled or reversed · excluded from totals';
            } elseif ($entry['kind'] === 'balance_edit') {
                $group = 'Manual adjustments';
            } elseif ($entry['reversal']) {
                $group = 'Returns and reversals';
            } elseif ($internal) {
                $group = $amount > 0 ? 'Transfers into cash' : 'Transfers out of cash';
            } else {
                $group = $amount > 0 ? 'Cash received' : 'Cash payments';
            }

            $label = $entry['label'];
            if ($internal && $entry['kind'] !== 'balance_edit') {
                $bank = $entry['changes']['savings_balance_cents'] !== 0 ? 'Savings' : 'Checking';
                $label = $amount > 0 ? "{$bank} to Cash on hand" : "Cash on hand to {$bank}";
                if (str_contains($entry['label'], ' · ')) {
                    $label .= ' · '.Str::after($entry['label'], ' · ');
                }
            }
            $label = Str::limit(Str::squish(preg_replace('/[^\pL\pM\pN .,·()&\/-]/u', ' ', $label)), 125);
            $value = $this->money(abs($amount));
            if (! $cancelled->has($entry['key'])) {
                $totals[$group] = ($totals[$group] ?? 0) + $amount;
                $value = ($amount > 0 ? '+' : '−').$value;
            }
            $sections[$group][] = "• **{$value}** · {$label} · {$entry['time']}";
        }

        $lines = ["**Cash on hand · {$date}**", 'Opening balance · '.$this->money($opening)];
        foreach ($totals as $name => $amount) {
            $lines[] = $name.' · '.($amount < 0 ? '−' : '+').$this->money(abs($amount));
        }
        $lines[] = 'Remaining cash · **'.$this->money($closing).'**';
        $lines[] = 'Total company fund · **'.$this->money(array_sum($report['closing'])).'** including cash, checking, savings and COOP';
        if ($opening < 0 || $closing < 0) {
            $lines[] = '⚠ Negative cash balance. Check the opening balance and fund history before relying on this report.';
        }
        if (! $sections) {
            $lines[] = 'No cash-on-hand movements were recorded.';
        }
        foreach ($sections as $heading => $items) {
            $lines[] = "**{$heading}**\n".array_shift($items);
            array_push($lines, ...$items);
        }

        return $lines;
    }

    private function money(int $cents): string
    {
        return ($cents < 0 ? '−' : '').'₱'.number_format(abs($cents) / 100, 2);
    }
}
