<?php

declare(strict_types=1);

namespace App\Domain\DeveloperTicket\Controllers;

use App\Domain\DeveloperTicket\Models\DeveloperTicket;
use App\Domain\DeveloperTicket\Resources\DeveloperTicketMessageResource;
use App\Domain\DeveloperTicket\Resources\DeveloperTicketResource;
use App\Domain\Identity\Models\Permission;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class DeveloperTicketController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        return $this->listing($request, $request->user()->id);
    }

    public function companyIndex(Request $request): JsonResponse
    {
        return $this->listing($request, null);
    }

    private function listing(Request $request, ?int $reporter): JsonResponse
    {
        $page = DeveloperTicket::query()->when($reporter !== null, fn ($q) => $q->where('reporter_id', $reporter))
            ->latest()->orderByDesc('id')->paginate($this->perPage($request));

        return $this->collection(DeveloperTicketResource::collection($page), $page);
    }

    public function store(Request $request): JsonResponse
    {
        abort_if(app(Tenant::class)->isNobody(), 403, 'Join a company before submitting a ticket.');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'description' => ['required', 'string', 'max:5000'],
            'page' => ['required', 'string', 'max:255', 'regex:/^\/(?!\/)[a-zA-Z0-9_\/-]*$/D'],
            'screenshot' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:4096'],
        ]);

        $path = null;
        if ($request->hasFile('screenshot')) {
            $path = $request->file('screenshot')->store('developer-tickets', 'local');
            abort_if($path === false, 503, 'The screenshot could not be saved.');
        }

        try {
            unset($data['screenshot']);
            $ticket = DeveloperTicket::query()->create([
                ...$data,
                'reporter_id' => $request->user()->id,
                'reporter_name' => $request->user()->name,
                'screenshot_path' => $path,
                'status' => 'queued',
            ]);
        } catch (Throwable $exception) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }

        return $this->item(new DeveloperTicketResource($ticket), status: 201);
    }

    public function screenshot(Request $request, DeveloperTicket $developerTicket): StreamedResponse
    {
        $this->requireTicketAccess($request, $developerTicket);

        return $this->download($developerTicket);
    }

    public function conversation(Request $request, DeveloperTicket $developerTicket): JsonResponse
    {
        $this->requireTicketAccess($request, $developerTicket);
        $before = $request->validate(['before' => ['sometimes', 'integer', 'min:1']])['before'] ?? null;
        $messages = $developerTicket->messages()->when($before !== null, fn ($query) => $query->where('id', '<', $before))
            ->latest('id')->limit(31)->get();
        $page = $messages->take(30)->reverse()->values();

        return $this->payload([
            'ticket' => (new DeveloperTicketResource($developerTicket->refresh()))->resolve($request),
            'messages' => DeveloperTicketMessageResource::collection($page)->resolve($request),
            'before' => $messages->count() > 30 ? $page->first()->id : null,
        ]);
    }

    public function reply(Request $request, DeveloperTicket $developerTicket): JsonResponse
    {
        $this->requireTicketAccess($request, $developerTicket);
        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);

        $message = DB::transaction(function () use ($request, $developerTicket, $data) {
            $ticket = DeveloperTicket::query()->whereKey($developerTicket->id)->lockForUpdate()->firstOrFail();
            abort_unless($ticket->acceptsReplies(), 409, 'This ticket is no longer accepting replies. Refresh for its latest status.');

            if ($ticket->agent_summary && ! $ticket->messages()->where('author', 'agent')->exists()) {
                $ticket->addAgentMessage($ticket->agent_summary);
            }
            $message = $ticket->messages()->create([
                'author' => $ticket->reporter_id === $request->user()->id ? 'reporter' : 'developer',
                'author_name' => $request->user()->name,
                'body' => $data['body'],
            ]);
            $ticket->update(['status' => 'queued', 'attempt' => null, 'agent_summary' => null]);

            return $message;
        }, 3);

        return $this->item(new DeveloperTicketMessageResource($message), status: 201);
    }

    public function review(Request $request, DeveloperTicket $developerTicket): JsonResponse
    {
        $action = $request->validate(['action' => ['required', Rule::in(['retry', 'resolve', 'reopen'])]])['action'];
        $query = DeveloperTicket::query()->whereKey($developerTicket->id);

        $updated = match ($action) {
            'retry' => $query->whereNull('pr_number')->where(fn ($q) => $q->where('status', 'needs_attention')
                ->orWhere(fn ($stalled) => $stalled->where('status', 'working')->where('updated_at', '<', now()->subMinutes(45))))
                ->update(['status' => 'queued', 'attempt' => null, 'agent_summary' => null]),
            'resolve' => $query->whereIn('status', ['queued', 'merged', 'closed', 'needs_attention', 'awaiting_reply'])
                ->update(['status' => 'resolved', 'attempt' => null]),
            'reopen' => $query->where('status', 'resolved')->whereNull('pr_number')->update(['status' => 'queued', 'agent_summary' => null]),
        };
        abort_unless($updated === 1, 409, 'The ticket has changed. Refresh before making another update.');

        return $this->item(new DeveloperTicketResource($developerTicket->refresh()));
    }

    private function requireTicketAccess(Request $request, DeveloperTicket $ticket): void
    {
        abort_unless(
            $ticket->reporter_id === $request->user()->id
                || $request->user()->hasPermission(Permission::DEVELOPER_ACCESS),
            404,
        );
    }

    protected function download(DeveloperTicket $ticket): StreamedResponse
    {
        $disk = Storage::disk('local');
        abort_unless($ticket->screenshot_path && $disk->exists($ticket->screenshot_path), 404);

        return $disk->download($ticket->screenshot_path, basename($ticket->screenshot_path), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
