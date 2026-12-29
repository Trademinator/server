<?php

namespace App\Domain\News;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Rubix\ML\Classifiers\LogisticRegression;
use Rubix\ML\Datasets\Labeled;

/** Isolated from the outcome models. Neither price nor another prediction is a label. */
final class IntakeLearning
{
    private array $models = [];

    private function features(array $doc): array
    {
        $doc['body'] = mb_substr($doc['body'] ?? '', 0, 1200);

        return NewsFeatures::sparse($doc, ['exposure' => 0], [], 0);
    }

    public function score(array $doc): ?float
    {
        $language = $doc['language'];
        foreach ($doc['body'] !== '' ? ['full', 'headline'] : ['headline'] as $scope) {
            try {
                $key = $language.'.'.$scope;
                if (! array_key_exists($key, $this->models)) {
                    $artifact = DB::table('news_pertinence')->where(compact('language', 'scope'))->value('model');
                    // The authenticated payload is generated locally. No external model files are read.
                    $this->models[$key] = $artifact ? unserialize(gzdecode(base64_decode(Crypt::decryptString($artifact), true))) : null;
                }
                if (! $this->models[$key]) {
                    continue;
                }
                [$map,$estimator] = $this->models[$key];
                $vector = NewsFeatures::vector($map, $this->features($doc));
                $score = NewsLearner::scores($estimator, $vector)['relevant'] ?? null;
                if ($score !== null && is_finite($score)) {
                    return $score;
                }
            } catch (\Throwable $error) {
                $this->models[$key] = null;
                report($error);
            }
        }

        return null;
    }

    /** Keep only one version of a report or event, even across publishers. */
    private function samples(string $language, string $scope): array
    {
        $seen = $groups = [];
        foreach (['relevant', 'irrelevant'] as $label) {
            $rows = DB::table('news_articles')->where(compact('language', 'label'))->whereNotNull('published_ms')
                ->whereNotNull('content')->orderByDesc('published_ms')->orderByDesc('id')->limit(2000);
            $count = 0;
            foreach ($rows->cursor() as $row) {
                $d = Intake::read($row);
                if ($scope === 'full' && $d['text'] === '') {
                    continue;
                }
                $keys = [$row->url_hash, $d['hf'][0]];
                if ($row->event_id) {
                    $keys[] = $row->event_id;
                }
                if ($d['text'] !== '') {
                    $keys[] = $d['bf'][0];
                }
                if (array_intersect_key($seen, array_flip($keys))) {
                    continue;
                }
                foreach ($keys as $key) {
                    $seen[$key] = true;
                }
                $group = $label === 'relevant' ? $label : ($d['negative_group'] ?? 'easy');
                $host = preg_replace('/^www\./', '', parse_url($row->url, PHP_URL_HOST));
                $groups[$group][] = ['host' => $host, 'time' => $row->published_ms, 'id' => $row->id, 'label' => $label];
                if (++$count >= 600) {
                    break;
                }
            }
        }
        $n = min(300, count($groups['relevant'] ?? []), count($groups['easy'] ?? []) + count($groups['difficult'] ?? []) + count($groups['ambiguous'] ?? []));
        if ($n < 50) {
            return [];
        }
        $items = array_slice($groups['relevant'], 0, $n);
        $reserve = [];
        foreach (['easy' => .4, 'difficult' => .4, 'ambiguous' => .2] as $group => $share) {
            $pool = $groups[$group] ?? [];
            array_push($items, ...array_splice($pool, 0, (int) ($n * $share)));
            array_push($reserve, ...$pool);
        }
        $items = array_merge($items, array_slice($reserve, 0, 2 * $n - count($items)));
        usort($items, fn ($a, $b) => [$a['time'], $a['id']] <=> [$b['time'], $b['id']]);

        return $items;
    }

    private function evaluate(\Rubix\ML\Probabilistic $model, array $validation): array
    {
        $tp = $fp = $fn = $tn = 0;
        foreach ($validation as $r) {
            $p = NewsLearner::scores($model, $r['vector'])['relevant'] ?? null;
            if ($p === null || ! is_finite($p)) {
                throw new \UnexpectedValueException('Missing probability');
            }
            if ($r['label'] === 'relevant') {
                $p >= .90 ? $tp++ : $fn++;
            } else {
                $p >= .90 ? $fp++ : $tn++;
            }
        }
        $precision = $tp / max(1, $tp + $fp);
        $recall = $tp / max(1, $tp + $fn);
        $f1 = 2 * $tp / max(1, 2 * $tp + $fp + $fn);

        return compact('precision', 'recall', 'f1', 'tp', 'fp', 'fn', 'tn');
    }

