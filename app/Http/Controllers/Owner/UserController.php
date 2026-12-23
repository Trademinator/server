<?php

namespace App\Http\Controllers\Owner;

use App\Domain\Commercial\AccountClosure;
use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\Emergency;
use App\Domain\Commercial\MarketDemand;
use App\Domain\Commercial\MarketSlots;
use App\Domain\Operations\ActionLog;
use App\Http\Controllers\Controller;
use App\Models\ClientApiKey;
use App\Models\MarketFeed;
use App\Models\User;
use App\Notifications\CommercialNotice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(['active', 'suspended', 'unverified'])]]);
        $users = User::query()->select(['user_id', 'name', 'email', 'email_verified_at', 'suspended_at', 'created_at', 'last_login_at', 'last_seen_at'])
            ->withCount(['subscriptions', 'subscriptions as active_subscriptions_count' => fn ($query) => $query->where('active', true)])
            ->when($filters['q'] ?? null, fn ($query, $term) => $query->where(fn ($q) => $q
                ->where('name', 'like', '%'.$term.'%')->orWhere('email', 'like', '%'.$term.'%')->orWhere('user_id', $term)))
            ->when(($filters['status'] ?? '') === 'active', fn ($q) => $q->whereNull('suspended_at'))
            ->when(($filters['status'] ?? '') === 'suspended', fn ($q) => $q->whereNotNull('suspended_at'))
            ->when(($filters['status'] ?? '') === 'unverified', fn ($q) => $q->whereNull('email_verified_at'))
            ->orderByDesc('created_at')->orderBy('user_id')->paginate(25)->withQueryString();

        return view('owner.users', compact('users'));
    }

    public function show(User $user): View
    {
        $subscriptions = $user->subscriptions()->with('market.exchange', 'market.feed')
            ->orderByDesc('created_at')->orderBy('market_subscription_id')->paginate(25);

        return view('owner.user', compact('user', 'subscriptions'));
    }

    public function update(Request $request, User $user, ActionLog $log): RedirectResponse
    {
        $data = $request->validate(['operation' => ['required', Rule::in(['profile', 'suspend', 'restore', 'close', 'revoke-api'])],
            'reason' => ['required_if:operation,suspend,restore,close', 'string', 'max:500'],
            'suppress' => ['sometimes', 'boolean'],
            'name' => ['required_if:operation,profile', 'string', 'max:255'],
            'email' => ['required_if:operation,profile', 'email', 'max:255', Rule::unique('users')->ignore($user->user_id, 'user_id')]]);
        abort_if($user->isOwner() && in_array($data['operation'], ['suspend', 'close', 'profile'], true), 422,
            'The configured owner cannot be suspended or edited here. Use your own profile settings.');
        $count = DB::transaction(function () use ($user, $data): int {
            $target = User::query()->lockForUpdate()->findOrFail($user->user_id);
            abort_if($target->commercial_closed_at, 422);
            $notify = ! ($data['suppress'] ?? false);
            $actor = auth()->id();
            if ($data['operation'] === 'close') {
                app(AccountClosure::class)->close($target, $actor, $data['reason'], false, $notify);

                return 1;
            }
            $count = 0;
            switch ($data['operation']) {
                case 'profile':
                    if ($target->email !== $data['email']) {
                        $target->email_verified_at = null;
                    }
                    $target->name = $data['name'];
                    $target->email = $data['email'];
                    break;
                case 'suspend':
                    Emergency::suspend($target->getKey(), 'OWNER_SUSPENSION', 'admin');
                    DB::table('commercial_dispute_holds')->where('user_id', $target->getKey())->whereNull('resolved_at')->update(['prior_suspended_at' => now('UTC')]);
                    $target->suspended_at ??= now();
                    $target->remember_token = Str::random(60);
                    $target->api_key = null;
                    ClientApiKey::query()->where('user_id', $target->user_id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'emergency_until' => now()->addDays(7)]);
                    $count = $target->subscriptions()->where('active', true)->update(['active' => false]);
                    app(MarketSlots::class)->retain($target, []);
                    DB::table('commercial_accounts')->where('user_id', $target->getKey())->update(['fallback_market_id' => null, 'updated_at' => now()]);
                    MarketFeed::query()->whereIn('market_id', $target->subscriptions()->select('market_id'))
                        ->where('status', '<>', 'delisted')->whereDoesntHave('market.subscriptions', fn ($query) => $query->where(MarketDemand::forPreparation(...)))
                        ->whereNull('lease_token')->update(['status' => 'idle', 'next_pull_at' => null]);
                    break;
                case 'restore':
                    abort_if($target->commercial_closed_at || DB::table('commercial_disputes')->where('user_id', $target->getKey())->where('status', 'active')->exists(), 422,
                        'A permanent closure or unresolved payment dispute cannot be restored.');
                    Emergency::release($target->getKey(), 'admin');
                    $target->suspended_at = null;
                    break;
                case 'revoke-api':
                    ClientApiKey::query()->where('user_id', $target->user_id)->whereNotNull('emergency_until')->update(['emergency_until' => null]);
                    $target->api_key = null;
                    ClientApiKey::query()->where('user_id', $target->user_id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
                    break;
            }
            $target->save();
            if (in_array($data['operation'], ['suspend', 'restore'], true)) {
                $suspend = $data['operation'] === 'suspend';
                DB::table('commercial_payment_agreements')->where('user_id', $target->getKey())
                    ->whereIn('status', $suspend ? ['active', 'dispute_hold'] : ['owner_hold'])->update(['status' => $suspend ? 'owner_hold' : 'active']);
                app(CommercialAccounts::class)->event($target, 'owner.'.$data['operation'],
                    ['reason' => $data['reason'], 'notify' => $notify], $actor);
                if ($notify) {
                    CommercialNotice::sendSafely($target, $suspend ? 'Account suspended' : 'Account restored',
                        $suspend ? 'Credits and billing are frozen. Exchange orders can still execute. Monitor them directly.' : 'Access restored. Review your markets and API keys before restarting.');
                }
            }

            return $count;
        });
        $log->write('owner.user.'.str_replace('-', '_', $data['operation']),
            ['subject_id' => $user->user_id, 'outcome' => 'completed', 'rows' => $count]);

        return back()->with('status', match ($data['operation']) {
            'suspend' => 'Account suspended, Client API keys revoked, and active subscriptions stopped. Existing sessions will be rejected on their next request.',
            'close' => 'Account permanently closed.',
            'restore' => 'Account restored. The user can choose which markets to subscribe to again.',
            'revoke-api' => 'All active Client API keys revoked.',
            default => 'User profile updated. A changed email address must be verified again.',
        });
    }
}
