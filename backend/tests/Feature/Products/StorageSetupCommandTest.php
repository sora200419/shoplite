<?php

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

/*
| The success path (bucket created, then "already exists") runs against real SeaweedFS in CI
| (.github/workflows/ci.yml) and in scripts/ci-replay.sh. Here: storage that never answers.
*/

it('retries with backoff, then fails with a message naming the endpoint and the bucket', function () {
    Sleep::fake();
    config([
        'filesystems.disks.s3.endpoint' => 'http://127.0.0.1:1',
        'filesystems.disks.s3.key' => 'test-access-key',
        'filesystems.disks.s3.secret' => 'test-secret-key',
        'filesystems.disks.s3.bucket' => 'shoplite',
        'filesystems.disks.s3.retries' => 0,
    ]);
    Storage::forgetDisk('s3');

    $this->artisan('shoplite:storage-setup')
        ->expectsOutputToContain('Could not set up bucket shoplite at http://127.0.0.1:1')
        ->assertFailed();

    Sleep::assertSequence([
        Sleep::for(1)->seconds(),
        Sleep::for(2)->seconds(),
        Sleep::for(4)->seconds(),
        Sleep::for(8)->seconds(),
    ]);
});
