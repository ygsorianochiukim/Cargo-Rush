<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

class GmailSentHistory
{
    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me';

    public function enabled(): bool
    {
        return filled(config('services.marketing.gmail_sent_client_id'))
            && filled(config('services.marketing.gmail_sent_client_secret'))
            && filled(config('services.marketing.gmail_sent_refresh_token'));
    }

    public function lastSentTo(string $email, string $mailbox): ?Carbon
    {
        try {
            $tokenResponse = $this->client()->asForm()->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'refresh_token',
                'client_id' => config('services.marketing.gmail_sent_client_id'),
                'client_secret' => config('services.marketing.gmail_sent_client_secret'),
                'refresh_token' => config('services.marketing.gmail_sent_refresh_token'),
            ]);
            $token = $tokenResponse->json('access_token');
            abort_unless($tokenResponse->successful() && is_string($token) && $token !== '', 503, 'Reconnect the Cargo Rush Gmail mailbox.');

            $gmail = $this->client()->withToken($token);
            $profile = $gmail->get(self::API.'/profile', ['fields' => 'emailAddress']);
            abort_unless($profile->successful() && strcasecmp((string) $profile->json('emailAddress'), $mailbox) === 0,
                503, 'The connected Gmail account does not match the Cargo Rush outreach mailbox.');
            $search = $gmail->get(self::API.'/messages', [
                'labelIds' => 'SENT',
                'q' => 'to:'.$email,
                'maxResults' => 10,
                'fields' => 'messages(id),nextPageToken',
            ]);
            abort_unless($search->successful(), 503, 'Gmail Sent could not be checked.');

            foreach ((array) $search->json('messages') as $entry) {
                $id = data_get($entry, 'id');
                abort_unless(is_string($id) && preg_match('/\A[a-z0-9]+\z/i', $id), 503, 'Gmail returned an unreadable result.');
                $message = $gmail->get(self::API.'/messages/'.$id, [
                    'format' => 'metadata',
                    'metadataHeaders' => 'To',
                    'fields' => 'internalDate,payload(headers)',
                ]);
                abort_unless($message->successful(), 503, 'Gmail Sent could not be checked.');
                foreach ((array) $message->json('payload.headers') as $header) {
                    if (strtolower((string) data_get($header, 'name')) !== 'to') {
                        continue;
                    }
                    preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', (string) data_get($header, 'value'), $addresses);
                    if (in_array(strtolower($email), array_map('strtolower', $addresses[0]), true)) {
                        $sentAt = $message->json('internalDate');
                        abort_unless(is_numeric($sentAt), 503, 'Gmail returned a message without a send date.');

                        return Carbon::createFromTimestampMs((int) $sentAt);
                    }
                }
            }
            abort_if($search->json('nextPageToken'), 503, 'Gmail returned too many matches to confirm the recipient.');

            return null;
        } catch (ConnectionException) {
            abort(503, 'Gmail Sent is temporarily unavailable.');
        }
    }

    private function client(): PendingRequest
    {
        return Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6);
    }
}
