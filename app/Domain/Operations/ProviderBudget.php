<?php

namespace App\Domain\Operations;

use App\Domain\News\NewsBudget;
use App\Domain\News\NewsMetrics;
use ccxt\Exchange;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

final class ProviderBudget
{
    public function limits(): array
    {
        $limits = [];
        foreach (explode(',', config('platform.rpm')) as $item) {
            if (! preg_match('/^([a-z0-9_-]+)=([1-9][0-9]{0,4})$/D', trim($item), $matches) || isset($limits[$matches[1]])) {
                throw new RuntimeException('Invalid or duplicate platform rate limit.');
            }
            $limits[$matches[1]] = (int) $matches[2];
        }
        if (array_diff(['exchange', 'coingecko', 'gdelt', 'kraken-assets', 'stripe', 'paypal'], array_keys($limits))) {
            throw new RuntimeException('Missing required platform rate limit provider.');
        }

        return $limits;
    }

    public function request(RequestInterface $request): RequestInterface
    {
        $host = strtolower($request->getUri()->getHost());
        foreach (['coingecko.com' => 'coingecko', 'gdeltproject.org' => 'gdelt', 'assets.kraken.com' => 'kraken-assets', 'stripe.com' => 'stripe', 'paypal.com' => 'paypal'] as $domain => $provider) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                $this->pace($provider);
                break;
            }
        }

        return $request;
    }

    // CCXT invokes this hook for every physical fetch, including pagination.
    // Preserve any configured URL proxy and never retain the URL or credentials.
    public function attach(Exchange $client): Exchange
    {
        if (! config('platform.distributed') && ! NewsBudget::active()) {
            return $client;
        }
        $id = strtolower($client->id);
        $existing = [];
        foreach (['proxyUrl', 'proxy_url', 'proxyUrlCallback', 'proxy_url_callback', 'proxy'] as $key) {
            if ($client->$key !== null) {
                $existing[] = $client->$key;
                $client->$key = null;
            }
        }
        if (count($existing) > 1) {
            throw new RuntimeException('Conflicting CCXT proxy settings.');
        }
        $proxy = $existing[0] ?? null;
        $client->proxyUrlCallback = function (...$args) use ($id, $proxy) {
            NewsBudget::consume($id);
            NewsMetrics::hit('provider');
            if (config('platform.distributed')) {
                $this->pace('exchange-'.$id);
            }

            return ! is_string($proxy) && is_callable($proxy) ? $proxy(...$args) : $proxy;
        };

        return $client;
    }

    public function waitMilliseconds(string $provider): int
    {
        $limits = $this->limits();
        $interval = (int) ceil(60000 / ($limits[$provider] ?? $limits['exchange']));

        $wait = app('redis')->connection()->eval(<<<'LUA'
local t = redis.call('time')
local now = t[1]*1000 + math.floor(t[2]/1000)
local wait = tonumber(redis.call('get',KEYS[1]) or '0') - now
if wait > 0 then return wait end
redis.call('psetex',KEYS[1],ARGV[1]*2,now+ARGV[1])
return 0
LUA, 1, 'm8:pace:'.$provider, $interval);
        if (! is_int($wait) || $wait < 0) {
            throw new RuntimeException('Shared provider coordination unavailable.');
        }

        return $wait;
    }

    public function pace(string $provider): void
    {
        $deadline = hrtime(true) + (app()->runningInConsole() ? 15000000000 : 2000000000);
        while (($wait = $this->waitMilliseconds($provider)) > 0) {
            if (hrtime(true) + $wait * 1000000 > $deadline) {
                throw new RuntimeException('Shared provider rate budget exhausted.');
            }
            usleep(($wait + random_int(1, 25)) * 1000);
        }
    }
}
