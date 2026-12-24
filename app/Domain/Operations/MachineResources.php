<?php

namespace App\Domain\Operations;

final class MachineResources
{
    private static function read(string $path): string
    {
        return trim((string) @file_get_contents($path));
    }

    public static function countList(string $list): int
    {
        $count = 0;
        foreach (explode(',', $list) as $part) {
            if (preg_match('/^(\d+)(?:-(\d+))?$/D', $part, $m)) {
                $count += max(0, (int) ($m[2] ?? $m[1]) - (int) $m[1] + 1);
            }
        }

        return $count;
    }

    // Walk visible ancestors as a parent slice can impose a tighter limit.
    public static function limits(string $root, string $relative, float $cores, int $total, int $free): array
    {
        $path = $root;
        $dirs = [$path];
        foreach (explode('/', trim($relative, '/')) as $name) {
            if ($name === '' || $name === '.' || $name === '..') {
                continue;
            }
            $dirs[] = $path .= '/'.$name;
        }
        $pressure = 0.;
        foreach ($dirs as $dir) {
            $effective = self::read("$dir/cpuset.cpus.effective");
            $cpus = self::countList($effective !== '' ? $effective : self::read("$dir/cpuset.cpus"));
            if ($cpus) {
                $cores = min($cores, $cpus);
            }
            [$quota,$period] = array_pad(explode(' ', self::read("$dir/cpu.max")), 2, null);
            if (! $quota) {
                $quota = self::read("$dir/cpu.cfs_quota_us");
                $period = self::read("$dir/cpu.cfs_period_us");
            }
            if (is_numeric($quota) && $quota > 0 && (int) $period > 0) {
                $cores = min($cores, $quota / $period);
            }
            $cap = self::read("$dir/memory.max") ?: self::read("$dir/memory.limit_in_bytes");
            $used = self::read("$dir/memory.current");
            if ($used === '') {
                $used = self::read("$dir/memory.usage_in_bytes");
            }
            if (is_numeric($cap) && $cap >= 0) {
                $total = min($total, (int) $cap);
                if (is_numeric($used)) {
                    $free = min($free, max(0, (int) $cap - (int) $used));
                }
            }
            foreach (['cpu', 'memory'] as $resource) {
                if (preg_match('/some avg10=([\d.]+)/', self::read("$dir/$resource.pressure"), $m)) {
                    $pressure = max($pressure, (float) $m[1] / 100);
                }
            }
        }

        return [$cores, $total, $free, $pressure];
    }

    public static function sample(): array
    {
        $info = self::read('/proc/cpuinfo');
        $online = max(1, preg_match_all('/^processor\s*:/m', $info));
        preg_match('/Cpus_allowed_list:\s*(\S+)/', self::read('/proc/self/status'), $allowed);
        $cores = (float) min($online, self::countList($allowed[1] ?? '') ?: $online);
        $mem = self::read('/proc/meminfo');
        preg_match('/MemTotal:\s+(\d+)/', $mem, $t);
        preg_match('/MemAvailable:\s+(\d+)/', $mem, $a);
        $total = ($t[1] ?? 0) * 1024;
        $free = ($a[1] ?? 0) * 1024;
        $pressure = 0.;
        $groups = explode("\n", self::read('/proc/self/cgroup'));
        foreach ($groups as $line) {
            if (! preg_match('/^\d+:([^:]*):(.*)$/', $line, $m)) {
                continue;
            }
            foreach (explode(',', $m[1]) as $controller) {
                if (! in_array($controller, ['', 'cpu', 'cpuset', 'memory'], true)) {
                    continue;
                }
                $root = '/sys/fs/cgroup'.($controller === '' ? '' : '/'.$controller);
                if (! is_dir($root)) {
                    $root = '/sys/fs/cgroup/'.$m[1];
                }
                [$cores,$total,$free,$psi] = self::limits($root, $m[2], $cores, $total, $free);
                $pressure = max($pressure, $psi);
            }
        }
        $load = (sys_getloadavg()[0] ?? 0) / $online;
        if ($cores == (float) $online) {
            foreach (['cpu', 'memory'] as $type) {
                if (preg_match('/some avg10=([\d.]+)/', self::read("/proc/pressure/$type"), $m)) {
                    $pressure = max($pressure, (float) $m[1] / 100);
                }
            }
        }
        $memory = (int) floor($total / 1048576);
        $available = (int) floor($free / 1048576);
        $busy = $load >= .85 || $pressure >= .15 || ($memory && $available < max(256, $memory * .12));
        // Hardware identifiers only invalidate the local calibration. They never affect scores.
        preg_match('/^(?:model name|CPU part|Hardware)\s*:\s*(.+)$/m', $info, $id);
        $signature = hash('xxh128', json_encode([CapacityProbe::VERSION, $id[1] ?? '', php_uname('m'), $cores, $memory, PHP_VERSION, PHP_ZTS, PHP_INT_SIZE, phpversion('bcmath'), ini_get('opcache.enable_cli'), ini_get('opcache.jit'), config('platform.worker_resources.php')]));

        return compact('cores', 'memory', 'available', 'pressure', 'load', 'busy', 'signature');
    }

    public static function budget(array $resources, int $php, int $count): int
    {
        if (! $resources['memory']) {
            return min(1, $count);
        }

        // Leave room for the scheduler, OS and each PHP supervisor.
        return max(0, min($count, (int) floor(($resources['available'] - max(128, $resources['memory'] * .08)) / ($php + 64))));
    }

    public static function plan(array $jobs, int $php, array $resources, int $minute): array
    {
        $scheduler = array_intersect_key($jobs, ['scheduler' => true]);
        unset($jobs['scheduler']);
        $budget = self::budget($resources, $php, count($jobs));
        if ($budget >= count($jobs)) {
            return $scheduler + $jobs;
        }
        if (! $budget) {
            return $scheduler;
        }
        // Rotate admission so a tight budget cannot permanently exclude later pools.
        $offset = $minute % count($jobs);
        $ordered = array_slice($jobs, $offset, null, true) + array_slice($jobs, 0, $offset, true);

        return $scheduler + array_slice($ordered, 0, $budget, true);
    }
}
