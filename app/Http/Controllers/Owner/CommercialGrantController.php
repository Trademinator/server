<?php

namespace App\Http\Controllers\Owner;

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\CommercialGrants;
use App\Domain\Commercial\OnboardingAllowance;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

final class CommercialGrantController extends Controller
{
    public function index(Request $request, CommercialAccounts $accounts, OnboardingAllowance $allowance): View
    {
        $lookup = $request->validate(['user_id' => ['nullable', 'string', 'max:255']])['user_id'] ?? null;
        $target = $lookup ? User::query()->where(Str::isUuid($lookup) ? 'user_id' : 'email', $lookup)->first() : null;
        $data = ['lookup' => $lookup, 'target' => $target];
        if ($target) {
            $account = $accounts->current($target);
            $access = $accounts->access($target, $account);
            $data += [
                'account' => $account,
                'access' => $access,
                'summary' => $allowance->summary($target, $account, $access),
                'timezone' => $request->user()->timezone ?: 'UTC',
                'plans' => DB::table('commercial_plans as p')
                    ->join('commercial_plan_versions as v', 'p.id', '=', 'v.plan_id')
                    ->whereColumn('p.current_version', 'v.version')->where('p.status', 'active')
                    ->orderBy('p.sort_order')->orderBy('p.slug')->get(['v.id', 'v.version', 'p.slug', 'v.market_slots']),
                'grants' => DB::table('commercial_grants as g')
                    ->leftJoin('commercial_plan_versions as v', 'v.id', '=', 'g.plan_version_id')
                    ->leftJoin('commercial_plans as p', 'p.id', '=', 'v.plan_id')
                    ->where('g.user_id', $target->getKey())->orderByDesc('g.created_at')->orderByDesc('g.id')
                    ->paginate(10, ['g.*', 'p.slug', 'v.version'])->withQueryString(),
                'usage' => DB::table('commercial_onboarding')->where('user_id', $target->getKey())
                    ->orderByDesc('created_at')->orderByDesc('id')
                    ->paginate(10, ['id', 'market_id', 'state', 'adjustment', 'actor_id', 'reason', 'created_at'], 'usage_page')->withQueryString(),
            ];
        }

        return view('owner.commercial.grants', $data);
    }

    public function store(Request $request, CommercialGrants $grants): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'uuid'],
            'type' => ['required', 'string', Rule::in(['scheduled', 'extension'])],
            'plan_version_id' => ['nullable', 'uuid'],
            'market_slots' => ['nullable', 'integer', 'between:1,1000000'],
            'monthly_onboardings' => ['nullable', 'integer', 'between:0,1000000'],
            'unlimited_slots' => ['sometimes', 'boolean'],
            'unlimited_onboardings' => ['sometimes', 'boolean'],
            'live_trading' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'max:500'],
            'starts_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'ends_at' => ['required_unless:lifetime,1', 'prohibited_if:lifetime,1', 'nullable', 'date_format:Y-m-d\TH:i'],
            'lifetime' => ['sometimes', 'boolean'],
        ], [], ['market_slots' => 'market limit', 'unlimited_slots' => 'unlimited markets']);
        $target = User::query()->findOrFail($data['user_id']);
        foreach (['starts_at', 'ends_at'] as $field) {
            if (isset($data[$field])) {
                $time = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data[$field], $request->user()->timezone ?: 'UTC');
                if (! $time || $time->format('Y-m-d\TH:i') !== $data[$field]) {
                    throw ValidationException::withMessages([$field => 'Choose a valid local time in your account time zone.']);
                }
                $data[$field] = $time->utc();
            }
        }
        try {
            $grants->issue($request->user(), $target, $data);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['grant' => $exception->getMessage()]);
        }

        return to_route('owner.commercial.grants.index', ['user_id' => $target->getKey()])->with('status', 'Complimentary access saved.');
    }

    public function revoke(Request $request, string $grant, CommercialGrants $grants): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', 'uuid'], 'revocation_reason' => ['required', 'string', 'max:500']]);
        $target = User::query()->findOrFail($data['user_id']);
        $grants->revoke($request->user(), $target, $grant, $data['revocation_reason']);

        return to_route('owner.commercial.grants.index', ['user_id' => $target->getKey()])->with('status', 'Complimentary access revoked.');
    }

    public function adjust(Request $request, OnboardingAllowance $allowance): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'uuid'],
            'amount' => ['required', 'integer', 'between:-1000000,1000000', 'not_in:0'],
            'adjustment_reason' => ['required', 'string', 'max:500'],
        ]);
        $target = User::query()->findOrFail($data['user_id']);
        try {
            $allowance->adjust($target, (int) $data['amount'], $data['adjustment_reason'], $request->user()->getKey());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['amount' => $exception->getMessage()]);
        }

        return to_route('owner.commercial.grants.index', ['user_id' => $target->getKey()])->with('status', 'Monthly allowance adjusted.');
    }
}
