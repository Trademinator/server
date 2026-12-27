<?php

namespace App\Jobs;

use App\Domain\Intelligence\ComparisonDigest;
use App\Domain\News\Intake;
use App\Domain\News\NewsBudget;
use App\Domain\News\NewsHistory;
use App\Domain\News\NewsMeasures;
use App\Domain\News\NewsTournament;
use App\Domain\News\NewsWindows;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class MeasureNewsWindow implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public int $tries = 3;

    public int $backoff = 60;

    public int $timeout = 90;

    public function __construct(public int $windowId, public string $marketId, public string $period, public bool $acquire) {}

    public function uniqueId(): string
    {
        return "$this->windowId:$this->marketId:$this->period";
    }

    public function handle(NewsHistory $history, Intake $intake): void
    {
        if (config('news.mode') === 'off') {
            return;
        }
        $window = DB::table('news_windows')->find($this->windowId);
        if (! $window || ! $window->mask) {
            return;
        }
        $market = DB::table('markets as m')->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
            ->where('m.market_id', $this->marketId)->first(['m.market_id', 'm.exchange_id', 'm.symbol', 'e.class as venue']);
        $event = DB::table('news_events')->find($window->event_id);
        if (! $market || ! $event || $event->revision !== $window->revision || NewsWindows::evaluate($event, $window->step_ms, $window->phase_ms)[1] !== $window->mask) {
            return;
        }
        $active = DB::table('market_subscriptions')->where('active', true)->where('market_id', $this->marketId)->exists();
        if (! $active && ! config('news.inactive')) {
            return;
        }
        $key = ['market_id' => $this->marketId, 'period' => $this->period, 'event_id' => $window->event_id];
        $lock = Cache::lock("news:history:$this->marketId:$this->period", 120);
        if (! $lock->get()) {
            $this->gap($key, 'busy', false);

            return;
        }
        try {
            $download = $active && $this->acquire && config('news.downloads');
            try {
                [$bars,$partial] = $history->load($market, $this->period, $window, $download);
            } catch (Throwable $e) {
                if ($download && NewsBudget::exhausted()) {
                    $this->gap($key, 'busy', false);
                } else {
                    $this->gap($key, 'provider_or_storage', true);
                }

                return;
            }
            $data = NewsMeasures::calculate($window, $bars, now()->getTimestampMs());
            if ($partial || ! $data) {
                $this->gap($key, $partial ? ($download ? 'missing' : 'local_only') : 'zero_volatility', $download || ! $partial);
            } else {
                DB::table('news_gaps')->where($key)->delete();
            }
            if (! $data) {
                $old = DB::table('news_observations')->where($key)->first();
                if ($old && $old->mask) {
                    NewsWindows::revoke($old, 0);
                }

                return;
            }
            $source = $intake->snapshot($event->id, $window->published_ms);
            if (! $source) {
                return;
            }
            $data['initial_hash'] = ComparisonDigest::hash([$source, json_decode($data['features'], true), $window->published_ms]);
            $data['update_hash'] = $data['t1'] ? ComparisonDigest::hash([$intake->snapshot($event->id, $data['c1_ms']), json_decode($data['update_features'], true)]) : null;
            $data['version'] = hash('sha256', $data['version'].$data['initial_hash'].$data['update_hash']);
            DB::transaction(function () use ($window, $key, $data) {
                $current = DB::table('news_events')->where('id', $window->event_id)->lockForUpdate()->first();
                if (! $current || $current->revision !== $window->revision || NewsWindows::evaluate($current, $window->step_ms, $window->phase_ms)[1] !== $data['mask']) {
                    return;
                }
                $old = DB::table('news_observations')->where($key)->lockForUpdate()->first();
                if ($old && $old->version === $data['version'] && $old->mask === $data['mask']) {
                    return;
                }
                if ($old) {
                    foreach (['initial_hash', 'update_hash', 't1', 't2', 't3'] as $k) {
                        if ($old->$k !== null && $data[$k] !== $old->$k) {
                            app(NewsTournament::class)->invalidate($old->id);
                            break;
                        }
                    }
                }
                DB::table('news_observations')->updateOrInsert($key, $data + ['updated_at' => now()]);
            }, 3);
        } finally {
            $lock->release();
        }
    }

    private function gap(array $key, string $reason, bool $count): void
    {
        $attempts = (int) DB::table('news_gaps')->where($key)->value('attempts') + (int) $count;
        $delay = match ($reason) {
            'busy' => 60000,'local_only' => 3600000,default => 60000 * 2 ** min($attempts, 10)
        };
        DB::table('news_gaps')->upsert([$key + ['attempts' => $attempts, 'reason' => $reason, 'retry_ms' => $attempts >= 6 || $reason === 'zero_volatility' ? null : now()->getTimestampMs() + $delay]], array_keys($key));
    }

    public function failed(?Throwable $error): void
    {
        DB::table('news_windows')->where('id', $this->windowId)->where('mask', '>', 0)
            ->update(['due_ms' => now()->getTimestampMs() + 300000, 'cursor' => null]);
    }
}
