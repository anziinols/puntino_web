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
    ];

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
