<?php

namespace App\Console\Commands;

use App\Domain\News\Intake;
use App\Jobs\NewsIntakeWork;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class NewsPertinence extends Command
{
    protected $signature = 'trademinator:news-pertinence {action=train : train, correct, status}
        {--article=} {--label=} {--event=} {--language=}';

    protected $description = 'Train reviewed News Intelligence pertinence models or correct a report';

    public function handle(Intake $intake): int
    {
        $action = $this->argument('action');
        if ($action === 'status') {
            foreach (DB::table('news_intake_state')->where('key', 'like', 'fit:%')->get() as $fit) {
                $this->line($fit->key.' '.$fit->value);
            }
        } elseif ($action === 'correct' && $this->option('article') && $this->option('label')) {
            $intake->correct((int) $this->option('article'), $this->option('label'), $this->option('event'));
        } elseif ($action === 'train') {
            if (config('news.mode', 'off') === 'off') {
                return self::SUCCESS;
            }
            $language = $this->option('language');
            $languages = DB::table('news_articles')->whereIn('label', ['relevant', 'irrelevant'])->groupBy('language')
                ->havingRaw('count(*) >= 100')->pluck('language');
            foreach ($languages as $lang) {
                if ($language && $language !== $lang) {
                    continue;
                }
                foreach (['headline', 'full'] as $scope) {
                    NewsIntakeWork::dispatch(0, $lang, $scope)->onQueue(config('history_backfill.queue', 'history'));
                }
            }
        } else {
            return self::INVALID;
        }

        return self::SUCCESS;
    }
}
