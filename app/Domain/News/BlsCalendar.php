<?php

namespace App\Domain\News;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class BlsCalendar
{
    public const URL = 'https://www.bls.gov/schedule/news_release/bls.ics';

    public function __construct(private ScheduledEvents $events) {}

    /** A calendar UID can change when a release moves. The report and reference period identify the release. */
    private function normalize(array $row): array
    {
        $title = trim(preg_replace('/\s+/u', ' ', $row['title']));
        $key = mb_strtolower(preg_replace('/[^\pL\pN]+/u', '', $title));
        $row['id'] = 'bls-'.hash('sha256', $key);
        $row['title'] = 'BLS · '.$title;
        $row['calendar'] = true;
        $row['date'] = (new DateTimeImmutable($row['date']))->setTimezone(new DateTimeZone('America/New_York'))->format('c');

        return $row;
    }

    public function collect(callable $fetch, callable $parse): array
    {
        $status = ['mode' => 'snapshot', 'live' => 0, 'added_from_snapshot' => 0];
        $error = Cache::get('scheduled:bls:backoff');
        if (! $error) {
            try {
                $body = $fetch(self::URL);
                if (! str_contains($body, 'BEGIN:VCALENDAR') || ! str_contains($body, 'END:VCALENDAR')) {
                    throw new RuntimeException('Invalid BLS calendar');
                }
                $rows = $parse($body, self::URL);
                if (! $rows) {
                    throw new RuntimeException('No upcoming BLS releases parsed');
                }
            } catch (RuntimeException|\DateException $e) {
                $error = $e->getMessage();
                Cache::put('scheduled:bls:backoff', $error, 21600);
            }
        }
        if ($error) {
            $status['error'] = $error;
        } else {
            foreach ($rows as $row) {
                $notice = $this->normalize($row);
                $existing = DB::table('scheduled_revisions')->where('event_id', hash('sha256', 'www.bls.gov|'.$notice['id']))->where('current', true)->first();
                if (! $existing || (int) $existing->start !== strtotime($notice['date']) || (json_decode($existing->notice, true)['cancelled'] ?? false) !== $notice['cancelled']) {
                    $this->events->record($notice);
                }
                $status['live']++;
            }
            $status['mode'] = 'live';
        }

        $data = json_decode(file_get_contents(resource_path('data/bls-releases.json')), true, flags: JSON_THROW_ON_ERROR);
        $status['verified'] = $data['verified'];
        $status['last_snapshot_date'] = substr(last($data['releases'])[0], 0, 10);
        $zone = new DateTimeZone('America/New_York');
        $pending = [];
        foreach ($data['releases'] as [$local,$title]) {
            $date = new DateTimeImmutable($local, $zone);
            if ($date->getTimestamp() <= now()->timestamp) {
                continue;
            }
            $row = $this->normalize(['title' => $title, 'category' => 'economic', 'date' => $date->format('c'), 'cancelled' => false, 'url' => 'https://www.bls.gov/schedule/'.$date->format('Y').'/']);
            $pending[hash('sha256', 'www.bls.gov|'.$row['id'])] = $row;
        }

        // A snapshot can seed missing releases, never revise a later official correction or cancellation.
        $existing = DB::table('scheduled_revisions')->whereIn('event_id', array_keys($pending))->where('current', true)->pluck('event_id');
        foreach ($existing as $key) {
            unset($pending[$key]);
        }
        foreach ($pending as $row) {
            $this->events->record($row);
            $status['added_from_snapshot']++;
        }
        $status['upcoming'] = DB::table('scheduled_revisions')->where('current', true)->where('start', '>', now()->timestamp)->where('notice->id', 'like', 'bls-%')->where('notice->cancelled', false)->count();
        if (! $status['upcoming']) {
            $status['mode'] = 'unavailable';
        }

        return $status;
    }
}
