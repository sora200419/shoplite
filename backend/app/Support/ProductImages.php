<?php

namespace App\Support;

use App\Exceptions\StorageUnavailable;
use Aws\S3\PostObjectV4;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Flysystem\FilesystemException;
use Throwable;

/**
 * Product images live in the S3 bucket (SeaweedFS). Browsers upload them straight to storage
 * with a signed POST form, never through PHP; anyone may read them (anonymous read on the bucket).
 *
 * Storage itself enforces the upload rules, because they are conditions of the signed policy:
 * the exact key, the exact Content-Type and a size of 1 byte to MAX_BYTES. A form expires after
 * UPLOAD_TTL_MINUTES. Before a key is saved on a product, checkUploaded() looks at the object.
 */
final class ProductImages
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    public const UPLOAD_TTL_MINUTES = 5;

    /** Allowed content types and the file extension each one gets. */
    public const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /** Keys look like products/{uuid}.{ext}; only presignUpload() makes them. */
    private const KEY_PATTERN = '#^products/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.(jpg|png|webp)$#';

    /**
     * A signed upload form for one new image. The server picks the key.
     *
     * @param  key-of<self::TYPES>  $contentType
     * @return array{key: string, url: string, fields: array<string, string>, max_bytes: int, expires_in: int}
     */
    public function presignUpload(string $contentType): array
    {
        $key = 'products/'.Str::uuid()->toString().'.'.self::TYPES[$contentType];

        // Signed with the browser-facing address (filesystems.disks.s3_public): the form's
        // action URL must be one the browser can reach. Signing makes no network call.
        /** @var AwsS3V3Adapter $disk */
        $disk = Storage::disk('s3_public');
        $bucket = (string) config('filesystems.disks.s3_public.bucket');

        $form = new PostObjectV4(
            $disk->getClient(),
            $bucket,
            ['key' => $key, 'Content-Type' => $contentType],
            [
                ['bucket' => $bucket],
                ['eq', '$key', $key],
                ['eq', '$Content-Type', $contentType],
                ['content-length-range', 1, self::MAX_BYTES],
            ],
            '+'.self::UPLOAD_TTL_MINUTES.' minutes',
        );

        return [
            'key' => $key,
            'url' => $form->getFormAttributes()['action'],
            'fields' => $form->getFormInputs(),
            'max_bytes' => self::MAX_BYTES,
            'expires_in' => self::UPLOAD_TTL_MINUTES * 60,
        ];
    }

    /**
     * Throws a 422 on `image_key` unless the key was made by presignUpload() and the object is in
     * storage as an allowed image type of at most MAX_BYTES. Throws StorageUnavailable (503) when
     * storage cannot be asked.
     *
     * @throws ValidationException
     * @throws StorageUnavailable
     */
    public function checkUploaded(string $key): void
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw ValidationException::withMessages([
                'image_key' => 'This image key was not issued by ShopLite. Upload the image again.',
            ]);
        }

        $disk = Storage::disk('s3');

        try {
            if (! $disk->fileExists($key)) {
                throw ValidationException::withMessages([
                    'image_key' => 'The uploaded image was not found. Upload it again.',
                ]);
            }
            $size = $disk->size($key);
            $type = $disk->mimeType($key);
        } catch (FilesystemException $e) {
            throw $this->unavailable($e);
        }

        if ($size < 1 || $size > self::MAX_BYTES || ! is_string($type) || ! isset(self::TYPES[$type])) {
            throw ValidationException::withMessages([
                'image_key' => 'The image must be a JPEG, PNG or WebP file of at most 2 MB.',
            ]);
        }
    }

    /** Where browsers read the image (anonymous read on the bucket). */
    public function url(?string $key): ?string
    {
        return $key === null ? null : Storage::disk('s3')->url($key);
    }

    /**
     * Logs only the error class and its first line: SDK errors can carry request details, and
     * none of that may reach the log or the client.
     */
    public function unavailable(Throwable $e): StorageUnavailable
    {
        $cause = $e->getPrevious() ?? $e;
        Log::warning('S3 storage unavailable', [
            'endpoint' => config('filesystems.disks.s3.endpoint'),
            'error' => get_class($cause).': '.strtok($cause->getMessage(), "\n"),
        ]);

        return new StorageUnavailable('Image storage is not reachable right now. Try again in a minute.');
    }
}
