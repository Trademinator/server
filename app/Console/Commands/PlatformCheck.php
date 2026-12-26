<?php

namespace App\Console\Commands;

use App\Domain\Operations\EffortRouter;
use App\Domain\Operations\PlatformNode;
use App\Domain\Operations\PlatformRelease;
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
            if ($action === 'verify') {
                $result = $release->verify();
                $this->line(json_encode($result, JSON_THROW_ON_ERROR));

                return $result['eligible'] || $result['reason'] === 'STANDALONE' ? self::SUCCESS : self::FAILURE;
            }
            if (! in_array($action, ['register', 'publish', 'check', 'status', 'drain', 'resume'], true) || (! $node->distributed() && in_array($action, ['publish', 'drain', 'resume'], true))) {
                $this->error('Choose register, verify, check or status. Publishing and draining require multiple registered workers.');

                return self::FAILURE;
            }
            if ($action === 'register' || ! $node->distributed()) {
                $this->line(json_encode(['node' => $node->hostname(), 'registered' => config('platform.registered'), 'roles' => config('platform.roles'), 'rank' => config('platform.rank'), 'distributed' => $node->distributed(), 'availability' => config('platform.availability'), 'max_seconds' => config('platform.max_seconds')], JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
            if (in_array($action, ['publish', 'check'], true)) {
                $release->operatorCheck($action === 'publish');
            } elseif (in_array($action, ['drain', 'resume'], true)) {
                $node->drain($node->hostname(), $action === 'drain');
            } else {
                $release->ready();
            }
            $this->line(json_encode(['node' => $node->hostname(), 'rank' => config('platform.rank'), 'distributed' => $node->distributed(), 'roles' => config('platform.roles'), 'queues' => $node->queues(),
                'release' => $release->version(), 'drained' => $node->drained(), 'capacity' => $node->has('worker') ? $router->capacity() : null], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error instanceof \RuntimeException && get_class($error) === \RuntimeException::class ? $error->getMessage() : 'Platform check failed. Verify SQL, Redis and shared storage.');

            return self::FAILURE;
        }
    }
}
