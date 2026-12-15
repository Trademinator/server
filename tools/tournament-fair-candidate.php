<?php

use App\Domain\Intelligence\FairCandidateEvaluator;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    if ($argc !== 3 || ! preg_match('/^[a-f0-9]{64}$/D', $argv[2]) || ! is_file($argv[1])) {
        throw new InvalidArgumentException('Expected private candidate input and SHA-256.');
    }
    $bytes = file_get_contents($argv[1]);
    if ($bytes === false || ! hash_equals($argv[2], hash('sha256', $bytes))) {
        throw new RuntimeException('Candidate input checksum mismatch.');
    }
    $input = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($input) || ! is_array($input['train'] ?? null) || ! array_is_list($input['train'])
        || ! is_array($input['test'] ?? null) || ! array_is_list($input['test'])
        || count($input['test']) + count($input['balance_queries'] ?? []) > 4000) {
        throw new InvalidArgumentException('Invalid candidate input or oversized scoring sample.');
    }
    $result = app(FairCandidateEvaluator::class)->evaluate($input);
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
} catch (Throwable $error) {
    fwrite(STDERR, $error::class.': '.$error->getMessage());
    exit(1);
}