    public function train(string $language, string $scope): bool
    {
        $rows = $this->samples($language, $scope);
        if (! $rows) {
            return false;
        }
        // Hold out the newest fifth and at least one distinct publisher per class.
        $cut = $rows[(int) (count($rows) * .8)]['time'];
        $counts = $held = [];
        foreach ($rows as $r) {
            if ($r['time'] >= $cut) {
                $label = $r['label'];
                $host = $r['host'];
                $counts[$label][$host] = ($counts[$label][$host] ?? 0) + 1;
            }
        }
        foreach ($counts as $hosts) {
            arsort($hosts);
            $held[array_key_first($hosts)] = true;
        }
        $training = $validation = [];
        foreach ($rows as $r) {
            $future = $r['time'] >= $cut;
            if ($future !== isset($held[$r['host']])) {
                continue;
            }
            if ($future) {
                $validation[] = $r;
            } else {
                $training[] = $r;
            }
        }
        foreach (['relevant', 'irrelevant'] as $label) {
            if ((array_count_values(array_column($training, 'label'))[$label] ?? 0) < 25 ||
                (array_count_values(array_column($validation, 'label'))[$label] ?? 0) < 5) {
                return false;
            }
        }
        $terms = function ($r) {
            return $this->features(Intake::read(DB::table('news_articles')->find($r['id'])));
        };
        $corpus = (function () use ($training, $terms) {
            foreach ($training as $r) {
                yield $terms($r);
            }
        })();
        $map = NewsFeatures::fit($corpus, $scope === 'full' ? 2 : 1, 192);
        if (! $map['idf']) {
            return false;
        }
        $vectorize = fn ($r) => ['vector' => NewsFeatures::vector($map, $terms($r)), 'label' => $r['label']];
        $training = array_map($vectorize, $training);
        $heldRows = $validation;
        $validation = array_map($vectorize, $validation);
        $best = null;
        $metrics = ['rows' => count($training), 'held' => count($validation), 'cut' => $cut, 'publishers' => array_keys($held), 'version' => NewsFeatures::VERSION];
        foreach (['naive_bayes', 'logistic', 'softmax', 'random_forest'] as $name) {
            try {
                if ($name === 'logistic') {
                    $model = new LogisticRegression;
                    $model->train(new Labeled(array_column($training, 'vector'), array_column($training, 'label')));
                } else {
                    $model = NewsLearner::fit($name, $training);
                }
                $result = $this->evaluate($model, $validation);
                $f1 = $result['f1'];
                $metrics['candidates'][$name] = $result;
                if ($result['precision'] >= .9 && $result['recall'] >= .65 && $f1 > ($metrics['f1'] ?? 0)) {
                    $best = $model;
                    $metrics['winner'] = $name;
                    $metrics['f1'] = $f1;
                }
            } catch (\Throwable $error) {
                $metrics['candidates'][$name] = ['error' => $error::class];
            }
        }
        DB::table('news_intake_state')->updateOrInsert(['key' => 'fit:'.$language.':'.$scope], ['value' => json_encode($metrics, JSON_THROW_ON_ERROR)]);
        if (! $best) {
            return false;
        }
        // Score both classifiers on the same articles, each with its own vocabulary.
        $key = compact('language', 'scope');
        $previous = DB::table('news_pertinence')->where($key)->value('model');
        if ($previous !== null) {
            [$priorMap, $prior] = unserialize(gzdecode(base64_decode(Crypt::decryptString($previous), true)));
            $baseline = $this->evaluate($prior, array_map(fn ($r) => [
                'vector' => NewsFeatures::vector($priorMap, $terms($r)), 'label' => $r['label'],
            ], $heldRows));
            if ($metrics['f1'] <= $baseline['f1']) {
                return false;
            }
        }
        $model = Crypt::encryptString(base64_encode(gzencode(serialize([$map, $best]))));
        // A concurrent winner must be evaluated before it can be replaced.
        $values = ['model' => $model, 'metrics' => json_encode($metrics, JSON_THROW_ON_ERROR), 'updated_at' => now()];
        $published = DB::transaction(function () use ($key, $previous, $values) {
            $table = DB::table('news_pertinence')->where($key);
            if ($previous === null) {
                return DB::table('news_pertinence')->insertOrIgnore($key + $values + ['created_at' => now()]);
            }
            if ((clone $table)->lockForUpdate()->value('model') !== $previous) {
                return 0;
            }

            return $table->update($values);
        });
        if (! $published) {
            return false;
        }
        unset($this->models[$language.'.'.$scope]);
        $idf = [];
        foreach ($map['idf'] as $key => $weight) {
            $token = explode(':', $key, 3)[2];
            if (! str_contains($token, ' ')) {
                $idf[$token] = $weight;
            }
        }
        DB::table('news_intake_state')->insertOrIgnore(['key' => 'idf', 'value' => json_encode($idf, JSON_THROW_ON_ERROR)]);

        return true;
    }
}
