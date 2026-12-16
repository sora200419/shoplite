<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** The SPA's origin; it is in SANCTUM_STATEFUL_DOMAINS (phpunit.xml). */
    public const SPA_ORIGIN = 'http://localhost:5173';

    /**
     * Requests come from the SPA by default, so Sanctum gives them a session like the browser
     * gets. Call flushHeaders() to send a request without an Origin.
     * (Laravel skips the CSRF check in tests; scripts/smoke-auth.sh checks it on the real stack.)
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Origin', self::SPA_ORIGIN);
    }
}
