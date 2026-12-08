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

    public const HIRING_VISUALS = [
        'worker' => ['label' => 'Truck helper', 'alt' => 'Logistics worker in a safety vest beside a delivery truck'],
        'driver' => ['label' => 'Delivery driver', 'alt' => 'Delivery driver holding a dispatch sheet beside a truck'],
        'warehouse' => ['label' => 'Warehouse crew', 'alt' => 'Warehouse crew moving cartons on a pallet beside a truck'],
        'office' => ['label' => 'Office staff', 'alt' => 'Office staff working on dispatch paperwork and a laptop'],
    ];

    private const LAYOUT_VERSION = '-layout4';

    // Image width and height, then left/right edges, top at each edge, and logo height at each edge.
    private const TRUCK_PANELS = [
        'highway' => [1672, 941, [925, 1270, 355, 409, 85, 65]],
        'depot' => [1672, 941, [280, 600, 414, 342, 67, 84]],
        'provincial' => [1536, 1024, [980, 1305, 365, 412, 84, 62]],
        'hiring-worker' => [1774, 887, [1311, 1661, 268, 320, 81, 69]],
        'hiring-driver' => [1774, 887, [1090, 1570, 232, 252, 108, 90]],
        'hiring-warehouse' => [1774, 887, [1060, 1475, 209, 210, 94, 94]],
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

    public function hiringPhoto(Company $company, string $visual): string
    {
        return $this->scenePhoto($this->hiringScene($visual), MarketingBrand::appliesTo($company->name));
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
        $previous = $draft->image_path;
        if ($previous === null || str_ends_with($previous, $suffix.'.jpg')) {
            return;
        }

        $path = $this->storeGraphic($company, $plan, $draft);
        if (MarketingDraft::query()->whereKey($draft->id)->where('image_path', $previous)->update(['image_path' => $path])) {
            $draft->forceFill(['image_path' => $path])->syncOriginalAttribute('image_path');
        } else {
            $draft->refresh();
        }
    }

    private function brandingSuffix(Company $company): string
    {
        $logo = MarketingBrand::appliesTo($company->name) ? '-trucking-panel' : '';
        $contact = MarketingContact::forCompany($company) === null ? '' : '-contact-v2';

        return self::LAYOUT_VERSION.$logo.$contact;
    }

    public function render(Company $company, MarketingDraft $draft): string
    {
        $converter = $this->converter();
        abort_if($converter === null, 502, 'The marketing graphics renderer is unavailable. Install Poppler on the queue worker.');

        $day = max(1, $draft->plan_day) - 1;
        $contact = MarketingContact::forCompany($company);
        $cargoRush = MarketingBrand::appliesTo($company->name);
        $hiring = $draft->content['hiring'] ?? null;
        $compensation = $hiring['compensation'] ?? '';
        $layout = $hiring === null ? ['hero', 'dispatch', 'route', 'hero', 'dispatch'][$day % 5] : 'hiring';
        [$headlineWidth, $headlineTop, $maxLines, $maxSize, $topicWidth] = match ($layout) {
            'dispatch' => [286, 154, 6, 49, 281],
            'route' => [676, 500, 3, 54, 676],
            'hiring' => [716, 180, 2, 100, 690],
            default => [688, 105, 3, 51, 685],
        };
        [$ctaWidth, $ctaHeight, $ctaLines, $ctaSize] = match ($layout) {
            'dispatch' => [228, 45, 3, 15],
            'route' => [500, 38, 2, 16],
            default => [480, 38, 2, 16],
        };
        $ctaBottom = $contact === null ? 774 : 698;
        $headlineBottom = match ($layout) {
            'hero' => 278,
            'hiring' => 302,
            default => $ctaBottom - $ctaHeight - 32,
        };
        $options = ['isRemoteEnabled' => false, 'isJavascriptEnabled' => false];
        if ($cargoRush) {
            $cache = storage_path('framework/cache/marketing-fonts');
            // The web process and queue worker share this cache through the storage ACL.
            File::ensureDirectoryExists($cache, 0775);
            abort_unless(is_writable($cache), 502, 'The worker cannot write to the marketing font cache. Repair its storage permissions before retrying.');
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
            if ($this->registerFont($metrics, 'Inter', 'normal', 'Inter-400.ttf')
                && $this->registerFont($metrics, 'Inter', 'bold', 'Inter-700.ttf')) {
                $body = 'Inter';
            }
        }
        $headline = $this->fitText(
            mb_strtoupper(Str::limit(Str::squish($hiring === null ? $draft->content['hook'] : $draft->topic), 125)),
            $metrics,
            $metrics->getFont(...$headings),
            $headlineWidth,
            $headlineBottom - $headlineTop,
            $maxLines,
            $maxSize,
            18,
        );
        $bodyFont = $metrics->getFont($body, 'bold') ?? $metrics->getFont('DejaVu Sans', 'bold');
        if ($hiring !== null) {
            $hiring['compensation_line'] = $compensation === '' ? null : $this->fitText(
                mb_strtoupper($compensation), $metrics, $bodyFont, 701, 54, 1, 40, 14,
            );
            $hiring['location_lines'] = $this->fitText(
                $hiring['location'], $metrics, $bodyFont, 682, 51, 2, 34, 14,
            );
            $hiring['location_top'] = $hiring['compensation_line'] === null
                ? 308
                : 307 + $hiring['compensation_line']['lineHeight'] + 32;
            $hiring['photo_top'] = $hiring['location_top'] + 10
                + count($hiring['location_lines']['lines']) * ($hiring['location_lines']['lineHeight'] + 4);
            $application = mb_strtoupper($hiring['apply']);
            $applicationLine = $this->fitText(
                mb_strlen($application) > 72 ? 'APPLY NOW' : $application,
                $metrics, $bodyFont, 688, 51, 1, 39, 18,
            );
            $hiring['application_line'] = Str::endsWith($applicationLine['lines'][0], '…') && $applicationLine['lines'][0] !== $application
                ? $this->fitText('APPLY NOW', $metrics, $bodyFont, 688, 51, 1, 39, 18)
                : $applicationLine;
        }
        $topic = $this->fitText(Str::squish($draft->topic), $metrics, $bodyFont, $topicWidth, 19, 1, 15, 13);
        $cta = $this->fitText(
            Str::limit(Str::squish($draft->content['cta']), 105), $metrics, $bodyFont, $ctaWidth - 8,
            $ctaHeight, $ctaLines, $ctaSize, 12,
        );
        $ctaTextWidth = max(array_map(fn (string $line): float => $metrics->getTextWidth($line, $bodyFont, $cta['size']), $cta['lines']));
        $scene = $draft->content['image_scene'] ?? null;
        if (! in_array($scene, self::SCENES, true)) {
            $scene = self::SCENES[$day % count(self::SCENES)];
        }
        if ($hiring !== null) {
            $visual = $hiring['visual'] ?? 'worker';
            $scene = $this->hiringScene($visual);
            $hiring['photo_alt'] = (self::HIRING_VISUALS[$visual] ?? self::HIRING_VISUALS['worker'])['alt'];
        }
        $photoBytes = $this->scenePhoto($scene, $cargoRush);
        $logo = $cargoRush
            ? $this->headerLogoUri(! in_array($layout, ['dispatch', 'hiring'], true))
            : $this->logos->dataUri($company->logo_path);
        $truck = null;
        if ($cargoRush && isset(self::TRUCK_PANELS[$scene])) {
            [$width, $height, $panel] = self::TRUCK_PANELS[$scene];
            $scale = $layout === 'dispatch' ? 810 / $height : 810 / $width;
            $truck = [
                'photo_left' => $layout === 'dispatch' ? round(482 - $panel[0] * $scale, 2) : 0,
                'photo_width' => round($width * $scale, 2),
            ];
        }

        $pdf = $pdf->loadView($hiring === null ? 'marketing.post-graphic' : 'marketing.hiring-graphic', [
            'company' => $cargoRush ? 'Cargorush Trucking Services' : Str::limit($company->name, 48),
            'logo' => $logo,
            'cargoRush' => $cargoRush,
            'truck' => $truck,
            'headlineFont' => $headings[0],
            'bodyFont' => $body,
            'topic' => $topic,
            'layout' => $layout,
            'scene' => $scene,
            'headline' => $headline,
            'headlineTop' => $headlineTop,
            'cta' => $cta,
            'ctaBottomInset' => 810 - $ctaBottom,
            'ctaWidth' => min($ctaWidth, (int) ceil($ctaTextWidth) + 8),
            'photo' => 'data:image/jpeg;base64,'.base64_encode($photoBytes),
            'contact' => $contact,
            'hiring' => $hiring,
        ])->setPaper([0, 0, 810, $hiring === null ? 810 : 1012.5])->output();

        $result = Process::timeout(20)->input($pdf)
            ->run([$converter, '-q', '-f', '1', '-l', '1', '-r', '96', '-jpeg', '-jpegopt', 'quality=90', '-singlefile', '-']);
        $bytes = $result->output();
        $size = $result->successful() ? @getimagesizefromstring($bytes) : false;
        abort_unless($size !== false && $size[0] === 1080 && $size[1] === ($hiring === null ? 1080 : 1350) && $size[2] === IMAGETYPE_JPEG,
            502, 'The HTML layout could not be converted to a post image. Check Poppler and retry the plan.');

        return $bytes;
    }

    private function scenePhoto(string $scene, bool $cargoRush): string
    {
        $file = resource_path("marketing/{$scene}.jpg");
        $photo = is_readable($file) ? file_get_contents($file) : false;
        abort_if($photo === false, 502, 'The marketing background photo is unavailable.');

        $panel = self::TRUCK_PANELS[$scene][2] ?? null;

        return $cargoRush && $panel !== null ? $this->panels->blend($photo, $panel) : $photo;
    }

    private function hiringScene(string $visual): string
    {
        return 'hiring-'.(isset(self::HIRING_VISUALS[$visual]) ? $visual : 'worker');
    }

    private function registerFont(FontMetrics $metrics, string $family, string $weight, string $filename): bool
    {
        return $metrics->registerFont(
            ['family' => $family, 'weight' => $weight, 'style' => 'normal'],
            resource_path("marketing/fonts/{$filename}"),
        );
    }

    private function headerLogoUri(bool $outline): string
    {
        $bytes = file_get_contents(resource_path(MarketingBrand::TRUCK_LOGO));
        if (! $outline || ! extension_loaded('gd')) {
            return 'data:image/png;base64,'.base64_encode($bytes);
        }

        $artwork = imagecreatefromstring($bytes);
        $logo = $artwork === false ? false : imagescale($artwork, 250, -1, IMG_BILINEAR_FIXED);
        if ($logo === false) {
            return 'data:image/png;base64,'.base64_encode($bytes);
        }

        $width = imagesx($logo);
        $height = imagesy($logo);
        $outlined = imagecreatetruecolor($width + 2, $height + 2);
        imagealphablending($outlined, false);
        imagesavealpha($outlined, true);
        imagefill($outlined, 0, 0, 0x7FFFFFFF);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ((imagecolorat($logo, $x, $y) >> 24) < 64) {
                    imagefilledellipse($outlined, $x + 1, $y + 1, 3, 3, 0x47DFF0FF);
                }
            }
        }
        imagealphablending($outlined, true);
        imagecopy($outlined, $logo, 1, 1, 0, 0, $width, $height);
        ob_start();
        try {
            imagepng($outlined);

            return 'data:image/png;base64,'.base64_encode(ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    /** @return array{lines: list<string>, size: int, lineHeight: int} */
    private function fitText(string $text, FontMetrics $metrics, string $font, int $width, int $height, int $maxLines, int $maxSize, int $minSize): array
    {
        $words = explode(' ', $text);

        for ($size = $maxSize; $size >= $minSize; $size--) {
            $lineHeight = (int) ceil($size * 1.16);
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
            if (count($lines) <= min($maxLines, intdiv($height, $lineHeight))
                && array_all($lines, fn (string $line): bool => $metrics->getTextWidth($line, $font, $size) <= $width)) {
                return ['lines' => $lines, 'size' => $size, 'lineHeight' => $lineHeight];
            }
        }

        $prefix = $text;
        while ($metrics->getTextWidth($prefix.'…', $font, $minSize) > $width) {
            $prefix = mb_substr($prefix, 0, -1);
        }

        return ['lines' => [rtrim($prefix).'…'], 'size' => $minSize, 'lineHeight' => (int) ceil($minSize * 1.16)];
    }

    private function converter(): ?string
    {
        $path = config('services.marketing.pdftoppm');

        return filled($path)
            ? (is_file($path) && is_executable($path) ? $path : null)
            : (new ExecutableFinder)->find('pdftoppm');
    }
}
