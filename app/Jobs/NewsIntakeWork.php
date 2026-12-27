<?php

namespace App\Jobs;

use App\Domain\News\IntakeCollect;
use App\Domain\News\IntakeLearning;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class NewsIntakeWork implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 55;

    public int $tries = 2;

    public int $uniqueFor = 600;

    public int $backoff = 60;

    public function __construct(public int $endpoint, public ?string $language = null, public ?string $scope = null) {}

    public function uniqueId(): string
    {
        return 'news:source:'.$this->endpoint.':'.$this->language.':'.$this->scope;
    }

    public function handle(IntakeCollect $collector, IntakeLearning $learning): void
    {
        if (config('news.mode', 'off') === 'off') {
            return;
        }
        Cache::lock($this->uniqueId(), 65)->get(function () use ($collector, $learning) {
            if ($this->language !== null && $this->scope !== null) {
                $learning->train($this->language, $this->scope);
            } else {
                $collector->run($this->endpoint);
            }
        });
    }
}
