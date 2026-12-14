<?php

namespace App\Libraries;

use RuntimeException;

/**
 * AI tip decision model (feature key: tip_decision), using a decision model such as TypeSafe Jev
 * through OpenRouter's Decisions API.
 *
 * Takes the tips produced by the race analysis (picks, value, roughie: the runners a HIT is
 * counted on) and asks one "choice" question: which runner wins? The options are each tipped
 * runner plus "another runner", so the probabilities cover the whole field. The tip with the
 * highest probability is the "likely hit", shown with a green dot on the form guide.
 */
class TipDecisionService
{
    public const FEATURE = 'tip_decision';

    private const QUESTION = 'winner';
    private const OTHER    = 'other';

    public function __construct(
        private ?OpenRouterService $ai = null,
        private ?AiFeatureService $features = null,
    ) {
        $this->ai       ??= service('openRouter');
        $this->features ??= new AiFeatureService();
    }

    /** True when the feature is switched on and a decision model is chosen. The key is checked by the race analysis. */
    public function ready(): bool
    {
        return $this->features->settings(self::FEATURE)['enabled']
            && service('aiSettings')->modelFor(self::FEATURE) !== null;
    }

    /**
     * @param array $race     the race as the analysis model saw it
     * @param array $analysis the cleaned analysis (RaceAnalysisService::clean())
     *
     * @return array{decision: array{likely: string, probabilities: array<string, int>, other: ?int, confidence: ?int, model: string}, tokens: int, cost: ?float}
     */
    public function decide(array $race, array $analysis): array
    {
        $tips = $this->tips($analysis);

        // Lessons for the decision model learned from post-race reviews (System → AI → Learnings from reviews)
        $lessons = (new ReviewInsightsService())->decisionBlock();

        $reply = $this->ai->decide(self::FEATURE, $this->state($race, $tips), [
            self::QUESTION => [
                'type'         => 'choice',
                'instructions' => $this->features->settings(self::FEATURE)['prompt'] . ($lessons !== '' ? "\n" . $lessons : ''),
                'criteria'     => $this->criteria($tips),
            ],
        ]);

        $usage = $reply['usage'];

        return [
            'decision' => $this->clean($reply['answers'][self::QUESTION] ?? null, $tips) + ['model' => $reply['model']],
            'tokens'   => (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['output_tokens'] ?? 0),
            'cost'     => isset($usage['cost']) ? (float) $usage['cost'] : null,
        ];
    }

    /** The tipped runners, keyed by number, with the role(s) the analysis gave them. */
    private function tips(array $analysis): array
    {
        $tips = [];
        $add  = static function (?array $x, string $role) use (&$tips): void {
            if ($x === null) {
                return;
            }
            $tips[$x['number']] ??= ['number' => (string) $x['number'], 'name' => $x['name'], 'roles' => [], 'reasons' => []];
            $tips[$x['number']]['roles'][] = $role;
            if (($x['reason'] ?? '') !== '') {
                $tips[$x['number']]['reasons'][] = $x['reason'];
            }
        };

        foreach ($analysis['picks'] as $i => $p) {
            $add($p, 'pick ' . ($i + 1) . ($p['win_chance'] !== '' ? " (analyst: {$p['win_chance']} to win)" : ''));
        }
        $add($analysis['value'], 'value');
        $add($analysis['roughie'], 'roughie');

        return $tips;
    }

    /** One option per tipped runner, plus "another runner wins" so the tips need not cover the field. */
    private function criteria(array $tips): array
    {
        $criteria = [];

        foreach ($tips as $t) {
            $criteria['runner_' . $t['number']] = "#{$t['number']} {$t['name']} wins the race.";
        }
        $criteria[self::OTHER] = 'A runner that was not tipped wins the race.';

        return $criteria;
    }

    /** Race data plus the analyst's tips, and any text reference files the admin uploaded. */
    private function state(array $race, array $tips): array
    {
        $state = [
            'race'          => $race,
            'analyst_tips'  => array_map(static fn ($t) => [
                'runner' => "#{$t['number']} {$t['name']}",
                'tipped_as' => implode(', ', $t['roles']),
                'analyst_reasons' => implode(' ', $t['reasons']),
            ], array_values($tips)),
        ];

        foreach ($this->features->contextParts(self::FEATURE) as $part) {
            if (($part['type'] ?? '') === 'text') {
                $state['reference'][] = $part['text']; // decisions take text state; PDFs/images are skipped
            }
        }

        return $state;
    }

    /** Percent per tipped runner; the likely hit is the highest. Unknown options are dropped. */
    private function clean(mixed $answer, array $tips): array
    {
        $probabilities = [];

        foreach ((array) ($answer['probabilities'] ?? []) as $option => $p) {
            $number = substr((string) $option, 7); // after "runner_"

            if (str_starts_with((string) $option, 'runner_') && isset($tips[$number]) && is_numeric($p)) {
                $probabilities[$number] = max(0, min(100, (int) round((float) $p * 100)));
            }
        }

        if ($probabilities === []) {
            throw new RuntimeException('The decision model returned no probabilities for the tipped runners.');
        }

        arsort($probabilities);

        $other      = $answer['probabilities'][self::OTHER] ?? null;
        $confidence = $answer['confidence'] ?? null;

        return [
            'likely'        => (string) array_key_first($probabilities),
            'probabilities' => $probabilities,
            'other'         => is_numeric($other) ? max(0, min(100, (int) round((float) $other * 100))) : null,
            'confidence'    => is_numeric($confidence) ? max(0, min(100, (int) round((float) $confidence * 100))) : null,
        ];
    }
}
