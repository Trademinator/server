<?php

namespace App\Http\Controllers\Owner;

use App\Domain\Commercial\CommercialSettings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Owner\CommercialPlanRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class CommercialPlanController extends Controller
{
    public function __construct(private readonly CommercialSettings $settings) {}

    public function create(): View
    {
        return $this->form(null);
    }

    public function edit(string $plan): View
    {
        return $this->form($plan);
    }

    private function form(?string $id): View
    {
        $settings = $this->settings->current();
        $plan = $id ? $this->findPlan($id) : null;
        $versions = DB::table('commercial_plan_versions')->where('plan_id', $id)->orderByDesc('version')->limit(20)->get();
        $terms = $versions->first();
        $prices = json_decode($terms?->prices ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $translations = json_decode($plan?->translations ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $currencies = DB::table('commercial_currencies')->where('enabled', true)->orderBy('code')->pluck('code');

        return view('owner.commercial.plan', compact('settings', 'plan', 'versions', 'terms', 'prices', 'translations', 'currencies'));
    }

    public function store(CommercialPlanRequest $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(CommercialPlanRequest $request, string $plan): RedirectResponse
    {
        return $this->save($request, $plan);
    }

    private function findPlan(string $id): object
    {
        $plan = DB::table('commercial_plans')->where('id', $id)->first();
        abort_if($plan === null, 404);

        return $plan;
    }

    private function save(CommercialPlanRequest $request, ?string $plan): RedirectResponse
    {
        $action = $plan === null ? 'plan.created' : 'plan.updated';
        $this->settings->change($request->integer('revision'), $action, (string) $request->user()->getAuthIdentifier(),
            function (object $settings) use ($request, $plan): array {
                if ($settings->credits_started_at ?? null) {
                    throw ValidationException::withMessages(['slug' => 'Legacy plans are retired. Manage credit packages instead.']);
                }
                $before = $plan ? $this->findPlan($plan) : null;
                $slug = $request->validated('slug');
                if ($before && $before->slug !== $slug) {
                    throw ValidationException::withMessages(['slug' => 'A plan slug cannot change.']);
                }
                if (! $before && DB::table('commercial_plans')->where('slug', $slug)->exists()) {
                    throw ValidationException::withMessages(['slug' => 'This plan slug is already in use.']);
                }

                $id = $plan ?? (string) Str::uuid7();
                $version = (int) ($before?->current_version ?? 0);
                $previous = $before ? DB::table('commercial_plan_versions')->where('plan_id', $id)->where('version', $version)->firstOrFail() : null;
                $prices = $request->prices($settings->default_currency);
                $priorPrices = json_decode($previous?->prices ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                if ($priorPrices !== []) {
                    $disabled = DB::table('commercial_currencies')->where('enabled', false)->pluck('code')->all();
                    $prices += array_intersect_key($priorPrices, array_flip($disabled));
                }
                $terms = [
                    'market_slots' => $request->integer('market_slots'),
                    'monthly_onboardings' => $request->integer('monthly_onboardings'),
                    'paper_trading' => $request->boolean('paper_trading'),
                    'live_trading' => $request->boolean('live_trading'),
                ];
                $newTerms = ! $previous || $this->termsChanged($previous, $terms) || $priorPrices != $prices;

                $metadata = [
                    'translations' => json_encode($request->translations(), JSON_THROW_ON_ERROR),
                    'status' => $request->validated('status'),
                    'sort_order' => $request->integer('sort_order'),
                    'is_public' => $request->boolean('is_public'),
                    'purchasable' => $request->boolean('purchasable'),
                    'current_version' => $version + (int) $newTerms,
                    'updated_at' => now(),
                ];

                if ($before) {
                    DB::table('commercial_plans')->where('id', $id)->update($metadata);
                } else {
                    DB::table('commercial_plans')->insert(['id' => $id, 'slug' => $slug, 'created_at' => now(), ...$metadata]);
                }

                if ($newTerms) {
                    DB::table('commercial_plan_versions')->insert([
                        'id' => (string) Str::uuid7(), 'plan_id' => $id,
                        'version' => $metadata['current_version'], ...$terms,
                        'prices' => json_encode((object) $prices, JSON_THROW_ON_ERROR),
                        'grandfather_existing' => $request->boolean('grandfather_existing'), 'created_at' => now(),
                    ]);
                }

                return ['id' => $id, 'slug' => $slug, 'before' => $before, 'after' => $metadata];
            });

        return redirect()->route('owner.commercial.index')->with('status', 'Plan saved.');
    }

    private function termsChanged(object $previous, array $terms): bool
    {
        return (int) $previous->market_slots !== $terms['market_slots']
            || (int) $previous->monthly_onboardings !== $terms['monthly_onboardings']
            || (bool) $previous->paper_trading !== $terms['paper_trading']
            || (bool) $previous->live_trading !== $terms['live_trading'];
    }
}
