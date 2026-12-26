<?php

namespace Tests\Support;

use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use RuntimeException;

/** Standalone integration harness: never boots Laravel or reads application DB configuration. */
final class CreditLedgerDatabase
{
    public static function connect(string $socket): Manager
    {
        if (! preg_match('~\A/dev/shm/trademinator-credit-[a-f0-9]{24}/mysql\.sock\z~', $socket)) {
            throw new RuntimeException('Credit integration tests require a private RAM-backed database socket.');
        }
        $database = new Manager(new class extends \Illuminate\Container\Container {
            public function runningUnitTests(): bool
            {
                return true;
            }
        });
        $database->addConnection([
            'driver' => 'mysql', 'unix_socket' => $socket, 'host' => 'localhost', 'database' => 'credit_test',
            'username' => 'root', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true,
        ]);
        $container = $database->getContainer();
        \Illuminate\Container\Container::setInstance($container);
        $container->instance('request', \Illuminate\Http\Request::create('/'));
        $container->instance('db', $database->getDatabaseManager());
        $container->bind('db.schema', fn () => $database->getConnection()->getSchemaBuilder());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);

        return $database;
    }
}
