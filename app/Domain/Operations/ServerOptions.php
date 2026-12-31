<?php

namespace App\Domain\Operations;

use Dotenv\Dotenv;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Crypt;

final class ServerOptions
{
    private const GROUPS = [
        'archive', 'candle_period', 'client', 'commercial', 'dashboard', 'features', 'gdelt',
        'history_backfill', 'human_training', 'lead_lag', 'research', 'intelligence',
        'market_data', 'news', 'operations', 'scheduled', 'signal_memory',
    ];

    public const PRIVATE_FIELDS = [
        'COINGECKO_API_KEY', 'SCHEDULED_ETH_RPC', 'SCHEDULED_BTC_RPC',
        'SCHEDULED_DISCOVERY_FEEDS', 'GDELT_LASTUPDATE_URL',
    ];

    private array $defaults = [];

    public function __construct(
        private readonly array $values = [],
        public readonly ?string $queue = null,
        public readonly ?string $cache = null,
    ) {}

    /** The same config expressions supply defaults, the editor catalogue and the runtime projection. */
    public function __invoke(string $key, mixed $default = null): mixed
    {
        $this->defaults[$key] = $default;

        return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
    }

    public function branding(): array
    {
        return [
            'repository_url' => $this('APP_REPOSITORY_URL', 'https://github.com/Trademinator/trader-server'),
            'logo_url' => $this('APP_LOGO_URL'),
        ];
    }

    public static function resolve(array $values): array
    {
        $option = new self($values, config('queue.default'), config('cache.ticker_fallback', 'redis'));
        $config = [];
        foreach ($option->branding() as $name => $value) {
            $config['app.'.$name] = $value;
        }
        $fields = ['branding' => $option->defaults];
        foreach (self::GROUPS as $group) {
            $option->defaults = [];
            $config[$group] = (static function (string $group, self $option): array {
                return require config_path($group.'.php');
            })($group, $option);
            // Intelligence also includes the training inputs declared by earlier groups.
            $fields[$group] = array_diff_key($option->defaults, ...array_values($fields));
        }

        return [$config, $fields];
    }

    /** Migrations run even when config:cache skipped Dotenv during bootstrap. */
    public static function loadLegacyEnvironment(): void
    {
        if (app()->configurationIsCached()) {
            Dotenv::create(Env::getRepository(), app()->environmentPath(), app()->environmentFile())->safeLoad();
        }
    }

    public static function legacy(): array
    {
        self::loadLegacyEnvironment();
        [, $groups] = self::resolve([]);
        $values = [];
        foreach (array_merge(...array_values($groups)) as $key => $default) {
            if (Env::getRepository()->has($key)) {
                $values[$key] = Env::get($key);
            }
        }

        return $values;
    }

    public static function seal(array $values): string
    {
        return Crypt::encryptString(json_encode($values, JSON_THROW_ON_ERROR));
    }

    public static function open(string $sealed): array
    {
        return json_decode(Crypt::decryptString($sealed), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function apply(string $sealed): void
    {
        [$config] = self::resolve(self::open($sealed));
        config($config);
    }
}
