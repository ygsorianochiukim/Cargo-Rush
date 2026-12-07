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

    private const AUDIO_FORMATS = 'mp3,mov,wav,ogg,matroska,flac,aac';

    public const INVALID_NARRATION = 'Each narration recording must contain audio and last up to 15 seconds.';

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

        try {
            foreach ($reel->scenes as $index => $scene) {
                $image = "scene-{$index}.jpg";
                $voice = "voice-{$index}.audio";
                $segment = "scene-{$index}.mp4";
                $segments[] = "file '{$segment}'";
                $this->frame($scene, $company, $work.DIRECTORY_SEPARATOR.$image);

                $audio = ['-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=mono'];
                $seconds = min(12, max(3, str_word_count($scene['caption']) / 2.4));
                if ($disk->exists("{$directory}/{$voice}")) {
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

                $this->run([
                    $ffmpeg, '-nostdin', '-v', 'error', '-y',
                    '-loop', '1', '-framerate', '24', '-i', $image, ...$audio,
                    '-map', '0:v:0', '-map', '1:a:0', '-af', 'apad', '-t', sprintf('%.3F', $seconds),
                    '-c:v', 'libx264', '-preset', 'ultrafast', '-crf', '21', '-threads', '2', '-pix_fmt', 'yuv420p',
                    '-c:a', 'aac', '-ar', '48000', '-ac', '1', $segment,
                ], $work, 10, 'A reel scene could not be encoded.');
            }

            if (file_put_contents($work.DIRECTORY_SEPARATOR.'scenes.txt', implode("\n", $segments)."\n") === false) {
                throw new RuntimeException('The reel scene list could not be saved.');
            }
            $this->run([
                $ffmpeg, '-nostdin', '-v', 'error', '-y', '-f', 'concat', '-safe', '1', '-i', 'scenes.txt',
                '-c', 'copy', '-movflags', '+faststart', 'reel.mp4',
            ], $work, 5, 'The MP4 could not be assembled.');
        } finally {
            foreach ($disk->files($directory) as $file) {
                if (basename($file) !== 'reel.mp4') {
                    $disk->delete($file);
                }
            }
        }
    }

    private function frame(array $scene, string $company, string $destination): void
    {
        $photo = imagecreatefromjpeg(resource_path('marketing/'.$scene['visual'].'.jpg'));
        $frame = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        if ($photo === false || $frame === false) {
            throw new RuntimeException('The reel background could not be loaded.');
        }

        $navy = imagecolorallocate($frame, 10, 24, 47);
        $blue = imagecolorallocate($frame, 75, 169, 255);
        $white = imagecolorallocate($frame, 247, 250, 255);
        imagefill($frame, 0, 0, $navy);

        $photoHeight = 700;
        $scale = max(self::WIDTH / imagesx($photo), $photoHeight / imagesy($photo));
        $width = (int) round(self::WIDTH / $scale);
        $height = (int) round($photoHeight / $scale);
        imagecopyresampled($frame, $photo, 0, 108, (int) ((imagesx($photo) - $width) / 2), (int) ((imagesy($photo) - $height) / 2),
            self::WIDTH, $photoHeight, $width, $height);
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

        if (! imagejpeg($frame, $destination, 92)) {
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
