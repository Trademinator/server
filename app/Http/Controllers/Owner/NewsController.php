<?php

namespace App\Http\Controllers\Owner;

use App\Domain\News\Intake;
use App\Domain\News\NewsMetrics;
use App\Domain\Operations\PlatformRegistry;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class NewsController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate(['event' => 'nullable|uuid', 'label' => 'nullable|in:relevant,irrelevant,unknown']);
        $articles = DB::table('news_articles')->when($filters['event'] ?? null, fn ($q, $v) => $q->where('event_id', $v))
            ->when($filters['label'] ?? null, fn ($q, $v) => $q->where('label', $v))->latest('id')
            ->simplePaginate(20, ['id', 'title', 'url', 'event_id', 'label', 'published_ms', 'score', 'manual'])->withQueryString();
        $sources = DB::table('news_endpoints')->whereNotIn('kind', ['article', 'archive'])->orderByDesc('failures')->latest('id')
            ->simplePaginate(20, ['id', 'url', 'kind', 'family', 'trusted', 'enabled', 'status', 'failures'], 'sources')->withQueryString();
        $snapshot = json_decode(DB::table('news_metrics')->where('scope', 'readiness')->value('data') ?? '{}', true);
        $measurement = NewsMetrics::status();
        $runs = DB::table('news_tournaments')->latest('id')->limit(12)->get(['id', 'period', 'target', 'status', 'leader', 'reason']);

        return view('owner.news', compact('sources', 'articles', 'snapshot', 'measurement', 'runs'));
    }

    public function review(Request $request, Intake $intake, PlatformRegistry $registry): RedirectResponse
    {
        $data = $request->validate(['operation' => 'required|in:article,source,add,baseline', 'id' => 'required_unless:operation,add,baseline|integer|min:1',
            'label' => 'required_if:operation,article|in:relevant,irrelevant,unknown', 'event' => 'nullable|string|max:36',
            'enabled' => 'required_if:operation,source,baseline|boolean', 'url' => 'required_if:operation,add|url:http,https|max:2000',
            'family' => 'required_if:operation,add|in:exchange,project,publication,negative', 'trusted' => 'sometimes|boolean']);
        if ($data['operation'] === 'baseline') {
            $registry->setNewsBaseline($request->boolean('enabled'));

            return back()->with('status', $request->boolean('enabled') ? 'Worker baseline started.' : 'Worker baseline stopped.');
        }
        if ($data['operation'] === 'article') {
            $event = $data['event'] ?? null;
            if ($event && $event !== 'new' && (! Str::isUuid($event) || ! DB::table('news_events')->where('active', true)->where('id', $event)->exists())) {
                return back()->withErrors(['event' => 'Choose an active event UUID or enter new.']);
            }
            try {
                $intake->correct($data['id'], $data['label'], $event);
            } catch (\InvalidArgumentException) {
                return back()->withErrors(['article' => 'Check the publication time and article.']);
            }
        } elseif ($data['operation'] === 'source') {
            DB::table('news_endpoints')->where('id', $data['id'])->update(['enabled' => $data['enabled'], 'next_ms' => 0]);
        } else {
            try {
                $intake->register($data['url'], $data['family'], $request->boolean('trusted'), 'feed');
            } catch (\RuntimeException|\InvalidArgumentException) {
                return back()->withErrors(['url' => 'This feed cannot be registered.']);
            }
        }

        return back()->with('status', 'News review saved.');
    }
}
