<?php

require __DIR__.'/common.php';
$root = workspace();
[, $scope,$markets,$days] = $argv;
$report = ['status' => 'failed', 'complete' => false, 'journeys' => [], 'checks' => []];
$stage = 'startup';
try {
    foreach (['storage', 'storage/logs', 'storage/framework', 'storage/framework/views', 'storage/framework/cache', 'storage/framework/sessions'] as $dir) {
        mkdir($root.'/'.$dir, 0700);
    }
    $cases = json_decode(file_get_contents(__DIR__.'/catalogue.json'), true, flags: JSON_THROW_ON_ERROR);
    $required = [];
    foreach (['A' => 8, 'B' => 14, 'C' => 10, 'D' => 17, 'E' => 14, 'F' => 15, 'G' => 14] as $group => $size) {
        for ($n = 1; $n <= $size; $n++) {
            $required[] = $group.$n;
        }
    }
    verify(array_keys($cases) === $required, 'Incomplete catalogue');
    $journeys = ['S1', 'S2', 'S3', 'S4', 'S5', 'stress'];
    $dependencies = [
        'S1' => ['A1', 'A2', 'A3', 'A4', 'A5', 'B7', 'B8', 'B9', 'C9', 'F14'],
        'S2' => ['B2', 'B6', 'B8', 'B9'],
        'S3' => ['D3', 'D5', 'D7'],
        'S4' => ['E1', 'E2', 'E3', 'E4', 'E5', 'E8', 'E9', 'E10', 'E13'],
        'S5' => ['B11', 'F8', 'G1', 'G2', 'G4', 'G6', 'G7', 'G13', 'G14'],
    ];
    $single = array_key_exists($scope, $cases);
    if ($scope !== 'all') {
        verify($single || in_array($scope, $journeys, true), 'Unknown catalogue ID');
        $journeys = $single ? array_keys(array_filter($dependencies, fn ($ids) => in_array($scope, $ids, true))) : [$scope];
        $cases = $single ? [$scope => $cases[$scope]] : [];
    }
    if (array_filter($cases)) {
        $stage = 'Pest';
        $files = array_unique(array_column(array_filter($cases), 0));
        $xml = $root.'/tests.xml';
        $p = child(['vendor/bin/pest', '--colors=never', '--fail-on-skipped', '--fail-on-incomplete', '--fail-on-risky', '--log-junit', $xml, ...($single ? ['--filter', $cases[$scope][1]] : []), ...array_values($files)], 900);
        $p->run();
        verify(is_file($xml), 'Missing JUnit results');
        $doc = new DOMDocument;
        verify($doc->load($xml, LIBXML_NONET), 'Invalid JUnit report');
        $evidence = [];
        foreach ($doc->getElementsByTagName('testcase') as $index => $test) {
            $name = $test->getAttribute('name');
            $file = explode('::', $test->getAttribute('file'))[0];
            $line = basename($file).'#'.$test->getAttribute('line');
            if ($test->childElementCount > 0 || (int) $test->getAttribute('assertions') === 0) {
                $report['failed_test'] = $line;
                $report['failed_case_index'] = $index + 1;
                foreach ($cases as $id => $spec) {
                    if ($spec && $file === $spec[0] && str_starts_with($name, 'it '.$spec[1])) {
                        $report['checks'][$id] = 'failed';
                    }
                }
                throw new DomainException('Failed, skipped or empty mandatory test');
            }
            $evidence[$file][] = $name;
        }
        verify($p->isSuccessful(), 'Pest exited unsuccessfully');
        foreach ($cases as $id => $spec) {
            if (! $spec) {
                continue;
            }
            [$file,$name,$minimum] = $spec;
            $matched = array_filter($evidence[$file] ?? [], fn ($v) => $v === 'it '.$name || str_starts_with($v, 'it '.$name.' with '));
            verify(count($matched) >= $minimum, 'Missing evidence for '.$id);
            $report['checks'][$id] = count($matched);
        }
        $report['tests'] = $doc->getElementsByTagName('testcase')->length;
    }
    foreach ($journeys as $stage) {
        $file = $root.'/'.$stage.'.sqlite';
        verify(fclose(fopen($file, 'x')), 'Database initialization');
        $p = child([__DIR__.'/journey.php', $stage, $markets, $days], 10800);
        $p->run();
        $path = $root.'/'.$stage.'.json';
        verify(is_file($path), 'Journey did not finish');
        $row = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $report['journeys'][$stage] = $row;
        verify($p->isSuccessful() && ($row['passed'] ?? false), 'Journey failed');
        verify(! array_diff($dependencies[$stage] ?? [], $row['checks']), 'Incomplete journey evidence');
        foreach ($row['checks'] as $id) {
            $report['checks'][$id] = ($report['checks'][$id] ?? 0) + 1;
        }
    }
    if ($single) {
        verify(! empty($report['checks'][$scope]), 'Missing '.$scope);
    }
    if ($scope === 'all') {
        foreach ($required as $id) {
            verify(! empty($report['checks'][$id]), 'Missing '.$id);
        }
        $report['checks'] = array_replace(array_fill_keys($required, 0), $report['checks']);
        verify(count($report['checks']) === 92, 'Unexpected catalogue ID');
        $report['complete'] = true;
        $report['passed_checks'] = count($required);
    }
    $report['status'] = $report['complete'] ? 'passed' : 'partial';
} catch (Throwable $e) {
    $report['failure'] = $stage.' '.safeFailure($e);
}
file_put_contents($root.'/result.json', json_encode($report, JSON_THROW_ON_ERROR));
exit($report['status'] === 'failed' ? 1 : 0);
