<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Commercial\CommercialSettings;
use App\Domain\Commercial\PublicCatalog;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class CommercialCatalogController extends Controller
{
    public function __construct(private readonly CommercialSettings $settings, private readonly PublicCatalog $catalog) {}

    public function currencies(): JsonResponse
    {
        $settings = $this->settings->current();
        if (! $settings->public_api_enabled) {
            return $this->unavailable();
        }

        return $this->respond([
            'default_currency' => $settings->default_currency,
            'currencies' => $this->catalog->currencies($settings),
        ]);
    }

    public function plans(Request $request, ?string $slug = null): JsonResponse
    {
        $settings = $this->settings->current();
        if (! $settings->public_api_enabled) {
            return $this->unavailable();
        }

        $validator = Validator::make($request->query(), [
            'currency' => ['sometimes', 'required', 'string', Rule::in($this->catalog->currencies($settings))],
            'language' => ['sometimes', 'required', 'string', Rule::in(['en', 'fr', 'es'])],
            'billing_period' => ['sometimes', 'required', 'string', Rule::in(['one_time', 'recurring', 'both'])],
        ]);
        if ($validator->fails()) {
            return $this->respond(['message' => 'Invalid plan filters.', 'errors' => $validator->errors()], 422);
        }

        $filters = $validator->validated();
        $currency = $filters['currency'] ?? $settings->default_currency;
        $language = $filters['language'] ?? 'en';
        $plans = $this->catalog->plans($settings, $currency, $language, $filters['billing_period'] ?? 'both');
        if ($slug !== null) {
            if (! isset($plans[$slug])) {
                return $this->unavailable();
            }
            $plans = [$slug => $plans[$slug]];
        }

        $parameters = array_filter([
            'currency' => $currency !== $settings->default_currency ? $currency : null,
            'language' => $language !== 'en' ? $language : null,
        ]);
        $baseUrl = rtrim(config('app.url'), '/');
        foreach ($plans as $key => $plan) {
            $plans[$key]['subscribe_url'] = $plan['purchasable']
                ? $baseUrl.route('commercial.subscribe', ['slug' => $plan['slug']] + $parameters, false)
                : null;
        }

        return $this->respond($slug === null ? ['plans' => array_values($plans)] : ['plan' => $plans[$slug]]);
    }

    private function unavailable(): JsonResponse
    {
        return $this->respond(['error' => ['code' => 'not_found', 'message' => 'Resource unavailable.']], 404);
    }

    /** @param array<string, mixed> $body */
    private function respond(array $body, int $status = 200): JsonResponse
    {
        return response()->json(['api_version' => 1] + $body, $status, ['X-Trademinator-API-Version' => '1']);
    }
}
