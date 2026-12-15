<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class AdvertisementImageOptimizer
{
    public function store(
        UploadedFile $file,
        string $directory,
        int $maxWidth = 1280,
        int $quality = 80
    ): string {
        $input = $file->getRealPath();

        if (!$input || !is_file($input)) {
            throw new RuntimeException('Uploaded image is unavailable.');
        }

        $temporaryBase = tempnam(sys_get_temp_dir(), 'nac-ad-');

        if ($temporaryBase === false) {
            throw new RuntimeException('Could not create temporary image file.');
        }

        $temporaryOutput = $temporaryBase . '.webp';
        @unlink($temporaryBase);

        try {
            $process = new Process([
                'magick',
                '-limit', 'memory', '256MiB',
                '-limit', 'map', '512MiB',
                $input . '[0]',
                '-auto-orient',
                '-thumbnail', $maxWidth . 'x' . $maxWidth . '>',
                '-strip',
                '-define', 'webp:method=6',
                '-quality', (string) $quality,
                $temporaryOutput,
            ]);

            $process->setTimeout(45);
            $process->mustRun();

            if (!is_file($temporaryOutput) || filesize($temporaryOutput) === 0) {
                throw new RuntimeException('Image conversion produced no output.');
            }

            $path = trim($directory, '/') . '/' . Str::uuid() . '.webp';
            $contents = file_get_contents($temporaryOutput);

            if ($contents === false) {
                throw new RuntimeException('Could not read optimized image.');
            }

            if (!Storage::disk('public')->put($path, $contents)) {
                throw new RuntimeException('Could not store optimized image.');
            }

            return $path;
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Advertisement image optimization failed: ' . $exception->getMessage(),
                0,
                $exception
            );
        } finally {
            if (is_file($temporaryOutput)) {
                @unlink($temporaryOutput);
            }

            if (is_file($temporaryBase)) {
                @unlink($temporaryBase);
            }
        }
    }
}
