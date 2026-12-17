<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Services;

use App\Domain\Dashboard\Models\ShareholderDocument;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Aws\S3\S3ClientInterface;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use ZipArchive;

class ShareholderDocumentStorage
{
    public function __construct(private ?S3ClientInterface $client = null) {}

    public function store(string $path, UploadedFile $file, string $mimeType): void
    {
        $this->client()->putObject([
            ...$this->object($path),
            'SourceFile' => $file->getPathname(),
            'ContentType' => $mimeType,
            'CacheControl' => 'private, no-store',
        ]);
    }

    public function delete(string $path): void
    {
        $this->client()->deleteObject($this->object($path));
    }

    public function download(ShareholderDocument $document): StreamedResponse
    {
        $headers = [
            'Content-Type' => $document->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($document->storage_disk === 'local') {
            $disk = Storage::disk('local');
            abort_unless($disk->exists($document->path), 404);

            return $disk->download($document->path, null, $headers);
        }

        $body = $this->readStream($document);

        return response()->streamDownload(static function () use ($body): void {
            try {
                while (! $body->eof()) {
                    echo $body->read(65536);
                }
            } finally {
                $body->close();
            }
        }, basename($document->path), $headers);
    }

    /** @param iterable<ShareholderDocument> $documents */
    public function downloadArchive(iterable $documents): BinaryFileResponse
    {
        abort_unless(class_exists(ZipArchive::class), 503, 'ZIP downloads are unavailable.');
        $path = $this->temporaryFile();
        $archive = new ZipArchive;
        $files = [];
        $names = [];

        try {
            if ($archive->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not open the document archive.');
            }

            foreach ($documents as $document) {
                $files[] = $file = $this->temporaryFile();
                $input = $this->readStream($document);
                try {
                    $output = Utils::streamFor(Utils::tryFopen($file, 'wb'));
                    try {
                        Utils::copyToStream($input, $output);
                    } finally {
                        $output->close();
                    }
                } finally {
                    $input->close();
                }

                $name = $this->archiveEntryName($document, $names);
                if (! $archive->addFile($file, $name)) {
                    throw new RuntimeException('Could not add a shareholder document to the archive.');
                }
                $names[mb_strtolower($name)] = true;
            }

            if (! $archive->close()) {
                throw new RuntimeException('Could not finish the document archive.');
            }

            return response()->download($path, 'shareholder-documents.zip', [
                'Content-Type' => 'application/zip',
                'Cache-Control' => 'private, no-store',
            ])->deleteFileAfterSend();
        } catch (Throwable $error) {
            unset($archive);
            if (is_file($path)) {
                unlink($path);
            }
            throw $error;
        } finally {
            foreach ($files as $file) {
                unlink($file);
            }
        }
    }

    private function readStream(ShareholderDocument $document): StreamInterface
    {
        if ($document->storage_disk === 'local') {
            $stream = Storage::disk('local')->readStream($document->path);
            abort_unless(is_resource($stream), 404);

            return Utils::streamFor($stream);
        }

        try {
            return $this->client()->getObject([
                ...$this->object($document->path),
                '@http' => ['stream' => true],
            ])['Body'];
        } catch (S3Exception $error) {
            abort_if($error->getAwsErrorCode() === 'NoSuchKey' || $error->getStatusCode() === 404, 404);
            throw $error;
        }
    }

    private function temporaryFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'shareholder-');
        if ($path === false) {
            throw new RuntimeException('Could not create temporary storage for the document archive.');
        }

        return $path;
    }

    private function archiveEntryName(ShareholderDocument $document, array $names): string
    {
        $title = preg_replace('~[\\/\\\\<>:"|?*[:cntrl:]]~u', '-', $document->title);
        $title = preg_replace('/\.(pdf|jpe?g|png|webp)$/i', '', trim($title ?? ''));
        $base = mb_strcut(trim($title ?? '', ' .'), 0, 220, 'UTF-8') ?: 'Document';
        $extension = match ($document->mime_type) {
            'application/pdf' => '.pdf',
            'image/jpeg' => '.jpg',
            'image/png' => '.png',
            'image/webp' => '.webp',
            default => '',
        };

        $name = $base.$extension;
        for ($suffix = 2; isset($names[mb_strtolower($name)]); $suffix++) {
            $name = $base.' ('.$suffix.')'.$extension;
        }

        return $name;
    }

    private function object(string $path): array
    {
        return ['Bucket' => config('filesystems.shareholder_documents.bucket'), 'Key' => $path];
    }

    private function client(): S3ClientInterface
    {
        if ($this->client === null) {
            $config = config('filesystems.shareholder_documents');
            abort_unless(filled($config['endpoint']) && filled($config['key']) && filled($config['secret']) && filled($config['bucket']),
                503, 'Shareholder document storage is not configured.');

            $this->client = new S3Client([
                'version' => 'latest',
                'region' => 'auto',
                'endpoint' => $config['endpoint'],
                'credentials' => ['key' => $config['key'], 'secret' => $config['secret']],
                'use_path_style_endpoint' => true,
                'request_checksum_calculation' => 'when_required',
                'response_checksum_validation' => 'when_required',
            ]);
        }

        return $this->client;
    }
}
