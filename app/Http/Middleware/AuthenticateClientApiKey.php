<?php

namespace App\Http\Middleware;

use App\Domain\Commercial\ClientCreditResponse;
use App\Domain\Commercial\ClientPresence;
use App\Domain\Commercial\ClientQuota;
use App\Domain\Commercial\CommercialEntitlements;
use App\Domain\Commercial\CommercialSettings;
use App\Domain\Commercial\Emergency;
use App\Domain\Commercial\MarketHours;
use App\Domain\Operations\ActionContext;
use App\Models\ClientApiKey;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateClientApiKey
{
    private const FAILED_ATTEMPTS_PER_MINUTE = 30;

    private const FAILED_ATTEMPTS_PER_HOUR = 300;

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('client.enabled')) {
            return $this->error('client_api_disabled', 'Client API is disabled.', 503);
        }

        if (($limited = $this->failedAttemptLimit($request)) !== null) {
            return $limited;
        }

        $secret = $request->bearerToken();
        if (! is_string($secret) || strlen($secret) < 32 || strlen($secret) > 128
            || (! str_starts_with($secret, 'tmk_') && ! Str::isUuid($secret))) {
            return $this->authenticationFailure($request, 'A valid Client API bearer token is required.');
        }

        $secretHash = hash('sha256', $secret);
        $key = ClientApiKey::query()->with('user')->where('secret_hash', $secretHash)->first();
        $channel = $request->is('*/commercial/emergency', '*/commercial/ack');
        $recovery = $channel && $key?->emergency_until && now()->lt($key->emergency_until) && (! $key->expires_at || $key->expires_at->isFuture());
        if ($key === null || ! hash_equals($key->secret_hash, $secretHash) || (! $key->active() && ! $recovery)) {
            return $this->authenticationFailure($request, 'The Client API key is invalid, expired, or revoked.');
        }
        if ($key->user !== null) {
            $request->setUserResolver(fn () => $key->user);
            $request->attributes->set('client_api_key_id', $key->getKey());
        }
        $reply = fn (Response $response) => app(ClientCreditResponse::class)->append($request, $response);
        if (! $key->user) {
            return $this->authenticationFailure($request, 'Account missing.');
        }
        try {
            $version = Emergency::version();
            $request->attributes->set('control_revision', $version);
            $request->attributes->set('control_channel', $channel);
            if ($limit = ClientQuota::check($request, $version)) {
                return $reply($limit);
            }
            $rules = Emergency::rules($key->user_id, $version);
        } catch (\Throwable $error) {
            report($error);

            return $this->error('policy_unavailable', 'Cannot confirm access.', 503);
        }
        if ($channel) {
            return $reply($next($request));
        }
        if ($key->user->suspended_at !== null || $key->user->commercial_closed_at !== null || ! $key->user->hasVerifiedEmail()) {
            return app(ClientCreditResponse::class)->append($request, $this->error('account_unavailable', 'The account is not available for Client API access.', 403));
        }

        if ($request->is('*/reports') && array_intersect(['SUSPEND_ACCOUNT', 'CLOSE_ACCOUNT'], array_column($rules, 'action'))) {
            return $reply($this->error('account_unavailable', 'Account restricted.', 403));
        }
        $instance = $request->header('X-Trademinator-Instance');
        if ($instance && $request->has('instance_id') && $instance !== $request->input('instance_id')) {
            return $reply($this->error('instance_mismatch', 'Instance identity mismatch.', 403));
        }
        $sub = $request->route('subscription');
        if (is_object($sub)) {
            $sub = $sub->getKey();
        }
        $market = null;
        if ($sub && ($rules || CommercialSettings::creditsStarted()) && ! $request->is('*/reports')) {
            $market = DB::table('market_subscriptions as s')->join('markets as m', 'm.market_id', '=', 's.market_id')->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')->where('s.market_subscription_id', $sub)->where('s.user_id', $key->user_id)->first(['e.class', 'm.symbol', 'm.market_id']);
            if (! $market) {
                return $reply($this->error('subscription_not_found', 'Unknown market subscription.', 404));
            }
        }
        if (! $request->is('*/reports', '*/commercial/shutdown', '*/commercial/markets/*/state')) {
            $denied = Emergency::blocked($rules, $market?->class, $market?->symbol, $instance);
            if ($denied) {
                return $reply($this->error($denied['action'], 'Restricted by Server policy.', Emergency::ACTIONS[$denied['action']]));
            }
        }
        if ($request->isMethod('GET') && is_string($instance) && ($request->is('*/commercial', '*/markets', '*/markets/*')) && ! $request->is('*/reports', '*/settings', '*/claim', '*/state')) {
            app(MarketHours::class)->boundary($key->user, $instance);
        }
        if ($market && CommercialSettings::creditsStarted() && ! $request->is('*/claim', '*/settings')) {
            $allowed = app(CommercialEntitlements::class)->marketIds($key->user);
            if ($allowed !== null && ! in_array($market->market_id, $allowed, true)) {
                return $reply($this->error('MARKET_ACCESS_DENIED', 'Market access unavailable.', 403));
            }
        }
        app(ActionContext::class)->actor($key->user_id);

        if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $instanceId = $request->header('X-Trademinator-Instance');
        if (! $request->attributes->get('renewal_pending') && is_string($instanceId) && Str::isUuid($instanceId)) {
            app(ClientPresence::class)->touch($key->user, $instanceId);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Trademinator-API-Version', '1');

        return app(ClientCreditResponse::class)->append($request, $response);
    }

    private function failedAttemptLimit(Request $request): ?JsonResponse
    {
        [$minuteKey, $hourKey] = $this->failedAttemptKeys($request);
        $retryAfter = 0;
        if (RateLimiter::tooManyAttempts($minuteKey, self::FAILED_ATTEMPTS_PER_MINUTE)) {
            $retryAfter = max($retryAfter, RateLimiter::availableIn($minuteKey));
        }
        if (RateLimiter::tooManyAttempts($hourKey, self::FAILED_ATTEMPTS_PER_HOUR)) {
            $retryAfter = max($retryAfter, RateLimiter::availableIn($hourKey));
        }
        if ($retryAfter === 0) {
            return null;
        }

        return $this->error('authentication_rate_limited',
            'Too many failed Client API authentication attempts. Try again later.', 429)
            ->header('Retry-After', (string) $retryAfter);
    }

    private function authenticationFailure(Request $request, string $message): JsonResponse
    {
        [$minuteKey, $hourKey] = $this->failedAttemptKeys($request);
        RateLimiter::hit($minuteKey, 60);
        RateLimiter::hit($hourKey, 3600);

        return $this->error('unauthenticated', $message, 401)->header('WWW-Authenticate', 'Bearer');
    }

    /** @return array{0: string, 1: string} */
    private function failedAttemptKeys(Request $request): array
    {
        $ip = $request->ip() ?? 'unknown';

        return ['client-api-auth-fail-minute:'.$ip, 'client-api-auth-fail-hour:'.$ip];
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['status' => $status, 'error' => ['code' => $code, 'message' => $message]], $status)
            ->header('Cache-Control', 'private, no-store');
    }
}
