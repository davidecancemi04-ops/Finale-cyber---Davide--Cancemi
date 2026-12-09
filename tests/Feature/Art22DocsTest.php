<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * ART22 - Documentazione bonus (docs/bonus/README.md).
 */
class Art22DocsTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
    }

    private function doc(): string
    {
        $file = $this->root() . 'docs/bonus/README.md';
        $this->assertFileExists($file);
        $text = (string) file_get_contents($file);
        $this->assertNotSame('', trim($text));

        return $text;
    }

    /** @return array<int,string> testo di ciascuna sezione bonus 1..5 */
    private function sections(): array
    {
        $text = $this->doc();
        preg_match_all('/^## Bonus (\d) - .*$/m', $text, $m, PREG_OFFSET_CAPTURE);
        $this->assertSame(['1', '2', '3', '4', '5'], array_map(fn ($x) => $x[0], $m[1]), 'Sezioni bonus 1..5 in ordine');
        $out = [];
        foreach ($m[0] as $i => $hit) {
            $start = $hit[1];
            $end = $m[0][$i + 1][1] ?? strlen($text);
            $out[$i + 1] = substr($text, $start, $end - $start);
        }

        return $out;
    }

    public function test_five_bonus_sections_with_required_subsections(): void
    {
        foreach ($this->sections() as $n => $sec) {
            foreach (['Scenario', 'Mitigazione', 'Verifica', 'Evidenze'] as $s) {
                $this->assertMatchesRegularExpression('/^###\s+' . $s . '\s*$/m', $sec, "Bonus {$n}: manca {$s}");
            }
        }
    }

    public function test_cited_images_exist_on_disk(): void
    {
        preg_match_all('/\]\((\.\.\/img\/[^)\s]+\.png)\)/', $this->doc(), $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $rel) {
            $this->assertFileExists($this->root() . 'docs/bonus/' . $rel, "Immagine inesistente: {$rel}");
        }
    }

    public function test_every_bonus_screenshot_is_cited(): void
    {
        $text = $this->doc();
        foreach (['bonus2-clickjacking', 'bonus3-scout', 'bonus4-zap', 'bonus5-policies'] as $dir) {
            $files = glob($this->root() . 'docs/img/' . $dir . '/*.png');
            $this->assertNotEmpty($files, $dir);
            foreach ($files as $f) {
                $this->assertStringContainsString('](../img/' . $dir . '/' . basename($f) . ')', $text, "Non citato: {$dir}/" . basename($f));
            }
        }
    }

    public function test_links_to_detailed_docs_exist(): void
    {
        $text = $this->doc();
        foreach (['bonus3-scout-fulltext.md', 'bonus4-owasp-zap.md'] as $f) {
            $this->assertStringContainsString('](' . $f . ')', $text);
            $this->assertFileExists($this->root() . 'docs/bonus/' . $f);
        }
    }

    public function test_placeholders_point_to_readme(): void
    {
        foreach (['bonus1-rate-limiter-login.md', 'bonus2-clickjacking.md', 'bonus5-policies.md'] as $f) {
            $file = $this->root() . 'docs/bonus/' . $f;
            $this->assertFileExists($file);
            $t = (string) file_get_contents($file);
            $this->assertStringNotContainsString('Segnaposto', $t);
            $this->assertStringContainsString('](README.md', $t);
        }
    }

    public function test_no_secrets_in_readme(): void
    {
        $text = $this->doc();
        $this->assertDoesNotMatchRegularExpression('/(password|passwd|secret|api[_-]?key|token)\s*[:=]\s*\S+/i', $text);
        $this->assertDoesNotMatchRegularExpression('/\b(sk|pk)_(live|test)_\w+/i', $text);
    }
}
