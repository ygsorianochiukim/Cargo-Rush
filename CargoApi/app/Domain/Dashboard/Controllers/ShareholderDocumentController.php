<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Controllers;

use App\Domain\Dashboard\Models\ShareholderDocument;
use App\Domain\Dashboard\Services\ShareholderDocumentStorage;
use App\Domain\Dashboard\Services\ShareholderResolutions;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ShareholderDocumentController extends ApiController
{
    private const PAGE_SIZE = 25;

    private const MIME_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'document_company' => ['sometimes', Rule::in(array_keys(ShareholderDocument::COMPANIES))],
            'category' => ['sometimes', Rule::in(array_keys(ShareholderDocument::CATEGORIES))],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        $access = $request->user()->portalAccess();
        $companies = array_intersect_key(ShareholderDocument::COMPANIES, array_flip($access['shareholder_document_companies']));
        $company = $filters['document_company'] ?? array_key_first($companies);
        abort_if($company !== null && ! isset($companies[$company]), 403);

        $documents = ShareholderDocument::query()
            ->visibleInCompanies($company === null ? [] : [$company])
            ->when($filters['category'] ?? null, fn ($query, $category) => $query->where('category', $category))
            ->latest('id')->paginate(self::PAGE_SIZE);

        return $this->payload([
            'categories' => ShareholderDocument::CATEGORIES,
            'companies' => (object) $companies,
            'document_company' => $company,
            'can_upload' => $access['shareholder_document_upload'],
            'documents' => $documents->getCollection()->map($this->summary(...))->all(),
            'total' => $documents->total(),
            'page' => $documents->currentPage(),
            'last_page' => $documents->lastPage(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(
        Request $request, Tenant $tenant, ShareholderDocumentStorage $storage, ShareholderResolutions $resolutions,
    ): JsonResponse {
        $input = $request->validate([
            'document_company' => ['sometimes', Rule::in([...array_keys(ShareholderDocument::COMPANIES), ShareholderDocument::BOTH_COMPANIES])],
            'category' => ['required', Rule::in(array_keys(ShareholderDocument::CATEGORIES))],
            'title' => ['required', 'string', 'max:150'],
            'file' => ['required', 'file', 'max:10240', 'mimetypes:'.implode(',', self::MIME_TYPES)],
        ]);
        $company = $input['document_company'] ?? 'cargo_rush';
        $allowed = $request->user()->portalAccess()['shareholder_document_companies'];
        $allowedForCompany = $company === ShareholderDocument::BOTH_COMPANIES
            ? count($allowed) === count(ShareholderDocument::COMPANIES)
            : in_array($company, $allowed, true);
        abort_unless($allowedForCompany, 403, 'You do not have document access for the selected company.');

        $file = $request->file('file');
        $mimeType = $file->getMimeType();
        $path = 'shareholder-documents/'.$tenant->id().'/'.$file->hashName();
        $storage->store($path, $file, $mimeType);

        try {
            return DB::transaction(function () use ($request, $resolutions, $input, $company, $mimeType, $path): JsonResponse {
                $document = ShareholderDocument::query()->create([
                    'document_company' => $company,
                    'category' => $input['category'],
                    'title' => $input['title'],
                    'uploaded_by' => $request->user()->id,
                    'mime_type' => $mimeType,
                    'path' => $path,
                    'storage_disk' => 'r2',
                ]);
                $resolution = $resolutions->publish($request->user(), 'document', $document->title, [
                    'document_id' => $document->id,
                    'document_company' => $document->document_company,
                    'category' => $document->category,
                ]);

                return $this->payload([...$this->summary($document), 'resolution_number' => $resolution->number()])->setStatusCode(201);
            }, 3);
        } catch (Throwable $error) {
            rescue(fn () => $storage->delete($path));

            throw $error;
        }
    }

    public function update(Request $request, string $id, ShareholderResolutions $resolutions): JsonResponse
    {
        $input = $request->validate([
            'category' => ['required', Rule::in(array_keys(ShareholderDocument::CATEGORIES))],
            'title' => ['required', 'string', 'max:150'],
            'original' => ['required', 'array:category,title'],
            'original.category' => ['required', Rule::in(array_keys(ShareholderDocument::CATEGORIES))],
            'original.title' => ['required', 'string', 'max:150'],
        ]);
        $author = $request->user();

        return DB::transaction(function () use ($id, $input, $author, $resolutions): JsonResponse {
            $companies = $author->portalAccess()['shareholder_document_companies'];
            $document = ShareholderDocument::query()->visibleInCompanies($companies)
                ->lockForUpdate()->findOrFail($id);
            abort_if($document->document_company === ShareholderDocument::BOTH_COMPANIES
                && count($companies) < count(ShareholderDocument::COMPANIES), 403);
            if ($document->title === $input['title'] && $document->category === $input['category']) {
                return $this->payload($this->summary($document));
            }
            abort_unless($document->title === $input['original']['title'] && $document->category === $input['original']['category'],
                409, 'This document has changed. Refresh and try again.');

            $document->update(['title' => $input['title'], 'category' => $input['category']]);
            $resolution = $resolutions->publish($author, 'document_updated', $document->title, [
                'document_id' => $document->id,
                'document_company' => $document->document_company,
                'category' => $document->category,
            ]);

            return $this->payload([...$this->summary($document), 'resolution_number' => $resolution->number()]);
        }, 3);
    }

    public function view(Request $request, string $id, ShareholderDocumentStorage $storage): StreamedResponse
    {
        $document = ShareholderDocument::query()
            ->visibleInCompanies($request->user()->portalAccess()['shareholder_document_companies'])->findOrFail($id);

        return $storage->download($document);
    }

    public function downloadSelected(Request $request, ShareholderDocumentStorage $storage): BinaryFileResponse
    {
        $ids = $request->validate([
            'ids' => ['required', 'array', 'list', 'min:1', 'max:'.self::PAGE_SIZE],
            'ids.*' => ['required', 'ulid', 'distinct:ignore_case'],
        ])['ids'];
        $documents = ShareholderDocument::query()
            ->visibleInCompanies($request->user()->portalAccess()['shareholder_document_companies'])
            ->whereKey($ids)->latest('id')->get();
        abort_unless($documents->count() === count($ids), 404);

        return $storage->downloadArchive($documents);
    }

    private function summary(ShareholderDocument $document): array
    {
        return [
            'id' => $document->id,
            'document_company' => $document->document_company,
            'category' => $document->category,
            'title' => $document->title,
            'mime_type' => $document->mime_type,
            'created_at' => $document->created_at->toIso8601String(),
        ];
    }
}
