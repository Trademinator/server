<?php

namespace App\Domain\News;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class IntakeHttp
{
    public static function url(string $raw, ?string $base = null): string
    {
        $raw = trim($raw);
        if (preg_match('/[\x00-\x20\\\\]/', $raw) || strlen($raw) > 2000) {
            throw new RuntimeException('Invalid URL');
        }
        $url = new Uri($raw);
        if ($base) {
            $url = UriResolver::resolve(new Uri($base), $url);
        }
        $host = $url->getHost();
        if (preg_match('/(^|\.)(twitter\.com|facebook\.com|x\.com|reddit\.com|instagram\.com|t\.me|youtube\.com|linkedin\.com|tiktok\.com|telegram\.org|discord\.com|bsky\.app|threads\.net)$/D', $host)) {
            throw new RuntimeException('Social source');
        }
        if (! in_array($url->getScheme(), ['http', 'https'], true) || $url->getPort() || $url->getUserInfo() ||
            ! preg_match('/^[a-z0-9.-]+\.[a-z]{2,63}$/D', $host) || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ||
            preg_match('/\.(internal|local|onion|test|localhost|home|lan|arpa)$/D', $host)) {
            throw new RuntimeException('Non-public destination');
        }
        $params = array_filter(explode('&', $url->getQuery()), fn ($v) => ! preg_match('/^(utm_\w+|gclid|fbclid)=/i', $v));

        return (string) $url->withFragment('')->withQuery(implode('&', $params));
    }

    private function robots(string $url): void
    {
        $uri = new Uri($url);
        $base = $uri->getScheme().'://'.$uri->getHost();
        $key = 'robots:'.hash('sha256', $base);
        $text = Cache::remember($key, 3600, function () use ($base) {
            $r = $this->get($base.'/robots.txt', [], true);
            if (in_array($r['status'], [404, 410], true)) {
                return ' ';
            }
            if ($r['status'] !== 200) {
                throw new RuntimeException('Robots unavailable');
            }

            return $r['body'];
        });
        if (! self::allowsPath($url, $text)) {
            throw new RuntimeException('Robots restricted', 403);
        }
    }

    public static function allowsPath(string $url, string $text): bool
    {
        $uri = new Uri($url);
        $applies = false;
        $rules = [];
        foreach (preg_split('/\R/', $text) as $line) {
            if (! preg_match('/^\s*(user-agent|disallow|allow):\s*([^#\s]+)/i', $line, $m)) {
                continue;
            }
            if (strtolower($m[1]) === 'user-agent') {
                $applies = in_array(strtolower($m[2]), ['*', 'trademinator'], true);
            } elseif ($applies && str_starts_with($m[2], '/')) {
                $pattern = str_replace(['\*', '\$'], ['.*', '$'], preg_quote($m[2], '~'));
                if (preg_match('~^'.$pattern.'~', ($uri->getPath() ?: '/').($uri->getQuery() === '' ? '' : '?'.$uri->getQuery()))) {
                    $rules[strlen($m[2])] = strtolower($m[1]);
                }
            }
        }

        return ! $rules || $rules[max(array_keys($rules))] !== 'disallow';
    }

    public function get(string $url, array $state = [], bool $robots = false): array
    {
        for ($i = 0; $i <= 5; $i++) {
            $url = self::url($url);
            $host = parse_url($url, PHP_URL_HOST);
            if (! $robots) {
                $this->robots($url);
            }
            $ip = gethostbyname($host);
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
                throw new RuntimeException('DNS not public');
            }
            $port = str_starts_with($url, 'https://') ? 443 : 80;
            $headers = ['Accept: */*'];
            foreach (['etag' => 'If-None-Match', 'last-modified' => 'If-Modified-Since'] as $k => $name) {
                if (! empty($state[$k]) && ! preg_match('/[\r\n]/', $state[$k])) {
                    $headers[] = $name.': '.$state[$k];
                }
            }
            $budget = match ($host) {
                'api.coingecko.com' => 3,'data.gdeltproject.org' => 6,default => 5
            };
            if (! Cache::add('news:domain:'.$host, 1, $budget)) {
                throw new RuntimeException('Busy host', 425);
            }
            $body = '';
            $response = [];
            $limit = $robots ? 524288 : ($state['limit'] ?? 5242880);
            NewsMetrics::hit('news_http');
            $curl = curl_init($url);
            curl_setopt_array($curl, [CURLOPT_RESOLVE => ["$host:$port:$ip"], CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => $headers,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 18, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_ENCODING => '',
                CURLOPT_USERAGENT => 'Trademinator/1.0 (+https://github.com/Trademinator/server)',
                CURLOPT_WRITEFUNCTION => static function ($ch, $s) use (&$body, $limit) {
                    if (strlen($body) + strlen($s) > $limit) {
                        return 0;
                    }
                    $body .= $s;

                    return strlen($s);
                }, CURLOPT_HEADERFUNCTION => static function ($ch, $s) use (&$response) {
                    $kv = explode(':', $s, 2);
                    if (count($kv) === 2) {
                        $response[strtolower($kv[0])] = trim($kv[1]);
                    }

                    return strlen($s);
                }]);
            if (! curl_exec($curl)) {
                throw new RuntimeException('Bounded download failed: '.curl_errno($curl));
            }
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($status === 429) {
                $after = $response['retry-after'] ?? '300';
                $delay = is_numeric($after) ? (int) $after : (strtotime($after) - time());
                Cache::put('news:domain:'.$host, 1, max(60, $delay));
            }
            if (in_array($status, [301, 302, 303, 307, 308]) && isset($response['location'])) {
                $next = self::url($response['location'], $url);
                if (($robots && parse_url($next, PHP_URL_HOST) !== $host) || (str_starts_with($url, 'https:') && str_starts_with($next, 'http:'))) {
                    throw new RuntimeException('Redirect restricted');
                }
                if (parse_url($next, PHP_URL_HOST) === $host) {
                    sleep($budget);
                }
                $url = $next;
                $state = [];

                continue;
            }

            return compact('url', 'body', 'status', 'response');
        }
        throw new RuntimeException('Redirect limit');
    }
}
