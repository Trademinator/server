<?php

namespace App\Domain\Operations;

use App\Domain\Intelligence\AlgorithmRegistry;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class ServerOptionEditor
{
    public static function change(array $before, string $key, mixed $input, bool $reset, ?string $actor, array $policy): array
    {
        [, $groups] = ServerOptions::resolve([]);
        $defaults = array_merge(...array_values($groups));
        if (! array_key_exists($key, $defaults) || ($key === 'NEWS_BASELINE' && isset($policy['news_baseline']))) {
            throw ValidationException::withMessages(['key' => 'Choose an editable Server setting.']);
        }
        $owners = self::owners($before);
        if ($actor === null) {
            abort_unless(app()->runningInConsole() && $key === 'OWNER_UUID' && ! $reset && $owners === [], 403);
        } else {
            abort_unless(in_array(strtolower($actor), $owners, true), 403);
        }

        $after = $before;
        if ($reset) {
            unset($after[$key]);
        } else {
            $after[$key] = self::parse($key, $input, $defaults[$key]);
        }
        if (in_array($key, ['OWNER_UUID', 'OWNER_UUIDS'], true)) {
            $ids = self::owners($after);
            if ($actor !== null && ! in_array(strtolower($actor), $ids, true)) {
                throw ValidationException::withMessages(['value' => 'Keep your own verified owner account in the list.']);
            }
            $new = array_diff($ids, $owners);
            if ($new && User::query()->whereIn('user_id', $new)->whereNotNull('email_verified_at')->whereNull('suspended_at')->count() !== count($new)) {
                throw ValidationException::withMessages(['value' => 'New owners must be active users with verified email addresses.']);
            }
        }
        ServerOptionRules::checkRelations($key, $after + $defaults);
        [$config] = ServerOptions::resolve($after);
        $ops = $config['operations'];
        try {
            TrustedProxyConfiguration::assertSafeForProduction(($key === 'TRUSTED_PROXIES' && $ops['trusted_proxies'] !== []) || $ops['reverse_proxy_enabled'], $ops['trusted_proxies']);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['value' => $e->getMessage()]);
        }
        if (config('platform.distributed') && $config['commercial']['cache_store'] !== 'redis') {
            throw ValidationException::withMessages(['value' => 'Distributed commercial operations require Redis.']);
        }

        return $after;
    }

    public static function owners(array $values): array
    {
        $ids = [$values['OWNER_UUID'] ?? '', ...explode(',', (string) ($values['OWNER_UUIDS'] ?? ''))];

        return array_values(array_unique(array_filter(array_map(fn ($id) => strtolower(trim($id)), $ids), Str::isUuid(...))));
    }

    private static function parse(string $key, mixed $input, mixed $default): mixed
    {
        $invalid = fn () => throw ValidationException::withMessages(['value' => 'Enter a valid value for '.$key.'.']);
        if (! is_string($input) || trim($input) === '' || strlen($input) > 8192 || preg_match('/[\x00-\x1f]/', $input)) {
            $invalid();
        }
        if (is_bool($default) || $key === 'REVERSE_PROXY_ENABLED') {
            return match ($input) {
                'true', '1' => true,
                'false', '0' => false,
                default => $invalid(),
            };
        }

        $choices = ServerOptionRules::choices($key, $default);
        if ($choices && ! in_array($input, $choices, true)) {
            $invalid();
        }
        $pattern = ServerOptionRules::pattern($key);
        if ($pattern && ! preg_match('~^'.$pattern.'$~D', $input)) {
            $invalid();
        }
        if ($key === 'OWNER_QUEUE_CONNECTIONS' && array_diff(array_map('trim', explode(',', $input)), array_keys(config('queue.connections')))) {
            $invalid();
        }
        if ($bounds = ServerOptionRules::bounds($key, $default)) {
            [$min, $max] = $bounds;
            $decimal = ServerOptionRules::decimal($key, $default);
            $syntax = $decimal ? '/^\d{1,12}(?:\.\d{1,12})?$/D' : '/^\d{1,12}$/D';
            if (! preg_match($syntax, $input) || $input < $min || $input > $max) {
                $type = $decimal ? 'a number' : 'a whole number';
                throw ValidationException::withMessages(['value' => "Enter $type between $min and $max for $key."]);
            }

            return $decimal ? (float) $input : (int) $input;
        }

        if (in_array($key, ['SCHEDULED_ETH_RPC', 'SCHEDULED_BTC_RPC'], true) && $input === 'false') {
            return false;
        }
        if (in_array($key, ['OWNER_UUID', 'OWNER_UUIDS', 'HUMAN_TRAINING_TRAINER_UUIDS', 'NEWS_PILOTS'], true)) {
            $ids = array_map('trim', explode(',', $input));
            if (($key === 'OWNER_UUID' && count($ids) !== 1) || ! array_all($ids, fn ($id) => Str::isUuid($id))) {
                $invalid();
            }

            return strtolower(implode(',', $ids));
        }
        if (str_ends_with($key, '_ALGORITHM')) {
            $target = $key === 'INTELLIGENCE_ACTION_ALGORITHM' ? 'action' : 'outcome';
            if (! AlgorithmRegistry::current()->supportsProduction($target, $input)) {
                $invalid();
            }
        }
        if (str_ends_with($key, '_PATH') && (! str_starts_with($input, '/') || trim($input, '/') === '' || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $input))) {
            $invalid();
        }
        if ($key === 'APP_LOGO_URL' && preg_match('~^/(?!/)[a-zA-Z0-9_./-]+$~D', $input)) {
            return $input;
        }
        if (str_ends_with($key, '_URL') || str_ends_with($key, '_RPC') || $key === 'SCHEDULED_DISCOVERY_FEEDS') {
            foreach ($key === 'SCHEDULED_DISCOVERY_FEEDS' ? explode(',', $input) : [$input] as $url) {
                if (! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
                    $invalid();
                }
            }
        }
        if ($key === 'CLIENT_PAPER_INITIAL_QUOTE' && ! preg_match('/[1-9]/', $input)) {
            $invalid();
        }

        return $input;
    }
}
