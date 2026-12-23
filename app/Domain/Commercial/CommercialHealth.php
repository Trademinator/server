<?php

namespace App\Domain\Commercial;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class CommercialHealth
{
    public static function beat(string $name, ?string $value = null): void
    {
        DB::table('commercial_monitor')->upsert([['name' => $name, 'value' => $value, 'seen_at' => now('UTC')]], ['name'], ['seen_at', 'value']);
    }

    public function inspect(): array
    {
        $issues = [];
        $times = DB::table('commercial_monitor')->whereIn('name', ['worker', 'scheduler', 'renewals', 'finance', 'availability'])->pluck('seen_at', 'name');
        foreach (['worker' => ['G1', 5], 'scheduler' => ['G2', 3], 'renewals' => ['G3', 3], 'finance' => ['G4', 390], 'availability' => ['G5', 3]] as $name => [$code,$minutes]) {
            $time = $times[$name] ?? null;
            if (! $time || $time < now('UTC')->subMinutes($minutes)->toDateTimeString()) {
                $issues[] = CommercialAudit::finding($code, $name, "last $minutes minutes", $time, 'Check scheduler and commercial worker logs.', $time ? null : 'unverifiable');
            }
        }
        try {
            Emergency::store()->get('commercial:health');
        } catch (Throwable) {
            $issues[] = CommercialAudit::finding('G6', 'redis', 'reachable', 'unavailable', 'Check commercial Redis.');
        }
        try {
            $size = Queue::size('commercial');
            if ($size > 500) {
                $issues[] = CommercialAudit::finding('G7', 'commercial', 'up to 500 waiting', $size, 'Check worker throughput.');
            }
        } catch (Throwable) {
            $issues[] = CommercialAudit::finding('G1', 'commercial', 'reachable', 'unavailable', 'Check queue connection.');
        }
        if (Schema::hasTable('failed_jobs')) {
            $failed = DB::table('failed_jobs')->where('queue', 'commercial')->count();
            if ($failed) {
                $issues[] = CommercialAudit::finding('G8', 'commercial', 0, $failed, 'Review failed jobs before replay.');
            }
        } else {
            $issues[] = CommercialAudit::finding('G8', 'failed_jobs', 'failure storage', 'unknown', 'Verify failure backend.', 'unverifiable');
        }
        foreach (['commercial_credit_entries' => [['operation_hash'], ['user_id', 'sequence']], 'commercial_market_terms' => [['entry_id'], ['access_id', 'ends_at']], 'commercial_market_access' => [['identity_hash']], 'commercial_credit_lots' => [['source_hash']], 'commercial_credit_allocations' => [['entry_id', 'lot_id']]] as $table => $sets) {
            $indexes = collect(Schema::getIndexes($table))->where('unique', true)->pluck('columns')->all();
            foreach ($sets as $columns) {
                if (! in_array($columns, $indexes, true)) {
                    $issues[] = CommercialAudit::finding('G9', $table.'.'.implode('.', $columns), 'unique constraint', 'missing', 'Restore required index.');
                }
            }
        }

        return $issues;
    }
}
