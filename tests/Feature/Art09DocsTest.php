<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * ART09 - Documentazione CH3 (logging mancante per operazioni critiche).
 */
class Art09DocsTest extends TestCase
{
    private const DOC = 'docs/challenges/ch3-logging.md';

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

    private function screenshots(): array
    {
        $out = [];
        foreach (['prima', 'dopo'] as $p) {
            foreach ([1, 2, 3, 4] as $n) {
                $out[] = "{$p}-{$n}.png";
            }
        }

        return $out;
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

    public function test_cites_all_eight_screenshots(): void
    {
        $text = $this->doc();
        foreach ($this->screenshots() as $img) {
            $this->assertStringContainsString("](../img/ch3-logging/{$img})", $text, "Screenshot non citato: {$img}");
        }
    }

    public function test_explains_accountability_and_non_repudiation(): void
    {
        $text = strtolower($this->doc());
        $this->assertStringContainsString('accountability', $text);
        $this->assertTrue(
            str_contains($text, 'non-repudiation') || str_contains($text, 'non ripudio'),
            'Manca non-repudiation / non ripudio'
        );
    }

    public function test_contains_log_excerpt(): void
    {
        $text = $this->doc();
        $this->assertStringContainsString('auth.login_failed', $text);
        $this->assertStringContainsString('access.denied', $text);
        $this->assertMatchesRegularExpression('/\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] local\.(INFO|WARNING)/', $text);
    }

    public function test_has_no_sensitive_data(): void
    {
        $raw = $this->doc();
        $text = strtolower($raw);
        foreach (['supersegreta', 'bearer ', 'remember_token'] as $vietato) {
            $this->assertStringNotContainsString($vietato, $text, "Dato sensibile nel documento: {$vietato}");
        }
        // nessuna coppia "chiave": valore con chiave sensibile e valore diverso da [REDACTED]
        $this->assertDoesNotMatchRegularExpression(
            '/"(password|token|api_key)"\s*(:|=>)\s*["\'](?!\[REDACTED\])/i',
            $raw,
            'Valore di credenziale in chiaro nel documento'
        );
        // nessuna riga tipo "password: valore" / "password = valore" (valore del seeder o altro)
        $this->assertDoesNotMatchRegularExpression(
            '/^\s*(password|token|api_key)\s*[:=]\s*(?!\[REDACTED\])\S+/im',
            $raw,
            'Riga "chiave: valore" con credenziale in chiaro'
        );
    }
}
