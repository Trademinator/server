<?php

namespace App\Domain\Operations;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

final class PlatformRelease
{
    private ?string $verified = null;

    private const ROOTS = ['intelligence.path', 'research.path', 'archive.root', 'archive.portable_root'];

    public function __construct(private PlatformNode $node) {}

    private function fingerprint(): string
    {
        $locked = json_decode(file_get_contents(base_path('composer.lock')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($locked['packages'] as $package) {
            $name = $package['name'];
            if (! InstalledVersions::isInstalled($name) || InstalledVersions::getReference($name) !== ($package['source']['reference'] ?? $package['dist']['reference'] ?? null)) {
                throw new RuntimeException("Installed dependency differs from composer.lock for $name.");
            }
        }
        $files = ['composer.lock', 'composer.json', 'bootstrap/providers.php', 'bootstrap/app.php'];
        foreach (['app', 'routes', 'config', 'database/migrations'] as $directory) {
            foreach (File::allFiles(base_path($directory)) as $file) {
                if ($file->getExtension() === 'php') {
                    $files[] = $directory.'/'.$file->getRelativePathname();
                }
            }
        }
        sort($files);
        $hash = hash_init('sha256');
        hash_update($hash, PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.':'.PHP_INT_SIZE);
        foreach ($files as $file) {
            hash_update($hash, $file."\0".hash_file('sha256', base_path($file)));
        }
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
            hash_update($hash, json_encode($value, JSON_THROW_ON_ERROR)."\n");
        }

        return hash_hmac('sha256', hash_final($hash), config('app.key'));
    }

    private function localPath(): string
    {
        return storage_path('framework/m8-'.$this->node->hostname().'.json');
    }

    private function seal(string $token): string
    {
        return hash_hmac('sha256', json_encode([$token, $this->node->hostname(), config('platform.api_host'), config('platform.rpm'),
            array_map(fn ($key) => config($key), self::ROOTS), config('app.url'), filemtime(base_path('composer.lock')), filemtime(base_path('config/platform.php')), filemtime(base_path('vendor/composer/installed.php'))], JSON_THROW_ON_ERROR), config('app.key'));
    }

    private function roots(): array
    {
        return ! $this->node->has('web') && ! $this->node->has('scheduler') && ! $this->node->has('worker')
            ? ['intelligence.path'] : self::ROOTS;
    }

    private function verifyProof(string $key, string $token, bool $publish = false): void
    {
        $root = config($key);
        // A stat of a dormant autofs trigger can report the placeholder's
        // permissions. Traverse it first and pin the mount through the proof.
        $directory = is_string($root) && $root !== '' ? @opendir($root.'/.') : false;
        if ($directory === false) {
            throw new RuntimeException("Cannot open storage directory for $key. Check mount and permissions.");
        }
        try {
            clearstatcache(true, $root);
            if (! is_dir($root) || ! is_readable($root) || (($publish || $this->node->has('worker') || $this->node->has('scheduler')) && ! is_writable($root))) {
                throw new RuntimeException("Check mount and permissions for $key.");
            }
            $path = $root.'/.m8-'.str_replace('.', '-', $key);
            $proof = hash('sha256', $key.$token);
            if ($publish) {
                File::replace($path, $proof, 0640);
            }
            if (! is_readable($path) || ! hash_equals(hash('sha256', $proof), (string) hash_file('sha256', $path))) {
                throw new RuntimeException("Shared artifact proof failed for $key.");
            }
        } finally {
            closedir($directory);
        }
    }

    /**
     * Only cron entry points may join. A running worker must keep its original
     * release token and fail its claim fence if a newer release appears.
     */
    public function ensureJoined(): void
    {
        if (! $this->node->distributed() || $this->verified !== null) {
            $this->guard();

            return;
        }

        $token = app('redis')->connection()->get('m8:release');
        if (! is_string($token) || $token === '' || Cache::get('m8:release') !== $token) {
            throw new RuntimeException('No consistent published release. Waiting for rank 1 to publish.');
        }

        if ($this->matchesLocalRelease($token)) {
            $this->verified = $token;

            return;
        }

        // The scheduler and eight pool processes can arrive in the same second.
        $key = 'm8:auto-join:'.$this->node->hostname();
        Cache::lock($key, 300)->block(8, function () use ($key, $token): void {
            if ($this->matchesLocalRelease($token)) {
                $this->guard();

                return;
            }

            $cooldown = $key.':failed:'.hash('sha256', $token);
            if (Cache::has($cooldown)) {
                throw new RuntimeException('Automatic platform verification failed. Retrying on the next cron tick.');
            }
            try {
                $this->check();
            } catch (\Throwable $error) {
                Cache::put($cooldown, true, 20);
                throw $error;
            }
        });
    }

    private function matchesLocalRelease(string $token): bool
    {
        $local = $this->localRelease();

        return $local !== null && hash_equals($token, $local);
    }

    private function localRelease(): ?string
    {
        $local = json_decode(@file_get_contents($this->localPath()) ?: '{}', true);
        if (! is_string($local['token'] ?? null) || ! is_string($local['seal'] ?? null)
            || ! hash_equals($this->seal($local['token']), $local['seal'])) {
            return null;
        }

        return $local['token'];
    }

    public function check(bool $publish = false): string
    {
        $this->node->validate();
        if ($publish) {
            return Cache::lock('m8:publish', 300)->block(1, fn () => $this->join(true));
        }

        return $this->join(false);
    }

    private function join(bool $publish): string
    {
        if (! $this->node->distributed() || ($publish && (! $this->node->has('scheduler') || (int) config('platform.rank') !== 1))) {
            throw new RuntimeException('Publishing requires multiple registered workers and scheduler rank 1.');
        }
        File::delete($this->localPath());
        $digest = $this->fingerprint();
        $redis = app('redis')->connection();
        $row = DB::table('platform_releases')->useWritePdo()->find(1);
        $nonce = $publish ? bin2hex(random_bytes(16)) : ($row->nonce ?? '');
        if (! $publish && ($nonce === '' || ! hash_equals($digest, $row->digest))) {
            throw new RuntimeException('Database release, source, key or shared settings differ.');
        }
        $token = $nonce.':'.$digest;
        foreach ($this->roots() as $key) {
            $this->verifyProof($key, $token, $publish);
        }
        if ($publish) {
            DB::table('platform_releases')->updateOrInsert(['id' => 1], compact('digest', 'nonce'));
            Cache::forever('m8:release', $token);
            $redis->set('m8:release', $token);
        }
        if (Cache::get('m8:release') !== $token || $redis->get('m8:release') !== $token) {
            throw new RuntimeException('Redis queue or cache namespace mismatch.');
        }
        $lock = Cache::lock('m8:probe:'.$this->node->hostname(), 15);
        if (! $lock->get()) {
            throw new RuntimeException('Shared lock unavailable.');
        }
        try {
            File::replace($this->localPath(), json_encode(['token' => $token, 'seal' => $this->seal($token)], JSON_THROW_ON_ERROR), 0600);
            $this->verified = null;
            $this->ready();
        } finally {
            $lock->release();
        }

        return substr($digest, 0, 12);
    }

    public function ready(): void
    {
        $this->guard();
        if (! $this->node->distributed()) {
            return;
        }
        $row = DB::table('platform_releases')->useWritePdo()->find(1);
        if (! $row || $row->nonce.':'.$row->digest !== $this->verified) {
            throw new RuntimeException('SQL release is unavailable or out of date.');
        }
        foreach ($this->roots() as $key) {
            $this->verifyProof($key, $this->verified);
        }
    }

    public function guard(): void
    {
        if (! $this->node->distributed()) {
            return;
        }
        if ($this->verified === null) {
            $this->verified = $this->localRelease() ?? throw new RuntimeException('Run trademinator:platform check on this node.');
        }
        if (app('redis')->connection()->get('m8:release') !== $this->verified || Cache::get('m8:release') !== $this->verified) {
            throw new RuntimeException('Release changed or shared coordination unavailable.');
        }
    }

    public function token(): string
    {
        return $this->verified ?? '';
    }

    public function version(): ?string
    {
        return $this->verified ? substr($this->verified, 33, 12) : null;
    }
}
