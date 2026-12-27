<?php

namespace App\Domain\News;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class BlockTracker
{
    public function __construct(private ScheduledEvents $events) {}

    public function refresh(): array
    {
        $chains = [];
        foreach (config('scheduled.chains') as $asset => $endpoint) {
            $state = ['checked_at' => now()->timestamp, 'status' => 'unavailable', 'tracked' => 0, 'updated' => 0, 'waiting' => 0];
            try {
                $eth = $asset === 'ETH';
                if ($eth) {
                    if ($this->rpc($endpoint, 'eth_chainId') !== '0x1') {
                        throw new RuntimeException('Wrong chain');
                    }
                    $head = $this->ethereum($endpoint, 'latest');
                } elseif ($asset === 'BTC') {
                    $data = $this->rpc($endpoint, 'getblockchaininfo');
                    if (($data['chain'] ?? null) !== 'main' || ($data['initialblockdownload'] ?? true) !== false) {
                        throw new RuntimeException('Wrong chain or syncing');
                    }
                    $head = ['height' => $data['blocks'] ?? null, 'time' => $data['time'] ?? null];
                } else {
                    throw new RuntimeException('Unsupported chain');
                }
                if (! is_int($head['height']) || $head['height'] < 1 || ! is_int($head['time']) || $head['time'] < now()->timestamp - ($eth ? 300 : 7200) || $head['time'] > now()->timestamp + ($eth ? 60 : 7200)) {
                    throw new RuntimeException('Invalid or stale head');
                }
                $state['status'] = 'ok';
                $state += $head;
                $finalized = null;
                $deadline = microtime(true) + 45;
                $rows = DB::table('scheduled_revisions')->where('current', true)->where('notice->height', '>', 0)->orderBy('id')->get(['id', 'notice']);
                foreach ($rows as $row) {
                    $n = json_decode($row->notice, true, flags: JSON_THROW_ON_ERROR);
                    if (($n['chain'] ?? null) !== $asset || ($n['cancelled'] ?? false) || ($n['executed'] ?? false) || (($n['postponed'] ?? false) && empty($n['date']))) {
                        continue;
                    }
                    $state['tracked']++;
                    $target = (int) $n['height'];
                    if ($target < 1 || microtime(true) > $deadline) {
                        $state['status'] = 'partial';

                        continue;
                    }
                    try {
                        if ($target > $head['height']) {
                            $seconds = ($target - $head['height']) * ($eth ? 12 : 600);
                            $ts = ($eth ? $head['time'] : now()->timestamp) + $seconds;
                            if ($ts <= now()->timestamp) {
                                $ts = now()->timestamp + 12;
                            }
                            if ($n['start'] && abs($ts - $n['start']) < max(60, $seconds * 0.01) && $n['start'] > now()->timestamp) {
                                continue;
                            }
                        } else {
                            if ($eth) {
                                $finalized ??= $this->ethereum($endpoint, 'finalized')['height'];
                                if ($finalized > $head['height']) {
                                    throw new RuntimeException('Inconsistent finalized head');
                                }
                                if ($target > $finalized) {
                                    $state['waiting']++;

                                    continue;
                                }
                                $block = $this->ethereum($endpoint, '0x'.dechex($target));
                            } else {
                                if ($head['height'] - $target < 5) {
                                    $state['waiting']++;

                                    continue;
                                }
                                $hash = $this->rpc($endpoint, 'getblockhash', [$target]);
                                if (! is_string($hash) || ! preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                                    throw new RuntimeException('Invalid block hash');
                                }
                                $block = $this->rpc($endpoint, 'getblockheader', [$hash]);
                                if (($block['hash'] ?? null) !== $hash || ! is_int($block['confirmations'] ?? null) || $block['confirmations'] < 6) {
                                    throw new RuntimeException('Unconfirmed block');
                                }
                            }
                            $ts = $block['time'] ?? null;
                            if (($block['height'] ?? null) !== $target || ! is_int($ts) || $ts < 1 || $ts > now()->timestamp) {
                                throw new RuntimeException('Invalid target header');
                            }
                            $n['executed'] = true;
                            $n['block_hash'] = $block['hash'];
                        }
                        $n['estimate'] = true;
                        $n['date'] = gmdate('c', $ts);
                        if ($this->events->record($n) !== $row->id) {
                            $state['updated']++;
                        }
                    } catch (Throwable) {
                        $state['status'] = 'partial';
                    }
                }
            } catch (Throwable) {
                // Never log request URLs, credentials, or response bodies.
                $state['status'] = 'unavailable';
            }
            $chains[$asset] = $state;
        }
        Cache::put('scheduled:block-health', $chains, 900);

        return $chains;
    }

    private function ethereum(string $endpoint, string $tag): array
    {
        $block = $this->rpc($endpoint, 'eth_getBlockByNumber', [$tag, false]);
        $hash = $block['hash'] ?? null;
        if (! is_string($hash) || ! preg_match('/^0x[a-f0-9]{64}$/D', $hash)) {
            throw new RuntimeException('Invalid Ethereum block');
        }

        return ['height' => $this->quantity($block['number'] ?? null), 'time' => $this->quantity($block['timestamp'] ?? null), 'hash' => $hash];
    }

    private function quantity(mixed $value): int
    {
        if (! is_string($value) || ! preg_match('/^0x[0-9a-f]{1,15}$/D', $value)) {
            throw new RuntimeException('Invalid Ethereum quantity');
        }

        return hexdec($value);
    }

    private function rpc(string $endpoint, string $method, array $params = []): mixed
    {
        $payload = Http::withoutRedirecting()->connectTimeout(3)->timeout(7)->post($endpoint, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])->throw()->json();
        if (($payload['id'] ?? null) !== 1 || isset($payload['error']) || ! isset($payload['result'])) {
            throw new RuntimeException('Invalid RPC response');
        }

        return $payload['result'];
    }
}
