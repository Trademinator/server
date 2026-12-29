<?php

namespace App\Http\Controllers\Owner;

use App\Domain\Intelligence\OwnerTournamentReport;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class TournamentDashboardController extends Controller
{
    private const CATEGORIES = ['market-action', 'market-outcome', 'news-relevance', 'news-outcome'];

    public function index(Request $request): View|RedirectResponse
    {
        $filters = $this->marketFilters($request);
        if (array_filter($filters, fn ($value) => $value !== null && $value !== '') !== []) {
            $target = ($filters['scope'] ?? null) === 'weekly' ? 'action' : ($filters['target'] ?? 'action');
            unset($filters['target']);

            return redirect()->route('owner.tournaments.category', ['category' => 'market-'.$target, ...$filters]);
        }

        $marketRuns = DB::table('intelligence_tournament_runs')->count();
        $dashboard = [
            'market-action' => $marketRuns,
            'market-outcome' => $marketRuns,
            'news-relevance' => DB::table('news_intake_state')->where('key', 'like', 'fit:%')->count(),
            'news-outcome' => DB::table('news_tournaments')->count(),
        ];

        return view('owner.tournaments.index', compact('dashboard'));
    }

    private function marketFilters(Request $request): array
    {
        return $request->validate([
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
    }

    private function marketCategory(Request $request, OwnerTournamentReport $reports, string $category, string $title): View
    {
        $selectedTarget = $category === 'market-action' ? 'action' : 'outcome';
        $filters = $this->marketFilters($request);
        $filters = array_replace(['scope' => 'latest', 'kind' => '', 'status' => '', 'market_key' => '', 'cohort_sha256' => '',
            'shadow_status' => '', 'target' => '', 'q' => '', 'direction' => 'desc'], array_filter($filters, fn ($v) => $v !== null));
        $filters['target'] = $selectedTarget;
        abort_if($selectedTarget === 'outcome' && $filters['scope'] === 'weekly', 404);
        if ($filters['scope'] === 'latest') {
            $filters['kind'] = 'fair';
        }
        $page = match ($filters['scope']) {
            'weekly' => $reports->weekly($filters),
            'legacy' => $reports->legacy($filters),
            'shadow' => $reports->sessions($filters),
            default => $reports->history($filters),
        };
        $page->appends(array_diff_key($filters, array_flip(['page', 'shadow_page', 'target'])));

        return view('owner.tournaments.market', compact('filters', 'page', 'category', 'title', 'selectedTarget'));
    }

    public function category(Request $request, OwnerTournamentReport $reports, string $category): View
    {
        abort_unless(in_array($category, self::CATEGORIES, true), 404);

        $title = match ($category) {
            'market-action' => 'Market Action',
            'market-outcome' => 'Market Outcome',
            'news-relevance' => 'News Relevance',
            'news-outcome' => 'News Outcome',
        };

        if (str_starts_with($category, 'market-')) {
            return $this->marketCategory($request, $reports, $category, $title);
        }

        if ($category === 'news-outcome') {
            $runs = DB::table('news_tournaments as t')
                ->leftJoin('markets as m', 'm.market_id', '=', 't.market_id')
                ->leftJoin('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
                ->select('t.id', 't.period', 't.target', 't.status', 't.leader', 't.reason', 't.created_at',
                    'm.symbol', 'e.name as exchange')
                ->orderByDesc('t.id')->paginate(20);
        } else {
            $runs = DB::table('news_intake_state')->where('key', 'like', 'fit:%')
                ->orderBy('key')->paginate(20);
            $trained = DB::table('news_pertinence')->get(['language', 'scope', 'metrics', 'updated_at'])
                ->keyBy(fn ($r) => $r->language.':'.$r->scope);
            $runs->getCollection()->transform(function ($row) use ($trained) {
                $parts = explode(':', $row->key, 3);
                $row->language = $parts[1] ?? 'und';
                $row->scope = $parts[2] ?? 'headline';
                $row->metrics = json_decode($row->value, true) ?: [];
                $row->trained = $trained->get($row->language.':'.$row->scope);

                return $row;
            });
        }

        return view('owner.tournaments.category', compact('category', 'title', 'runs'));
    }

    public function newsOutcome(int $run): View
    {
        $tournament = DB::table('news_tournaments as t')
            ->leftJoin('markets as m', 'm.market_id', '=', 't.market_id')
            ->leftJoin('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
            ->where('t.id', $run)->select('t.*', 'm.symbol', 'e.name as exchange')->first();
        abort_unless($tournament, 404);
        $candidates = DB::table('news_candidates')->where('run_id', $run)
            ->orderBy('name')->get(['name', 'step', 'evidence'])->map(function ($row) {
                $row->metrics = json_decode($row->evidence ?? '{}', true) ?: [];
                unset($row->evidence);

                return $row;
            });
        $report = json_decode($tournament->report ?? '{}', true) ?: [];
        $manifest = json_decode($tournament->manifest ?? '{}', true) ?: [];
        // Never expose fitted artifacts, model bytes, or immutable observation payloads.
        unset($manifest['ids'], $manifest['paired_ids']);
        $predictions = DB::table('news_predictions')->where('run_id', $run)
            ->selectRaw('mode, qualified, count(*) as total')->groupBy('mode', 'qualified')->get();

        return view('owner.tournaments.news-outcome', compact('tournament', 'candidates', 'report', 'manifest', 'predictions'));
    }

    public function newsRelevance(string $language, string $scope): View
    {
        abort_unless(preg_match('/^[a-z]{2,12}$/D', $language) && in_array($scope, ['headline', 'full'], true), 404);
        $state = DB::table('news_intake_state')->where('key', "fit:$language:$scope")->value('value');
        $trained = DB::table('news_pertinence')->where(compact('language', 'scope'))
            ->first(['metrics', 'updated_at']);
        abort_if($state === null && $trained === null, 404);
        $evaluation = json_decode($state ?? '{}', true) ?: [];
        $model = $trained ? (json_decode($trained->metrics, true) ?: []) : [];

        return view('owner.tournaments.news-relevance', compact('language', 'scope', 'evaluation', 'model', 'trained'));
    }
}
