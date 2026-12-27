<?php

namespace App\Domain\News;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class NewsBudget
{
    private static bool $active = false;

    private static bool $limited = false;

    public static function exhausted(): bool
    {
        return self::$limited;
    }

    public static function run(callable $callback): mixed
    {
        self::$active = true;
        self::$limited = false;
        try {
            return $callback();
        } finally {
            self::$active = false;
        }
    }

    public static function active(): bool
    {
        return self::$active;
    }

    public static function consume(string $venue): void
    {
        if (! self::$active) {
            return;
        }
        $key = 'news:requests:'.$venue.':'.intdiv(time(), 60);
        Cache::add($key, 0, 120);
        if (Cache::increment($key) > 6) {
            self::$limited = true;
            throw new RuntimeException('News budget exhausted');
        }
        NewsMetrics::hit('news_exchange');
    }
}
