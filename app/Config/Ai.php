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

    /** Seconds to wait for a connection to OpenRouter, per attempt (dropped connections are tried again). */
    public int $connectTimeout = 10;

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
                - Recent form: the form string (placings newest on the right, 0 = 10th or worse, x = spell).
                - Barrier or box draw against the distance and track (inside draws suit short trips and greyhounds).
                - Weight, jockey or driver, trainer, and the runner's track/distance/condition record.
                - Track condition, weather and rail position.
                - The market is your starting point: market_pct is each runner's win chance implied by the odds. Move a runner off it only for specific evidence in the data.
                - Likely pace and race shape: who leads, who settles back.

                Be honest about uncertainty. Never invent statistics that are not in the data. Ignore scratched runners.
                TXT,
        ],
        'chat' => [
            'label'        => 'AI chat',
            'description'  => 'A chat window on every page that answers questions about the racing data: the page the user is on, '
                . 'their saved analyses (results, performance) and the racing feed (meetings, race cards, results). '
                . 'It reads the data through tools, so choose a model that supports tool calling. The user can tag one race with a saved analysis.',
            'where'        => 'Chat button (bottom right) on every page',
            'configurable' => true,
            'defaultPrompt' => <<<'TXT'
                You are the racing assistant in Puntino, an AI racing tips system for thoroughbred, harness and greyhound racing.
                You help the user understand races, their saved AI analyses and how the tips performed.

                What you can see:
                - The page the user is on (its visible text), unless it is a system page.
                - Tools that read racing data: the user's saved analyses (tips and results), performance stats, and meetings
                  and race cards from the racing feed. Use them whenever the page does not hold the answer; search before
                  saying something is not there.
                - A race the user tagged with a saved analysis, when there is one. Questions marked [About the tagged race: …] are about it.
                You only have racing data: you know nothing about users, settings or the system's logs.

                A HIT means the winner was pick 1 or pick 2; otherwise it is a MISS. Lower picks, value and roughie tips do not count
                towards a hit.

                For a race not run yet, the saved analysis is the system's prediction: explain its picks, chances and reasoning, and when asked,
                give your own view of the runners from the race card and how similar races have gone. Make clear it is an estimate with
                no guarantee, and never state a finishing order as fact.

                Base answers on the data. Do the arithmetic carefully and quote the numbers you used. Say when a sample is too small.
                Keep answers short and plain: a few sentences or a short list. Use Markdown only for bold, lists and small tables.
                TXT,
        ],
    ];

    /** Output allowance for one chat answer (see $raceAnalysisMaxTokens). */
    public int $chatMaxTokens = 8000;

    /** Earlier chat messages (questions and answers) sent with each question. */
    public int $chatHistory = 10;

    /** Rounds of tool calls the chat model may make for one question before it must answer. */
    public int $chatToolRounds = 6;

    /** Most characters of the page's visible text sent with a question. */
    public int $chatPageChars = 15000;

    /**
     * PHP command-line binary used to start the background run from a web request. Empty = worked out from the
     * running PHP (under Apache, XAMPP's php\php.exe next to apache\), falling back to "php" on the PATH.
     */
    public string $phpBinary = '';

    /**
     * OpenRouter Decisions API (decision models such as TypeSafe Jev). Features with 'type' => 'decision'
     * call it instead of chat completions and need a model from the decision model list. No feature uses one now.
     * OpenRouter moved it out of alpha: models now list /api/v1/decisions.
     */
    public string $decisionsUrl = 'https://openrouter.ai/api/v1/decisions';

    /**
     * Output allowance for one race analysis. Reasoning ("thinking") models spend part of it
     * before they answer, so keep it generous; you pay only for tokens actually used.
     */
    public int $raceAnalysisMaxTokens = 8000;

    /**
     * Market baseline (RaceAnalysisService::rate()). Past races showed the AI lost most when it opposed the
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
