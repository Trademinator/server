<?php

namespace App\Domain\News;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class ScheduledEvents
{
    public const TYPES = ['network_support_end' => '📅', 'chain_split' => '🔱', 'protocol_hard_fork' => '🔱', 'snapshot_airdrop' => '🎁', 'halving' => '📅', 'unlock' => '🔓', 'burn' => '🔥', 'migration' => '📅', 'staking' => '🎁', 'listing' => '📅', 'delisting' => '📅', 'regulation' => '⚖️', 'rates' => '🏦', 'economic' => '📅', 'maintenance' => '📅'];

    public const BEFORE = [129600, 86400, 64800, 43200, 30240, 20160, 10080, 4320, 2880, 1440, 720, 240, 60, 15, 5];

    public const AFTER = [5, 15, 60, 240, 720, 1440, 2880, 4320, 10080, 20160, 43200, 64800, 86400, 129600];

    public static function range(?string $date): array
    {
        if (! $date) {
            return [null, null, 'unknown'];
        }
        $zone = new DateTimeZone('UTC');
        if (preg_match('/^(\d{4})-Q([1-4])$/D', $date, $m)) {
            $date = sprintf('%s-%02d-01', $m[1], 3 * $m[2] - 2);
            $span = '3 months';
            $precision = 'quarter';
        } elseif (preg_match('/^\d{4}-\d\d$/D', $date)) {
            $date .= '-01';
            $span = '1 month';
            $precision = 'month';
        } elseif (preg_match('/^\d{4}-\d\d-\d\d$/D', $date)) {
            $span = '1 day';
            $precision = 'day';
        } elseif (preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?(Z|[+-]\d\d:\d\d)$/D', $date)) {
            $span = '0 seconds';
            $precision = 'instant';
        } else {
            throw new InvalidArgumentException('Ambiguous date');
        }
        $start = new DateTimeImmutable($date, $zone);
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw new InvalidArgumentException('Invalid date');
        }

