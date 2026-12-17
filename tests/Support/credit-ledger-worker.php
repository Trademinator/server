<?php

use App\Domain\Commercial\ClientPresence;
use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\MarketHours;
use App\Domain\Commercial\MarketOwnershipConflict;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreditLedgerDatabase;
use Tests\Support\MarketHoursDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';

try {
    [$script, $socket, $userId, $operation, $key, $target] = $argv;
    $database = CreditLedgerDatabase::connect($socket);
    if (str_starts_with($operation, 'market_')) {
        MarketHoursDatabase::configure($database);
    }
    $user = new User;
    $user->setRawAttributes(['user_id' => $userId, 'email_verified_at' => '2026-12-16 10:00:00']);
    $ledger = new CreditLedger;
    $barrier = static function (): void {
        fwrite(STDOUT, "ready\n");
        if (trim((string) fgets(STDIN)) !== 'go') {
            throw new RuntimeException('Missing concurrency barrier release.');
        }
        fwrite(STDOUT, "running\n");
    };
    $execute = fn (): object => match ($operation) {
        'issue', 'stale_issue' => $ledger->issue($user, $key, 5, ['origin' => 'promotion', 'reference' => $target], 'Campaign'),
        'debit' => $ledger->debit($user, $key, 1, 'Market hour'),
        'reverse' => $ledger->reverse($user, $target, $key, 'Correction'),
        'market_claim' => (object) (new MarketHours($ledger, new ClientPresence))->claim($user, $target, $key),
        'market_renew' => (object) ['charged' => (new MarketHours($ledger, new ClientPresence))->renew($user)],
        default => throw new RuntimeException('Unknown test operation.'),
    };
    try {
        if ($operation === 'stale_issue') {
            $waiting = true;
            $entry = DB::transaction(function () use (&$waiting, $barrier, $execute): object {
                DB::table('commercial_credit_entries')->count();
                if ($waiting) {
                    $barrier();
                    $waiting = false;
                }

                return $execute();
            }, 5);
        } else {
            $barrier();
            $entry = $execute();
        }
        fwrite(STDOUT, json_encode(str_starts_with($operation, 'market_') ? (array) $entry : ['id' => $entry->id, 'delta' => $entry->delta], JSON_THROW_ON_ERROR)."\n");
    } catch (MarketOwnershipConflict $exception) {
        fwrite(STDOUT, json_encode(['error' => 'MARKET_ALREADY_IN_USE'], JSON_THROW_ON_ERROR)."\n");
    } catch (InvalidArgumentException $exception) {
        fwrite(STDOUT, json_encode(['error' => $exception->getMessage()], JSON_THROW_ON_ERROR)."\n");
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(1);
}
