<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingPlan;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Services\LogoStore;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\FontMetrics;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Symfony\Component\Process\ExecutableFinder;

class MarketingImages
{
    private const SCENES = ['highway', 'depot', 'provincial'];

    // Image width and height, then left/right edges, top at each edge, and logo height at each edge.
    private const TRUCK_PANELS = [
        'highway' => [1672, 941, [925, 1270, 355, 409, 85, 65]],
        'depot' => [1672, 941, [280, 600, 414, 342, 67, 84]],
        'provincial' => [1536, 1024, [980, 1305, 365, 412, 84, 62]],
    ];

    public function __construct(private readonly LogoStore $logos, private readonly TruckPanelLogo $panels) {}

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
        $branding = $this->brandingSuffix($company);
        $path = "marketing/{$company->id}/{$plan->id}/day-{$draft->plan_day}{$replacement}{$suffix}{$branding}.jpg";
        try {
            $saved = Storage::disk('local')->put($path, $bytes);
        } catch (FilesystemException $error) {
            report($error);
            $saved = false;
        }
        abort_unless($saved, 502, 'The worker could not save the post graphic. Check private storage permissions before retrying.');

        return $path;
    }

    public function ensureCurrentBranding(Company $company, MarketingPlan $plan, MarketingDraft $draft): void
    {
        $suffix = $this->brandingSuffix($company);
        if ($suffix !== '' && $draft->image_path !== null && ! str_ends_with($draft->image_path, $suffix.'.jpg')) {
            $this->generate($company, $plan, $draft);
        }
    }

    private function brandingSuffix(Company $company): string
    {
        $logo = MarketingBrand::appliesTo($company->name) ? '-trucking-panel' : '';
        $contact = MarketingContact::forCompany($company) === null ? '' : '-contact';

        return $logo.$contact;
    }

    public function render(Company $company, MarketingDraft $draft): string
    {
        $converter = $this->converter();
        abort_if($converter === null, 502, 'The marketing graphics renderer is unavailable. Install Poppler on the queue worker.');

        $day = max(1, $draft->plan_day) - 1;
        $contact = MarketingContact::forCompany($company);
        $cargoRush = MarketingBrand::appliesTo($company->name);
        $layout = ['hero', 'dispatch', 'route', 'hero', 'dispatch'][$day % 5];
        [$headlineWidth, $maxLines, $maxSize] = match ($layout) {
            'dispatch' => [286, 6, 49],
            'route' => [676, 3, $contact === null ? 55 : 43],
            default => [688, 3, $cargoRush ? 54 : 60],
        };
        $options = ['isRemoteEnabled' => false, 'isJavascriptEnabled' => false];
        if ($cargoRush) {
            $cache = storage_path('framework/cache/marketing-fonts');
            File::ensureDirectoryExists($cache);
            $options += ['fontDir' => $cache, 'fontCache' => $cache];
        }
        $pdf = Pdf::setOptions($options, true);
        $metrics = $pdf->getDomPDF()->getFontMetrics();
        $headings = ['DejaVu Sans', 'bold_italic'];
        $body = 'DejaVu Sans';
        if ($cargoRush) {
            if ($this->registerFont($metrics, 'Archivo', 'bold', 'Archivo-800.ttf')) {
                $headings = ['Archivo', 'bold'];
            }
            if ($this->registerFont($metrics, 'Inter', 'normal', 'Inter-400.ttf')) {
                $this->registerFont($metrics, 'Inter', 'bold', 'Inter-700.ttf');
                $body = 'Inter';
            }
        }
        [$lines, $size] = $this->fitHeadline(
            mb_strtoupper(Str::limit(Str::squish($draft->content['hook']), 125)),
            $metrics,
            $metrics->getFont(...$headings),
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
        $logo = $cargoRush
            ? $this->logoUri(MarketingBrand::TRUCK_LOGO)
            : $this->logos->dataUri($company->logo_path);
        $truck = null;
        if ($cargoRush) {
            [$width, $height, $panel] = self::TRUCK_PANELS[$scene];
            $scale = $layout === 'dispatch' ? 810 / $height : 810 / $width;
            $truck = [
                'photo_left' => $layout === 'dispatch' ? round(482 - $panel[0] * $scale, 2) : 0,
                'photo_width' => round($width * $scale, 2),
            ];
            $photoBytes = $this->panels->blend($photoBytes, $panel);
        }

        $pdf = $pdf->loadView('marketing.post-graphic', [
            'company' => $cargoRush ? 'Cargorush Trucking Services' : Str::limit($company->name, 48),
            'logo' => $logo,
            'cargoRush' => $cargoRush,
            'truck' => $truck,
            'headlineFont' => $headings[0],
            'bodyFont' => $body,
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

    private function registerFont(FontMetrics $metrics, string $family, string $weight, string $filename): bool
    {
        return $metrics->registerFont(
            ['family' => $family, 'weight' => $weight, 'style' => 'normal'],
            resource_path("marketing/fonts/{$filename}"),
        );
    }

    private function logoUri(string $resource): string
    {
        return 'data:image/png;base64,'.base64_encode(file_get_contents(resource_path($resource)));
    }

    /** @return array{list<string>, int} */
    private function fitHeadline(string $headline, FontMetrics $metrics, string $font, int $width, int $maxLines, int $maxSize): array
    {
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
