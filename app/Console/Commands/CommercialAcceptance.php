<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;
use Throwable;

final class CommercialAcceptance extends Command
{
    protected $signature = 'trademinator:commercial-acceptance {--scenario= : Catalogue ID, S1 to S5 or stress (partial)} {--markets=31} {--days=2} {--client= : Path to the patched Client checkout} {--json}';

    protected $description = 'Run isolated M6 acceptance with disposable SQLite, Redis and a loopback Client';

    public function handle(Filesystem $files): int
    {
        $scenario = $this->option('scenario');
        $markets = $this->option('markets');
        $days = $this->option('days');
        $report = ['status' => 'failed', 'complete' => false, 'scenario' => null];
        $root = null;
        try {
            $step = 'Requires testing environment, sqlite :memory:, no DB_URL or cached configuration';
            $sqlite = config('database.connections.sqlite');
            if (! app()->environment('testing') || app()->configurationIsCached() || config('database.default') !== 'sqlite' || ($sqlite['database'] ?? null) !== ':memory:' || ! empty($sqlite['url']) || isset($sqlite['read']) || isset($sqlite['write'])) {
                throw new \RuntimeException;
            }
            $step = 'Remove payment credentials from the acceptance environment';
            foreach (array_keys(array_merge($_ENV, $_SERVER, getenv())) as $name) {
                if (preg_match('/(?:stripe|paypal).*(?:key|secret|token|client_id|password|live)/i', $name) && env($name)) {
                    throw new \RuntimeException;
                }
            }
            $step = 'Use a catalogue ID, S1–S5 or stress, 1–100 markets and 1–365 days';
            if (($scenario !== null && ! in_array($scenario, ['S1', 'S2', 'S3', 'S4', 'S5', 'stress'], true) && ! preg_match('/^[A-G][1-9][0-9]?$/D', $scenario)) || ! ctype_digit($markets) || ! ctype_digit($days) || $markets < 1 || $markets > 100 || $days < 1 || $days > 365) {
                throw new \RuntimeException;
            }
            $report['scenario'] = $scenario;
            $report['markets'] = (int) $markets;
            $report['days'] = (int) $days;
            $step = 'Install Server development dependencies, PHP Redis, cURL, PCNTL, DOM, SQLite and the patched Client with Composer dependencies';
            $client = realpath($this->option('client') ?: base_path('../client'));
            foreach (['redis', 'pdo_sqlite', 'pcntl', 'curl', 'dom', 'bcmath'] as $extension) {
                if (! extension_loaded($extension)) {
                    throw new \RuntimeException;
                }
            }
            if (! $client || ! is_file($client.'/tests/commercial-acceptance.php') || ! is_file($client.'/vendor/autoload.php') || ! is_file(base_path('vendor/bin/pest'))) {
                throw new \RuntimeException;
            }
            $step = 'Cannot create private workspace';
            $dir = sys_get_temp_dir().'/tm-f5-'.bin2hex(random_bytes(12));
            if (! mkdir($dir, 0700)) {
                throw new \RuntimeException;
            }
            $root = realpath($dir);
            if (! $root) {
                throw new \RuntimeException;
            }
            // Start with an allowlist. Symfony inherits every omitted variable unless explicitly removed.
            $env = array_fill_keys(array_keys(array_merge(getenv(), $_ENV, $_SERVER)), false);
            foreach (['PATH', 'PHPRC', 'LD_LIBRARY_PATH', 'PHP_INI_SCAN_DIR'] as $k) {
                $env[$k] = getenv($k);
            }
            $env = array_merge($env, ['HOME' => $root, 'TMPDIR' => $root, 'F5_ROOT' => $root, 'F5_CLIENT' => $client, 'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'F5_SECRET' => bin2hex(random_bytes(32))]);
            $step = 'Acceptance process failed or timed out';
            $process = new Process([PHP_BINARY, base_path('tests/Acceptance/suite.php'), $scenario ?? 'all', $markets, $days], base_path(), $env, null, 14400);
            $process->run();
            if (is_file($root.'/result.json')) {
                $result = json_decode(file_get_contents($root.'/result.json'), true, flags: JSON_THROW_ON_ERROR);
                $report = array_replace($report, $result);
            }
            if (! $process->isSuccessful() || ! in_array($report['status'], ['passed', 'partial'], true)) {
                throw new \RuntimeException;
            }
        } catch (Throwable) {
            $report['status'] = 'failed';
            $report['complete'] = false;
            $report['failure'] ??= $step;
        } finally {
            if ($root && ! $files->deleteDirectory($root)) {
                $report['status'] = 'failed';
                $report['complete'] = false;
                $report['failure'] = 'Workspace cleanup failed';
            }
        }
        $this->output->writeln(json_encode($report, JSON_THROW_ON_ERROR | ($this->option('json') ? 0 : JSON_PRETTY_PRINT)), OutputInterface::OUTPUT_RAW);

        return $report['status'] === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
