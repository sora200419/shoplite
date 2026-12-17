<?php

namespace App\Console\Commands;

use Aws\S3\Exception\S3Exception;
use Illuminate\Console\Command;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Creates the product-image bucket if it is missing. Safe to run again. SeaweedFS can report
 * healthy a few seconds before it accepts requests, so failures are retried with backoff.
 */
class StorageSetup extends Command
{
    protected $signature = 'shoplite:storage-setup';

    protected $description = 'Create the S3 bucket for product images (safe to run again)';

    /** Seconds to wait before each retry. */
    private const BACKOFF = [1, 2, 4, 8];

    public function handle(): int
    {
        /** @var AwsS3V3Adapter $disk */
        $disk = Storage::disk('s3');
        $client = $disk->getClient();
        $bucket = (string) config('filesystems.disks.s3.bucket');
        $endpoint = (string) config('filesystems.disks.s3.endpoint');

        $attempt = 0;
        while (true) {
            try {
                if ($client->doesBucketExistV2($bucket, false)) {
                    $this->info("Bucket {$bucket} already exists at {$endpoint}; nothing changed.");
                } else {
                    $client->createBucket(['Bucket' => $bucket]);
                    $this->info("Created bucket {$bucket} at {$endpoint}.");
                }

                return self::SUCCESS;
            } catch (Throwable $e) {
                // Only the error code or the first line: SDK errors can carry request details.
                $cause = $e instanceof S3Exception && $e->getAwsErrorCode() !== null
                    ? $e->getAwsErrorCode()
                    : strtok($e->getMessage(), "\n");

                if (! isset(self::BACKOFF[$attempt])) {
                    $this->error("Could not set up bucket {$bucket} at {$endpoint}: {$cause}. Is the s3 service running, with S3_ACCESS_KEY / S3_SECRET_KEY set in .env?");

                    return self::FAILURE;
                }

                $wait = self::BACKOFF[$attempt++];
                $this->warn("S3 storage not ready ({$cause}); retrying in {$wait}s.");
                Sleep::for($wait)->seconds();
            }
        }
    }
}
