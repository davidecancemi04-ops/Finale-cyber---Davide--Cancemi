<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * ART01 - Template documentazione e indice nel README.
 */
class Art01DocsTest extends TestCase
{
    private function path(string $rel): string
    {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
    }

    private function read(string $rel): string
    {
        $file = $this->path($rel);
        $this->assertFileExists($file, "File mancante: {$rel}");
        $text = (string) file_get_contents($file);
        $this->assertNotSame('', trim($text), "File vuoto: {$rel}");

        return $text;
    }

    // acc: docs/TEMPLATE.md con le sezioni Scenario, Attacco, Mitigazione, Verifica, Evidenze
    public function test_template_has_required_sections(): void
    {
        $text = $this->read('docs/TEMPLATE.md');
        foreach (['Scenario', 'Attacco', 'Mitigazione', 'Verifica', 'Evidenze'] as $sezione) {
            $this->assertMatchesRegularExpression(
                '/^#{1,6}\s+' . preg_quote($sezione, '/') . '\s*$/mi',
                $text,
                "Sezione mancante nel template: {$sezione}"
            );
        }
    }

    // acc: README.md con indice verso docs/challenges (1-6) e docs/bonus (1-5), link a file esistenti
    public function test_readme_index_links_challenges_and_bonus(): void
    {
        $text = $this->read('README.md');
        $this->assertStringContainsString('Indice della documentazione', $text, 'Sezione indice mancante nel README');

        preg_match_all('/\]\((docs\/(?:challenges|bonus)\/[^)\s]+)\)/', $text, $m);
        $links = array_unique($m[1]);

        foreach (['challenges' => 'ch', 'bonus' => 'bonus'] as $dir => $prefix) {
            $n = $dir === 'challenges' ? 6 : 5;
            for ($i = 1; $i <= $n; $i++) {
                $found = array_filter($links, fn ($l) => str_starts_with($l, "docs/{$dir}/{$prefix}{$i}-"));
                $this->assertNotEmpty($found, "Link mancante nel README per {$dir} {$i}");
            }
        }

        foreach ($links as $link) {
            $this->assertFileExists($this->path($link), "Link del README verso file inesistente: {$link}");
        }
    }
}
