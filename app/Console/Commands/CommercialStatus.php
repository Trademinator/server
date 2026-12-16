<?php

namespace App\Console\Commands;

use App\Domain\Commercial\CommercialEntitlements;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use PDOException;

final class CommercialStatus extends Command
{
    protected $signature = 'trademinator:commercial-status {--user= : Account email or UUID} {--json : Print the result as JSON}';

    protected $description = 'Inspect effective commercial access for one user without changing the account';

    public function handle(CommercialEntitlements $entitlements): int
    {
        $lookup = trim((string) $this->option('user'));
        if ($lookup === '') {
            return $this->failure('Supply an email or UUID with --user.');
        }

        try {
            $user = User::query()->where(Str::isUuid($lookup) ? 'user_id' : 'email', $lookup)->first();
            if (! $user) {
                return $this->failure('User not found.');
            }

            $status = [
                'user_id' => $user->getKey(),
                'account_initialized' => DB::table('commercial_accounts')->where('user_id', $user->getKey())->exists(),
                ...$entitlements->snapshot($user),
            ];
        } catch (PDOException|RecordNotFoundException|InvalidArgumentException|JsonException) {
            return $this->failure('Commercial access unavailable. Run trademinator:commercial-doctor.');
        }

        if ($this->option('json')) {
            $this->line(json_encode($status, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            $rows = [];
            foreach (Arr::dot($status) as $field => $value) {
                $rows[] = [$field, match (true) {
                    is_bool($value) => $value ? 'yes' : 'no',
                    $value !== null => $value,
                    Str::endsWith($field, ['.maximum', '.available', '.remaining']) => 'unlimited',
                    default => 'none',
                }];
            }
            $this->table(['Field', 'Value'], $rows);
        }

        return self::SUCCESS;
    }

    private function failure(string $message): int
    {
        if ($this->option('json')) {
            $this->line(json_encode(['error' => $message], JSON_THROW_ON_ERROR));
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
