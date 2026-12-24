<?php

namespace App\Console\Commands;

use App\Domain\Operations\EffortRouter;
use App\Domain\Operations\PlatformNode;
use App\Domain\Operations\PlatformRelease;
use App\Domain\Operations\WorkerQueueRoles;
use Illuminate\Console\Command;
use Throwable;

final class PlatformCheck extends Command
{
    protected $signature = 'trademinator:platform {action=check}';

    protected $description = 'Publish or check the distributed release and inspect or drain the local node';

    public function handle(PlatformNode $node, PlatformRelease $release, EffortRouter $router): int
    {
        try {
            $action = $this->argument('action');
            if (! in_array($action, ['publish', 'check', 'status', 'drain', 'resume'], true) || ! $node->distributed()) {
                $this->error('Enable distributed mode and choose publish, check, status, drain or resume.');

                return self::FAILURE;
            }
            if (in_array($action, ['publish', 'check'], true)) {
                $release->check($action === 'publish');
                app(WorkerQueueRoles::class)->register();
            } elseif (in_array($action, ['drain', 'resume'], true)) {
                $node->drain($node->hostname(), $action === 'drain');
            } else {
                $release->ready();
            }
            $this->line(json_encode(['node' => $node->hostname(), 'roles' => config('platform.roles'), 'queues' => $node->queues(),
                'release' => $release->version(), 'drained' => $node->drained(), 'capacity' => $node->has('worker') ? $router->capacity() : null], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error instanceof \RuntimeException && get_class($error) === \RuntimeException::class ? $error->getMessage() : 'Platform check failed. Verify SQL, Redis and shared storage.');

            return self::FAILURE;
        }
    }
}
