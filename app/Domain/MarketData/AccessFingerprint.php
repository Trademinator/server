<?php

namespace App\Domain\MarketData;

use PhpToken;
use ReflectionClass;
use RuntimeException;

/** Offline only. Keep overrides, parents, endpoint wrappers and non-method declarations. */
final class AccessFingerprint
{
    private const ROOTS = ['__construct', '__call', '__callstatic', '__get', '__set', 'describe', 'load_markets', 'fetch_markets', 'fetch_spot_markets', 'fetch_currencies', 'fetch_ohlcv', 'fetchohlcv', 'check_required_credentials', 'sign', 'request', 'fetch2', 'fetch'];

    public static function of(ReflectionClass $class): string
    {
        $files = $methods = [];
        do {
            $path = $class->getFileName();
            $files[$path] ??= file($path);
            // Include the complete source of imported traits in the review.
            $traitFiles = [];
            foreach ($class->getTraits() as $trait) {
                $file = $trait->getFileName();
                if (! $file || $trait->getTraits() !== []) {
                    throw new RuntimeException('Unsupported adapter trait requires review.');
                }
                $files[$file] ??= file($file);
                $traitFiles[$file] = true;
            }
            foreach ($class->getMethods() as $method) {
                if ($method->getDeclaringClass()->name !== $class->name) {
                    continue;
                }
                $source = $method->getFileName();
                if ($source !== $path && ! isset($traitFiles[$source])) {
                    throw new RuntimeException('External adapter method requires review.');
                }
                $start = $method->getStartLine() - 1;
                $end = $method->getEndLine();
                $body = '';
                for ($i = $start; $i < $end; $i++) {
                    if (! isset($files[$source][$i])) {
                        throw new RuntimeException('Overlapping method ranges.');
                    }
                    $body .= $files[$source][$i];
                    if ($source === $path) {
                        unset($files[$path][$i]);
                    }
                }
                $methods[strtolower($method->name)][$class->name] = self::tokens('<?php '.$body);
            }
        } while ($class = $class->getParentClass());

        $aliases = [];
        foreach (array_keys($methods) as $method) {
            $aliases[str_replace('_', '', $method)][] = $method;
        }
        $selected = [];
        $queue = self::ROOTS;
        while ($queue !== []) {
            $name = array_pop($queue);
            if (isset($selected[$name]) || ! isset($methods[$name])) {
                continue;
            }
            $selected[$name] = $methods[$name];
            foreach ($selected[$name] as $owner => $tokens) {
                // These reviewed base helpers dispatch numeric conversions, aliases
                // and pagination. Their bodies and market-data targets are hashed.
                $knownDispatch = $owner === 'ccxt\\BaseExchange' && in_array($name, ['__call', 'number', 'array_concat', 'base32_decode', 'safe_deterministic_call', 'fetch_paginated_call_dynamic', 'fetch_paginated_call_cursor', 'fetch_paginated_call_incremental'], true);
                foreach ($tokens as $i => $token) {
                    if (! $knownDispatch && self::dynamicCall($tokens, $i)) {
                        // Unresolved dispatch requires the entire hierarchy to match.
                        $selected = $methods;
                        break 3;
                    }
                    if (($tokens[$i + 1] ?? null) === '(' || ($tokens[$i - 2] ?? null) === '$this' && ($tokens[$i - 1] ?? null) === ',') {
                        $alias = strtolower(str_replace('_', '', trim($token, "'\\\"")));
                        foreach ($aliases[$alias] ?? [] as $target) {
                            $queue[] = $target;
                        }
                    }
                }
            }
        }
        ksort($selected);

        return hash('sha256', serialize(['access-v1', array_map(fn ($lines) => self::tokens(implode('', $lines)), array_values($files)), $selected]));
    }

    private static function dynamicCall(array $tokens, int $i): bool
    {
        $token = $tokens[$i];
        if (in_array(strtolower($token), ['call_user_func', 'call_user_func_array', 'eval', 'forward_static_call', 'forward_static_call_array'], true)) {
            return true;
        }
        $next = $tokens[$i + 1] ?? null;
        if (str_starts_with($token, '$') && $next === '(' && ($tokens[$i - 1] ?? null) !== 'new') {
            return true;
        }
        if (! in_array($token, ['->', '?->', '::'], true) || $next !== '{') {
            return false;
        }

        return ($tokens[$i + 3] ?? null) !== '}' || ($tokens[$i + 4] ?? null) === '(';
    }

    private static function tokens(string $source): array
    {
        $tokens = [];
        foreach (PhpToken::tokenize($source) as $token) {
            if (! $token->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE])) {
                $tokens[] = $token->text;
            }
        }

        return $tokens;
    }
}
