<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class DiscordFinanceCalendar
{
    private function client(#[\SensitiveParameter] string $token): PendingRequest
    {
        return Http::baseUrl('https://discord.com/api/v10/')->withToken($token, 'Bot')
            ->withoutRedirecting()->connectTimeout(5)->timeout(15);
    }

    public function destination(#[\SensitiveParameter] string $token, string $channel, ?string $anchor): array
    {
        $http = $this->client($token);
        $destination = $http->get("channels/{$channel}")->throw()->json();
        $guild = $destination['guild_id'] ?? null;
        $everyone = collect($destination['permission_overwrites'] ?? [])->firstWhere('id', $guild);
        if (! $guild || ($destination['type'] ?? null) !== 0 || ! ((int) ($everyone['deny'] ?? 0) & 1024)
            || ($anchor && $http->get("channels/{$anchor}")->throw()->json('guild_id') !== $guild)) {
            throw new RuntimeException('Check the private Finance approvals channel and server before sending.');
        }

        return $destination;
    }

    /**
     * @param  list<string>  $lines
     * @return array{changes:int, message_url:?string}
     */
    public function sync(#[\SensitiveParameter] string $token, string $channel, ?string $anchor, string $today, array $lines, bool $funds = false, bool $verifyExisting = false): array
    {
        $guild = $this->destination($token, $channel, $anchor)['guild_id'];
        $http = $this->client($token);
        $path = "channels/{$channel}";
        $pages = [];
        $text = '';
        $heading = '';
        foreach ($lines as $line) {
            if (str_starts_with($line, '**')) {
                $heading = explode("\n", $line, 2)[0];
            }
            if (mb_strlen($text) + mb_strlen($line) > 3500) {
                $pages[] = trim($text);
                $text = str_starts_with($line, '**') ? '' : $heading."\n";
            }
            $text .= $line."\n";
        }
        if ($text !== '') {
            $pages[] = trim($text);
        }

        $key = ($funds ? 'daily-funds' : 'finance-calendar').":{$channel}:{$today}:messages";
        $marker = ($funds ? 'Cargo Rush · Daily funds' : 'Cargo Rush')." · Manila · {$today} · ";
        $previous = Cache::get($key);
        if ($previous === null) {
            // Recover today's messages after a restart or a deployment with a fresh cache.
            $previous = [];
            $bot = $http->get('users/@me')->throw()->json('id');
            if (! $bot) {
                throw new RuntimeException('Could not verify the Discord bot.');
            }
            foreach ($http->get("{$path}/messages", ['limit' => 100])->throw()->json() as $message) {
                $footer = $message['embeds'][0]['footer']['text'] ?? '';
                if (($message['author']['id'] ?? null) !== $bot || ! str_starts_with($footer, $marker)) {
                    continue;
                }
                $page = substr($footer, strlen($marker));
                if (ctype_digit($page) && (int) $page >= 1) {
                    $previous[(int) $page - 1] = ['id' => $message['id'], 'text' => implode("\n", array_column($message['embeds'], 'description')),
                        'review' => ($message['components'][0]['components'][0]['custom_id'] ?? null) === 'payroll:page:0'];
                }
            }
        }

        $changes = 0;
        foreach (array_unique([...array_keys($pages), ...array_keys($previous)]) as $index) {
            $description = $pages[$index] ?? ($funds ? 'No further fund entries.' : 'No remaining deadlines on this page.');
            $old = $previous[$index] ?? null;
            $review = ! $funds && str_contains(strtolower($description), 'payroll');
            if (($old['text'] ?? null) === $description && ($old['review'] ?? false) === $review) {
                if (! $verifyExisting) {
                    continue;
                }
                // A deleted live test post can still be present in our cache.
                $existing = $http->get("{$path}/messages/{$old['id']}");
                if ($existing->status() === 404 && $existing->json('code') === 10008) {
                    $old = null;
                } else {
                    $existing->throw();
                    if ($existing->json('id') !== $old['id']) {
                        throw new RuntimeException('Could not verify the existing Discord message.');
                    }

                    continue;
                }
            }
            $page = $index + 1;
            // Keep summary and itemized sections together in a single daily post.
            $sections = $funds ? preg_split('/\n(?=\*\*)/u', $description) : [$description];
            $embeds = [[
                'title' => $funds ? 'Daily fund report · '.$today : 'Finance · due dates and cutoffs',
                'description' => array_shift($sections),
                'color' => $funds ? 0x17785A : 0x3677CA,
                'footer' => ['text' => $marker.$page],
            ]];
            foreach ($sections as $section) {
                $embeds[] = ['description' => $section, 'color' => str_starts_with($section, '**Cancelled') ? 0xE6A127 : 0x3677CA];
            }
            $body = [
                'embeds' => $embeds,
                'components' => $review ? [['type' => 1, 'components' => [[
                    'type' => 2, 'style' => 1, 'custom_id' => 'payroll:page:0', 'label' => 'Review payroll',
                ]]]] : [],
                'allowed_mentions' => ['parse' => []],
            ];
            $response = $old ? $http->patch("{$path}/messages/{$old['id']}", $body) : null;
            if (! $response || ($response->status() === 404 && $response->json('code') === 10008)) {
                $response = $http->post("{$path}/messages", [
                    ...$body, 'nonce' => substr(hash('sha256', "{$key}:{$page}"), 0, 24), 'enforce_nonce' => true,
                ]);
            }
            $id = $response->throw()->json('id');
            if (! $id) {
                throw new RuntimeException('Discord did not acknowledge the calendar message.');
            }
            $previous[$index] = ['id' => $id, 'text' => $description, 'review' => $review];
            Cache::put($key, $previous, now()->addDays(2));
            $changes++;
        }

        $first = $previous[0]['id'] ?? null;

        return ['changes' => $changes, 'message_url' => $first ? "https://discord.com/channels/{$guild}/{$channel}/{$first}" : null];
    }
}
