<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Commercial\CommercialEntitlements;
use App\Http\Controllers\Controller;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use JsonException;
use PDOException;

final class ClientEntitlementController extends Controller
{
    public function __invoke(Request $request, CommercialEntitlements $entitlements): JsonResponse
    {
        try {
            $snapshot = $entitlements->snapshot($request->user());
        } catch (PDOException|RecordNotFoundException|InvalidArgumentException|JsonException $error) {
            report($error);

            return response()->json(['api_version' => 1, 'error' => [
                'code' => 'entitlements_unavailable', 'message' => 'Commercial access is temporarily unavailable.',
            ]], 503)->header('Retry-After', '30');
        }

        return response()->json(['api_version' => 1, ...$snapshot]);
    }
}
