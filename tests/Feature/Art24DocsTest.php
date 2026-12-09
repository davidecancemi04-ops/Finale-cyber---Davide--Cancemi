<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * ART24 - Documentazione Bonus 4 (triage scansione OWASP ZAP).
 */
class Art24DocsTest extends TestCase
{
    private const FINDINGS = [
        'PHP Version with Known Vulnerabilities',
        'CSP: Failure to Define Directive with No Fallback',
        'CSP: Wildcard Directive',
        'CSP: script-src unsafe-inline',
        'CSP: style-src unsafe-inline',
        'Sub Resource Integrity Attribute Missing',
        'Big Redirect Detected',
        'Cookie No HttpOnly Flag',
        'Cross-Domain JavaScript Source File Inclusion',
        'Server Leaks Information via "X-Powered-By" HTTP Response Header',
        'X-Content-Type-Options Header Missing',
        'Authentication Request Identified',
        'Modern Web Application',
        'Session Management Response Identified',
    ];

    private function root(): string
    {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
    }

    private function doc(): string
    {
        $file = $this->root() . 'docs/bonus/bonus4-owasp-zap.md';
        $this->assertFileExists($file);
        $text = (string) file_get_contents($file);
        $this->assertNotSame('', trim($text));

        return $text;
    }

    /** @return array<int, array<int, string>> righe dati della tabella di triage */
    private function rows(): array
    {
        $rows = [];
        $header = false;
        foreach (preg_split('/\R/', $this->doc()) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] !== '|') {
                continue;
            }
            $cells = array_map('trim', explode('|', trim($line, '|')));
            if (! $header) {
                if (count($cells) >= 4 && $cells[0] === 'Finding') {
                    $header = true;
                    $this->assertSame(['Finding', 'Gravità', 'Decisione', 'Motivo'], array_slice($cells, 0, 4));
                }
                continue;
            }
            if (preg_match('/^:?-+:?$/', $cells[0])) {
                continue;
            }
            $rows[] = $cells;
        }
        $this->assertTrue($header, 'Tabella con colonne Finding, Gravità, Decisione, Motivo non trovata');

        return $rows;
    }

    public function test_has_required_sections(): void
    {
        $text = $this->doc();
        foreach (['Scenario', 'Attacco', 'Triage dei finding', 'Mitigazione', 'Verifica', 'Limiti noti', 'Evidenze'] as $s) {
            $this->assertMatchesRegularExpression('/^#{1,6}\s+' . preg_quote($s, '/') . '\s*$/mi', $text, "Sezione mancante: {$s}");
        }
    }

    public function test_table_has_all_zap_findings(): void
    {
        $rows = $this->rows();
        $this->assertCount(count(self::FINDINGS), $rows);
        $text = $this->doc();
        foreach (self::FINDINGS as $f) {
            $this->assertStringContainsString($f, $text, "Finding mancante: {$f}");
        }
    }

    public function test_every_row_has_valid_decision(): void
    {
        foreach ($this->rows() as $c) {
            $this->assertGreaterThanOrEqual(4, count($c));
            $this->assertContains(strtolower($c[2]), ['corretto', 'accettato', 'rimandato'], "Decisione non valida: {$c[0]}");
        }
    }

    public function test_high_findings_have_written_reason(): void
    {
        $high = 0;
        foreach ($this->rows() as $c) {
            if (stripos($c[1], 'High') !== false) {
                $high++;
                $this->assertGreaterThan(20, strlen($c[3]), "Motivo mancante per High: {$c[0]}");
            }
        }
        $this->assertGreaterThanOrEqual(1, $high);
    }

    public function test_cited_evidence_exists_on_disk(): void
    {
        $text = $this->doc();
        foreach (['prima-zap-avviato.png', 'prima-spider.png', 'prima-scansione-avvisi.png', 'zap-report.html'] as $f) {
            $this->assertStringContainsString('](../img/bonus4-zap/' . $f . ')', $text, "Non citato: {$f}");
        }
        preg_match_all('/\]\((\.\.\/img\/[^)\s]+)\)/', $text, $m);
        foreach ($m[1] as $rel) {
            $this->assertFileExists($this->root() . 'docs/bonus/' . $rel, "File inesistente: {$rel}");
        }
        foreach (glob($this->root() . 'docs/img/bonus4-zap/*') as $path) {
            $this->assertStringContainsString(basename($path), $text, 'File evidenza non citato: ' . basename($path));
        }
    }

    public function test_no_sensitive_values(): void
    {
        $text = $this->doc();
        $this->assertDoesNotMatchRegularExpression('/(laravel_session|cyberblog_session|XSRF-TOKEN)\s*=\s*[A-Za-z0-9%+\/]{8,}/', $text);
        $this->assertDoesNotMatchRegularExpression('/password\s*[=:]\s*\S+/i', $text);
        $this->assertDoesNotMatchRegularExpression('#cdn\.tiny\.cloud/1/(?!<chiave pubblica>)[a-z0-9]{20,}#i', $text);
    }
}
