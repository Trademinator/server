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
    public function show(Request $request, string $run, OwnerTournamentReport $reports): View
    {
        $filters = $request->validate([
            'target' => ['nullable', Rule::in(['action', 'outcome'])],
            'step_kind' => ['nullable', Rule::in(['fold', 'select', 'holdout', 'incumbent', 'finalize'])],
            'step_status' => ['nullable', Rule::in(['pending', 'blocked', 'queued', 'running', 'completed', 'failed', 'cancelled'])],
            'step_target' => ['nullable', Rule::in(['action', 'outcome'])],
            'step_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'shadow_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $filters = array_replace(['step_kind' => '', 'step_status' => '', 'step_target' => ''], array_filter($filters, fn ($v) => $v !== null));
        $selectedTarget = $filters['target'] ?? null;
        if ($selectedTarget !== null) {
            $filters['step_target'] = $selectedTarget;
        }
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
        $sessions = $reports->sessions(['target' => $selectedTarget ?? ''], $run)->appends(array_diff_key($filters, ['shadow_page' => true]));

        $shadowRequirement = app(ShadowComparisonRequirement::class);
        $context = $shadowRequirement->context([$detail['row']->market_key]);
        $requirements = [];
        foreach (TournamentComparison::TARGETS as $target => $_) {
            $requirements[$target] = $shadowRequirement->assess($detail, $target, $context, $cohortError);
        }

        return view('owner.tournaments.show', compact('detail', 'cohort', 'cohortError', 'progress', 'steps', 'workers', 'fits', 'sessions', 'filters', 'requirements', 'selectedTarget'));
    }

    public function compare(Request $request, OwnerTournamentReport $reports): View
    {
        $ids = $request->validate(['left' => ['required', 'uuid'], 'right' => ['required', 'uuid', 'different:left'],
            'target' => ['nullable', Rule::in(['action', 'outcome'])]]);
        $selectedTarget = $ids['target'] ?? null;
        unset($ids['target']);
        foreach ($ids as $id) {
            abort_unless(DB::table('intelligence_tournament_runs')->where('run_id', $id)->exists(), 404);
        }
        try {
            $detail = $reports->compare($ids['left'], $ids['right']);
        } catch (Throwable) {
            return view('owner.tournaments.unavailable', ['title' => 'Comparison evidence unavailable', 'id' => implode(' / ', $ids)]);
        }

        return view('owner.tournaments.compare', compact('detail', 'selectedTarget'));
    }

    public function progress(string $run, OwnerTournamentReport $reports): JsonResponse
    {
        $status = DB::table('intelligence_tournament_runs')->where('run_id', $run)->value('status');
        abort_if($status === null, 404);

        return response()->json(['status' => $status, 'progress' => $reports->progressFor([$run])[$run] ?? null]);
    }

    public function legacy(Request $request, string $dataset, OwnerTournamentReport $reports): View
    {
        $selectedTarget = $request->validate(['target' => ['nullable', Rule::in(['action', 'outcome'])]])['target'] ?? null;
        $detail = $reports->legacyDetail($dataset);
        abort_if($detail === null, 404);

        return view('owner.tournaments.legacy', compact('detail', 'selectedTarget'));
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
