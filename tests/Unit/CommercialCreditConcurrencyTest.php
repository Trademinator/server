<?php

namespace Tests\Unit;

use App\Domain\Commercial\CreditLedger;
use App\Models\User;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Support\CreditLedgerDatabase;
use Tests\Support\MarketHoursDatabase;

/** Real process/row-lock test, deliberately independent of the application's SQLite test bootstrap. */
final class CommercialCreditConcurrencyTest extends TestCase
{
    public function test_concurrent_writers_cannot_duplicate_credits_overspend_or_reverse_twice(): void
    {
        $finder = new ExecutableFinder;
        $serverBinary = $finder->find('mariadbd');
        $installer = $finder->find('mariadb-install-db');
        if (! $serverBinary || ! $installer || ! extension_loaded('pdo_mysql') || ! is_writable('/dev/shm')) {
            $this->markTestSkipped('Requires MariaDB tools, pdo_mysql and writable /dev/shm for a private in-memory server.');
        }
        $root = '/dev/shm/trademinator-credit-'.bin2hex(random_bytes(12));
        mkdir($root, 0700);
        $socket = $root.'/mysql.sock';
        $previous = Facade::getFacadeApplication();
        $previousContainer = Container::getInstance();
        $previousResolver = Model::getConnectionResolver();
        $server = null;
        $database = null;
        try {
            $install = new Process([$installer, '--no-defaults', '--datadir='.$root.'/data', '--auth-root-authentication-method=normal', '--skip-test-db'], timeout: 30);
            $install->mustRun();
            $server = new Process([
                $serverBinary, '--no-defaults', '--datadir='.$root.'/data', '--socket='.$socket,
                '--pid-file='.$root.'/mysql.pid', '--log-error='.$root.'/mysql.log', '--tmpdir='.$root,
                '--skip-networking', '--skip-log-bin', '--skip-name-resolve', '--performance-schema=OFF',
                '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M', '--max-connections=24',
            ], timeout: 60);
            $server->start();
            $deadline = microtime(true) + 15;
            do {
                try {
                    $pdo = new PDO('mysql:unix_socket='.$socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                    break;
                } catch (\PDOException) {
                    if (! $server->isRunning() || microtime(true) > $deadline) {
                        $this->fail('Private MariaDB failed to start: '.($server->getErrorOutput()).(is_file($root.'/mysql.log') ? file_get_contents($root.'/mysql.log') : ''));
                    }
                    usleep(10000);
                }
            } while (true);
            $pdo->exec('CREATE DATABASE credit_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $pdo = null;
            $database = CreditLedgerDatabase::connect($socket);
            Schema::create('users', function (Blueprint $table): void {
                $table->uuid('user_id')->primary();
                $table->dateTime('suspended_at')->nullable();
            });
            $user = new User;
            $user->setRawAttributes(['user_id' => (string) Str::uuid7()]);
            DB::table('users')->insert(['user_id' => $user->getKey()]);
            $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_16_194528_create_commercial_credit_ledger.php';
            $migration->up();
            // Install the emergency schema against empty API key and dispute fixtures.
            Schema::table('users', fn (Blueprint $t) => $t->dateTime('commercial_closed_at')->nullable());
            Schema::create('client_api_keys', fn (Blueprint $t) => $t->uuid('id')->primary());
            Schema::create('commercial_dispute_holds', function (Blueprint $t): void {
                $t->uuid('user_id')->primary();
                $t->dateTime('resolved_at')->nullable();
            });
            (require dirname(__DIR__, 2).'/database/migrations/2026_12_23_114419_create_emergency_controls.php')->up();
            (require dirname(__DIR__, 2).'/database/migrations/2026_12_23_132542_create_commercial_diagnostics.php')->up();
            $this->assertSame(0, (new CreditLedger)->balance($user));
            $this->assertSame(1, DB::table('commercial_credit_wallets')->count());

            // Exercise lazy first use under contention as well as backfilled accounts.
            $fresh = new User;
            $fresh->setRawAttributes(['user_id' => (string) Str::uuid7()]);
            DB::table('users')->insert(['user_id' => $fresh->getKey()]);
            $issues = $this->race($socket, $fresh->getKey(), 'issue', array_fill(0, 10, 'same-issuance'), 'one-redemption');
            $this->assertCount(1, array_unique(array_column($issues, 'id')));
            $this->assertCount(10, array_column($issues, 'id'));
            $this->assertSame(5, (new CreditLedger)->balance($fresh));

            $sourceRetries = $this->race($socket, $fresh->getKey(), 'issue', array_map(fn (int $i): string => 'recovery:'.$i, range(1, 10)), 'one-redemption');
            $this->assertCount(10, array_column($sourceRetries, 'id'));
            $this->assertSame([$issues[0]['id']], array_values(array_unique(array_column($sourceRetries, 'id'))));
            $this->assertSame(5, (new CreditLedger)->balance($fresh));

            $debits = $this->race($socket, $fresh->getKey(), 'debit', array_map(fn (int $i): string => 'hour:'.$i, range(1, 10)));
            $this->assertCount(5, array_column($debits, 'id'));
            $this->assertSame(array_fill(0, 5, 'Insufficient credits.'), array_values(array_column($debits, 'error')));
            $this->assertSame(0, (new CreditLedger)->balance($fresh));
            $this->assertSame(6, DB::table('commercial_credit_entries')->count());
            $this->assertSame(0, (int) DB::table('commercial_credit_lot_balances')->sum('remaining'));

            $debitId = array_values(array_column($debits, 'id'))[0];
            $reversals = $this->race($socket, $fresh->getKey(), 'reverse', array_fill(0, 10, 'same-correction'), $debitId);
            $this->assertCount(1, array_unique(array_column($reversals, 'id')));
            $this->assertCount(10, array_column($reversals, 'id'));
            $this->assertSame(1, (new CreditLedger)->balance($fresh));

            $retries = $this->race($socket, $fresh->getKey(), 'debit', array_fill(0, 10, 'same-hour'));
            $this->assertCount(1, array_unique(array_column($retries, 'id')));
            $this->assertCount(10, array_column($retries, 'id'));
            $this->assertSame(0, (new CreditLedger)->balance($fresh));
            $this->assertSame(8, DB::table('commercial_credit_entries')->count());

            $snapshotUser = new User;
            $snapshotUser->setRawAttributes(['user_id' => (string) Str::uuid7()]);
            DB::table('users')->insert(['user_id' => $snapshotUser->getKey()]);
            $snapshots = $this->race($socket, $snapshotUser->getKey(), 'stale_issue', array_fill(0, 10, 'stale-issuance'), 'stale-redemption');
            $this->assertCount(10, array_column($snapshots, 'id'));
            $this->assertCount(1, array_unique(array_column($snapshots, 'id')));
            $this->assertSame(5, (new CreditLedger)->balance($snapshotUser));
            $this->assertSame(9, DB::table('commercial_credit_entries')->count());

            MarketHoursDatabase::configure($database);
            MarketHoursDatabase::schema();
            DB::table('users')->where('user_id', $fresh->getKey())->update(['email_verified_at' => now('UTC')]);
            $exchangeId = (string) Str::uuid7();
            $marketId = (string) Str::uuid7();
            $subscriptionId = (string) Str::uuid7();
            DB::table('exchanges')->insert(['exchange_id' => $exchangeId, 'class' => 'bitso']);
            DB::table('markets')->insert(['market_id' => $marketId, 'exchange_id' => $exchangeId, 'symbol' => 'XRP/USD']);
            DB::table('market_subscriptions')->insert(['market_subscription_id' => $subscriptionId, 'user_id' => $fresh->getKey(), 'market_id' => $marketId, 'active' => true]);
            DB::table('commercial_accounts')->insert(['user_id' => $fresh->getKey(), 'fallback_market_id' => $marketId]);
            (new CreditLedger)->issue($fresh, 'claim-funding', 3, ['origin' => 'promotion', 'reference' => 'claim-funding'], 'Campaign');
            $instances = array_map(fn (): string => (string) Str::uuid7(), range(1, 10));
            $claims = $this->race($socket, $fresh->getKey(), 'market_claim', $instances, $subscriptionId);
            $this->assertCount(1, array_column($claims, 'markets'));
            $this->assertCount(9, array_column($claims, 'error'));
            $this->assertSame(['MARKET_ALREADY_IN_USE'], array_values(array_unique(array_column($claims, 'error'))));
            $this->assertSame(2, (new CreditLedger)->balance($fresh));
            $this->assertSame(1, DB::table('commercial_market_terms')->count());
            $winningInstance = DB::table('commercial_market_access')->value('instance_id');
            $duplicates = $this->race($socket, $fresh->getKey(), 'market_claim', array_fill(0, 10, $winningInstance), $subscriptionId);
            $this->assertCount(10, array_column($duplicates, 'markets'));
            $this->assertSame(2, (new CreditLedger)->balance($fresh));
            $this->assertSame(1, DB::table('commercial_market_terms')->count());

            // A second market is charged exactly once under concurrent renewal sweeps.
            $renewalId = (string) Str::uuid7();
            DB::table('commercial_market_access')->insert([
                'id' => $renewalId, 'user_id' => $fresh->getKey(), 'identity_hash' => hash('sha256', json_encode([$fresh->getKey(), 'bitso', 'BTC/USD'])),
                'exchange_class' => 'bitso', 'symbol' => 'BTC/USD', 'instance_id' => $winningInstance,
                'state' => 'active', 'activated_at' => now('UTC'), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $secondMarket = (string) Str::uuid7();
            DB::table('markets')->insert(['market_id' => $secondMarket, 'exchange_id' => $exchangeId, 'symbol' => 'BTC/USD']);
            DB::table('market_subscriptions')->insert(['market_subscription_id' => (string) Str::uuid7(), 'user_id' => $fresh->getKey(), 'market_id' => $secondMarket, 'active' => true]);
            $renewals = $this->race($socket, $fresh->getKey(), 'market_renew', array_fill(0, 10, 'sweep'));
            $this->assertSame(1, array_sum(array_column($renewals, 'charged')));
            $this->assertSame(1, (new CreditLedger)->balance($fresh));
            $this->assertSame(2, DB::table('commercial_market_terms')->count());
            try {
                DB::table('commercial_market_terms')->update(['activation_bonus' => false]);
                $this->fail('MariaDB accepted a paid term rewrite.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('Paid market history is immutable', $exception->getMessage());
            }

            try {
                DB::table('commercial_credit_entries')->update(['reason' => 'Rewritten']);
                $this->fail('MariaDB accepted a credit history rewrite.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('Credit history is immutable', $exception->getMessage());
            }
            try {
                DB::table('commercial_credit_wallets')->update(['balance' => -1]);
                $this->fail('MariaDB accepted a negative credit wallet.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('Invalid credit wallet balance', $exception->getMessage());
            }
        } finally {
            $database?->getDatabaseManager()->disconnect();
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($previous);
            Container::setInstance($previousContainer);
            if ($previousResolver !== null) {
                Model::setConnectionResolver($previousResolver);
            } else {
                Model::unsetConnectionResolver();
            }
            $server?->stop(5);
            $this->removeDirectory($root);
        }
    }

    /** @param list<string> $keys
     * @return list<array<string, mixed>>
     */
    private function race(string $socket, string $userId, string $operation, array $keys, string $target = ''): array
    {
        $workers = [];
        try {
            foreach ($keys as $key) {
                $input = new InputStream;
                $worker = new Process([PHP_BINARY, dirname(__DIR__).'/Support/credit-ledger-worker.php', $socket, $userId, $operation, $key, $target], timeout: 20);
                $worker->setInput($input);
                $worker->start();
                $workers[] = [$worker, $input];
            }
            $deadline = microtime(true) + 10;
            foreach ($workers as [$worker]) {
                while (! str_contains($worker->getOutput(), "ready\n")) {
                    if (! $worker->isRunning() || microtime(true) > $deadline) {
                        $this->fail('Credit worker failed before barrier: '.$worker->getErrorOutput());
                    }
                    usleep(1000);
                }
            }
            DB::transaction(function () use ($workers, $userId, $operation, $keys, $target): void {
                DB::table('users')->where('user_id', $userId)->lockForUpdate()->firstOrFail();
                if ($operation === 'stale_issue') {
                    $user = new User;
                    $user->setRawAttributes(['user_id' => $userId]);
                    (new CreditLedger)->issue($user, $keys[0], 5, ['origin' => 'promotion', 'reference' => $target], 'Campaign');
                }
                foreach ($workers as [$worker, $input]) {
                    $input->write("go\n");
                    $input->close();
                }
                // Flush every worker's input while retaining the shared account lock.
                // Waiting for workers one at a time would accidentally serialize the test.
                $deadline = microtime(true) + 10;
                foreach ($workers as [$worker]) {
                    while (! str_contains($worker->getOutput(), "running\n")) {
                        if (! $worker->isRunning() || microtime(true) > $deadline) {
                            $this->fail('Credit worker failed at contention barrier: '.$worker->getErrorOutput());
                        }
                        usleep(1000);
                    }
                    $this->assertTrue($worker->isRunning(), 'A credit writer bypassed the locked account.');
                }
            });
            $results = [];
            foreach ($workers as [$worker]) {
                $worker->wait();
                $this->assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
                $lines = explode("\n", trim($worker->getOutput()));
                $results[] = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
            }

            return $results;
        } finally {
            foreach ($workers as [$worker, $input]) {
                $input->close();
                $worker->stop(1);
            }
        }
    }

    private function removeDirectory(string $path): void
    {
        foreach (new \FilesystemIterator($path) as $file) {
            if ($file->isDir() && ! $file->isLink()) {
                $this->removeDirectory($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($path);
    }
}
