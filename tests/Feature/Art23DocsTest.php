<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * ART23 - Documentazione Bonus 3 (ricerca full text con Scout).
 */
class Art23DocsTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
    }

    private function doc(): string
    {
        $file = $this->root() . 'docs/bonus/bonus3-scout-fulltext.md';
        $this->assertFileExists($file);
        $text = (string) file_get_contents($file);
        $this->assertNotSame('', trim($text));

        return $text;
    }

    public function test_has_required_sections(): void
    {
        $text = $this->doc();
        foreach (['Scenario', 'Attacco', 'Mitigazione', 'Verifica', 'Limiti noti', 'Evidenze'] as $s) {
            $this->assertMatchesRegularExpression('/^#{1,6}\s+' . $s . '\s*$/mi', $text, "Sezione mancante: {$s}");
        }
    }

    public function test_cited_images_exist_on_disk(): void
    {
        $text = $this->doc();
        preg_match_all('/\]\((\.\.\/img\/[^)\s]+)\)/', $text, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $rel) {
            $this->assertFileExists($this->root() . 'docs/bonus/' . $rel, "Immagine inesistente: {$rel}");
        }
        $this->assertStringContainsString('](../img/bonus3-scout/prima-sqli-input.png)', $text);
        $this->assertStringContainsString('](../img/bonus3-scout/prima-sqli-risultato.png)', $text);
    }

    public function test_explains_why_search_is_safe(): void
    {
        $text = strtolower($this->doc());
        foreach (['tntsearch', 'whereIn', 'prepared', 'binding', 'DB::raw', 'SEC12', "' OR 1=1 --"] as $k) {
            $this->assertStringContainsString(strtolower($k), $text, "Manca: {$k}");
        }
    }
}
