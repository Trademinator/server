<?php

namespace App\Domain\Commercial;

use App\Models\User;
use App\Notifications\CommercialNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CreditWarnings
{
    private const CATALOGUE = [
        'CREDITS_ADVISORY' => ['info', 'Paid market coverage is running low', 'credit_advisory'],
        'CREDITS_WARNING' => ['warning', 'One day or less of full market coverage', 'credit_warning'],
        'CREDITS_CRITICAL' => ['critical', 'One hour or less of full market coverage', null],
        'CREDITS_PARTIAL_EXHAUSTION' => ['critical', 'Some markets have lost paid access', null],
        'CREDITS_EXHAUSTED' => ['critical', 'Paid market access has ended', null],
        'CREDITS_RESTORED' => ['info', 'Full paid market coverage restored', 'credit_restored'],
    ];

    public function __construct(private CreditCoverage $coverage) {}

    private function state(User $user): array
    {
        $id = $user->getKey();
        $query = DB::table('commercial_coverage_states')->useWritePdo()->where('user_id', $id);
        if (DB::transactionLevel() > 0) {
            $json = $query->value('state');
        } else {
            $revision = $query->value('revision');
            $json = $revision ? Emergency::cached("f3:history:$id:$revision", 300, fn () => $query->where('revision', $revision)->value('state')) : null;
        }

        return $json ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : ['sent' => [], 'loss' => null, 'event' => null];
    }

    public function snapshot(User $user, string $instance, ?array $snapshot = null): array
    {
        $forecast = $this->coverage->forecast($user, $snapshot);
        $event = $forecast['renewing'] ? $this->state($user)['event'] : null;
        if ($forecast['renewing'] && $event && $instance === $event['instance'] && ($event['code'] !== 'CREDITS_RESTORED' || now()->timestamp < $event['issued_at'] + 3600) && $this->current($event['code'], $forecast)) {
            unset($event['instance']);
            $event['message'] = $this->message($forecast);
            $forecast['notice'] = $event;
        }
        unset($forecast['leader']);

        return $forecast;
    }

    private function current(string $code, array $forecast): bool
    {
        $now = now()->timestamp;
        $seconds = ($forecast['first_at'] ?? PHP_INT_MAX) - $now;

        return match ($code) {
            'CREDITS_ADVISORY' => $seconds > 86400 && $seconds <= 259200,
            'CREDITS_WARNING' => $seconds > 3600 && $seconds <= 86400,
            'CREDITS_CRITICAL' => $seconds > 0 && $seconds <= 3600,
            'CREDITS_PARTIAL_EXHAUSTION' => $seconds <= 0 && $forecast['last_at'] > $now,
            'CREDITS_EXHAUSTED' => $seconds <= 0 && $forecast['last_at'] <= $now,
            'CREDITS_RESTORED' => $seconds > 0,
            default => false
        };
    }

    private function transition(array $old, array $forecast): array
    {
        $state = $old;
        $code = null;
        $remaining = ($forecast['first_at'] ?? PHP_INT_MAX) - now()->timestamp;
        $thresholds = [72 => 'CREDITS_ADVISORY', 24 => 'CREDITS_WARNING', 1 => 'CREDITS_CRITICAL'];
        foreach ($thresholds as $hours => $name) {
            if ($remaining > ($hours + 1) * 3600) {
                unset($state['sent'][$name]);
            }
            if ($remaining <= $hours * 3600) {
                if (! isset($old['sent'][$name])) {
                    $code = $name;
                }
                $state['sent'][$name] = true;
            }
        }
        if ($remaining <= 0) {
            $loss = $forecast['last_at'] > now()->timestamp ? 'CREDITS_PARTIAL_EXHAUSTION' : 'CREDITS_EXHAUSTED';
            // A small grant can move an exhausted account back to partial coverage.
            // Both losses belong to the same cycle until all renewing markets are paid.
            $code = isset($old['sent'][$loss]) ? null : $loss;
            $state['sent'][$loss] = true;
            $state['loss'] = $loss;
        } elseif ($old['loss']) {
            $state['loss'] = null;
            unset($state['sent']['CREDITS_PARTIAL_EXHAUSTION'],$state['sent']['CREDITS_EXHAUSTED']);
            $code = 'CREDITS_RESTORED';
        }
        if ($state['event'] && ! $this->current($state['event']['code'], $forecast)) {
            $state['event'] = null;
        }

        return [$state, $code];
    }

    /** The scheduler alone creates notices. Reads and additional Client instances cannot issue them. */
    public function check(User $user): void
    {
        $forecast = $this->coverage->forecast($user);
        if (! $forecast['renewing']) {
            return;
        }
        $old = $this->state($user);
        [$state,$code] = $this->transition($old, $forecast);
        if ($state === $old && ! $code) {
            return;
        }
        DB::transaction(function () use ($user) {
            $user = User::whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $forecast = $this->coverage->forecast($user);
            if (! $forecast['renewing']) {
                return;
            }
            $old = $this->state($user);
            [$state,$code] = $this->transition($old, $forecast);
            if ($state === $old && ! $code) {
                return;
            }
            if ($code) {
                [$level,$title,$preference] = self::CATALOGUE[$code];
                $id = (string) Str::uuid7();
                $message = $this->message($forecast);
                $state['event'] = ['id' => $id, 'issued_at' => now()->timestamp, 'instance' => $forecast['leader'], 'code' => $code, 'severity' => $level, 'title' => $title, 'message' => $message];
                $user->notifications()->create(['id' => $id, 'type' => CommercialNotice::class, 'data' => compact('title', 'message', 'code') + ['severity' => $level, 'mandatory_mail' => ! $preference]]);
                DB::afterCommit(function () use ($user, $preference, $title, $message, $id) {
                    if (! $preference || $this->subscribed($user, $preference)) {
                        CommercialNotice::sendSafely($user, $title, $message, mailOnly: true, deliveryKey: "mail:{$user->getKey()}:$id");
                    }
                });
            }
            DB::table('commercial_coverage_states')->updateOrInsert(['user_id' => $user->getKey()], ['revision' => (string) Str::uuid7(), 'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now('UTC')]);
        }, 5);
    }

    private function subscribed(User $user, string $key): bool
    {
        $id = $user->getKey();
        $revision = DB::table('commercial_notice_preferences')->where('user_id', $id)->value('coverage_revision') ?? 0;
        $prefs = Emergency::cached("f3:prefs:$id:$revision", 3600, fn () => (array) DB::table('commercial_notice_preferences')->where('user_id', $id)->first(['credit_advisory', 'credit_warning', 'credit_restored']));

        return (bool) ($prefs[$key] ?? true);
    }

    private function message(array $f): string
    {
        $time = static fn (?int $t) => $t === null ? 'beyond forecast range' : ($t <= now()->timestamp ? 'now' : gmdate('Y-m-d H:i', $t).' UTC');

        return sprintf('%d credits remain for %d renewing markets. Estimated first loss of paid access at %s (%d affected). Last paid access ends at %s. Future purchases are excluded. Exhaustion never triggers a purchase.', $f['balance'], $f['renewing'], $time($f['first_at']), $f['affected'], $time($f['last_at']));
    }
}
