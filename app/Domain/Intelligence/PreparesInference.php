<?php

namespace App\Domain\Intelligence;

use Closure;

/** A fitted session may reuse validated state across successive inference batches. */
interface PreparesInference
{
    public function prepareInference(array $state, string $target, array $settings): Closure;
}
