<?php

namespace App\Domain\Commercial;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

final class MarketOwnershipConflict extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('This market is already controlled by another Client instance. Stop and release it there before claiming it here.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => ['code' => 'MARKET_ALREADY_IN_USE', 'message' => $this->getMessage()]], 409);
    }
}
