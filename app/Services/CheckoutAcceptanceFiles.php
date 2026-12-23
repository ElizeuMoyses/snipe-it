<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class CheckoutAcceptanceFiles
{
    private const PNG_PREFIX = 'data:image/png;base64,';

    private array $paths = [];

    public static function signatureImage(mixed $data): ?string
    {
        $maxBytes = config('eula.max_signature_size', 1048576);
        if (! is_string($data) || ! str_starts_with($data, self::PNG_PREFIX)
            || strlen($data) > strlen(self::PNG_PREFIX) + 4 * ceil($maxBytes / 3)) {
            return null;
        }

        $image = base64_decode(substr($data, strlen(self::PNG_PREFIX)), true);
        $size = $image && strlen($image) <= $maxBytes ? @getimagesizefromstring($image) : false;

        if (! $size || $size[2] !== IMAGETYPE_PNG || $size[0] > 4096 || $size[1] > 2048
            || ! @imagecreatefromstring($image)) {
            return null;
        }

        return $image;
    }

    /** Store an ID-scoped artifact while holding the corresponding acceptance lock. */
    public function write(string $path, string $contents): void
    {
        if (Storage::exists($path)) {
            throw new RuntimeException('The checkout acceptance file already exists: '.$path);
        }

        // A failed write can leave a partial file. Only clean paths owned by this attempt.
        $this->paths[] = $path;
        if (! Storage::put($path, $contents)) {
            throw new RuntimeException('The checkout acceptance file could not be saved: '.$path);
        }
    }

    public function discard(): void
    {
        foreach ($this->paths as $path) {
            try {
                if (! Storage::delete($path)) {
                    Log::warning('Could not discard a checkout acceptance file after rollback.', compact('path'));
                }
            } catch (Throwable $error) {
                report($error);
            }
        }
    }
}
