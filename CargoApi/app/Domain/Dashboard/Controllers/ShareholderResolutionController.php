<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Controllers;

use App\Domain\Dashboard\Models\ShareholderDocument;
use App\Domain\Dashboard\Models\ShareholderResolution;
use App\Domain\Dashboard\Services\ShareholderResolutions;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShareholderResolutionController extends ApiController
{
    public function __construct(private readonly ShareholderResolutions $resolutions) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'number' => ['sometimes', 'string', 'regex:/\ASR-[0-9]{4}-[0-9]{4,10}\z/'],
        ]);
        $user = $request->user();
        $companies = $user->portalAccess()['shareholder_document_companies'];
        $documentAudiences = $companies === [] ? [] : [...$companies, ShareholderDocument::BOTH_COMPANIES];
        $canPublish = $this->canSubmitMemo($user);
        $canManage = $user->hasPermission('company.manage');
        $query = ShareholderResolution::query()
            ->withExists('revision')
            ->where(fn ($query) => $query->whereIn('status', ShareholderResolution::PUBLIC_STATUSES)
                ->orWhere('submitted_by', $user->id))
            ->where(fn ($query) => $query->whereNotIn('kind', ShareholderResolution::DOCUMENT_KINDS)
                ->orWhereIn('payload->document_company', $documentAudiences));
        if (isset($filters['number'])) {
            [, $year, $sequence] = explode('-', $filters['number']);
            $query->where('year', (int) $year)->where('sequence', (int) $sequence);
        }
        $rows = $query->orderByDesc('year')->orderByDesc('sequence')->paginate(25);

        return $this->payload([
            'resolutions' => $rows->getCollection()->map(fn (ShareholderResolution $row): array => [
                ...$this->resolutions->summary($row),
                'superseded' => $row->revision_exists,
                'can_edit' => $canPublish && isset(ShareholderResolution::NOTICE_TYPES[$row->kind])
                    && in_array($row->status, ShareholderResolution::PUBLIC_STATUSES, true)
                    && ! $row->revision_exists && ($row->submitted_by === $user->id || $canManage),
                'can_publish' => $canPublish && isset(ShareholderResolution::NOTICE_TYPES[$row->kind])
                    && $row->status === ShareholderResolution::PENDING && $row->submitted_by === $user->id,
            ])->all(),
            'can_submit_memo' => $canPublish,
            'page' => $rows->currentPage(),
            'last_page' => $rows->lastPage(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function submitMemo(Request $request): JsonResponse
    {
        $author = $request->user();
        abort_unless($this->canSubmitMemo($author), 403);
        $input = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:10000'],
        ]);
        $row = $this->resolutions->submit($author, 'memo', $input['title'], ['body' => $input['body']]);

        return $this->payload($this->resolutions->summary($row))->setStatusCode(202);
    }

    public function publishNotice(Request $request): JsonResponse
    {
        $author = $request->user();
        abort_unless($this->canSubmitMemo($author), 403);
        $input = $request->validate([
            'type' => ['required', 'in:memo,announcement'],
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:10000'],
        ]);
        $row = $this->resolutions->publish($author, $input['type'], $input['title'], ['body' => $input['body']]);

        return $this->payload($this->resolutions->summary($row))->setStatusCode(201);
    }

    public function publishDraft(Request $request, string $id): JsonResponse
    {
        $author = $request->user();
        abort_unless($this->canSubmitMemo($author), 403);

        return $this->payload($this->resolutions->summary($this->resolutions->publishDraft($author, $id)));
    }

    public function editNotice(Request $request, string $id): JsonResponse
    {
        $author = $request->user();
        abort_unless($this->canSubmitMemo($author), 403);
        $input = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:10000'],
        ]);
        $row = $this->resolutions->reviseNotice($author, $id, $input['title'], $input['body']);

        return $this->payload($this->resolutions->summary($row));
    }

    private function canSubmitMemo(User $user): bool
    {
        return $user->hasPermission(Permission::SHAREHOLDER_DOCUMENT_UPLOAD) || $user->hasPermission('company.manage');
    }
}
