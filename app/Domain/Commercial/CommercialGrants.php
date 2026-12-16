<?php

namespace App\Domain\Commercial;

use App\Models\User;
use App\Notifications\CommercialNotice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class CommercialGrants
{
    public function hasScheduled(User $user): bool
    {
        return $this->open($user)->where('type', 'scheduled')->exists();
    }

    private function open(User $user): Builder
    {
        return DB::table('commercial_grants')->where('user_id', $user->getKey())
            ->whereNull('finished_at')->whereNull('revoked_at')
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /** @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    public function apply(User $user, object $account, array $base): array
    {
        $grant = $this->open($user)->where('starts_at', '<=', now())->first();
        $base['grant_id'] = $grant?->id;
        $base['grant_start'] = $grant?->starts_at;
        $base['grant_end'] = $grant?->ends_at;
        $base['grant_type'] = $grant?->type;
        if (! $grant || $base['unrestricted']) {
            return $base;
        }

        $version = $grant->plan_version_id ? app(CommercialAccounts::class)->version($grant->plan_version_id) : null;
        $base['slug'] = $version?->slug ?? 'custom';
        $base['slots'] = $grant->unlimited_slots ? null
            : max($base['slots'], (int) ($grant->market_slots ?? $version?->market_slots));
        $base['onboarding'] = $grant->unlimited_onboardings ? null
            : max($base['onboarding'], (int) ($grant->monthly_onboardings ?? $version?->monthly_onboardings));
        $base['paper'] = $base['paper'] || $version?->paper_trading;
        $base['live'] = $grant->live_trading === null
            ? ($base['live'] || $version?->live_trading) : (bool) $grant->live_trading;

        return $base;
    }

    /** @param array<string,mixed> $data Validated values. Dates are UTC. */
    public function issue(User $actor, User $user, array $data): string
    {
        abort_unless($actor->can('manage-server'), 403);
        $accounts = app(CommercialAccounts::class);

        return $accounts->locked($user, function (object $account) use ($accounts, $actor, $user, $data): string {
            $now = CarbonImmutable::now('UTC')->startOfSecond();
            $takeover = $data['type'] === 'scheduled';
            $paidUntil = $account->type === 'paid' && $account->ends_at ? CarbonImmutable::parse($account->ends_at, 'UTC') : null;
            if ($takeover && (! $paidUntil || $paidUntil <= $now)) {
                throw new InvalidArgumentException('Only an active paid account can schedule access after its paid term. Choose a privilege extension instead.');
            }
            $start = $data['starts_at'] ?? ($takeover ? $paidUntil : $now);
            $end = $data['ends_at'] ?? null;
            if ($start < $now->startOfMinute() || ($takeover && $start < $paidUntil) || ($end && ($end <= $start || $end <= $now))) {
                throw new InvalidArgumentException('Check the start and end times. Scheduled access must start at or after the paid term ends.');
            }
            $conflict = $this->open($user)
                ->when($end, fn (Builder $query) => $query->where('starts_at', '<', $end))
                ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $start))->exists();
            if ($conflict) {
                throw new InvalidArgumentException('This period overlaps another grant. Revoke that grant or choose another period.');
            }

            $versionId = $data['plan_version_id'] ?? null;
            if ($versionId && ! DB::table('commercial_plans as p')
                ->join('commercial_plan_versions as v', 'p.id', '=', 'v.plan_id')
                ->where('v.id', $versionId)->whereColumn('p.current_version', 'v.version')
                ->where('p.status', 'active')->exists()) {
                throw new InvalidArgumentException('Choose a current active plan version.');
            }

            $slots = (bool) ($data['unlimited_slots'] ?? false);
            $onboardings = (bool) ($data['unlimited_onboardings'] ?? false);
            if (! $versionId && ! $slots && ! $onboardings && ! isset($data['market_slots']) && ! isset($data['monthly_onboardings']) && ! isset($data['live_trading'])) {
                throw new InvalidArgumentException('Choose a plan or specify at least one individual override.');
            }
            $grantId = (string) Str::uuid7();
            $values = [
                'id' => $grantId, 'user_id' => $user->getKey(), 'granted_by' => $actor->getKey(),
                'type' => $data['type'], 'plan_version_id' => $versionId, 'reason' => $data['reason'],
                'starts_at' => $start->toDateTimeString(), 'ends_at' => $end?->toDateTimeString(),
                'market_slots' => $slots ? null : ($data['market_slots'] ?? null),
                'monthly_onboardings' => $onboardings ? null : ($data['monthly_onboardings'] ?? null),
                'unlimited_slots' => $slots, 'unlimited_onboardings' => $onboardings,
                'live_trading' => $data['live_trading'] ?? null,
            ];
            DB::table('commercial_grants')->insert([...$values, 'created_at' => $now]);
            $accounts->event($user, 'grant.created', $values, $actor->getKey());
            if ($start <= $now) {
                $this->sync($user, $account);
            }

            return $grantId;
        });
    }

    public function revoke(User $actor, User $user, string $id, string $reason): void
    {
        abort_unless($actor->can('manage-server'), 403);
        $accounts = app(CommercialAccounts::class);
        $accounts->locked($user, function (object $account) use ($user, $id, $actor, $reason, $accounts): void {
            $grant = $this->open($user)->where('id', $id)->first();
            abort_if(! $grant, 404);
            DB::table('commercial_grants')->where('id', $id)->update([
                'revoked_at' => now(), 'finished_at' => now(), 'revoked_by' => $actor->getKey(), 'revocation_reason' => $reason,
            ]);
            $accounts->event($user, 'grant.revoked', ['grant_id' => $id, 'reason' => $reason], $actor->getKey());
            if ($grant->starts_at <= now()->toDateTimeString()) {
                $this->restoreCapacity($user, $account, $grant);
            }
        });
    }

    public function reconcile(User $user): void
    {
        app(CommercialAccounts::class)->locked($user, function (object $account) use ($user): void {
            $this->sync($user, $account);
        });
    }

    private function sync(User $user, object $account): void
    {
        $accounts = app(CommercialAccounts::class);
        $due = DB::table('commercial_grants')->where('user_id', $user->getKey())
            ->whereNull('finished_at')->whereNull('revoked_at')->where('starts_at', '<=', now())
            ->orderBy('starts_at')->orderBy('id')->get();

        foreach ($due as $grant) {
            $row = DB::table('commercial_grants')->where('id', $grant->id);
            $end = $grant->ends_at ? CarbonImmutable::parse($grant->ends_at, 'UTC') : null;
            if ($end && $end <= now()) {
                $row->update(['finished_at' => now()]);
                $this->restoreCapacity($user, $account, $grant);
                $accounts->event($user, 'grant.expired', ['grant_id' => $grant->id]);

                continue;
            }
            if (! $grant->activated_at) {
                $original = app(MarketSlots::class)->active($user);
                $row->update(['activated_at' => now(), 'original_markets' => json_encode($original, JSON_THROW_ON_ERROR)]);
                $accounts->event($user, 'grant.activated', ['grant_id' => $grant->id]);
            }
            if (! $end || $end > now()->addDays(7)) {
                continue;
            }
            $lastDay = $end <= now()->addDay();
            $field = $lastDay ? 'day_notice_at' : 'week_notice_at';
            if (! $grant->$field) {
                $row->update([$field => now()]);
                $user->notify(new CommercialNotice('Complimentary access ending',
                    "Your complimentary access ends on {$grant->ends_at} UTC. Review which markets to keep before your regular limits return."));
            }
        }
    }

    private function restoreCapacity(User $user, object $account, object $grant): void
    {
        $access = app(CommercialAccounts::class)->access($user, $account);
        $slots = app(MarketSlots::class);
        $chosen = json_decode($account->retention ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $original = json_decode($grant->original_markets ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        if (! $access['unrestricted'] && $access['slots'] !== null) {
            $active = $slots->active($user);
            $keep = array_values(array_unique([...array_intersect($chosen, $active), ...array_intersect($original, $active), ...$active]));
            if ($access['slug'] === 'free') {
                $keep = array_filter([$slots->fallback($user, $chosen[0] ?? $account->fallback_market_id)]);
            }
            $slots->retain($user, array_slice($keep, 0, $access['slots']));
        }
        DB::table('commercial_accounts')->where('user_id', $user->getKey())->update(['retention' => null, 'updated_at' => now()]);
        $account->retention = null;
    }
}
