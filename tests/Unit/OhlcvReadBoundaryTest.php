<?php

it('keeps application OHLCV payload reads behind streamHistory', function () {
    $root = dirname(__DIR__, 2);
    $paths = [
        $root.'/app/Http/Controllers/Api/V1/HistoricalPriceController.php',
        $root.'/app/Domain/MarketData/MarketChart.php',
        $root.'/app/Domain/MarketSuggestions/CandleEvidence.php',
        $root.'/app/Domain/Research/DatasetSnapshotBuilder.php',
        $root.'/app/Domain/Intelligence/MarketIntelligence.php',
        $root.'/app/Domain/Intelligence/LeadLagSeries.php',
        $root.'/app/Domain/Intelligence/HumanTraining.php',
        $root.'/app/Domain/Features/FeatureBuilder.php',
    ];

    foreach ($paths as $path) {
        $source = (string) file_get_contents($path);
        expect($source)
            ->not->toContain('App\\Models\\Ticker')
            ->not->toContain('Ticker::query()')
            ->toContain('streamHistory(');
    }
});

it('requires review for every new direct ticker data source in application code and pages', function () {
    $root = dirname(__DIR__, 2);
    // Only the repository, raw archive transports, writes and reviewed metadata queries.
    $expected = [
        'app/Console/Commands/ArchiveEligibleTickers.php' => 2,
        'app/Console/Commands/ImportKrakenHistory.php' => 1,
        'app/Domain/Client/HypotheticalInference.php' => 1,
        'app/Domain/Features/DerivedMarketHistory.php' => 1,
        'app/Domain/News/HistoricalStudy.php' => 1,
        'app/Domain/News/NewsWindows.php' => 1,
        'app/Http/Controllers/Owner/ReportController.php' => 1,
        'app/Jobs/BackfillMarketHistory.php' => 3,
    ];
    $sources = [];
    foreach (['app', 'resources/views'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $path = substr($file->getPathname(), strlen($root) + 1);
            if (in_array($path, ['app/Repositories/TickerRepository.php', 'app/Domain/Archive/TickerArchive.php', 'app/Domain/Archive/PortablePackage.php', 'app/Domain/Archive/MultipartPortableArchive.php'], true)) {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            $pattern = <<<'REGEX'
~(?:\bTicker\s*::|\b(?:table|from|join|leftJoin)\s*\(\s*['"]tickers\b|\b(?:from|join)\s+[`"]?tickers\b|\buse\s+App\\Models\\Ticker\s+as\b)[^;]*~i
REGEX;
            if (preg_match_all($pattern, $code, $hits)) {
                $sources[$path] = count($hits[0]);
                foreach ($hits[0] as $statement) {
                    if (str_starts_with($path, 'app/Domain/News/')) {
                        expect($statement)->toMatch("~^table\\('tickers'\\)->where\\(\\['exchange' => [^,]+, 'symbol' => [^,]+, 'period' => [^]]+\\]\\)->max\\('microtimestamp'\\)(?: \\?\\? -1 : -1)?$~D");
                    }
                    expect($statement)->not->toMatch('/\bpayload\b|->(?:get|lazy|find|all)\s*\(/i');
                }
            }
        }
    }
    ksort($sources);
    expect($sources)->toBe($expected);
});
