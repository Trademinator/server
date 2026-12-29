<?php

namespace App\Http\Controllers\Owner;

use App\Domain\Intelligence\OwnerTournamentReport;
use App\Domain\Intelligence\ShadowComparisonRequirement;
use App\Domain\Intelligence\TournamentComparison;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

final class TournamentController extends Controller
{
    public function index(Request $request, OwnerTournamentReport $reports): View
    {
        $filters = $request->validate([
            'scope' => ['nullable', Rule::in(['latest', 'history', 'legacy', 'shadow', 'weekly'])],
            'kind' => ['nullable', Rule::in(['fair', 'legacy'])],
            'status' => ['nullable', Rule::in(['running', 'completed', 'failed', 'cancelled', 'legacy'])],
            'shadow_status' => ['nullable', Rule::in(['collecting', 'draining', 'closed', 'cancelled'])],
            'target' => ['nullable', Rule::in(['action', 'outcome'])],
            'market_key' => ['nullable', 'regex:/^[a-f0-9]{64}$/D'],
            'cohort_sha256' => ['nullable', 'regex:/^[a-f0-9]{64}$/D'],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'shadow_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $filters = array_replace(['scope' => 'latest', 'kind' => '', 'status' => '', 'market_key' => '', 'cohort_sha256' => '',
            'shadow_status' => '', 'target' => '', 'q' => '', 'direction' => 'desc'], array_filter($filters, fn ($v) => $v !== null));
        if ($filters['scope'] === 'latest') {
            $filters['kind'] = 'fair';
        }
        $page = match ($filters['scope']) {
            'weekly' => $reports->weekly($filters),
            'legacy' => $reports->legacy($filters),
            'shadow' => $reports->sessions($filters),
            default => $reports->history($filters),
        };
        $page->appends(array_diff_key($filters, array_flip(['page', 'shadow_page'])));

        $dashboard = [
            'market-action' => DB::table('intelligence_tournament_runs')->count(),
            'market-outcome' => DB::table('intelligence_tournament_runs')->count(),
            'news-relevance' => DB::table('news_intake_state')->where('key', 'like', 'fit:%')->count(),
            'news-outcome' => DB::table('news_tournaments')->count(),
        ];

        return view('owner.tournaments.index', compact('filters', 'page', 'dashboard'));
    }

    public function show(Request $request, string $run, OwnerTournamentReport $reports): View
    {
        $filters = $request->validate([
            'step_kind' => ['nullable', Rule::in(['fold', 'select', 'holdout', 'incumbent', 'finalize'])],
            'step_status' => ['nullable', Rule::in(['pending', 'blocked', 'queued', 'running', 'completed', 'failed', 'cancelled'])],
            'step_target' => ['nullable', Rule::in(['action', 'outcome'])],
            'step_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'shadow_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $filters = array_replace(['step_kind' => '', 'step_status' => '', 'step_target' => ''], array_filter($filters, fn ($v) => $v !== null));
        abort_unless(DB::table('intelligence_tournament_runs')->where('run_id', $run)->exists(), 404);
        try {
            $detail = $reports->readRun($run);
            if ($detail === null) {
                abort(404);
            }
        } catch (Throwable) {
            return view('owner.tournaments.unavailable', ['title' => 'Tournament evidence unavailable', 'id' => $run]);
        }
        $cohort = null;
        $cohortError = false;
        try {
            $cohort = $reports->cohort($detail['row']->cohort_sha256, $detail);
        } catch (Throwable) {
            $cohortError = true;
        }
        $progress = $reports->progressFor([$run])[$run] ?? null;
        $steps = $progress === null ? null : $reports->steps($run, $filters)->appends(array_diff_key($filters, ['step_page' => true]));
        $workers = $progress === null ? [] : $reports->workers($run);
        $fits = $reports->fitPointers($run);
        $sessions = $reports->sessions([], $run)->appends(array_diff_key($filters, ['shadow_page' => true]));

        $shadowRequirement = app(ShadowComparisonRequirement::class);
        $context = $shadowRequirement->context([$detail['row']->market_key]);
        $requirements = [];
        foreach (TournamentComparison::TARGETS as $target => $_) {
            $requirements[$target] = $shadowRequirement->assess($detail, $target, $context, $cohortError);
        }

        return view('owner.tournaments.show', compact('detail', 'cohort', 'cohortError', 'progress', 'steps', 'workers', 'fits', 'sessions', 'filters', 'requirements'));
    }

    public function compare(Request $request, OwnerTournamentReport $reports): View
    {
        $ids = $request->validate(['left' => ['required', 'uuid'], 'right' => ['required', 'uuid', 'different:left']]);
        foreach ($ids as $id) {
            abort_unless(DB::table('intelligence_tournament_runs')->where('run_id', $id)->exists(), 404);
        }
        try {
            $detail = $reports->compare($ids['left'], $ids['right']);
        } catch (Throwable) {
            return view('owner.tournaments.unavailable', ['title' => 'Comparison evidence unavailable', 'id' => implode(' / ', $ids)]);
        }

        return view('owner.tournaments.compare', compact('detail'));
    }

    public function progress(string $run, OwnerTournamentReport $reports): JsonResponse
    {
        $status = DB::table('intelligence_tournament_runs')->where('run_id', $run)->value('status');
        abort_if($status === null, 404);

        return response()->json(['status' => $status, 'progress' => $reports->progressFor([$run])[$run] ?? null]);
    }

    public function legacy(string $dataset, OwnerTournamentReport $reports): View
    {
        $detail = $reports->legacyDetail($dataset);
        abort_if($detail === null, 404);

        return view('owner.tournaments.legacy', ['detail' => $detail]);
    }

    public function shadow(Request $request, string $session, OwnerTournamentReport $reports): View
    {
        $request->validate(['observation_page' => ['nullable', 'integer', 'min:1', 'max:10000']]);
        abort_unless(DB::table('fair_shadow_sessions')->where('session_id', $session)->exists(), 404);
        try {
            $detail = $reports->shadow($session);
            if ($detail === null) {
                abort(404);
            }
            $observations = $reports->shadowObservations($session);
        } catch (Throwable) {
            return view('owner.tournaments.unavailable', ['title' => 'Shadow evidence unavailable', 'id' => $session]);
        }

        return view('owner.tournaments.shadow', compact('detail', 'observations'));
    }
}
