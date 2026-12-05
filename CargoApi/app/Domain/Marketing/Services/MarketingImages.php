<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingPlan;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Services\LogoStore;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\FontMetrics;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Symfony\Component\Process\ExecutableFinder;

class MarketingImages
{
    private const SCENES = ['highway', 'depot', 'provincial'];

    public function __construct(private readonly LogoStore $logos) {}

    public function available(): bool
    {
        return $this->converter() !== null;
    }

    public function generate(Company $company, MarketingPlan $plan, MarketingDraft $draft): void
    {
        $draft->forceFill(['image_path' => $this->storeGraphic($company, $plan, $draft)])->saveOrFail();
    }

    public function storeGraphic(Company $company, MarketingPlan $plan, MarketingDraft $draft): string
    {
        $bytes = $this->render($company, $draft);
        $suffix = $draft->review_revision > 1 ? '-v'.$draft->review_revision : '';
        $replacement = $draft->replaces_draft_id === null ? '' : '-'.$draft->id;
        $contact = MarketingContact::forCompany($company) === null ? '' : '-contact';
        $path = "marketing/{$company->id}/{$plan->id}/day-{$draft->plan_day}{$replacement}{$suffix}{$contact}.jpg";
        try {
            $saved = Storage::disk('local')->put($path, $bytes);
        } catch (FilesystemException $error) {
            report($error);
            $saved = false;
        }
        abort_unless($saved, 502, 'The worker could not save the post graphic. Check private storage permissions before retrying.');

        return $path;
    }

    public function ensureContactFooter(Company $company, MarketingPlan $plan, MarketingDraft $draft): void
    {
        if ($draft->image_path !== null && ! str_ends_with($draft->image_path, '-contact.jpg')
            && MarketingContact::forCompany($company) !== null) {
            $this->generate($company, $plan, $draft);
        }
    }

    public function render(Company $company, MarketingDraft $draft): string
    {
        $converter = $this->converter();
        abort_if($converter === null, 502, 'The marketing graphics renderer is unavailable. Install Poppler on the queue worker.');

        $day = max(1, $draft->plan_day) - 1;
        $contact = MarketingContact::forCompany($company);
        $layout = ['hero', 'dispatch', 'route', 'hero', 'dispatch'][$day % 5];
        [$headlineWidth, $maxLines, $maxSize] = match ($layout) {
            'dispatch' => [286, 6, 49],
            'route' => [676, 3, $contact === null ? 55 : 43],
            default => [688, 3, 60],
        };
        $pdf = Pdf::setOptions(['isRemoteEnabled' => false, 'isJavascriptEnabled' => false], true);
        [$lines, $size] = $this->fitHeadline(
            mb_strtoupper(Str::limit(Str::squish($draft->content['hook']), 125)),
            $pdf->getDomPDF()->getFontMetrics(),
            $headlineWidth,
            $maxLines,
            $maxSize,
        );
        $scene = $draft->content['image_scene'] ?? null;
        if (! in_array($scene, self::SCENES, true)) {
            $scene = self::SCENES[$day % count(self::SCENES)];
        }
        $photo = resource_path("marketing/{$scene}.jpg");
        $photoBytes = is_readable($photo) ? file_get_contents($photo) : false;
        abort_if($photoBytes === false, 502, 'The marketing background photo is unavailable.');
        $logo = $this->logos->dataUri($company->logo_path);
        $cargoRush = in_array(Str::slug($company->name), [
            'cargorush', 'cargo-rush', 'cargorush-trucking-services', 'cargo-rush-trucking-services',
        ], true);
        $bundledMark = $logo === null && $cargoRush
            ? 'data:image/png;base64,'.base64_encode(file_get_contents(resource_path('marketing/cargorush-mark.png')))
            : null;

        $pdf = $pdf->loadView('marketing.post-graphic', [
            'company' => Str::limit($company->name, 48),
            'logo' => $logo,
            'bundledMark' => $bundledMark,
            'topic' => Str::limit(Str::squish($draft->topic), 72),
            'layout' => $layout,
            'scene' => $scene,
            'lines' => $lines,
            'size' => $size,
            'cta' => Str::limit(Str::squish($draft->content['cta']), 105),
            'photo' => 'data:image/jpeg;base64,'.base64_encode($photoBytes),
            'contact' => $contact,
        ])->setPaper([0, 0, 810, 810])->output();

        $result = Process::timeout(20)->input($pdf)
            ->run([$converter, '-q', '-f', '1', '-l', '1', '-r', '96', '-jpeg', '-jpegopt', 'quality=90', '-singlefile', '-']);
        $bytes = $result->output();
        $size = $result->successful() ? @getimagesizefromstring($bytes) : false;
        abort_unless($size !== false && $size[0] === 1080 && $size[1] === 1080 && $size[2] === IMAGETYPE_JPEG,
            502, 'The HTML layout could not be converted to a post image. Check Poppler and retry the plan.');

        return $bytes;
    }

    /** @return array{list<string>, int} */
    private function fitHeadline(string $headline, FontMetrics $metrics, int $width, int $maxLines, int $maxSize): array
    {
        $font = $metrics->getFont('DejaVu Sans', 'bold_italic');
        $words = explode(' ', $headline);

        for ($size = $maxSize; $size >= 18; $size--) {
            $lines = [''];
            foreach ($words as $word) {
                $index = count($lines) - 1;
                $candidate = ltrim($lines[$index].' '.$word);
                if ($metrics->getTextWidth($candidate, $font, $size) <= $width) {
                    $lines[$index] = $candidate;
                } else {
                    $lines[] = $word;
                }
            }
            if (count($lines) <= $maxLines && array_all($lines, fn (string $line): bool => $metrics->getTextWidth($line, $font, $size) <= $width)) {
                return [$lines, $size];
            }
        }

        $prefix = Str::words($headline, 10, '…');
        while ($metrics->getTextWidth($prefix, $font, 18) > $width) {
            $prefix = mb_substr($prefix, 0, -2).'…';
        }

        return [[$prefix], 18];
    }

    private function converter(): ?string
    {
        $path = config('services.marketing.pdftoppm');

        return filled($path)
            ? (is_file($path) && is_executable($path) ? $path : null)
            : (new ExecutableFinder)->find('pdftoppm');
    }
}
