<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * S3 storage (SeaweedFS) could not be reached or answered with an error. Rendered as
 * 503 STORAGE_UNAVAILABLE by App\Support\ApiError; the cause is in the server log only.
 */
class StorageUnavailable extends RuntimeException {}
