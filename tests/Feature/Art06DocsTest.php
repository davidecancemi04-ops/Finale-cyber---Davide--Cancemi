<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * ART06 - Documentazione CH2 (CSRF su GET).
 */
class Art06DocsTest extends TestCase
{
    private const DOC = 'docs/challenges/ch2-csrf-get.md';
    private const IMG_DIR = 'docs/img/ch2-csrf-get/';

    private function root(): string
    {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
    }

    private function doc(): string
    {
        $file = $this->root() . str_replace('/', DIRECTORY_SEPARATOR, self::DOC);
        $this->assertFileExists($file);
        $text = (string) file_get_contents($file);
        $this->assertNotSame('', trim($text));

        return $text;
    }

    public function test_has_required_sections(): void
    {
        $text = $this->doc();
        foreach (['Scenario', 'Attacco', 'Mitigazione', 'Verifica', 'Evidenze'] as $s) {
            $this->assertMatchesRegularExpression('/^#{1,6}\s+' . $s . '\s*$/mi', $text, "Sezione mancante: {$s}");
        }
    }

    public function test_cited_images_exist_on_disk(): void
    {
        $text = $this->doc();
        preg_match_all('/\]\((\.\.\/img\/[^)\s]+)\)/', $text, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $rel) {
            $path = $this->root() . 'docs/challenges/' . $rel;
            $this->assertFileExists($path, "Immagine citata inesistente: {$rel}");
        }
    }

    public function test_cites_before_and_after_screenshots(): void
    {
        $text = $this->doc();
        $this->assertMatchesRegularExpression('#\]\(\.\./img/ch2-csrf-get/prima-[^)\s]+\.png\)#', $text, 'Nessuno screenshot prima-*');
        $this->assertMatchesRegularExpression('#\]\(\.\./img/ch2-csrf-get/dopo-[^)\s]+\.png\)#', $text, 'Nessuno screenshot dopo-*');

        // ogni screenshot presente in cartella e' citato
        $files = glob($this->root() . self::IMG_DIR . '*.png') ?: [];
        $this->assertNotEmpty($files);
        foreach ($files as $f) {
            $this->assertStringContainsString('](../img/ch2-csrf-get/' . basename($f) . ')', $text, 'Screenshot non citato: ' . basename($f));
        }
    }

    public function test_contains_mitigation_code(): void
    {
        $text = $this->doc();
        foreach (['Route::patch', 'Route::get', '@csrf', "@method('PATCH')", '405', '419'] as $s) {
            $this->assertStringContainsString($s, $text, "Codice mancante: {$s}");
        }
    }

    public function test_explains_same_site_values(): void
    {
        $text = strtolower($this->doc());
        foreach (['same_site', 'lax', 'strict', 'none'] as $w) {
            $this->assertStringContainsString($w, $text, "Spiegazione same_site mancante: {$w}");
        }
    }

    public function test_has_no_sensitive_data(): void
    {
        $raw = $this->doc();
        $text = strtolower($raw);
        foreach (['supersegreta', 'bearer ', 'remember_token'] as $vietato) {
            $this->assertStringNotContainsString($vietato, $text, "Dato sensibile nel documento: {$vietato}");
        }
        $this->assertDoesNotMatchRegularExpression(
            '/"(password|token|api_key)"\s*(:|=>)\s*["\'](?!\[REDACTED\])/i',
            $raw,
            'Valore di credenziale in chiaro nel documento'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/^\s*(password|token|api_key)\s*[:=]\s*(?!\[REDACTED\])\S+/im',
            $raw,
            'Riga "chiave: valore" con credenziale in chiaro'
        );
    }
}
