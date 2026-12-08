<?php

namespace App\Domain\Intelligence;

interface AlgorithmDefinition
{
    public function id(): string;

    public function label(): string;

    public function targets(): array;
}
