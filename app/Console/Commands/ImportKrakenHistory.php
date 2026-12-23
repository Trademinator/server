<?php

namespace App\Console\Commands;

use App\Domain\MarketData\HistoryChanges;
use App\Domain\MarketData\OhlcvNormalizer;
use App\Models\MarketFeed;
use App\Models\Ticker;
use App\Repositories\TickerRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

class ImportKrakenHistory extends Command
{
    protected $signature = 'trademinator:kraken-history {--dry-run : List eligible feeds without downloading} {--retry : Recheck completed entries}';

    protected $description = 'Fill missing Kraken candles from full and quarterly OHLCVT archives';

    private const BASE = 'https://assets.kraken.com/marketing/institutions/';

    private const PERIODS = ['1m' => 1, '5m' => 5, '15m' => 15, '1h' => 60, '4h' => 240, '12h' => 720, '1d' => 1440];

    public static function selectionChanged(): bool
    {
        $last = config('platform.distributed') ? Cache::get('m8:kraken-selection') : @file_get_contents(storage_path('framework/kraken-selection'));

        return self::selection(self::feeds()->get()) !== $last;
    }

    private function recordSelection(string $selection): void
    {
        if (config('platform.distributed')) {
            Cache::forever('m8:kraken-selection', $selection);
        } else {
            file_put_contents(storage_path('framework/kraken-selection'), $selection, LOCK_EX);
        }
    }

    private static function selection($feeds): string
    {
        return $feeds->map(fn ($feed) => $feed->market_id.':'.$feed->selected_period)->sort()->implode('|');
    }

    private static function feeds()
    {
        return MarketFeed::query()->whereIn('selected_period', array_keys(self::PERIODS))
            ->whereHas('market.exchange', fn ($q) => $q->where('class', 'kraken'))
            ->whereHas('market.subscriptions', fn ($q) => $q->where('active', true)
                ->whereHas('user', fn ($user) => $user->whereNull('suspended_at')));
    }

    public function handle(): int
    {
        $feeds = $this->feeds()->with('market')->get();
        foreach ($feeds as $feed) {
            $this->line($feed->market->symbol.' '.$feed->selected_period);
        }
        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }
        File::ensureDirectoryExists(storage_path('framework'));
        if ($feeds->isEmpty()) {
            $this->recordSelection('');

            return self::SUCCESS;
        }
        $lock = Cache::lock('kraken-ohlcvt-import', 86400);
        if (! $lock->get()) {
            return self::SUCCESS;
        }
        try {
            $dir = storage_path('app/private/kraken-ohlcvt');
            File::ensureDirectoryExists($dir);
            $failed = false;
            foreach ($this->archives() as $name) {
                try {
                    $path = "$dir/Kraken_OHLCVT_$name.zip";
                    if (! is_file($path) && ! $this->download($path, $name)) {
                        continue;
                    }
                    $zip = new ZipArchive;
                    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                        throw new RuntimeException("Invalid archive $path");
                    }
                    try {
                        $entries = [];
                        for ($i = 0; $i < $zip->numFiles; $i++) {
                            $entries[strtoupper(basename($zip->getNameIndex($i)))][] = $i;
                        }
                        foreach ($feeds as $feed) {
                            try {
                                [$base,$quote] = explode('/', $feed->market->symbol);
                                $alias = ['BTC' => 'XBT', 'DOGE' => 'XDG'];
                                $minutes = self::PERIODS[$feed->selected_period];
                                $symbols = array_unique([$base.$quote, ($alias[$base] ?? $base).($alias[$quote] ?? $quote)]);
                                $matches = [];
                                foreach ($symbols as $symbol) {
                                    array_push($matches, ...($entries[strtoupper($symbol)."_$minutes.CSV"] ?? []));
                                }
                                if (! $matches) {
                                    $this->warn("$name missing ".$feed->market->symbol." $minutes");

                                    continue;
                                }
                                if (count($matches) !== 1) {
                                    throw new RuntimeException('Ambiguous archive entry for '.$feed->market->symbol);
                                }
                                $this->import($zip, $matches[0], $feed, $path, $minutes);
                            } catch (Throwable $e) {
                                $failed = true;
                                $this->error($e->getMessage());
                                report($e);
                            }
                        }
                    } finally {
                        $zip->close();
                    }
                } catch (Throwable $e) {
                    $failed = true;
                    $this->error($e->getMessage());
                    report($e);
                }
            }

            if (! $failed) {
                $this->recordSelection(self::selection($feeds));
            }

            return $failed ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    private function archives(): iterable
    {
        yield 'Full';
        for ($date = now('UTC')->setDate(2026, 1, 1)->startOfDay(); $date < now('UTC')->startOfQuarter(); $date->addQuarter()) {
            yield $date->year.'Q'.$date->quarter;
        }
    }

