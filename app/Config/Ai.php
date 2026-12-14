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
                - The market is your starting point: market_pct is each runner's win chance implied by the odds. Move a runner off it only for specific evidence in the data.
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
        'review_insights' => [
            'label'        => 'Learnings from reviews',
            'description'  => 'Reads all post-race reviews (and the current guidelines) and reports on both the race analysis AI and the tip decision model: measured hit rates, an assessment of each, and suggested system improvements. It also writes updated guidelines: race-type ones are added to every race analysis prompt, decision-model ones to the decision model\'s instructions. Switch it off to stop adding them.',
            'where'        => 'System → AI → Learnings from reviews → "Analyse reviews" button; used by Race analysis & tips',
            'configurable' => true,
            'defaultPrompt' => <<<'TXT'
                You audit an AI racing tips system covering thoroughbred, harness and greyhound racing, and maintain its house guidelines.
                The system has two AIs: a race analysis AI that writes the tips (ranked picks, value, roughie), and a tip decision model that estimates each tip's chance to win and marks the most likely hit with a green dot.
                You are given measured performance stats, post-race reviews of past analyses (tips, finishing positions, the decision model's probabilities and whether its green dot won, what went wrong, recommendations, lessons) and the current guidelines.

                Assess both AIs honestly from the stats and reviews:
                - Analysis AI: hit rate, how often pick 1 wins, recurring reasoning mistakes, race types where it struggles.
                - Decision model: does the green dot beat simply backing pick 1 (compare when they disagree), is it calibrated (average probability vs actual win rate), is the "untipped runner wins" chance realistic.
                - Small samples: say how confident the conclusions are.

                Suggest system improvements an admin can act on: prompt changes, a different model for a feature, data the analysis lacks, workflow or feature changes.

                Write the updated list of guidelines:
                - Keep guidelines that are still supported, sharpen vague ones, merge duplicates, and drop ones the reviews contradict.
                - Add a guideline only when a pattern shows up in more than one review, or one review shows a clear, general mistake.
                - Each guideline is one concrete, actionable instruction for analysing a race before it is run (e.g. how to weigh wet-track form, wide barriers at short trips, first-up runners).
                - Do not turn bad luck or one-off race incidents into guidelines.
                - Say which race type each applies to when it is specific to one.
                - Guidelines for the decision model (applies_to D) are short instructions for judging which tipped runner wins; only add them when the reviews show a pattern in its mistakes.
                TXT,
        ],
    ];

    /** Most recent reviews sent when learning guidelines; older ones are left out. */
    public int $insightsMaxReviews = 80;

    /** Output allowance for writing guidelines; doubled once if a reasoning model runs out (see $raceAnalysisMaxTokens). */
    public int $insightsMaxTokens = 16000;

    /** Most guidelines kept in a list (and attached to the analysis prompt). */
    public int $insightsMaxGuidelines = 25;

    /** Output allowance for one post-race review (see $raceAnalysisMaxTokens). */
    public int $raceReviewMaxTokens = 8000;

    /**
     * OpenRouter Decisions API (decision models such as TypeSafe Jev). Features with 'type' => 'decision'
     * call it instead of chat completions and need a model from the decision model list.
     */
    public string $decisionsUrl = 'https://openrouter.ai/api/alpha/decisions';

    /**
     * Tip decision model calibration (TipDecisionService::calibrate()). Reviews showed it overconfident,
     * so each probability is blended with the odds-implied chance: this share goes to the model, the rest
     * to the market (1.0 = model only). Then one runner is capped at $decisionMaxProbability percent, or at
     * $decisionThinDataCap when its form shows fewer than 3 starts.
     */
    public float $decisionModelWeight = 0.5;

    public int $decisionMaxProbability = 60;

    public int $decisionThinDataCap = 50;

    /**
     * Output allowance for one race analysis. Reasoning ("thinking") models spend part of it
     * before they answer, so keep it generous; you pay only for tokens actually used.
     */
    public int $raceAnalysisMaxTokens = 8000;

    /**
     * Market baseline (RaceAnalysisService::rate()). Reviews showed the AI lost most when it opposed the
     * favourite, so each runner starts at its odds-implied win chance and the AI may only move it by up to
     * this many percentage points either way. The system then ranks the picks from the final chances.
     */
    public int $raceAnalysisMaxAdjust = 10;

    /**
     * Least expected return for a value tip, computed by the system: final win chance × decimal odds − 1.
     * 0.10 = the runner must pay at least 10% more than its rated chance deserves. Below it: no value tip.
     */
    public float $valueMinEdge = 0.10;

    /** Least final win chance (percent) for a value tip, so a long shot's rounding noise is not called value. */
    public int $valueMinChance = 5;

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
