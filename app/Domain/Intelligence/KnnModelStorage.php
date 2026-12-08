<?php

namespace App\Domain\Intelligence;

use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/** Lossless streaming persistence of existing v1/v2/v3 KNN models. */
final class KnnModelStorage implements ProductionModelStorage
{
    public const FORMAT_VERSION = 'm4-intelligence-v3';

    public function formatVersion(): string
    {
        return self::FORMAT_VERSION;
    }

    public function supportsFormat(?string $format): bool
    {
        return in_array($format, ['m4-intelligence-v1', 'm4-intelligence-v2', 'm4-intelligence-v3'], true);
    }

    public function paths(string $id): array
    {
        return [$this->knowledgePath($id), $this->humanKnowledgePath($id, 'outcome'), $this->humanKnowledgePath($id, 'action')];
    }

    public function knowledgePath(string $id): string
    {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('Model ID must be a UUID.');
        }

        return rtrim(config('intelligence.path'), '/').'/'.$id.'.knowledge.jsonl';
    }

    /** One sidecar per KNN source; do not allow arbitrary paths from model data. */
    public function humanKnowledgePath(string $id, string $source): string
    {
        if (! in_array($source, ['outcome', 'action'], true)) {
            throw new InvalidArgumentException('Unknown human knowledge source.');
        }

        $path = $this->knowledgePath($id);

        return substr($path, 0, -strlen('.knowledge.jsonl')).'.'.$source.'.knowledge.jsonl';
    }

    public function publish(string $id, array &$artifact): void
    {
        // Refuse a metadata-only artifact: quietly writing empty knowledge
        // files here would change trained predictions without retraining.
        if (! array_key_exists('knowledge', $artifact) && ($artifact['knowledge_rows'] ?? 0) > 0) {
            throw new RuntimeException('Automatic KNN knowledge must be supplied when saving a model.');
        }
        // Never serialize the training rows used during inference. A bounded
        // nearest-neighbor scan can stream all three verified JSONL sidecars.
        $artifact['knowledge_sha256'] = $this->publishRows($this->knowledgePath($id), $artifact['knowledge'] ?? []);
        unset($artifact['knowledge']);
        foreach (['outcome', 'action'] as $source) {
            $artifact[$source]['human'] ??= [];
            $bundle = &$artifact[$source]['human'];
            if (! array_key_exists('knowledge', $bundle) && ($bundle['knowledge_rows'] ?? 0) > 0) {
                throw new RuntimeException('Human '.$source.' knowledge must be supplied when saving a model.');
            }
            $bundle['knowledge_sha256'] = $this->publishRows(
                $this->humanKnowledgePath($id, $source), $bundle['knowledge'] ?? []
            );
            unset($bundle['knowledge'], $bundle['estimator']);
            unset($bundle);
        }
        // These old aliases are retained as metadata, not as second copies
        // of potentially hundreds of thousands of human training rows.
        $artifact['human_guidance'] = $artifact['outcome']['human'];
        $artifact['candle_guidance'] = $artifact['action']['human'];
    }

    public function hydrate(array &$artifact): void
    {
        if (in_array($artifact['format_version'] ?? null, ['m4-intelligence-v2', 'm4-intelligence-v3'], true)) {
            $artifact['knowledge'] = iterator_to_array($this->knowledge($artifact), false);
        }
        if (($artifact['format_version'] ?? null) === 'm4-intelligence-v3') {
            foreach (['outcome', 'action'] as $source) {
                $artifact[$source]['human']['knowledge'] = iterator_to_array(
                    $this->humanKnowledge($artifact, $source), false
                );
            }
            // Keep full artifact loading compatible with older admin/test callers;
            // inference and model-info deliberately never materialize these rows.
            $artifact['human_guidance'] = $artifact['outcome']['human'];
            $artifact['candle_guidance'] = $artifact['action']['human'];
        }

    }

    public function verify(array $artifact): void
    {
        foreach ($this->knowledge($artifact) as $_) {
            // Checksums are finalized only after the full stream is consumed.
        }
        foreach (['outcome', 'action'] as $source) {
            foreach ($this->humanKnowledge($artifact, $source) as $_) {
            }
        }
    }

    public function knowledge(array $artifact): iterable
    {
        if (($artifact['format_version'] ?? null) === 'm4-intelligence-v1') {
            yield from $artifact['knowledge'] ?? [];

            return;
        }
        if (! in_array($artifact['format_version'] ?? null, ['m4-intelligence-v2', 'm4-intelligence-v3'], true)) {
            throw new RuntimeException('Unsupported intelligence artifact.');
        }

        yield from $this->readRows($this->knowledgePath($artifact['model_id']),
            (string) ($artifact['knowledge_sha256'] ?? ''), 'Intelligence model knowledge');
    }

    /** Human rows are inline only in legacy v1/v2 models. */
    public function humanKnowledge(array $artifact, string $source): iterable
    {
        if (! in_array($source, ['outcome', 'action'], true)) {
            throw new InvalidArgumentException('Unknown human knowledge source.');
        }
        if (($artifact['format_version'] ?? null) === 'm4-intelligence-v3') {
            yield from $this->readRows($this->humanKnowledgePath($artifact['model_id'], $source),
                (string) ($artifact[$source]['human']['knowledge_sha256'] ?? ''), 'Human '.$source.' knowledge');

            return;
        }
        if (! in_array($artifact['format_version'] ?? null, ['m4-intelligence-v1', 'm4-intelligence-v2'], true)) {
            throw new RuntimeException('Unsupported intelligence artifact.');
        }

        yield from $artifact[$source]['human']['knowledge'] ?? [];
    }

    private function publishRows(string $path, iterable $rows): string
    {
        $handle = fopen($path.'.tmp', 'wb');
        if ($handle === false) {
            throw new RuntimeException('Cannot create private model knowledge file.');
        }
        $hash = hash_init('sha256');
        try {
            foreach ($rows as $row) {
                $line = json_encode($row, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n";
                if (fwrite($handle, $line) !== strlen($line)) {
                    throw new RuntimeException('Cannot write private model knowledge file.');
                }
                hash_update($hash, $line);
            }
        } finally {
            fclose($handle);
        }
        if (! chmod($path.'.tmp', 0600) || ! rename($path.'.tmp', $path)) {
            throw new RuntimeException('Cannot publish private model knowledge file.');
        }

        return hash_final($hash);
    }

    private function readRows(string $path, string $expectedHash, string $description): iterable
    {
        $handle = is_file($path) ? fopen($path, 'rb') : false;
        if ($handle === false) {
            throw new RuntimeException($description.' is missing.');
        }

        $hash = hash_init('sha256');
        try {
            while (($line = fgets($handle)) !== false) {
                hash_update($hash, $line);
                yield json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        } finally {
            fclose($handle);
        }
        if (! hash_equals($expectedHash, hash_final($hash))) {
            throw new RuntimeException($description.' checksum does not match.');
        }
    }
}
