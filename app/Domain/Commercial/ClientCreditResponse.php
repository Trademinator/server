<?php

namespace App\Domain\Commercial;

use App\Models\ClientApiKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ClientCreditResponse
{
    public function __construct(private readonly CreditBalanceCache $balances) {}

    public function append(Request $request, Response $response): Response
    {
        if (! $request->is('api/v1/client/*') || ! $response instanceof JsonResponse || in_array($response->getStatusCode(), [204, 304], true)) {
            return $response;
        }
        $data = $response->getData(true);
        $status = $response->getStatusCode();
        if ($status !== 200) {
            // Rebuild from the error contract. Never forward an arbitrary response body.
            $safe = ['status' => $status, 'api_version' => 1];
            if ($status === 201 && $request->is('*/reports') && isset($data['report'])) {
                $safe['report'] = $data['report'];
            }
            foreach (['code', 'period', 'comparable', 'retry_after', 'reason', 'model_id'] as $field) {
                if (array_key_exists($field, $data) && ! is_array($data[$field])) {
                    $safe[$field] = $data[$field];
                }
            }
            if (isset($data['error']) && is_array($data['error'])) {
                $safe['error'] = array_filter(array_intersect_key($data['error'], array_flip(['code', 'message'])), 'is_string');
            }
            if (isset($data['errors']) && $status === 422) {
                $safe['errors'] = array_filter(array_map(fn ($list) => is_array($list) ? array_values(array_filter($list, 'is_string')) : [], $data['errors']));
            }
            if (! isset($safe['error']) && $status >= 400) {
                $safe['error'] = ['code' => $safe['code'] ?? match ($status) {
                    404 => 'RESOURCE_NOT_FOUND',429 => 'RATE_LIMIT_EXCEEDED',default => 'HTTP_'.$status
                }, 'message' => Response::$statusTexts[$status] ?? 'Request failed'];
            }
            if (isset($data['signal'])) {
                $safe['signal'] = ['action' => 'none'];
            }
            $data = $safe;
        }
        if ($request->attributes->has('client_api_key_id')) {
            try {
                $user = $request->user();
                $version = Emergency::version();
                $channel = $request->attributes->get('control_channel', false);
                if (! $channel && $status === 200 && ($version !== $request->attributes->get('control_revision') || ! ClientApiKey::query()->useWritePdo()->whereKey($request->attributes->get('client_api_key_id'))->whereNull('revoked_at')->whereHas('user', fn ($q) => $q->whereNull('suspended_at')->whereNull('commercial_closed_at')->whereNotNull('email_verified_at'))->exists())) {
                    $response = response()->json([], 409);
                    $data = ['status' => 409, 'error' => ['code' => 'POLICY_CHANGED', 'message' => 'Refresh permissions.']];
                }
                $rules = Emergency::rules($user->getKey(), $version);
                $packet = Emergency::packet($user->getKey(), $request->header('X-Trademinator-Instance'), $version, $rules);
                if (! $channel) {
                    $data['meta']['credits'] = ['balance' => $this->balances->balance($user)];
                }
                $data['meta'] = $packet + ($data['meta'] ?? []);
                $data['meta']['http_status'] = $response->getStatusCode();
                $response->headers->add($request->attributes->get('quota_headers', []));
            } catch (Throwable $error) {
                report($error);

                return response()->json(['status' => 503, 'error' => ['code' => 'policy_unavailable']], 503, ['Cache-Control' => 'private, no-store', 'Retry-After' => 15]);
            }
        }
        if ($response->getStatusCode() === 200 && ($deadline = $request->attributes->get('provisional_deadline'))) {
            if (now('UTC')->gte($deadline)) {
                return response()->json(['status' => 409, 'error' => ['code' => 'RECHECK_RENEWAL']], 409, ['Cache-Control' => 'private, no-store']);
            }
            $data['meta']['provisional_until'] = $deadline->toIso8601ZuluString();
        }
        $response->setData($data);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Trademinator-API-Version', '1');

        return $response;
    }
}
