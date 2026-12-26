<?php

namespace App\Domain\Operations;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

final class PlatformRelease
{
    private ?string $verified = null;

    private const ROOTS = ['intelligence.path', 'research.path', 'archive.root', 'archive.portable_root'];

    public function __construct(private PlatformNode $node) {}

    private ?array $snapshot = null;

    private ?array $pinned = null;

    private bool $leader = false;

    private function fingerprint(): string
    {
        return (new ReleaseManifest)->measure()['digest'];
    }

    private function measure(): array
    {
        return $this->snapshot ??= (new ReleaseManifest)->measure();
    }

    private function localPath(): string
    {
        return storage_path('framework/m8-'.$this->node->hostname().'.json');
    }

    private function seal(string $token, array $snapshot): string
    {
        return hash_hmac('sha256', json_encode([2, $token, $snapshot, $this->node->hostname(), config('platform.api_host'),
            array_map(fn ($key) => config($key), self::ROOTS)], JSON_THROW_ON_ERROR), config('app.key'));
    }

    private function writeCertificate(string $token, array $snapshot): void
    {
        $seal = $this->seal($token, $snapshot);
        File::replace($this->localPath(), json_encode(compact('token', 'snapshot', 'seal'), JSON_THROW_ON_ERROR), 0600);
        $this->pinned = $snapshot;
    }

    public function launchProof(): string
    {
        return $this->verified && $this->pinned ? $this->seal($this->verified, $this->pinned) : '';
    }

