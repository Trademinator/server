<?php

namespace App\Providers;

use App\Domain\Operations\EffortRouter;
use App\Domain\Operations\ManagedRedisConnector;
use App\Domain\Operations\PlatformMetrics;
use App\Domain\Operations\PlatformNode;
use App\Domain\Operations\PlatformRegistry;
use App\Domain\Operations\PlatformRelease;
use App\Domain\Operations\ProviderBudget;
use App\Domain\Operations\QueuePayload;
use App\Domain\Operations\WorkerRegistry;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class QueueManagementServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        $this->app->booting(function (): void {
            $args = $this->app->runningInConsole() ? ($_SERVER['argv'] ?? []) : [];
            $command = $args[1] ?? '';
            // Installation commands must work before SQL exists. Never bake node data into config:cache.
            $install = preg_match('/^(migrate|db:wipe|schema:dump|config:cache|config:clear|package:discover|key:generate|vendor:publish|test)(:|$)/D', $command);
            if (! $install && ! ($this->app->runningUnitTests() && config('database.connections.sqlite.database') === ':memory:' && config('database.default') === 'sqlite')) {
                $join = ($command === 'trademinator:platform' && in_array($args[2] ?? 'check', ['register', 'check', 'publish'], true))
                    || ($command === 'trademinator:queue-work' && preg_grep('/^--pool(=|$)/', $args));
                $join = $join || ($command === 'trademinator:node-run' && ! array_intersect(['--preview', '--import-cron', '--help', '-h'], $args));
                app(PlatformRegistry::class)->load((bool) $join);
                if (in_array($command, ['schedule:run', 'trademinator:queue-work', 'trademinator:queue-child'], true) &&
                    getenv('TRADEMINATOR_NODE_REVISION') !== false && (string) config('platform.revision') !== getenv('TRADEMINATOR_NODE_REVISION')) {
                    throw new RuntimeException('Worker settings changed during launch. Retry on the next tick.');
                }
            }
            if (! app(PlatformNode::class)->has('web')) {
                config(['filesystems.disks.local.serve' => false]);
            }
        });
        $this->app->singleton(WorkerRegistry::class);
        $this->app->singleton(PlatformRelease::class);
        $this->app->singleton(EffortRouter::class);
        $this->app->singleton(QueuePayload::class);
        $this->app->afterResolving('queue', function ($manager, $app): void {
            $manager->addConnector('redis', fn (): ManagedRedisConnector => new ManagedRedisConnector($app['redis']));
        });
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        $node = app(PlatformNode::class);
        $node->validate();
        if (! $node->has('web') || ! $node->has('api')) {
            URL::resolveMissingNamedRoutesUsing(static function ($name, $parameters, $absolute) {
                $path = match ($name) {
                    'commercial.subscribe' => '/subscribe/'.rawurlencode($parameters['slug']).(count($parameters) > 1 ? '?'.http_build_query(array_diff_key($parameters, ['slug' => true]), '', '&', PHP_QUERY_RFC3986) : ''),
                    'subscription.index' => '/subscription',
                    'payments.webhook' => '/api/payments/webhooks/'.rawurlencode((string) ($parameters['provider'] ?? $parameters[0])).'/'.rawurlencode((string) ($parameters['environment'] ?? $parameters[1])),
                    'payments.show' => '/payments/'.rawurlencode((string) head((array) $parameters)),
                    default => null,
                };

                return $path === null ? null : ($absolute ? rtrim(config('app.url'), '/') : '').$path;
            });
        }
        if ($node->distributed()) {
            Event::listen(ScheduledTaskStarting::class, static function (ScheduledTaskStarting $event): void {
                app(PlatformRelease::class)->guard();
                if ($event->task->onOneServer) {
                    app(PlatformMetrics::class)->scheduler(true);
                }
            });
            Http::globalRequestMiddleware(app(ProviderBudget::class)->request(...));
        }
        Event::listen(CommandStarting::class, static function (CommandStarting $event) use ($node): void {
            if (! $node->has('scheduler') && (str_starts_with($event->command, 'trademinator:dispatch-')
                || in_array($event->command, ['trademinator:tournament-work', 'trademinator:tournament-weekly'], true))) {
                throw new RuntimeException('Dispatch requires the scheduler role.');
            }
            if (! $node->has('scheduler') && ! $node->has('worker') && str_starts_with($event->command, 'trademinator:')
                && ! in_array($event->command, ['trademinator:platform', 'trademinator:node-run', 'trademinator:refresh-exchanges', 'trademinator:queue-work'], true)) {
                throw new RuntimeException('This operation requires a scheduler or worker role.');
            }
            if (in_array($event->command, ['queue:listen', 'queue:work'], true)
                && (! $node->has('worker') || ($node->distributed() && ! app(WorkerRegistry::class)->attached()))) {
                throw new RuntimeException('Use an enabled managed worker on a worker node.');
            }
            if ($node->distributed() && str_starts_with($event->command, 'trademinator:')
                && ! in_array($event->command, ['trademinator:platform', 'trademinator:node-run', 'trademinator:queue-work'], true)) {
                app(PlatformRelease::class)->guard();
            }
            if ($node->distributed() && in_array($event->command, ['schedule:run', 'schedule:test'], true)) {
                if ($event->command === 'schedule:run' && config('platform.registered') && $node->has('scheduler')) {
                    app(PlatformRelease::class)->ensureJoined();
                }
                app(PlatformRelease::class)->ready();
                if ($node->has('scheduler')) {
                    app(PlatformMetrics::class)->scheduler();
                    $delay = ((int) config('platform.rank') - 1) * 5;
                    $second = (int) now()->format('s');
                    if ($delay > $second) {
                        sleep($delay - $second);
                    }
                }
            }
        });
        Event::listen(JobTimedOut::class, fn (JobTimedOut $event) => app(EffortRouter::class)->finish($event));
        Event::listen(Looping::class, function (): void {
            app(WorkerRegistry::class)->guard(true);
            // Pop exceptions are retried by Laravel. A stale process must exit
            // outside that retry loop before it can reserve another job.
            app(PlatformRelease::class)->guard();
        });
        Event::listen(JobProcessing::class, function (JobProcessing $event): void {
            app(WorkerRegistry::class)->processing($event);
            app(QueuePayload::class)->processing($event);
            app(EffortRouter::class)->begin($event);
        });
        Event::listen(JobAttempted::class, function (JobAttempted $event): void {
            try {
                app(EffortRouter::class)->finish($event);
                app(WorkerRegistry::class)->attempted($event);
            } finally {
                app(QueuePayload::class)->attempted($event);
            }
        });
    }
}
