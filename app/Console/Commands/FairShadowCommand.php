<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\DistributedTournament;
use App\Domain\Intelligence\FairShadowSession;
use App\Jobs\RunFairShadow;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class FairShadowCommand extends Command
{
    protected $signature = 'trademinator:fair-shadow {mode : publish|inspect|stop|capture|score|labels}
        {id? : Fair run UUID for publish; session UUID for inspect or stop}
        {--target= : Independently confirmed outcome or action}
        {--candles= : Default five days of decisions, capped at 2400. The final fill must close within seven days.}
        {--slippage-bps=5 : Must match the five basis points used for tournament limits}
        {--force : Confirm stopping a research session}';

    protected $description = 'Publish exact evaluated research fits, dispatch prospective paired evidence, or inspect research-only qualification';

    public function handle(FairShadowSession $sessions, DistributedTournament $queue): int
    {
        try {
            $mode = (string) $this->argument('mode');
            $id = $this->argument('id');
            if ($id !== null && ! Str::isUuid($id)) {
                throw new \RuntimeException('Invalid run or session UUID.');
            }
            if ($mode === 'publish') {
                $queue->assertQueue();
                $option = $this->option('candles');
                $count = $option === null ? null : filter_var($option, FILTER_VALIDATE_INT);
                if ($id === null || $count === false) {
                    throw new \RuntimeException('Supply a run UUID, target and valid candle count.');
                }
                $session = $sessions->publish($id, (string) $this->option('target'), $count, (string) $this->option('slippage-bps'));
                $this->info('Fair shadow session: '.$session);
                $this->info('Both models start with 1000 quote units under the tournament rules. The comparison closes within seven days. Incomplete evidence keeps the incumbent.');
                $this->info('Research only. The minute scheduler will capture prospective pairs; no production action or Client paper account is changed.');
            } elseif ($mode === 'inspect') {
                if ($id === null) {
                    throw new \RuntimeException('Supply a session UUID.');
                }
                $this->line(json_encode($sessions->inspect($id), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            } elseif ($mode === 'stop') {
                if ($id === null || ! $this->option('force') || ! $sessions->stop($id)) {
                    throw new \RuntimeException('Supply an active session UUID and --force.');
                }
                $this->info('Stopped shadow session; existing evidence retained.');
            } elseif (in_array($mode, ['capture', 'score', 'labels'], true)) {
                $queue->assertQueue();
                if ($mode === 'capture') {
                    $sessions->closeExpired($id);
                }
                $rows = DB::table('fair_shadow_sessions as s')->join('intelligence_tournament_runs as r', 'r.run_id', '=', 's.run_id')
                    ->whereIn('s.status', $mode === 'capture' ? ['collecting'] : ['collecting', 'draining']);
                if ($mode === 'capture') {
                    $rows->where('s.next_decision_ms', '<=', now()->getTimestampMs());
                }
                if ($mode === 'labels') {
                    $rows->where('s.target', 'action')->where('s.next_label_build_ms', '<=', now()->getTimestampMs())
                        ->whereExists(function ($query): void {
                            $query->selectRaw('1')->from('fair_shadow_observations as o')
                                ->leftJoin('fair_shadow_labels as l', function ($join) {
                                    $join->on('l.session_id', '=', 'o.session_id')->on('l.decision_at_ms', '=', 'o.decision_at_ms');
                                })->whereColumn('o.session_id', 's.session_id')->where('o.status', 'paired')->whereNull('l.session_id');
                        });
                }
                if ($id !== null) {
                    $rows->where('s.session_id', $id);
                }
                $queued = 0;
                foreach ($rows->orderBy('s.updated_at')->limit(FairShadowSession::MAX_SESSIONS)->get(['s.session_id', 'r.dataset_id']) as $row) {
                    $queued += (int) RunFairShadow::enqueue($row->session_id, $row->dataset_id, $mode);
                }
                $this->info("Fair shadow {$mode} jobs queued: {$queued}.");
            } else {
                throw new \RuntimeException('Choose publish, inspect, stop, capture, score or labels.');
            }

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
