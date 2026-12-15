<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Marketing\Models\MarketingReel;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class MarketingReelVideo
{
    private const WIDTH = 720;

    private const HEIGHT = 1280;

    private const PHOTO_HEIGHT = 700;

    private const FPS = 24;

    private const AUDIO_FORMATS = 'mp3,mov,wav,ogg,matroska,flac,aac';

    public const INVALID_NARRATION = 'Each narration recording must contain audio and last up to 15 seconds.';

    public const MUSIC_FILE = 'studio-music.mp3';

    public function available(): bool
    {
        return function_exists('imagettftext') && $this->binary() !== null;
    }

    public function render(MarketingReel $reel, string $company, string $renderId): void
    {
        $ffmpeg = $this->binary();
        if ($ffmpeg === null || ! function_exists('imagettftext')) {
            throw new RuntimeException('The reel renderer is unavailable.');
        }

        $disk = Storage::disk('local');
        $directory = $reel->renderDirectory($renderId);
        $disk->makeDirectory($directory);
        $work = $disk->path($directory);
        $segments = [];
        $totalFrames = 0;
        $hasNarration = false;

        try {
            foreach ($reel->scenes as $index => $scene) {
                $layout = "layout-{$index}.jpg";
                $image = "photo-{$index}.jpg";
                $voice = "voice-{$index}.audio";
                $segment = "scene-{$index}.mp4";
                $segments[] = "file '{$segment}'";
                $this->sceneImages($reel, $scene, $company, $work.DIRECTORY_SEPARATOR.$layout, $work.DIRECTORY_SEPARATOR.$image);

                $audio = ['-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=mono'];
                $seconds = min(12, max(3, str_word_count($scene['caption']) / 2.4));
                if ($disk->exists("{$directory}/{$voice}")) {
                    $hasNarration = true;
                    $pcm = "voice-{$index}.pcm";
                    $this->run([
                        $ffmpeg, '-nostdin', '-v', 'error', '-y',
                        '-protocol_whitelist', 'file,pipe', '-format_whitelist', self::AUDIO_FORMATS, '-i', $voice,
                        '-map', '0:a:0', '-t', '16', '-ar', '48000', '-ac', '1', '-f', 's16le', $pcm,
                    ], $work, 3, self::INVALID_NARRATION);
                    // Count decoded samples so browser recordings without duration metadata still work.
                    $duration = $disk->size("{$directory}/{$pcm}") / (48000 * 2);
                    if ($duration <= 0 || $duration > 15) {
                        throw new RuntimeException(self::INVALID_NARRATION);
                    }
                    $audio = ['-f', 's16le', '-ar', '48000', '-ac', '1', '-i', $pcm];
                    $seconds = max(2, $duration + 0.2);
                }

                $frames = (int) ceil($seconds * self::FPS);
                $totalFrames += $frames;
                $motion = $this->motionFilter($scene['motion'] ?? 'auto', $index, $frames);
                $this->run([
                    $ffmpeg, '-nostdin', '-v', 'error', '-y',
                    '-loop', '1', '-framerate', (string) self::FPS, '-i', $layout, '-i', $image, ...$audio,
                    '-filter_complex_threads', '2', '-filter_complex', $motion,
                    '-map', '[scene]', '-map', '2:a:0', '-af', 'apad', '-t', sprintf('%.6F', $frames / self::FPS),
                    '-c:v', 'libx264', '-preset', 'ultrafast', '-crf', '21', '-threads', '2', '-pix_fmt', 'yuv420p',
                    '-c:a', 'aac', '-ar', '48000', '-ac', '1', $segment,
                ], $work, 10, 'A reel scene could not be encoded.');
            }

            if (file_put_contents($work.DIRECTORY_SEPARATOR.'scenes.txt', implode("\n", $segments)."\n") === false) {
                throw new RuntimeException('The reel scene list could not be saved.');
            }
            $this->assemble($ffmpeg, $work, $totalFrames / self::FPS, $disk->exists($directory.'/'.self::MUSIC_FILE), $hasNarration);
        } finally {
            foreach ($disk->files($directory) as $file) {
                if (basename($file) !== 'reel.mp4') {
                    $disk->delete($file);
                }
            }
        }
    }

    private function motionFilter(string $motion, int $index, int $frames): string
    {
        $automatic = ['zoom_in', 'pan_right', 'zoom_out', 'pan_left'];
        $motion = $motion === 'auto' ? $automatic[$index % count($automatic)] : $motion;
        $progress = '(1-cos(PI*on/'.($frames - 1).'))/2';
        $centerX = '(iw-iw/zoom)/2';
        $centerY = '(ih-ih/zoom)/2';
        [$zoom, $x] = match ($motion) {
            'zoom_in' => ['1+0.14*('.$progress.')', $centerX],
            'zoom_out' => ['1.14-0.14*('.$progress.')', $centerX],
            'pan_left' => ['1.14', '(iw-iw/zoom)*(1-('.$progress.'))'],
            'pan_right' => ['1.14', '(iw-iw/zoom)*('.$progress.')'],
            default => ['1', $centerX],
        };
        $size = self::WIDTH.'x'.self::PHOTO_HEIGHT;

        return "[1:v]zoompan=z='{$zoom}':x='{$x}':y='{$centerY}':d={$frames}:s={$size}:fps=".self::FPS
            .'[photo];[0:v][photo]overlay=0:108:shortest=1[scene]';
    }

    private function assemble(string $ffmpeg, string $work, float $seconds, bool $music, bool $hasNarration): void
    {
        $arguments = [$ffmpeg, '-nostdin', '-v', 'error', '-y', '-f', 'concat', '-safe', '1', '-i', 'scenes.txt'];
        $volume = $hasNarration ? '0.16' : '0.55';
        $fadeOut = sprintf('%.3F', $seconds - 0.8);
        $sound = "[1:a]volume={$volume},afade=d=0.4,afade=t=out:st={$fadeOut}:d=0.8[music];"
            .'[0:a][music]amix=inputs=2:duration=first:normalize=0,alimiter=limit=0.90:level=false:latency=true[audio]';
        $encoding = $music ? [
            '-stream_loop', '-1', '-i', self::MUSIC_FILE, '-filter_complex', $sound,
            '-map', '0:v:0', '-map', '[audio]', '-c:v', 'copy', '-c:a', 'aac', '-b:a', '128k',
        ] : ['-c', 'copy'];
        $this->run([...$arguments, ...$encoding, '-movflags', '+faststart', 'reel.mp4'], $work, 8, 'The MP4 could not be assembled.');
    }

    private function sceneImages(MarketingReel $reel, array $scene, string $company, string $layoutPath, string $photoPath): void
    {
        $visual = $scene['visual'];
        if (in_array($visual, $reel->photoVisuals(), true)) {
            $contents = Storage::disk('local')->get($reel->photoDirectory().'/'.$visual);
            $photo = $contents === null ? false : imagecreatefromstring($contents);
        } else {
            $photo = imagecreatefromjpeg(resource_path('marketing/'.$visual.'.jpg'));
        }
        $frame = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        $crop = imagecreatetruecolor(self::WIDTH * 2, self::PHOTO_HEIGHT * 2);
        if ($photo === false || $frame === false || $crop === false) {
            throw new RuntimeException('The reel background could not be loaded.');
        }

        $navy = imagecolorallocate($frame, 10, 24, 47);
        $blue = imagecolorallocate($frame, 75, 169, 255);
        $white = imagecolorallocate($frame, 247, 250, 255);
        imagefill($frame, 0, 0, $navy);
        imagefill($crop, 0, 0, $navy);

        $scale = max(self::WIDTH / imagesx($photo), self::PHOTO_HEIGHT / imagesy($photo));
        $width = (int) round(self::WIDTH / $scale);
        $height = (int) round(self::PHOTO_HEIGHT / $scale);
        imagecopyresampled($crop, $photo, 0, 0, (int) ((imagesx($photo) - $width) / 2), (int) ((imagesy($photo) - $height) / 2),
            imagesx($crop), imagesy($crop), $width, $height);
        imagefilledrectangle($frame, 48, 845, 126, 851, $blue);

        $font = resource_path('marketing/fonts/Inter-700.ttf');
        imagettftext($frame, 20, 0, 48, 66, $white, $font, Str::limit($company, 22));
        $size = 38;
        do {
            $lines = $this->wrap($scene['caption'], $font, $size);
            $lineHeight = (int) ceil($size * 1.45);
            if (count($lines) * $lineHeight <= 315) {
                break;
            }
            $size -= 2;
        } while ($size >= 20);
        foreach ($lines as $index => $line) {
            imagettftext($frame, $size, 0, 48, 905 + $index * $lineHeight, $white, $font, $line);
        }

        if (! imagejpeg($frame, $layoutPath, 92) || ! imagejpeg($crop, $photoPath, 92)) {
            throw new RuntimeException('The reel frame could not be saved.');
        }
    }

    private function wrap(string $text, string $font, int $size): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $next = $line === '' ? $word : $line.' '.$word;
            if ($this->textWidth($next, $font, $size) <= 624) {
                $line = $next;

                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            $line = '';
            foreach (mb_str_split($word) as $character) {
                if ($this->textWidth($line.$character, $font, $size) > 624) {
                    $lines[] = $line;
                    $line = '';
                }
                $line .= $character;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }

    private function textWidth(string $text, string $font, int $size): int
    {
        $box = imagettfbbox($size, 0, $font, $text);

        return $box[2] - $box[0];
    }

    private function binary(): ?string
    {
        $configured = config('services.marketing.ffmpeg');

        return filled($configured) ? (is_file($configured) && is_executable($configured) ? $configured : null)
            : (new ExecutableFinder)->find('ffmpeg');
    }

    private function run(array $arguments, string $directory, int $timeout, string $message): void
    {
        $process = new Process($arguments, $directory, timeout: $timeout);
        if ($process->run() !== 0) {
            report(new RuntimeException($message.' '.mb_substr(trim($process->getErrorOutput()), 0, 500)));

            throw new RuntimeException($message);
        }
    }
}
