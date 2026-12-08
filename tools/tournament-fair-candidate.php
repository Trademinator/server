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
    if (! is_array($input) || count($input['train'] ?? []) + count($input['test'] ?? []) > 4000) {
        throw new InvalidArgumentException('Candidate rows exceed the frozen sample cap.');
    }
    $result = app(FairCandidateEvaluator::class)->evaluate($input);
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
} catch (Throwable $error) {
    fwrite(STDERR, $error::class.': '.$error->getMessage());
    exit(1);
}
