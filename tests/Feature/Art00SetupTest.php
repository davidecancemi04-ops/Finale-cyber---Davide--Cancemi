<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * ART00 - Setup e gate di progetto (config/struttura repo, senza stampare segreti).
 */
class Art00SetupTest extends TestCase
{
    private function root(string $p = ''): string
    {
        return dirname(__DIR__, 2) . ($p === '' ? '' : DIRECTORY_SEPARATOR . $p);
    }

    private function lines(string $file): array
    {
        $this->assertFileExists($file);
        return preg_split('/\R/', (string) file_get_contents($file));
    }

    // acc: .env in .gitignore (SEC05)
    public function test_env_is_gitignored(): void
    {
        $l = array_map('trim', $this->lines($this->root('.gitignore')));
        $this->assertTrue(in_array('.env', $l, true) || in_array('/.env', $l, true));
    }

    // SEC05: .env.example senza chiavi reali
    public function test_env_example_has_no_real_secrets(): void
    {
        $bad = [];
        foreach ($this->lines($this->root('.env.example')) as $line) {
            if (! preg_match('/^([A-Z0-9_]*(KEY|SECRET|PASSWORD|TOKEN)[A-Z0-9_]*)=(.*)$/', trim($line), $m)) {
                continue;
            }
            $v = trim($m[3], " \"'");
            $ok = $v === '' || in_array(strtolower($v), ['null', 'changeme', 'your-key-here', 'your_api_key'], true)
                || preg_match('/^(your|change|example|placeholder|xxx)/i', $v);
            if (! $ok) {
                $bad[] = $m[1]; // solo il nome, mai il valore
            }
        }
        $this->assertSame([], $bad, 'Valori non placeholder per: ' . implode(',', $bad));
    }

    // SEC05 robustezza: chiave NewsAPI presente ma vuota/placeholder
    public function test_env_example_declares_newsapi_key_without_value(): void
    {
        $found = false;
        foreach ($this->lines($this->root('.env.example')) as $line) {
            if (preg_match('/^NEWSAPI_API_KEY=(.*)$/', trim($line), $m)) {
                $found = true;
                $this->assertDoesNotMatchRegularExpression('/^[0-9a-f]{32}$/i', trim($m[1], " \"'"));
            }
        }
        $this->assertTrue($found, 'NEWSAPI_API_KEY mancante in .env.example');
    }

    // acc: APP_URL
    public function test_env_example_app_url(): void
    {
        $this->assertContains('APP_URL=http://cyber.blog:8000', array_map('trim', $this->lines($this->root('.env.example'))));
    }

    // acc: cartelle docs
    public function test_docs_folders_exist(): void
    {
        foreach (['docs/challenges', 'docs/bonus', 'docs/img'] as $d) {
            $this->assertDirectoryExists($this->root($d));
        }
    }

    // acc: esito iniziale annotato in docs/README-setup.md
    public function test_readme_setup_records_initial_results(): void
    {
        $f = $this->root('docs/README-setup.md');
        $this->assertFileExists($f);
        $c = strtolower((string) file_get_contents($f));
        foreach (['php artisan test', 'pint', 'composer audit'] as $needle) {
            $this->assertStringContainsString($needle, $c);
        }
    }

    // SEC05 robustezza: README-setup non contiene segreti/valori .env
    public function test_readme_setup_has_no_secrets(): void
    {
        $f = $this->root('docs/README-setup.md');
        $this->assertFileExists($f);
        $this->assertDoesNotMatchRegularExpression('/\b[0-9a-f]{32}\b/i', (string) file_get_contents($f));
        $this->assertDoesNotMatchRegularExpression('/base64:[A-Za-z0-9+\/=]{20,}/', (string) file_get_contents($f));
    }

    /** Legge .env come mappa chiave => valore (mai stampare i valori). */
    private function envMap(): array
    {
        $f = $this->root('.env');
        if (! is_file($f)) {
            $this->fail('File .env mancante: copia .env.example in .env, compila DB_* e NEWSAPI_API_KEY, poi rilancia i test. STOP.');
        }
        $map = [];
        foreach ($this->lines($f) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || ! str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $map[trim($k)] = trim($v, " \t\"'");
        }
        return $map;
    }

    // acc: git remote -v mostra la repo personale
    public function test_git_remote_is_personal_repo(): void
    {
        $out = trim((string) shell_exec('git -C ' . escapeshellarg($this->root()) . ' remote get-url origin 2>&1'));
        $this->assertStringContainsString(
            'davidecancemi04-ops/Finale-cyber---Davide--Cancemi',
            $out,
            'Il remote "origin" manca o non punta a davidecancemi04-ops/Finale-cyber---Davide--Cancemi: crea la repo su GitHub e collegala con "git remote add origin <url>". STOP.'
        );
    }

    // prerequisito utente: voci hosts
    public function test_hosts_file_maps_required_domains(): void
    {
        $hosts = PHP_OS_FAMILY === 'Windows' ? 'C:\\Windows\\System32\\drivers\\etc\\hosts' : '/etc/hosts';
        $content = is_readable($hosts) ? (string) file_get_contents($hosts) : '';
        $active = [];
        foreach (preg_split('/\R/', $content) as $line) {
            $line = trim(preg_replace('/#.*/', '', $line));
            if ($line !== '') {
                $active[] = strtolower($line);
            }
        }
        $missing = [];
        foreach (['cyber.blog', 'internal.admin', 'internal.finance'] as $d) {
            $found = false;
            foreach ($active as $l) {
                if (in_array($d, preg_split('/\s+/', $l), true)) {
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                $missing[] = $d;
            }
        }
        $this->assertSame([], $missing, 'Voci mancanti nel file hosts (' . $hosts . '): ' . implode(', ', $missing)
            . '. Aggiungile come amministratore mappandole a 127.0.0.1. STOP.');
    }

    // prerequisito utente: database MySQL raggiungibile
    public function test_database_connection_responds(): void
    {
        $e = $this->envMap();
        $msg = 'Database MySQL non raggiungibile: avvia MySQL, crea il database e compila DB_* in .env. STOP.';
        try {
            $pdo = new \PDO(
                sprintf('mysql:host=%s;port=%s;dbname=%s', $e['DB_HOST'] ?? '127.0.0.1', $e['DB_PORT'] ?? '3306', $e['DB_DATABASE'] ?? ''),
                $e['DB_USERNAME'] ?? '',
                $e['DB_PASSWORD'] ?? '',
                [\PDO::ATTR_TIMEOUT => 3, \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
            $ok = $pdo->query('SELECT 1') !== false;
        } catch (\Throwable $t) {
            $ok = false;
        }
        $this->assertTrue($ok, $msg);
    }

    // prerequisito utente: chiave NewsAPI valorizzata in .env (valore mai stampato)
    public function test_newsapi_key_is_set_in_env(): void
    {
        $e = $this->envMap();
        $this->assertTrue(
            ($e['NEWSAPI_API_KEY'] ?? '') !== '',
            'NEWSAPI_API_KEY è vuota o assente in .env: registrati su NewsAPI e inserisci la chiave solo in .env. STOP.'
        );
    }

    // SEC09 (parte verificabile): composer.lock esiste per l'audit
    public function test_composer_lock_exists_for_audit(): void
    {
        $this->assertFileExists($this->root('composer.lock'));
    }
}
