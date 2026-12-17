<?php

declare(strict_types=1);

use App\Domain\Dashboard\Models\ShareholderDocument;
use App\Domain\Dashboard\Services\ShareholderDocumentStorage;
use App\Domain\Identity\Models\User;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\RequestInterface;

it('gives shareholders categorized read access and restricts company uploads to developer grants', function (): void {
    Storage::fake('local');
    $developer = User::factory()->create();
    $developer->forceFill(['developer_access' => true])->save();
    $uploader = User::factory()->create();
    $shareholder = User::factory()->create(['role' => 'owner']);
    $otherCompany = $this->makeCompany('Other operator');
    $otherShareholder = $this->asCompany($otherCompany, fn () => User::factory()->create(['role' => 'owner']));
    $path = '/api/v1/shareholders/documents';
    $grant = '/api/v1/access/portals/'.$uploader->id;
    $bytes = "%PDF-1.4\n%%EOF\n";
    $objects = [];
    config(['filesystems.shareholder_documents.bucket' => 'eisenlink']);
    $put = function (CommandInterface $command, RequestInterface $request) use (&$objects, $bytes): Result {
        expect($command->getName())->toBe('PutObject')
            ->and($command['Bucket'])->toBe('eisenlink')
            ->and($command['Key'])->toStartWith('shareholder-documents/'.$this->company->getKey().'/')
            ->and($request->hasHeader('x-amz-acl'))->toBeFalse()
            ->and((string) $request->getBody())->toBe($bytes);
        $objects[$command['Key']] = $bytes;

        return new Result;
    };
    $get = function (CommandInterface $command) use (&$objects): Result {
        expect($command->getName())->toBe('GetObject')->and($command['Bucket'])->toBe('eisenlink');

        return new Result(['Body' => Utils::streamFor($objects[$command['Key']])]);
    };
    $this->app->instance(ShareholderDocumentStorage::class, new ShareholderDocumentStorage(new S3Client([
        'region' => 'auto',
        'endpoint' => 'https://example.r2.cloudflarestorage.com',
        'credentials' => ['key' => 'test-access-key', 'secret' => 'test-secret-key'],
        'handler' => new MockHandler([$put, $get, $get, $get]),
        'request_checksum_calculation' => 'when_required',
        'response_checksum_validation' => 'when_required',
    ])));
    $upload = fn (string $category = 'permits', ?UploadedFile $file = null): array => [
        'document_company' => 'cargo_rush',
        'category' => $category,
        'title' => 'Business permit',
        'file' => $file ?? UploadedFile::fake()->createWithContent('permit.pdf', $bytes),
    ];

    $this->getJson($path)->assertUnauthorized();
    $this->actingAs($developer)->getJson($path)->assertForbidden();
    $this->actingAs($shareholder)->getJson($path)->assertOk()->assertJsonPath('data.can_upload', false);
    $this->postJson($path, $upload())->assertForbidden();
    $this->putJson($grant, ['shareholders' => true, 'marketing' => null, 'shareholder_document_upload' => true])->assertForbidden();

    $this->actingAs($developer)->putJson($grant, ['shareholders' => false, 'marketing' => null, 'shareholder_document_upload' => true])
        ->assertOk()->assertJsonPath('data.access.shareholder_document_upload', false);
    $this->actingAs($uploader->fresh())->postJson($path, $upload())->assertForbidden();
    $this->actingAs($developer)->putJson($grant, ['shareholders' => true, 'marketing' => null])
        ->assertOk()->assertJsonPath('data.access.shareholder_document_upload', true);

    $this->actingAs($uploader->fresh())->postJson($path, $upload('unknown'))->assertUnprocessable()->assertJsonValidationErrors('category');
    $html = UploadedFile::fake()->createWithContent('fake.pdf', '<html>HTML</html>');
    $disguised = new UploadedFile($html->getPathname(), 'fake.pdf', 'application/pdf', UPLOAD_ERR_OK, true);
    $this->postJson($path, $upload(file: $disguised))
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    $created = $this->postJson($path, $upload())->assertCreated()
        ->assertJsonPath('data.mime_type', 'application/pdf')->assertJsonPath('data.document_company', 'cargo_rush')
        ->assertJsonMissingPath('data.path')->json('data');
    $id = $created['id'];
    $old = ['title' => 'Business permit', 'category' => 'permits'];
    $edit = ['title' => 'Renewed permit', 'category' => 'permits', 'original' => $old];
    $updated = $this->patchJson($path.'/'.$id, $edit)->assertOk()
        ->assertJsonPath('data.title', 'Renewed permit')->json('data');
    expect($created['resolution_number'])->toMatch('/^SR-\d{4}-\d{4}$/')
        ->and($updated['resolution_number'])->not->toBe($created['resolution_number']);
    $this->patchJson($path.'/'.$id, $edit)->assertOk()->assertJsonMissingPath('data.resolution_number');
    $this->patchJson($path.'/'.$id, [...$edit, 'title' => 'Stale title'])->assertConflict();
    $document = ShareholderDocument::query()->findOrFail($id);
    expect($document->storage_disk)->toBe('r2')->and($objects[$document->path])->toBe($bytes);
    Storage::disk('local')->assertMissing($document->path);
    $this->getJson($path)->assertOk()->assertJsonPath('data.can_upload', true);

    $this->actingAs($shareholder)->getJson($path.'?category=contracts')->assertOk()->assertJsonCount(0, 'data.documents');
    $this->patchJson($path.'/'.$id, $edit)->assertForbidden();
    $this->getJson('/api/v1/shareholders/resolutions')->assertOk()->assertJsonCount(2, 'data.resolutions')
        ->assertJsonFragment(['number' => $created['resolution_number'], 'change' => 'New document'])
        ->assertJsonFragment(['number' => $updated['resolution_number'], 'change' => 'Document updated']);
    $this->getJson($path.'?category=permits')->assertOk()->assertJsonPath('data.documents.0.id', $id)
        ->assertJsonPath('data.categories.permits', 'Permits & licenses')->assertJsonMissingPath('data.documents.0.path');
    $this->get($path.'/'.$id)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertStreamedContent($bytes);
    $archive = $this->postJson($path.'/download', ['ids' => [$id]])->assertDownload('shareholder-documents.zip');
    $zipFile = $archive->baseResponse->getFile()->getPathname();
    $zip = new ZipArchive;
    try {
        expect($zip->open($zipFile))->toBeTrue()
            ->and($zip->getFromName('Renewed permit.pdf'))->toBe($bytes);
    } finally {
        $zip->close();
        unlink($zipFile);
    }
    $this->actingAs($otherShareholder)->getJson($path)->assertOk()->assertJsonCount(0, 'data.documents');
    $this->getJson($path.'/'.$id)->assertNotFound();
    $this->getJson('/api/v1/shareholders/resolutions')->assertOk()->assertJsonCount(0, 'data.resolutions');
    $this->postJson($path.'/download', ['ids' => [$id]])->assertNotFound();

    $this->actingAs($developer)->putJson($grant, ['shareholders' => true, 'marketing' => null, 'shareholder_document_upload' => false])
        ->assertOk()->assertJsonPath('data.access.shareholder_document_upload', false);
    $this->actingAs($uploader->fresh())->postJson($path, $upload())->assertForbidden();
    $this->get($path.'/'.$id)->assertOk();
});

