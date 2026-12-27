<?php

namespace App\Domain\News;

use App\Domain\Operations\MachineResources;
use App\Domain\Operations\PlatformNode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class NewsCapacity
{
    public const SIZES = ['XS' => [100, 100], 'S' => [500, 500], 'M' => [1000, 1000], 'L' => [5000, 2000], 'XL' => [10000, 5000], 'XXL' => [10000, 7000]];

    public static function node(): string
    {
        return app(PlatformNode::class)->hostname();
    }

    public static function signature(): string
    {
        return hash('sha256', json_encode([MachineResources::sample()['signature'], NewsFeatures::VERSION, phpversion('tensor'),
            hash_file('sha256', __DIR__.'/NewsLearner.php'), config('news.benchmark_mb')], JSON_THROW_ON_ERROR));
    }

    private static function profiles(string $algorithm, int $rows, int $dimensions): Builder
    {
        return DB::table('news_profiles')->where(['algorithm' => $algorithm, 'passed' => true])->where('created_at', '>=', now()->subDays(30))
            ->where('samples', '>=', $rows)->where('dimensions', '>=', $dimensions);
    }

    public static function available(string $algorithm, int $rows, int $dimensions): bool
    {
        return self::profiles($algorithm, $rows, $dimensions)->exists();
    }

    public static function allows(string $algorithm, int $rows, int $dimensions): bool
    {
        $resources = MachineResources::sample();

        return ! $resources['busy'] && $resources['available'] > config('news.benchmark_mb') && self::profiles($algorithm, $rows, $dimensions)
            ->where('node', self::node())->where('signature', self::signature())->exists();
    }
}