        return [$start->getTimestamp(), $start->modify('+'.$span)->getTimestamp(), $precision];
    }

    public static function state(array $n, int $now): string
    {
        if ($n['cancelled'] ?? false) {
            return 'cancelled';
        }
        if ($n['executed'] ?? false) {
            return 'executed';
        }
        if ($n['precision'] === 'block' && ! ($n['postponed'] ?? false)) {
            return 'scheduled';
        }
        if (! $n['start']) {
            return ($n['postponed'] ?? false) ? 'postponed' : 'announced';
        }
        if ($n['precision'] === 'block') {
            return 'scheduled';
        }

        return $now >= $n['end'] ? 'executed' : 'scheduled';
    }

    public function record(array $input): int
    {
        $n = Validator::make($input, [
            'id' => 'required|string|max:2000', 'category' => ['required', Rule::in(array_keys(self::TYPES))], 'title' => 'required|string|max:512', 'url' => 'required|string|max:2000',
            'date' => 'nullable|string', 'assets' => 'array|max:40', 'assets.*' => 'alpha_dash:ascii|max:32', 'exchange' => 'nullable|alpha_dash:ascii|max:40', 'cancelled' => 'boolean', 'postponed' => 'boolean', 'executed' => 'boolean', 'chain' => 'nullable|in:BTC,ETH', 'block_hash' => 'nullable|regex:/^(?:0x)?[a-f0-9]{64}$/D', 'height' => 'nullable|integer|min:1|max:999999999', 'published' => 'nullable|integer', 'announced_date' => 'nullable|string', 'calendar' => 'boolean', 'estimate' => 'boolean', 'support' => 'nullable|boolean', 'group' => 'nullable|string|max:200',
        ])->validate();
        $n['url'] = IntakeHttp::url($n['url']);
        $host = parse_url($n['url'], PHP_URL_HOST);
        if (! str_starts_with($n['url'], 'https://') || ! in_array($host, config('scheduled.authorities'), true)) {
            throw new InvalidArgumentException('Official source required');
        }
        [$n['start'],$n['end'],$n['precision']] = self::range($n['date'] ?? null);
        $now = now()->timestamp;
        if (($n['published'] ?? 0) > $now || (($n['executed'] ?? false) && ($n['start'] ?? 0) > $now)) {
            throw new InvalidArgumentException('Future confirmation');
        }
        if (isset($n['height']) && ! array_key_exists('chain', $n) && count($n['assets'] ?? []) === 1 && in_array($n['assets'][0], ['BTC', 'ETH'], true)) {
            $n['chain'] = $n['assets'][0];
        }
        if (isset($n['height']) && ! ($n['executed'] ?? false)) {
            $n['precision'] = 'block';
        }
        $id = hash('sha256', $host.'|'.$n['id']);
        $n['family'] = hash('sha256', $n['group'] ?? (isset($n['height'], $n['assets'][0]) ? $n['category'].'|'.$n['assets'][0].'|'.$n['height'] : $id));
        if (isset($n['height']) && ! ($n['estimate'] ?? false)) {
            $n['announced_date'] = $n['date'] ?? null;
        }
        ksort($n);
        $json = json_encode($n, JSON_THROW_ON_ERROR);
        $digest = hash('sha256', $json);

        return DB::transaction(function () use ($id, $now, $n, $json, $digest): int {
            $query = DB::table('scheduled_revisions')->where('event_id', $id)->where('current', true);
            $old = (clone $query)->lockForUpdate()->first();
            if ($old) {
                $previous = json_decode($old->notice, true);
                if (isset($n['height']) && ($previous['estimate'] ?? false) && ! ($n['estimate'] ?? false) && ($previous['published'] ?? null) === ($n['published'] ?? null) && $previous['height'] === $n['height'] && $previous['title'] === $n['title'] && ($previous['postponed'] ?? false) === ($n['postponed'] ?? false) && ($previous['chain'] ?? null) === ($n['chain'] ?? null) && ($previous['announced_date'] ?? null) === ($n['date'] ?? null) && ($n['cancelled'] ?? false) === ($previous['cancelled'] ?? false)) {
                    return $old->id;
                }
                if ($old->digest === $digest || ($n['published'] ?? $now) < ($previous['published'] ?? 0)) {
                    return $old->id;
                }
                $query->update(['current' => false]);
                DB::table('scheduled_windows')->where('revision_id', $old->id)->where('phase', 'not like', 'notice%')->where('finish', '>', $now)->when($n['estimate'] ?? false, fn ($q) => $q->where('anchor', '>', $now))->update(['due' => null]);
                $prior = DB::table('scheduled_revisions')->where('event_id', $id)->select('id');
                if (isset($previous['height']) && ! ($n['estimate'] ?? false)) {
                    DB::table('scheduled_windows')->whereIn('revision_id', $prior)->where('phase', 'like', 'pre%')->whereNotNull('due')->update(['due' => null]);
                }
                if ($n['estimate'] ?? false) {
                    if ($n['executed'] ?? false) {
                        DB::table('scheduled_windows')->whereIn('revision_id', $prior)->where('phase', 'like', 'pre%')->where('anchor', '>=', $n['start'])->update(['due' => null]);
                    }
                    DB::table('scheduled_windows')->whereIn('revision_id', $prior)->where('phase', 'like', 'pre%')
                        ->whereNotNull('due')->where('anchor', '<=', min($now, $n['start']))->update(['finish' => $n['start'], 'due' => max($n['start'], $now)]);
                }
            }
            $key = DB::table('scheduled_revisions')->insertGetId(['event_id' => $id, 'category' => $n['category'], 'known' => $now, 'start' => $n['start'], 'end' => $n['end'], 'notice' => $json, 'digest' => $digest, 'current' => true]);
            $windows = [];
            $add = function (string $phase, int $anchor, int $finish) use (&$windows, $key): void {
                $windows[] = ['revision_id' => $key, 'phase' => $phase, 'anchor' => $anchor, 'finish' => $finish, 'due' => $anchor];
            };
            if (! ($n['estimate'] ?? false) && (! ($n['calendar'] ?? false) || $old)) {
                foreach (self::AFTER as $minutes) {
                    $add('notice'.$minutes, $now, $now + $minutes * 60);
                }
            }
            if ($n['start'] && ! ($n['cancelled'] ?? false)) {
                $width = $n['end'] - $n['start'];
                foreach (self::BEFORE as $minutes) {
                    $delta = $minutes * 60;
                    if ($delta >= $width && $now <= $n['start'] - $delta) {
                        $add('pre'.$minutes, $n['start'] - $delta, $n['start']);
                    }
                }
                if ($n['precision'] !== 'block') {
                    foreach (self::AFTER as $minutes) {
                        $delta = $minutes * 60;
                        if ($delta >= $width && ($n['end'] >= $now - 300 || (($n['executed'] ?? false) && $now < $n['end'] + $delta))) {
                            $add('post'.$minutes, $n['end'], $n['end'] + $delta);
                        }
                    }
                }
            }
            if ($windows) {
                DB::table('scheduled_windows')->insert($windows);
            }

            return $key;
        }, 3);
    }

    public function calendar(string $marketId): array
    {
        $now = now()->timestamp;
        $heads = DB::table('scheduled_revisions')->where('current', true)->where('known', '<=', $now)->where(fn ($q) => $q->whereNull('end')->orWhere('end', '>=', $now - 86400))->orderByRaw('case when scheduled_revisions.start >= ? then 0 else 1 end', [$now])->orderBy('start')->limit(500)->get();
        if ($heads->isEmpty()) {
            return [];
        }
        $history = DB::table('scheduled_revisions')->whereIn('event_id', $heads->pluck('event_id'))->where('known', '<=', $now)->orderByDesc('id')->get()->groupBy('event_id');
        $scores = DB::table('scheduled_samples as s')->join('scheduled_windows as w', 'w.id', '=', 's.window_id')->whereIn('w.revision_id', $heads->pluck('id'))->where('s.market_id', $marketId)->where('w.anchor', '<=', $now)->where('w.finish', '>', $now)->orderByDesc('w.anchor')->orderBy('w.finish')->get()->groupBy('revision_id');

        return $heads->map(function (object $r) use ($now, $history, $scores): array {
            $n = json_decode($r->notice, true);
            $active = $scores->get($r->id) ?? collect();
            $score = $active->first(fn (object $s): bool => ! str_starts_with($s->phase, 'notice')) ?? $active->first();

            return $n + ['known' => $r->known, 'state' => self::state($n, $now), 'icon' => self::TYPES[$r->category], 'seconds_remaining' => $r->start === null ? null : max(0, $r->start - $now), 'phase' => $score?->phase, 'forecast_until' => $score?->finish, 'shadow' => $score ? json_decode($score->forecast, true) : null, 'revisions' => $history[$r->event_id]->reject(fn (object $h): bool => $h->id !== $r->id && (json_decode($h->notice, true)['estimate'] ?? false))->values()->map(fn (object $h): array => ['known' => $h->known] + json_decode($h->notice, true))->all()];
        })->all();
    }
}
