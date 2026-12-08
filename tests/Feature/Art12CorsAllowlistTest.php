<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * ART12 / SEC08 - CORS: allowed_origins limitato a due origini fidate, mai '*'.
 * Nessun DB necessario.
 */
class Art12CorsAllowlistTest extends TestCase
{
    private const CYBER = 'http://cyber.blog:8000';
    private const ADMIN = 'http://internal.admin:8000';
    private const EVIL = 'http://evil.example';

    public function test_origine_cyber_blog_ammessa_riceve_header(): void
    {
        $this->withHeaders(['Origin' => self::CYBER])
            ->get('/')
            ->assertHeader('Access-Control-Allow-Origin', self::CYBER);
    }

    public function test_origine_internal_admin_ammessa_riceve_header(): void
    {
        $this->withHeaders(['Origin' => self::ADMIN])
            ->get('/')
            ->assertHeader('Access-Control-Allow-Origin', self::ADMIN);
    }

    public function test_origine_esterna_non_riceve_header_allow_origin(): void
    {
        $this->withHeaders(['Origin' => self::EVIL])
            ->get('/')
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_preflight_origine_esterna_non_riceve_header_allow_origin(): void
    {
        $this->withHeaders([
            'Origin' => self::EVIL,
            'Access-Control-Request-Method' => 'POST',
        ])->call('OPTIONS', '/')
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_sec08_config_allowed_origins_senza_wildcard_e_solo_due_origini(): void
    {
        $origins = config('cors.allowed_origins');

        $this->assertIsArray($origins);
        $this->assertNotContains('*', $origins);
        $this->assertEqualsCanonicalizing([self::CYBER, self::ADMIN], $origins);
    }
}