    private function unchanged(array $snapshot): bool
    {
        return hash_equals($snapshot['stamp'], (new ReleaseManifest)->stamp($snapshot['at']));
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

        if (! $this->leader) {
            $this->snapshot = null;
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
                $this->verified = $token;
                $this->guard();

                return;
            }

            $cooldown = $key.':failed:'.hash('sha256', $token);
            if (Cache::has($cooldown)) {
                throw new RuntimeException('Automatic platform verification failed. Retrying on the next cron tick.');
            }
            try {
                $this->node->validate();
                $this->join(false);
            } catch (Throwable $error) {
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
        $snapshot = $local['snapshot'] ?? null;
        $token = $local['token'] ?? null;
        if (! is_string($token) || ! is_array($snapshot) || ! is_int($snapshot['at'] ?? null)
            || ! is_string($local['seal'] ?? null) || ! hash_equals($this->seal($token, $snapshot), $local['seal'])
            || ! hash_equals(substr($token, 33), $snapshot['digest'])) {
            return null;
        }

        $age = time() - $snapshot['at'];
        $child = hash_equals($local['seal'], (string) getenv('TRADEMINATOR_LAUNCH_PROOF'));
        if (! $this->leader && ($child || ! app()->runningInConsole()) && $age >= 0 && $age <= 65 && $this->unchanged($snapshot)) {
            $this->pinned = $snapshot;

            return $token;
        }
        // Independently started commands must verify bytes even with a valid seal.
        $current = $this->measure();
        if (! hash_equals($snapshot['digest'], $current['digest'])) {
            return null;
        }
        $this->pinned = $current;

        return $token;
    }

    public function operatorCheck(bool $publish): void
    {
        $start = hrtime(true);
        try {
            $this->check($publish);
        } catch (Throwable $error) {
            $report = $this->verify();
            $this->record($report['eligible'] ? 'JOIN_FAILED' : $report['reason'], $report['local'], $report['published'], $start);
            throw $error;
        }
        $this->record('OK', $this->pinned['digest'], $this->pinned['digest'], $start);
    }

    public function check(bool $publish = false): string
    {
        $this->node->validate();
        $this->snapshot = null;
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
        $snapshot = $this->measure();
        $digest = $snapshot['digest'];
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
            if (! $this->unchanged($snapshot)) {
                throw new RuntimeException('Source changed during publication.');
            }
            DB::transaction(function () use ($digest, $nonce, $snapshot) {
                DB::table('platform_releases')->updateOrInsert(['id' => 1], compact('digest', 'nonce'));
                DB::table('release_publications')->insert([
                    'hostname' => $this->node->hostname(), 'digest' => $digest,
                    'source' => $snapshot['source'], 'settings' => $snapshot['settings'], 'created_at' => now(),
                ]);
            });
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
            $this->writeCertificate($token, $snapshot);
            $this->verified = $token;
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
        if ($this->verified !== null && (! $this->pinned || ! $this->unchanged($this->pinned))) {
            throw new RuntimeException('Release changed on disk or in shared settings. Restart this process.');
        }
        if ($this->verified === null) {
            $this->snapshot = null;
            $this->verified = $this->localRelease() ?? throw new RuntimeException('Run trademinator:platform check on this node.');
        }
        if (app('redis')->connection()->get('m8:release') !== $this->verified || Cache::get('m8:release') !== $this->verified) {
            throw new RuntimeException('Release changed or shared coordination unavailable.');
        }
    }

    // Never join, publish, delete certificates or change coordination keys here.
    public function verify(): array
    {
        return $this->diagnose(null);
    }

    private function diagnose(?array $snapshot): array
    {
        $result = ['node' => $this->node->hostname(), 'local' => null, 'published' => null,
            'sql' => false, 'redis' => false, 'cache' => false, 'storage' => null, 'eligible' => false];
        $stage = 'SOURCE_UNAVAILABLE';
        try {
            $snapshot ??= (new ReleaseManifest)->measure();
            $result['local'] = $snapshot['digest'];
            if (! $this->node->distributed()) {
                return $result + ['reason' => 'STANDALONE'];
            }
            $stage = 'SQL_UNAVAILABLE';
            $row = DB::table('platform_releases')->useWritePdo()->find(1);
            if (! $row) {
                return $result + ['reason' => 'UNPUBLISHED'];
            }
            $result['published'] = $row->digest;
            $result['sql'] = hash_equals($row->digest, $snapshot['digest']);
            $token = $row->nonce.':'.$row->digest;
            $stage = 'REDIS_UNAVAILABLE';
            $result['redis'] = app('redis')->connection()->get('m8:release') === $token;
            $stage = 'CACHE_UNAVAILABLE';
            $result['cache'] = Cache::get('m8:release') === $token;
            if (! $result['sql']) {
                $stage = 'SQL_UNAVAILABLE';
                $history = DB::table('release_publications')->useWritePdo()->where('digest', $row->digest)->latest('id')->first();

                return $result + ['reason' => ! $history ? 'LEGACY_OR_UNKNOWN_RELEASE' :
                    ($history->source === $snapshot['source'] ? 'SETTINGS_MISMATCH' : 'SOURCE_MISMATCH')];
            }
            if (! $result['redis'] || ! $result['cache']) {
                return $result + ['reason' => 'COORDINATION_MISMATCH'];
            }
            $stage = 'SETTINGS_MISMATCH';
            $this->node->validate();
            $stage = 'STORAGE_MISMATCH';
            $result['storage'] = false;
            foreach ($this->roots() as $key) {
                $this->verifyProof($key, $token);
            }
            $result['storage'] = $result['eligible'] = true;

            return $result + ['reason' => 'OK'];
        } catch (Throwable $e) {
            return $result + ['reason' => $this->reason($e, $stage)];
        }
    }

    private function reason(Throwable $e, string $fallback): string
    {
        return match (true) {
            str_contains($e->getMessage(), 'dependency'), str_contains($e->getMessage(), 'composer.lock') => 'DEPENDENCY_MISMATCH',
            str_contains($e->getMessage(), 'training limits') => 'SETTINGS_MISMATCH',
            str_contains($e->getMessage(), 'storage'), str_contains($e->getMessage(), 'artifact proof') => 'STORAGE_MISMATCH',
            default => $fallback,
        };
    }

    public function cycle(): bool
    {
        if (! $this->node->distributed()) {
            return true;
        }
        $lock = fopen(storage_path('framework/m8-verification.lock'), 'c');
        if (! $lock) {
            throw new RuntimeException('Cannot open local verification lock.');
        }
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return false;
            }
            $start = hrtime(true);
            try {
                // Always measure in the parent, even if it inherited a launch proof.
                $this->leader = true;
                $this->snapshot = null;
                $this->snapshot = (new ReleaseManifest)->measure();
                $this->ensureJoined();
                $this->ready();
                $this->writeCertificate($this->verified, $this->pinned);
                $this->record('OK', $this->pinned['digest'], $this->pinned['digest'], $start);

                return true;
            } catch (Throwable $error) {
                $report = $this->diagnose($this->snapshot);
                $reason = $report['eligible'] ? $this->reason($error, 'JOIN_FAILED') : $report['reason'];
                $log = $this->record($reason, $report['local'], $report['published'], $start);
                if ($log) {
                    throw new RuntimeException('Release verification failed: '.$reason.'. Run trademinator:platform verify.');
                }

                return false;
            }
        } finally {
            $this->leader = false;
            fclose($lock);
        }
    }

    private function record(string $reason, ?string $local, ?string $published, int $start): bool
    {
        $host = $this->node->hostname();
        $data = ['hostname' => $host, 'local_digest' => $local, 'published_digest' => $published,
            'reason' => $reason, 'duration_ms' => (int) round((hrtime(true) - $start) / 1000000), 'checked_at' => now()];
        if ($reason === 'OK') {
            $data += ['verified_digest' => $local, 'verified_at' => now()];
        }
        DB::table('release_verifications')->upsert([$data], ['hostname'], array_diff(array_keys($data), ['hostname']));
        $redis = app('redis')->connection();
        $key = 'm8:verification:'.$host;
        $redis->setex($key, 180, json_encode($data, JSON_THROW_ON_ERROR));
        if ($reason === 'OK') {
            $redis->del($key.':warning');

            return true;
        }

        return (bool) $redis->eval(<<<'LUA'
if redis.call('get',KEYS[1]) == ARGV[1] then return 0 end
redis.call('set',KEYS[1],ARGV[1],'EX',900)
return 1
LUA, 1, $key.':warning', $reason);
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
