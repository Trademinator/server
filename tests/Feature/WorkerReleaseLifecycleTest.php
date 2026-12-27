<?php

use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

it('ends the worker before polling when its distributed release cannot be verified', function () {
    $directory = sys_get_temp_dir().'/worker-release-'.Str::uuid();
    app()->useStoragePath($directory);
    File::makeDirectory(storage_path('framework'), 0700, true);
    config(['platform.distributed' => true]);
    $polled = false;
    Event::listen(Looping::class, function () use (&$polled): void {
        $polled = true;
        throw new LogicException('Worker continued past the release check.');
    });

    try {
        expect(fn () => app('queue.worker')->daemon('redis', 'signals', new WorkerOptions))
            ->toThrow(RuntimeException::class, 'Run trademinator:platform check on this node.');
        expect($polled)->toBeFalse();
    } finally {
        File::deleteDirectory($directory);
    }
});

it('keeps standalone workers independent of distributed release certificates', function () {
    config(['platform.distributed' => false]);

    expect(Event::until(new Looping('database', 'default', new WorkerOptions)))->toBeNull();
});
