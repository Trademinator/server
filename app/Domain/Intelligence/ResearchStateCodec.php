<?php

namespace App\Domain\Intelligence;

/** Optional learner-owned representation inside the private, checksummed fit envelope. */
interface ResearchStateCodec
{
    public function exportState(array $state): array;

    public function restoreState(array $payload): array;
}