it('uses company tabs for listing, downloading and uploading documents', function (): void {
    Storage::fake('local');
    $developer = User::factory()->create();
    $developer->forceFill(['developer_access' => true])->save();
    $shareholder = User::factory()->create(['role' => 'owner']);
    $cargoViewer = User::factory()->create(['role' => 'owner']);
    $cargoViewer->forceFill(['portal_access' => ['shareholder_document_companies' => ['cargo_rush']]])->save();
    $path = '/api/v1/shareholders/documents';
    $grant = '/api/v1/access/portals/'.$shareholder->id;
    $bytes = "%PDF-1.4\n%%EOF\n";
    $documents = [];
    foreach (['cargo_rush', 'eisenlink', 'both'] as $company) {
        $file = 'shareholder-documents/'.$this->company->id.'/'.$company.'.pdf';
        Storage::disk('local')->put($file, $bytes);
        $documents[$company] = ShareholderDocument::query()->create([
            'document_company' => $company,
            'category' => 'permits',
            'title' => $company,
            'path' => $file,
            'mime_type' => 'application/pdf',
        ]);
    }
    $this->partialMock(ShareholderDocumentStorage::class, fn ($storage) => $storage->shouldReceive('store')->once());
    $upload = fn (string $company): array => [
        'document_company' => $company,
        'category' => 'permits',
        'title' => 'Company permit',
        'file' => UploadedFile::fake()->createWithContent('permit.pdf', $bytes),
    ];

    $this->actingAs($shareholder)->getJson($path)->assertOk()->assertJsonCount(2, 'data.documents')
        ->assertJsonPath('data.document_company', 'cargo_rush')
        ->assertJsonFragment(['id' => $documents['cargo_rush']->id])
        ->assertJsonFragment(['id' => $documents['both']->id])
        ->assertJsonMissing(['id' => $documents['eisenlink']->id]);
    $this->getJson($path.'?document_company=eisenlink')->assertOk()->assertJsonCount(2, 'data.documents')
        ->assertJsonFragment(['id' => $documents['eisenlink']->id])
        ->assertJsonFragment(['id' => $documents['both']->id])
        ->assertJsonMissing(['id' => $documents['cargo_rush']->id]);

    $settings = ['shareholders' => true, 'marketing' => null, 'shareholder_document_upload' => true];
    $this->actingAs($developer)->putJson($grant, [...$settings, 'shareholder_document_companies' => ['both']])
        ->assertUnprocessable()->assertJsonValidationErrors('shareholder_document_companies.0');
    $this->putJson($grant, [...$settings, 'shareholder_document_companies' => ['eisenlink']])
        ->assertOk()->assertJsonPath('data.access.shareholder_document_companies', ['eisenlink']);

    $this->actingAs($shareholder->fresh())->getJson($path)->assertOk()
        ->assertJsonPath('data.document_company', 'eisenlink')
        ->assertJsonPath('data.companies.eisenlink', 'Eisenlink')
        ->assertJsonMissingPath('data.companies.cargo_rush');
    $this->getJson($path.'?document_company=cargo_rush')->assertForbidden();
    $this->get($path.'/'.$documents['cargo_rush']->id)->assertNotFound();
    $this->get($path.'/'.$documents['both']->id)->assertOk()->assertStreamedContent($bytes);
    $this->postJson($path.'/download', ['ids' => [$documents['eisenlink']->id, $documents['cargo_rush']->id]])->assertNotFound();
    $this->postJson($path.'/download', ['ids' => [$documents['eisenlink']->id, $documents['eisenlink']->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('ids.0');
    $this->postJson($path, $upload('cargo_rush'))->assertForbidden();
    $this->postJson($path, $upload('both'))->assertForbidden();
    $this->postJson($path, $upload('eisenlink'))->assertCreated()->assertJsonPath('data.document_company', 'eisenlink');
    $this->patchJson($path.'/'.$documents['both']->id, [
        'title' => 'Shared permit', 'category' => 'permits', 'original' => ['title' => 'both', 'category' => 'permits'],
    ])->assertForbidden();
    $this->actingAs($cargoViewer)->getJson('/api/v1/shareholders/resolutions')->assertOk()->assertJsonCount(0, 'data.resolutions');

    $this->actingAs($developer)->putJson($grant, [...$settings, 'shareholder_document_companies' => []])
        ->assertOk()->assertJsonPath('data.access.shareholder_document_upload', false);
    $this->actingAs($shareholder->fresh())->getJson($path)->assertOk()
        ->assertJsonCount(0, 'data.companies')->assertJsonCount(0, 'data.documents');
    $this->get($path.'/'.$documents['both']->id)->assertNotFound();
    $this->postJson($path, $upload('eisenlink'))->assertForbidden();
});

it('archives selected documents from the local disk under unique safe file names', function (): void {
    Storage::fake('local');
    $shareholder = User::factory()->create(['role' => 'owner']);
    $ids = [];
    foreach (['first file', 'second file'] as $index => $content) {
        $path = 'shareholder-documents/'.$this->company->id.'/'.$index.'.pdf';
        Storage::disk('local')->put($path, $content);
        $ids[] = ShareholderDocument::query()->create([
            'category' => 'permits',
            'title' => '../Business\\Permit.pdf',
            'path' => $path,
            'mime_type' => 'application/pdf',
        ])->id;
    }

    $response = $this->actingAs($shareholder)->postJson('/api/v1/shareholders/documents/download', ['ids' => $ids])
        ->assertDownload('shareholder-documents.zip')->assertHeader('Content-Type', 'application/zip');
    $archive = $response->baseResponse;
    $file = $archive->getFile()->getPathname();
    $zip = new ZipArchive;
    try {
        expect($zip->open($file))->toBeTrue()
            ->and($zip->numFiles)->toBe(2)
            ->and([$zip->getFromName('-Business-Permit.pdf'), $zip->getFromName('-Business-Permit (2).pdf')])
            ->toEqualCanonicalizing(['first file', 'second file']);
    } finally {
        $zip->close();
        ob_start();
        $archive->sendContent();
        ob_end_clean();
    }
    expect(is_file($file))->toBeFalse();
});

it('keeps legacy files readable and requires R2 configuration for new uploads', function (): void {
    Storage::fake('local');
    config(['filesystems.shareholder_documents.endpoint' => null]);
    $shareholder = User::factory()->create(['role' => 'owner']);
    $shareholder->forceFill(['portal_access' => ['shareholder_document_upload' => true]])->save();
    $bytes = "%PDF-1.4\n%%EOF\n";
    $legacy = ShareholderDocument::query()->create([
        'category' => 'permits',
        'title' => 'Existing permit',
        'path' => 'shareholder-documents/'.$this->company->getKey().'/legacy.pdf',
        'mime_type' => 'application/pdf',
    ]);
    Storage::disk('local')->put($legacy->path, $bytes);
    $path = '/api/v1/shareholders/documents';

    $this->actingAs($shareholder)->get($path.'/'.$legacy->id)->assertOk()->assertStreamedContent($bytes);
    $this->postJson($path, [
        'category' => 'permits', 'title' => 'New permit',
        'file' => UploadedFile::fake()->createWithContent('new.pdf', $bytes),
    ])->assertServiceUnavailable();
    expect(ShareholderDocument::query()->count())->toBe(1);
});
