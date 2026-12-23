<?php

namespace App\Domain\Intelligence;

use RuntimeException;

/** Synthetic, reproducible inputs. Never enroll a candidate or publish a model. */
final class LearnerBenchmark
{
    public function run(int $count): array
    {
        $registry = AlgorithmRegistry::current();
        $config = (array) config('intelligence');
        $result = [];
        foreach (TournamentComparison::TARGETS as $target => $classes) {
            $start = hrtime(true);
            $rows = [];
            for ($i = 0; $i < $count + 50; $i++) {
                $vector = [];
                for ($j = 0; $j < 8; $j++) {
                    $vector[] = (($i * (17 + $j) + $j * 23) % 101) / 100.0;
                }
                $rows[] = ['decision_at_ms' => 1700000000000 + $i * 60000, 'vector' => $vector, 'feature_weights' => [],
                    'label_available_at_ms' => 1700000000001 + $i * 60000, 'action_label_available_at_ms' => 1700000000001 + $i * 60000,
                    $target => $classes[(int) floor($vector[0] * count($classes)) % count($classes)]];
            }
            $test = array_splice($rows, $count);
            $training = ResearchPipeline::training($rows, $target);
            $result[$target]['prepare_ms'] = (hrtime(true) - $start) / 1e6;
            foreach ($registry->researchIds($target) as $id) {
                $learner = $registry->research($id, $target);
                $settings = $learner->researchSettings($config);
                $seed = 731;
                mt_srand($seed, MT_RAND_MT19937);
                memory_reset_peak_usage();
                $baseline = memory_get_usage();
                $start = hrtime(true);
                $state = $learner->fit($training, $target, $settings);
                $trained = hrtime(true);
                $fit = EvaluatedResearchFit::freeze($state, [
                    'version' => FairResearchTournament::VERSION, 'algorithm' => $id, 'target' => $target, 'variant_id' => 'benchmark',
                    'split_sha256' => ComparisonDigest::hash($test), 'policy' => $learner->researchPolicy(),
                    'runtime' => FairCandidateEvaluator::runtime(), 'parameters' => $learner->parameters($count, $settings),
                    'settings' => $settings, 'seed' => $seed, 'train' => $rows, 'minimum_probability' => ResearchAlgorithmParameters::MINIMUM_PREDICTION_PROBABILITY,
                ]);
                $restored = EvaluatedResearchFit::decode($fit)['state'];
                $loaded = hrtime(true);
                $predict = ResearchPipeline::predictor($learner, $restored, $target, $settings, 8);
                $answers = $predict($test);
                $end = hrtime(true);
                $peak = memory_get_peak_usage() - $baseline;
                $queries = array_map(static fn (array $row): array => array_intersect_key($row, ['decision_at_ms' => true, 'vector' => true, 'feature_weights' => true]), $test);
                if ($answers !== $learner->probabilities($state, $queries, $target, $settings)) {
                    throw new RuntimeException("Prediction mismatch after restoring $target / $id.");
                }
                $result[$target]['learners'][$id] = ['policy' => $learner->researchPolicy(), 'training_rows' => $count, 'predictions' => count($answers),
                    'fit_ms' => ($trained - $start) / 1e6, 'round_trip_ms' => ($loaded - $trained) / 1e6, 'inference_ms' => ($end - $loaded) / 1e6,
                    'peak_extra_bytes' => $peak, 'artifact_base64_bytes' => strlen($fit['base64']), 'round_trip_equal' => true,
                    'prediction_sha256' => hash('sha256', serialize($answers))];
                unset($predict,$state,$restored,$fit,$answers);
            }
        }

        return $result;
    }
}
