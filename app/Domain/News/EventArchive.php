<?php

namespace App\Domain\News;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class EventArchive
{
    public function save(array $n, ?int $known = null, array $history = []): bool
    {
        $host = parse_url($n['url'], PHP_URL_HOST);
        if (! str_starts_with($n['url'], 'https://') || ! in_array($host, config('scheduled.authorities'), true) || ! isset(ScheduledEvents::TYPES[$n['category']])) {
            throw new InvalidArgumentException('Unverified archive');
        }
        [$start,$end,$precision] = ScheduledEvents::range($n['date'] ?? null);
        $now = now()->timestamp;
        $id = hash('sha256', $host.'|'.$n['id']);
        $family = $n['family'] ?? hash('sha256', $n['group'] ?? (isset($n['height'],$n['assets'][0]) ? $n['category'].'|'.$n['assets'][0].'|'.$n['height'] : $id));
        if (! $history && DB::table('scheduled_revisions')->where('event_id', $id)->exists()) {
            return false;
        }
        if (($n['cancelled'] ?? false) || ($n['postponed'] ?? false) || ! $end || $end > $now || (isset($n['height']) && empty($n['executed']))) {
            if ($history || ! empty($n['cancelled']) || ! empty($n['postponed'])) {
                DB::table('sei_events')->where('family', $family)->delete();
            }

            return false;
        }
        if (! $known || $known > $start) {
            $known = null;
        }
        $n = array_replace($n, compact('family', 'known', 'start', 'end', 'precision', 'history'));
        $json = json_encode($n, JSON_THROW_ON_ERROR);
        $digest = hash('sha256', $json);

        return DB::transaction(function () use ($family, $n, $json, $digest, $now, $end, $known) {
            $q = DB::table('sei_events')->where('family', $family);
            $old = (clone $q)->lockForUpdate()->first();
            if ($old && $old->digest === $digest) {
                return false;
            }
            if ($old) {
                DB::table('sei_work')->where('event_id', $old->id)->delete();
            }
            DB::table('sei_events')->updateOrInsert(['family' => $family], ['category' => $n['category'], 'at' => $end, 'known' => $known, 'digest' => $digest, 'collected' => $now, 'evidence' => $json]);
            // A changed neighbour can also change the overlap features.
            foreach (array_filter([$old?->at, $end]) as $time) {
                DB::table('sei_work')->whereIn('event_id', DB::table('sei_events')->select('id')->whereBetween('at', [$time - 86400, $time + 86400]))->where('due', '>', $now)->where('state', '!=', 'running')->update(['due' => $now]);
            }

            return true;
        });
    }

    public function windows(array $n): array
    {
        $out = [];
        $add = function (string $phase, int $anchor, int $finish, array $version) use (&$out) {
            if ($finish > $anchor && $finish <= now()->timestamp) {
                $out[$phase] = [$anchor, $finish, $version];
            }
        };
        $width = $n['end'] - $n['start'];
        foreach (ScheduledEvents::AFTER as $minutes) {
            $span = 60 * $minutes;
            if ($span >= $width) {
                $add('post'.$minutes, $n['end'], $n['end'] + $span, $n);
            }
        }
        $versions = $n['history'] ?: [$n];
        foreach ($versions as $i => $v) {
            $known = $v['known'] ?? null;
            if (! $known || $known > $n['start'] || ! empty($v['cancelled']) || ! empty($v['postponed'])) {
                continue;
            }
            $until = $versions[$i + 1]['known'] ?? PHP_INT_MAX;
            if (empty($v['estimate']) && empty($v['calendar']) && empty($v['date_only']) && empty($v['protocol_rule'])) {
                foreach (ScheduledEvents::AFTER as $minutes) {
                    if ($known + 60 * $minutes <= $until) {
                        $add('notice'.$minutes, $known, $known + 60 * $minutes, $v);
                    }
                }
            }
            foreach (ScheduledEvents::BEFORE as $minutes) {
                $span = 60 * $minutes;
                if (isset($v['height'])) {
                    // Checkpoint heights are chosen by the protocol cadence before reading the header.
                    $anchor = $v['checkpoints'][$minutes]['time'] ?? null;
                    if (! $anchor) {
                        continue;
                    }
                } else {
                    if (($v['start'] ?? null) !== $n['start'] || $span < $width) {
                        continue;
                    }
                    $anchor = $v['start'] - $span;
                }
                if ($anchor >= $known && $anchor < $until) {
                    $add('pre'.$minutes, $anchor, $n['start'], $v);
                }
            }
        }

        return $out;
    }

    public function completed(): void
    {
        DB::table('scheduled_revisions')->where('current', true)->where('known', '<=', now()->timestamp)->orderBy('id')->chunkById(100, function ($rows) {
            $groups = DB::table('scheduled_revisions')->whereIn('event_id', $rows->pluck('event_id'))->orderBy('id')->get()->groupBy('event_id');
            foreach ($rows as $r) {
                $history = $groups[$r->event_id]->map(fn ($x) => ['known' => (int) $x->known] + json_decode($x->notice, true))->all();
                $head = end($history);
                $this->save($head, $head['known'], $history);
            }
        });
    }
}
