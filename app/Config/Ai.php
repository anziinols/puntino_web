<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * AI platform settings (OpenRouter). Override from .env with the "ai." prefix,
 * e.g. ai.timeout = 90
 *
 * $features is the single source of truth for AI features. To add one:
 *   1. add a key here, e.g. 'race_summary' => ['label' => ..., 'description' => ...]
 *   2. call service('openRouter')->chat('race_summary', $messages)
 * It then appears on System → AI and uses the default model until an admin picks one.
 *
 * Keys per feature:
 *   label, description   shown on the AI page
 *   where                where in the app the feature is used (omit for 'default')
 *   configurable         true = admins can edit its prompt and upload context files
 *   defaultPrompt        instructions used until an admin saves their own
 *   type                 'decision' = uses a decision model via service('openRouter')->decide()
 *                        (omit for chat models via chat())
 */
class Ai extends BaseConfig
{
    /** API base, trailing slash required. */
    public string $baseUrl = 'https://openrouter.ai/api/v1/';

    /** Seconds per request. */
    public int $timeout = 90;

    /** Sent as X-OpenRouter-Title so usage is attributed on openrouter.ai. */
    public string $appTitle = 'Puntino';

    /** Text/vision features. 'default' is mandatory. */
    public array $features = [
        'default' => [
            'label'       => 'Default model',
            'description' => 'Used by every AI feature that has no model of its own.',
        ],
        'race_analysis' => [
            'label'        => 'Race analysis & tips',
            'description'  => 'Reads the race on the form guide (runners, form, barriers, weights, jockeys, trainers, odds, track) and returns an analysis with ranked tips. Uploaded PDFs and images need a model that accepts files and images.',
            'where'        => 'Form guide → "AI analysis" button on each race',
            'configurable' => true,
            'defaultPrompt' => <<<'TXT'
                You are an experienced racing analyst and form handicapper covering thoroughbred, harness and greyhound racing.
                Analyse the race using only the data provided and any reference material attached.

                Weigh up:
                - Recent form: the form string (Ladbrokes: placings newest on the right, 0 = 10th or worse, x = spell; PMU "musique": placing then race type, newest on the left).
                - Barrier or box draw against the distance and track (inside draws suit short trips and greyhounds).
                - Weight, jockey or driver, trainer, and the runner's track/distance/condition record.
                - Track condition, weather and rail position.
                - The market: odds show expectation; look for runners whose chances are better than their price.
                - Likely pace and race shape: who leads, who settles back.

                Be honest about uncertainty. Never invent statistics that are not in the data. Ignore scratched runners.
                TXT,
        ],
        'tip_decision' => [
            'label'        => 'Tip decision model',
            'description'  => 'Runs after the race analysis. A decision model (e.g. TypeSafe Jev) reads the race and the analysis tips (picks, value and roughie), returns the probability that each tip is the hit (wins the race), and the most likely hit gets a green dot. Needs a decision model, not a chat model. Text context files are sent as reference; PDFs and images are not.',
            'where'        => 'Form guide → AI analysis panel (green dot on the likely hit)',
            'configurable' => true,
            'type'         => 'decision',
            'defaultPrompt' => <<<'TXT'
                Which runner wins this race? The state holds the race data from the form guide and the runners an analyst tipped.
                Start from the market odds, then weigh recent form, barrier or box against the distance and track, weight, jockey or driver, trainer, track/distance/condition record and likely pace.
                Treat the analyst's reasons as claims to check, not as facts. Ignore scratched runners.
                TXT,
        ],
        'race_review' => [
            'label'        => 'Post-race analysis review',
            'description'  => 'After a race has run, reviews the saved AI analysis (and the tip decision model\'s likely hit) against the result: what went right, where it went wrong or why the winner was missed, and recommendations to improve future analyses. Reviews are saved with the analysis.',
            'where'        => 'Form guide → saved AI analysis of a race with results → "Review analysis" button',
            'configurable' => true,
            'defaultPrompt' => <<<'TXT'
                You are a senior racing analyst reviewing a pre-race analysis after the race has been run, to improve future analyses.
                You are given the race data as it was before the race, the analysis and tips that were made, and the official result.

                Be specific and evidence-based:
                - Judge the process, not just the outcome: a well-reasoned tip can lose, and a poorly reasoned one can win.
                - For the winner (and placegetters the analysis missed), identify the signals in the pre-race data that pointed to them — form, barrier/box, weight, jockey/driver, trainer, track/distance/condition record, market, pace — and whether the analysis under- or over-weighted them.
                - For each tip, say whether its reasoning held up.
                - If a decision model marked a likely hit, say whether it helped.
                - Separate bad luck or unknowable events (interference, slow start, track bias that was not in the data) from analysis mistakes.
                - Recommendations must be concrete changes to how races like this should be analysed next time.

                Never invent data or race-running events that are not in the information given.
                TXT,
        ],
    ];

    /** Output allowance for one post-race review (see $raceAnalysisMaxTokens). */
    public int $raceReviewMaxTokens = 8000;

    /**
     * OpenRouter Decisions API (decision models such as TypeSafe Jev). Features with 'type' => 'decision'
     * call it instead of chat completions and need a model from the decision model list.
     */
    public string $decisionsUrl = 'https://openrouter.ai/api/alpha/decisions';

    /**
     * Output allowance for one race analysis. Reasoning ("thinking") models spend part of it
     * before they answer, so keep it generous; you pay only for tokens actually used.
     */
    public int $raceAnalysisMaxTokens = 8000;

    /** Reasoning effort requested from thinking models: low, medium or high ('' = model default). Others ignore it. */
    public string $raceAnalysisReasoning = 'low';

    /** Context files a configurable feature may have. */
    public int $contextMaxFiles = 10;

    /** Max size of one context file, in KB. */
    public int $contextMaxKb = 5120;

    /** Context file extensions → MIME type sent to the model. */
    public array $contextTypes = [
        'txt'  => 'text/plain',
        'md'   => 'text/markdown',
        'csv'  => 'text/csv',
        'json' => 'application/json',
        'pdf'  => 'application/pdf',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
    ];
}
