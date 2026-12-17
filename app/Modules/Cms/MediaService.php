<?php

namespace App\Modules\Cms;

use App\Modules\Cms\Models\Media;
use App\Modules\Platform\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tenant-isolated media pipeline (spec P2A-04): validated image
 * uploads stored under media/{tenant_id}/ on the public disk, with
 * responsive variants generated via GD when available.
 */
class MediaService
{
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** @var array<string, int> variant name => max width */
    public const VARIANTS = ['thumb' => 400, 'medium' => 900, 'large' => 1600];

    /** @var array<int, string> */
    public const ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function storeUploaded(UploadedFile $file, Tenant $tenant, ?int $branchId = null, ?string $altEn = null, ?string $altBn = null, ?int $membershipId = null): Media
    {
        if (! in_array($file->getMimeType(), self::ALLOWED_MIMES, true)) {
            throw ValidationException::withMessages(['file' => 'Only JPEG, PNG or WebP images are allowed.']);
        }
        if ($file->getSize() > self::MAX_BYTES) {
            throw ValidationException::withMessages(['file' => 'Image must be at most 8 MB.']);
        }

        // Extension comes from the validated (server-detected) image
        // type, never from the client-supplied file name.
        $extension = match ($file->getMimeType()) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $path = 'media/'.$tenant->id.'/'.Str::uuid().'.'.$extension;
        Storage::disk('public')->put($path, file_get_contents($file->getRealPath()));

        return $this->register($path, (string) $file->getMimeType(), $tenant, $branchId, $altEn, $altBn, $membershipId);
    }

    /** Register a file already on the public disk (seeders, imports). */
    public function register(string $path, string $mime, Tenant $tenant, ?int $branchId = null, ?string $altEn = null, ?string $altBn = null, ?int $membershipId = null): Media
    {
        $disk = Storage::disk('public');
        $absolute = $disk->path($path);
        [$width, $height] = $this->dimensions($absolute);

        return Media::withoutTenantScope()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branchId,
            'disk' => 'public',
            'path' => $path,
            'mime' => $mime,
            'size' => $disk->exists($path) ? $disk->size($path) : 0,
            'width' => $width,
            'height' => $height,
            'variants' => $this->generateVariants($path, $mime, $width),
            'alt_en' => $altEn,
            'alt_bn' => $altBn,
            'uploaded_by_membership_id' => $membershipId,
        ]);
    }

    public function delete(Media $media): void
    {
        $disk = Storage::disk($media->disk);
        $disk->delete($media->path);
        foreach ($media->variants ?? [] as $variantPath) {
            $disk->delete($variantPath);
        }
        $media->delete();
    }

    /** @return array{0: int|null, 1: int|null} */
    private function dimensions(string $absolute): array
    {
        if (! is_file($absolute)) {
            return [null, null];
        }
        $info = @getimagesize($absolute);

        return $info === false ? [null, null] : [$info[0], $info[1]];
    }

    /**
     * Downscale-only responsive variants. Returns null when GD is
     * unavailable or the image needs no smaller variants.
     *
     * @return array<string, string>|null
     */
    private function generateVariants(string $path, string $mime, ?int $width): ?array
    {
        if (! extension_loaded('gd') || $width === null) {
            return null;
        }

        $disk = Storage::disk('public');
        $source = false;
        if ($mime === 'image/jpeg') {
            $source = @imagecreatefromjpeg($disk->path($path));
        } elseif ($mime === 'image/png') {
            $source = @imagecreatefrompng($disk->path($path));
        } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
            $source = @imagecreatefromwebp($disk->path($path));
        }
        if ($source === false) {
            return null;
        }

        $variants = [];
        $height = imagesy($source);
        foreach (self::VARIANTS as $name => $maxWidth) {
            if ($width <= $maxWidth) {
                continue;
            }
            $newHeight = (int) round($height * $maxWidth / $width);
            $scaled = imagescale($source, $maxWidth, $newHeight);
            if ($scaled === false) {
                continue;
            }
            $variantPath = preg_replace('/(\.[a-z0-9]+)$/i', '-'.$name.'$1', $path) ?? $path.'-'.$name;
            $written = false;
            if ($mime === 'image/jpeg') {
                $written = imagejpeg($scaled, $disk->path($variantPath), 82);
            } elseif ($mime === 'image/png') {
                $written = imagepng($scaled, $disk->path($variantPath), 6);
            } elseif (function_exists('imagewebp')) {
                // Only WebP remains: other mimes never produce a source image.
                $written = imagewebp($scaled, $disk->path($variantPath), 82);
            }
            imagedestroy($scaled);
            if ($written) {
                $variants[$name] = $variantPath;
            }
        }
        imagedestroy($source);

        return $variants === [] ? null : $variants;
    }
}