    private function download(string $path, string $name): bool
    {
        $tmp = $path.'.partial';
        if ($name === 'Full') {
            $manifest = Http::timeout(60)->get(self::BASE.'OHLCVT_Full_PARTS_SHA256SUMS.txt')->throw()->body();
            $parts = [];
            foreach (preg_split('/\R/', trim($manifest)) as $line) {
                if (! preg_match('/^([a-f0-9]{64})\s+(Kraken_OHLCVT_Full\.zip\.part(\d+))$/', trim($line), $m) || (int) $m[3] !== count($parts)) {
                    throw new RuntimeException('Invalid Kraken part list');
                }
                $parts[$m[2]] = $m[1];
            }
            if (is_file($tmp)) {
                File::delete($tmp);
            }
            foreach ($parts as $file => $sha) {
                // Reserve space for both the next part and its copy in the assembled ZIP.
                if (disk_free_space(dirname($path)) < 5 * 1024 ** 3) {
                    throw new RuntimeException('Insufficient space for Kraken archive assembly');
                }
                $part = dirname($path).'/'.$file;
                if (! is_file($part) || hash_file('sha256', $part) !== $sha) {
                    Http::timeout(3600)->sink($part)->get(self::BASE.$file)->throw();
                    if (hash_file('sha256', $part) !== $sha) {
                        throw new RuntimeException("Checksum mismatch $file");
                    }
                }
                $in = fopen($part, 'rb');
                $out = fopen($tmp, 'ab');
                try {
                    if (stream_copy_to_stream($in, $out) !== filesize($part)) {
                        throw new RuntimeException('Archive assembly failed');
                    }
                } finally {
                    fclose($in);
                    fclose($out);
                }
            }
        } else {
            if (disk_free_space(dirname($path)) < 2 * 1024 ** 3) {
                throw new RuntimeException('Insufficient space for Kraken quarterly archive');
            }
            $response = Http::timeout(3600)->sink($tmp)->get(self::BASE.basename($path));
            if ($response->status() === 404) {
                File::delete($tmp);
                $this->warn("$name pending publication");

                return false;
            }
            $response->throw();
        }
        $check = new ZipArchive;
        if ($check->open($tmp, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException("Invalid Kraken ZIP $name");
        }
        $check->close();
        rename($tmp, $path);
        foreach ($parts ?? [] as $file => $sha) {
            File::delete(dirname($path).'/'.$file);
        }

        return true;
    }

    private function import(ZipArchive $zip, int $index, MarketFeed $feed, string $path, int $minutes): void
    {
        $stat = $zip->statIndex($index);
        $marker = $path.'.'.hash('sha256', $feed->market_id.'|'.$stat['name'].'|'.$stat['crc']).'.done';
        if (is_file($marker) && ! $this->option('retry')) {
            return;
        }
        $stream = $zip->getStreamIndex($index);
        $crc = hash_init('crc32b');
        try {
            if (hash_update_stream($crc, $stream) !== $stat['size'] || hexdec(hash_final($crc)) !== $stat['crc']) {
                throw new RuntimeException('Invalid entry checksum '.$stat['name']);
            }
        } finally {
            fclose($stream);
        }
        $stream = $zip->getStreamIndex($index);
        $batch = [];
        $previous = 0;
        $count = 0;
        $step = $minutes * 60;
        try {
            while (($line = fgets($stream, 4096)) !== false) {
                $row = explode(',', trim($line));
                if (count($row) !== 7 || ! ctype_digit($row[0]) || ! ctype_digit($row[6]) || ! array_all(array_slice($row, 1, 5), fn ($v) => is_numeric($v))) {
                    throw new RuntimeException('Invalid OHLCVT row in '.$stat['name']);
                }
                $at = (int) $row[0];
                if ($at <= $previous || $at % $step || $at + $step > time() || min(array_map('floatval', array_slice($row, 1, 4))) <= 0 || (float) $row[5] < 0) {
                    throw new RuntimeException("Invalid Kraken candle $at");
                }
                $previous = $at;
                $row[0] = $at * 1000;
                $batch[] = array_slice($row, 0, 6);
                if (count($batch) >= 500) {
                    $count += $this->save($feed, $batch);
                    $batch = [];
                }
            }
            if (! feof($stream)) {
                throw new RuntimeException('Archive read failed');
            }
            if ($batch) {
                $count += $this->save($feed, $batch);
            }
            File::put($marker, (string) $count);
            $this->info($stat['name']." added $count");
        } finally {
            fclose($stream);
        }
    }

    private function save(MarketFeed $feed, array $batch): int
    {
        $symbol = $feed->market->symbol;
        $period = $feed->selected_period;
        $repository = app(TickerRepository::class);
        $candles = app(OhlcvNormalizer::class)->normalize($batch, true, 'milliseconds');
        $from = array_key_first($candles);
        $to = array_key_last($candles);
        // Include compressed storage in the overlap check. Never overwrite a concurrent live insert.
        $existing = $repository->timestamps('kraken', $symbol, $period, $from, $to);
        $rows = [];
        foreach (array_diff_key($candles, array_flip($existing)) as $at => $candle) {
            $rows[] = ['ticker_id' => (string) Str::uuid7(), 'exchange' => 'kraken', 'symbol' => $symbol, 'period' => $period,
                'microtimestamp' => $at, 'payload' => json_encode($candle, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()];
        }
        if (! $rows) {
            return 0;
        }
        $count = DB::transaction(function () use ($feed, $period, $rows, $from, $to) {
            if (! $this->feeds()->whereKey($feed->market_id)->where('selected_period', $period)->lockForUpdate()->first()) {
                throw new RuntimeException('Kraken feed changed during import');
            }
            $count = 0;
            foreach (array_chunk($rows, 100) as $chunk) {
                $count += Ticker::query()->insertOrIgnore($chunk);
            }
            if ($count) {
                app(HistoryChanges::class)->record($feed->market_id, $period, $from, $to, 'kraken_archive');
                DB::table('market_history_backfills')->where('market_id', $feed->market_id)->where('period', $period)
                    ->where(fn ($q) => $q->whereNull('oldest_candle_ms')->orWhere('oldest_candle_ms', '>', $from))->update(['oldest_candle_ms' => $from]);
            }

            return $count;
        }, 3);
        if ($count) {
            $repository->invalidateHistory('kraken', $symbol, $period);
        }

        return $count;
    }
}
