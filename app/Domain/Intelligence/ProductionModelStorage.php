<?php

namespace App\Domain\Intelligence;

/** Private production artifact payload and sidecar format. */
interface ProductionModelStorage
{
    public function formatVersion(): string;

    public function supportsFormat(?string $format): bool;

    public function paths(string $id): array;

    public function publish(string $id, array &$artifact): void;

    public function hydrate(array &$artifact): void;

    public function verify(array $artifact): void;

    public function knowledgePath(string $id): string;

    public function humanKnowledgePath(string $id, string $source): string;

    public function knowledge(array $artifact): iterable;

    public function humanKnowledge(array $artifact, string $source): iterable;
}
