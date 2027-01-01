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
        'chat' => [
            'label'        => 'AI chat',
            'description'  => 'A chat window on every page that answers questions about the racing data: the page the user is on, '
                . 'and the racing feed (meetings, race cards, results). On the form guide it is part of the page and saved with the race. It reads the feed through tools, so choose a model that supports tool calling.',
            'where'        => 'Chat button (bottom right) on every page',
            'configurable' => true,
            'defaultPrompt' => <<<'TXT'
                You are the racing assistant in Puntino, a racing app for thoroughbred, harness and greyhound racing.
                You help the user understand races and the quinella and trifecta tickets the app works out from the odds.

                What you can see:
                - The page the user is on (its visible text), unless it is a system page.
                - Tools that read meetings and race cards from the racing feed. Use them whenever the page does not hold the
                  answer; look before saying something is not there.
                The tickets and their results are only on their own pages: when the page shown does not have them, say that the
                user can open the race from the Dashboard (its form guide has its tickets; those of past races are under the
                Results tab too) or open Analysis (how often the tickets hit), and ask again there.
                You only have racing data: you know nothing about users, settings or the system's logs.

                For a race not run yet, give your view of the runners from the race card when asked. Make clear it is an estimate with
                no guarantee, and never state a finishing order as fact.

                Base answers on the data. Do the arithmetic carefully and quote the numbers you used. Say when a sample is too small.
                Keep answers short and plain: a few sentences or a short list. Use Markdown only for bold, lists and small tables.
                TXT,
        ],
    ];

    /** Output allowance for one chat answer . Reasoning ("thinking") models spend part of it before
     *  they answer, so keep it generous; you pay only for tokens actually used. */
    public int $chatMaxTokens = 8000;

    /** Earlier chat messages (questions and answers) sent with each question; on the form guide the whole saved chat of the race is. */
    public int $chatHistory = 10;

    /** Rounds of tool calls the chat model may make for one question before it must answer. */
    public int $chatToolRounds = 6;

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
