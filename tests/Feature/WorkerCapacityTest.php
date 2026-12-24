<?php

use App\Domain\Operations\CapacityProbe;
use App\Domain\Operations\MachineResources;
use App\Domain\Operations\PlatformRegistry;
use App\Domain\Operations\WorkerCapacity;
use App\Domain\Operations\WorkloadProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

it('anchors all eight kernels to a fixed reference and rejects unstable measurements', function () {
    $reference = array_map(fn ($pair) => $pair[0], CapacityProbe::REFERENCE);
    expect(array_sum(array_column(CapacityProbe::REFERENCE, 1)))->toBe(100)
        ->and(array_keys(CapacityProbe::unit()))->toBe(array_keys($reference));
    $double = array_map(fn ($n) => $n * 2, $reference);
    expect(CapacityProbe::evaluate([$reference, $double, $reference])['speed'])->toBe(1.0)
        ->and(CapacityProbe::evaluate([$double, $double, $reference])['speed'])->toBe(.5)
        ->and(fn () => CapacityProbe::evaluate([$reference, $double, array_map(fn ($n) => $n * 4, $reference)]))->toThrow(RuntimeException::class, 'Unstable');
    expect(WorkerCapacity::grade(.96))->toBe(3)->and(WorkerCapacity::grade(.96, 2))->toBe(2)
        ->and(WorkerCapacity::grade(.92, 3))->toBe(3)->and(WorkerCapacity::grade(.84, 3))->toBe(2)
        ->and(WorkerCapacity::grade(2.2, 4))->toBe(5);
});

it('recalibrates changed hosts and stale or requested baselines only while idle', function () {
    $state = ['signature' => 'a', 'at' => time(), 'provisional' => false];
    $idle = ['signature' => 'a', 'busy' => false];
    expect(WorkerCapacity::due([], $idle, false))->toBeTrue()
        ->and(WorkerCapacity::due($state, $idle, false))->toBeFalse()
        ->and(WorkerCapacity::due($state, $idle, true))->toBeTrue()
        ->and(WorkerCapacity::due($state, ['busy' => true] + $idle, true))->toBeFalse()
        ->and(WorkerCapacity::due($state, ['signature' => 'b'] + $idle, false))->toBeTrue()
        ->and(WorkerCapacity::due(['at' => time() - 604801] + $state, $idle, false))->toBeTrue()
        ->and(WorkerCapacity::due(['at' => time() - 301, 'provisional' => true] + $state, $idle, false))->toBeTrue();
});

it('respects nested quotas, CPU zero, memory headroom and rotating admission', function () {
    $tmp = sys_get_temp_dir().'/capacity-'.Str::uuid();
    File::makeDirectory("$tmp/worker", 0700, true);
    try {
        file_put_contents("$tmp/cpu.max", '150000 100000');
        file_put_contents("$tmp/worker/cpu.max", 'max 100000');
        file_put_contents("$tmp/memory.max", '8000');
        file_put_contents("$tmp/memory.current", '6000');
        file_put_contents("$tmp/worker/cpu.pressure", 'some avg10=22.00');
        expect(MachineResources::countList('0-3,5,9-10'))->toBe(7)
            ->and(MachineResources::limits($tmp, '/worker', 12, 10000, 9000))->toBe([1.5, 8000, 2000, .22]);
        file_put_contents("$tmp/worker/cpuset.cpus.effective", '0');
        expect(MachineResources::limits($tmp, '/worker', 12, 10000, 9000)[0])->toBe(1);
        file_put_contents("$tmp/worker/cpu.cfs_quota_us", '50000');
        file_put_contents("$tmp/worker/cpu.cfs_period_us", '100000');
        unlink("$tmp/worker/cpu.max");
        expect(MachineResources::limits($tmp, '/worker', 12, 10000, 9000)[0])->toBe(.5);
    } finally {
        File::deleteDirectory($tmp);
    }
    $jobs = ['scheduler' => [], 'signals' => [], 'features' => []];
    $low = ['memory' => 2048, 'available' => 1000];
    expect(array_keys(MachineResources::plan($jobs, 512, $low, 0)))->toBe(['scheduler', 'signals'])
        ->and(array_keys(MachineResources::plan($jobs, 512, $low, 1)))->toBe(['scheduler', 'features'])
        ->and(MachineResources::plan($jobs, 512, ['available' => 100] + $low, 0))->toBe(['scheduler' => []])
        ->and(MachineResources::plan($jobs, 512, ['available' => 1800] + $low, 0))->toBe($jobs);
});

it('separates future algorithm names, data sizes, feature widths and parameters', function () {
    $id = fn ($name, $rows, $width, $n) => WorkloadProfile::tournament($name, 'action', 'v', ['split_sha256' => 's', 'train' => range(1, $rows), 'test' => [0]], ['rows' => [['vector' => range(1, $width)]]], ['splits' => ['s' => ['parameters' => ['k' => $n]]]]);
    expect(array_unique([$id('new', 100, 4, 5), $id('new', 500, 4, 5), $id('new', 100, 5, 5), $id('new', 100, 4, 7), $id('tree', 100, 4, 5)]))->toHaveCount(5);
});

it('queues an audited owner request for an existing worker without changing its grants', function () {
    config(['queue_management.workers.hostname' => 'tortulio']);
    $registry = app(PlatformRegistry::class);
    $registry->load(true);
    $revision = $registry->snapshot()['revision'];
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $path = '/owner/queue-backlog/benchmark';
    $this->actingAs(User::factory()->create())->postJson($path, ['host' => 'tortulio'])->assertForbidden();
    $this->actingAs($owner)->postJson($path, ['host' => 'absent'])->assertNotFound();
    $this->post($path, ['host' => 'tortulio'])->assertRedirect();
    expect(DB::table('platform_nodes')->where('hostname','tortulio')->value('benchmark_request'))->not->toBeNull()
        ->and($registry->snapshot()['revision'])->toBe($revision);
    $this->get('/owner/queue-backlog')->assertOk()->assertSee('Request benchmark for tortulio')->assertSee('Requested');
    $this->assertDatabaseHas('worker_policy_changes',['operation' => 'benchmark-request', 'hostname' => 'tortulio']);
});
