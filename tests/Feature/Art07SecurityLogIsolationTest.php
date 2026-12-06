<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * I test non devono scrivere nel vero log di sicurezza (storage/logs/security-*.log):
 * phpunit.xml imposta LOG_SECURITY_FILE su logs/testing/security.log.
 */
class Art07SecurityLogIsolationTest extends TestCase
{
    public function test_security_channel_points_to_testing_file_during_tests(): void
    {
        $path = config('logging.channels.security.path');

        $this->assertNotSame(storage_path('logs/security.log'), $path);
        $this->assertSame(storage_path('logs/testing/security.log'), $path);
    }
}
