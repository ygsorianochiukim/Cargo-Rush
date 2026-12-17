<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Services;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Dashboard\Models\ShareholderResolution;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Company;
use Illuminate\Support\Facades\DB;

class ShareholderResolutions
{
    public function submit(User $author, string $kind, string $title, array $payload): ShareholderResolution
    {
        return $this->record($author, $kind, $title, $payload, ShareholderResolution::PENDING);
    }

    public function publish(User $author, string $kind, string $title, array $payload = []): ShareholderResolution
    {
        return $this->record($author, $kind, $title, $payload, ShareholderResolution::PUBLISHED);
    }

    public function publishDraft(User $author, string $id): ShareholderResolution
    {
        return DB::transaction(function () use ($author, $id): ShareholderResolution {
            Company::query()->lockForUpdate()->findOrFail($author->company_id);
            $row = ShareholderResolution::query()->where('submitted_by', $author->id)
                ->whereIn('kind', ['memo', 'announcement'])->lockForUpdate()->findOrFail($id);
            abort_unless(in_array($row->status, [ShareholderResolution::PENDING, ShareholderResolution::PUBLISHED], true), 409);
            if ($row->status === ShareholderResolution::PENDING) {
                $row->forceFill([
                    'status' => ShareholderResolution::PUBLISHED,
                    'decided_by' => $author->id,
                    'decided_at' => now(),
                ])->save();
            }

            return $row;
        }, 3);
    }

    public function reviseNotice(User $author, string $id, string $title, string $body): ShareholderResolution
    {
        return DB::transaction(function () use ($author, $id, $title, $body): ShareholderResolution {
            Company::query()->lockForUpdate()->findOrFail($author->company_id);
            $row = ShareholderResolution::query()->whereIn('kind', array_keys(ShareholderResolution::NOTICE_TYPES))
                ->whereIn('status', ShareholderResolution::PUBLIC_STATUSES)->lockForUpdate()->findOrFail($id);
            abort_unless($row->submitted_by === $author->id || $author->hasPermission('company.manage'), 403);
            $revision = $row->revision()->lockForUpdate()->first();
            if ($revision !== null) {
                abort_unless($revision->title === $title && $revision->payload['body'] === $body, 409,
                    'This notice has already been edited. Refresh to view the latest version.');

                return $revision;
            }
            if ($row->title === $title && $row->payload['body'] === $body) {
                return $row;
            }

            return $this->create(
                $author, ShareholderResolution::NOTICE_TYPES[$row->kind].'_updated', $title,
                ['body' => $body], ShareholderResolution::PUBLISHED, $row->id,
            );
        }, 3);
    }

    private function record(User $author, string $kind, string $title, array $payload, string $status): ShareholderResolution
    {
        return DB::transaction(function () use ($author, $kind, $title, $payload, $status): ShareholderResolution {
            Company::query()->lockForUpdate()->findOrFail($author->company_id);

            return $this->create($author, $kind, $title, $payload, $status);
        }, 3);
    }

    private function create(
        User $author, string $kind, string $title, array $payload, string $status, ?string $supersedes = null,
    ): ShareholderResolution {
        $year = now(BillingCutoff::TIMEZONE)->year;
        $last = ShareholderResolution::query()->where('year', $year)
            ->orderByDesc('sequence')->lockForUpdate()->first(['sequence']);
        $published = $status === ShareholderResolution::PUBLISHED;
        $resolution = new ShareholderResolution;
        $resolution->forceFill([
            'year' => $year,
            'sequence' => ($last?->sequence ?? 0) + 1,
            'kind' => $kind,
            'title' => $title,
            'payload' => $payload,
            'status' => $status,
            'submitted_by' => $author->id,
            'decided_by' => $published ? $author->id : null,
            'decided_at' => $published ? now() : null,
            'supersedes_id' => $supersedes,
        ])->save();

        return $resolution;
    }

    public function summary(ShareholderResolution $row): array
    {
        return [
            'id' => $row->id,
            'number' => $row->number(),
            'kind' => $row->kind,
            'change' => ShareholderResolution::KINDS[$row->kind],
            'title' => $row->title,
            'status' => $row->status,
            'memo' => isset(ShareholderResolution::NOTICE_TYPES[$row->kind]) ? $row->payload['body'] : null,
            'notice_type' => ShareholderResolution::NOTICE_TYPES[$row->kind] ?? null,
            'submitted_at' => $row->created_at->toIso8601String(),
            'decided_at' => $row->decided_at?->toIso8601String(),
        ];
    }
}
