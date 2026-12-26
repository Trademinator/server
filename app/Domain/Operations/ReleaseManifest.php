<?php

namespace App\Domain\Operations;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\File;
use RuntimeException;

final class ReleaseManifest
{
    private function settings(): string
    {
        $inputs = ['runtime' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.':'.PHP_INT_SIZE];
        $settings = ['app.url', 'intelligence.enabled', 'intelligence.targets', 'dashboard.signals_enabled', 'session.connection', 'commercial.cache_store', 'cache.stores.redis', 'app.timezone', 'cache.prefix', 'database.redis.options.prefix', 'session.driver',
            'session.cookie', 'session.domain', 'intelligence.queue', 'intelligence.signals', 'intelligence.tournament.queue',
            'intelligence.tournament.connection', 'archive.portable_queue', 'history_backfill.queue', 'features.queue', 'platform.rpm',
            'queue.connections.redis', 'queue.connections.redis-signals', 'queue.connections.redis-tournament'];
        foreach ($settings as $key) {
            $value = config($key);
            // SQL-managed settings are protected by the registry revision at claim time.
            if (in_array($key, ['queue.connections.redis-signals', 'queue.connections.redis-tournament'], true)) {
                unset($value['retry_after']);
            }
            if ($key === 'queue.connections.redis' && config('platform.training_limits') !== null) {
                $limits = TrainingSettings::limits(config('platform.training_limits'));
                if ($value['retry_after'] !== $limits['redis_retry_after'] || config('intelligence.job_timeout') !== $limits['job_timeout']
                    || (float) config('intelligence.max_seconds') !== $limits['algorithm_seconds']
                    || (float) config('research.dataset_max_seconds') !== $limits['dataset_seconds']) {
                    throw new RuntimeException('Effective training limits differ from the platform settings.');
                }
                // Hash the local inputs to the reservation formula. The shared
                // SQL inputs are fenced separately by the registry revision.
                $value['retry_after'] = [
                    'runs' => $limits['runs'],
                    'publication_seconds' => $limits['publication_seconds'],
                ];
            }
            $inputs[$key] = $value;
        }

        return hash_hmac('sha256', json_encode($inputs, JSON_THROW_ON_ERROR), config('app.key'));
    }

    // Linux ctime catches edits followed by touch -r. PHP only exposes whole
    // seconds, so also compare bytes for files in the certificate's time bucket.
    public function stamp(int $since, ?array &$paths = null): string
    {
        clearstatcache(true);
        $paths = ['composer.lock', 'composer.json', 'bootstrap/providers.php', 'bootstrap/app.php', 'artisan', 'public/index.php'];
        foreach (['app', 'routes', 'config', 'database/migrations'] as $directory) {
            foreach (File::allFiles(base_path($directory), true) as $file) {
                if ($file->getExtension() === 'php') {
                    $paths[] = $directory.'/'.$file->getRelativePathname();
                }
            }
        }
        sort($paths, SORT_STRING);
        $hash = hash_init('sha256');
        hash_update($hash, $this->settings());
        foreach ([...$paths, 'vendor/composer/installed.php'] as $name) {
            $path = base_path($name);
            $stat = @stat($path);
            if (! $stat || ! is_file($path) || ! is_readable($path)) {
                throw new RuntimeException('Release file unavailable: '.$name);
            }
            hash_update($hash, json_encode([$name, $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']], JSON_THROW_ON_ERROR));
            if ($stat['ctime'] >= $since || PHP_OS_FAMILY !== 'Linux') {
                hash_update($hash, $this->bytes($name));
            }
        }

        return hash_final($hash);
    }

    private function bytes(string $name): string
    {
        $value = @hash_file('sha256', base_path($name));
        if ($value === false) {
            throw new RuntimeException('Release file unavailable: '.$name);
        }

        return $value;
    }

    public function measure(): array
    {
        $at = time();
        $stamp = $this->stamp($at, $paths);
        try {
            $locked = json_decode(file_get_contents(base_path('composer.lock')), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($locked['packages'] ?? null)) {
                throw new RuntimeException('Invalid composer.lock');
            }
        } catch (\JsonException $error) {
            throw new RuntimeException('Invalid composer.lock', previous: $error);
        }
        foreach ($locked['packages'] as $package) {
            $name = $package['name'];
            if (! InstalledVersions::isInstalled($name) || InstalledVersions::getReference($name) !== ($package['source']['reference'] ?? $package['dist']['reference'] ?? null)) {
                throw new RuntimeException("Installed dependency differs from composer.lock for $name.");
            }
        }

        $hash = hash_init('sha256');
        foreach ($paths as $name) {
            hash_update($hash, $name."\0".$this->bytes($name));
        }
        $source = hash_final($hash);
        $settings = $this->settings();
        $digest = hash_hmac('sha256', "m8-v2\0".$source.$settings, config('app.key'));
        if (! hash_equals($stamp, $this->stamp($at))) {
            throw new RuntimeException('Source changed during verification.');
        }

        return compact('at', 'stamp', 'source', 'settings', 'digest');
    }
}
