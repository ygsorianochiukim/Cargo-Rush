<?php

declare(strict_types=1);

namespace App\Domain\DeveloperTicket\Controllers;

use App\Domain\DeveloperTicket\Models\DeveloperTicket;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TicketRunnerController extends ApiController
{
    public function claim(): JsonResponse
    {
        $ticket = DB::transaction(function (): ?DeveloperTicket {
            $ticket = DeveloperTicket::query()->where('status', 'queued')->oldest()->orderBy('id')->lockForUpdate()->first();
            $ticket?->update([
                'status' => 'working',
                'attempt' => (string) Str::ulid(),
                'repository' => config('developer-tickets.repository'),
            ]);

            return $ticket;
        }, 3);

        if ($ticket === null) {
            return $this->noContent();
        }

        return $this->payload([
            'id' => $ticket->id,
            'title' => $ticket->title,
            'description' => $ticket->description,
            'page' => $ticket->page,
            'attempt' => $ticket->attempt,
            'repository' => $ticket->repository,
            'has_screenshot' => $ticket->screenshot_path !== null,
            'conversation' => $ticket->messages()->latest('id')->limit(16)->get(['author', 'body'])->reverse()->values(),
        ]);
    }

    public function screenshot(Request $request, string $id): StreamedResponse
    {
        $ticket = $this->attempt($request, $id)->firstOrFail();
        $disk = Storage::disk('local');
        abort_unless($ticket->screenshot_path && $disk->exists($ticket->screenshot_path), 404);

        return $disk->download($ticket->screenshot_path, basename($ticket->screenshot_path), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'pr_number' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'summary' => ['required', 'string', 'max:4000'],
            'question' => ['nullable', 'string', 'max:1200', 'prohibits:pr_number'],
        ]);
        $pr = $data['pr_number'] ?? null;
        $question = $data['question'] ?? null;
        DB::transaction(function () use ($request, $id, $data, $pr, $question): void {
            $ticket = $this->attempt($request, $id)->lockForUpdate()->first();
            abort_if($ticket === null, 409, 'This attempt is no longer active.');
            $status = match (true) {
                $question !== null => 'awaiting_reply',
                $pr !== null => 'review',
                default => 'needs_attention',
            };
            $ticket->addAgentMessage($question === null ? $data['summary'] : $data['summary']."\n\n".$question);
            $ticket->update([
                'status' => $status,
                'pr_number' => $pr,
                'pr_status' => $pr === null ? null : 'draft',
                'agent_summary' => $data['summary'],
                'attempt' => null,
            ]);
        }, 3);

        return $this->noContent();
    }

    public function pullRequests(Request $request): JsonResponse
    {
        $query = DeveloperTicket::query()->whereIn('status', ['review', 'closed'])->whereNotNull('pr_number')->orderBy('id');
        $after = $request->query('after');
        if ($after !== null) {
            abort_unless(is_string($after) && Str::isUlid($after), 422);
            $query->where('id', '>', $after);
        }

        return $this->payload($query->limit(50)->get(['id', 'repository', 'pr_number'])->toArray());
    }

    public function sync(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'pr_number' => ['required', 'integer', 'min:1'],
            'pr_status' => ['required', Rule::in(['draft', 'review_required', 'changes_requested', 'approved', 'merged', 'closed'])],
        ]);
        $ticket = DeveloperTicket::query()->whereKey($id)->where('pr_number', $data['pr_number'])->firstOrFail();
        $status = $data['pr_status'];
        DeveloperTicket::query()->whereKey($ticket->id)->whereIn('status', ['review', 'closed'])
            ->where('pr_status', '!=', $status)
            ->update(['pr_status' => $status, 'status' => in_array($status, ['merged', 'closed'], true) ? $status : 'review']);

        return $this->noContent();
    }

    private function attempt(Request $request, string $id): Builder
    {
        $key = $request->header('X-Ticket-Attempt', '');
        abort_unless(Str::isUlid($key), 404);

        return DeveloperTicket::query()->whereKey($id)->where('status', 'working')->where('attempt', $key);
    }
}
