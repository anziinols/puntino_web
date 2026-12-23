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
 *   page                 route of the feature's own page, when it is not configured under System → AI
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
        'race_review' => [
            'label'        => 'Post-race analysis review',
            'description'  => 'After a race has run, reviews the saved AI analysis against the result: what went right, where it went wrong or why the winner was missed, and recommendations to improve future analyses. Reviews are saved with the analysis.',
            'where'        => 'Form guide → saved AI analysis of a race with results → "Review analysis" button',
            'configurable' => true,
            'defaultPrompt' => <<<'TXT'
                You are a senior racing analyst reviewing a pre-race analysis after the race has been run, to improve future analyses.
                You are given the race data as it was before the race, the analysis and tips that were made, and the official result.

                Be specific and evidence-based:
                - Judge the process, not just the outcome: a well-reasoned tip can lose, and a poorly reasoned one can win.
                - For the winner (and placegetters the analysis missed), identify the signals in the pre-race data that pointed to them — form, barrier/box, weight, jockey/driver, trainer, track/distance/condition record, market, pace — and whether the analysis under- or over-weighted them.
                - For each tip, say whether its reasoning held up.
                - Tips start from the market (market_pct) and the analysis may only adjust it: say whether each adjustment away from the market was justified.
                - Separate bad luck or unknowable events (interference, slow start, track bias that was not in the data) from analysis mistakes.
                - Recommendations must be concrete changes to how races like this should be analysed next time.

                Never invent data or race-running events that are not in the information given.
                TXT,
        ],
        'review_analysis' => [
            'label'        => 'Review analysis (suggested fixes)',
            'description'  => 'Reads the post-race reviews and reports on the race analysis AI: measured hit rates against simply backing the favourite, an assessment, and suggested updates and fixes to the system for an admin to act on. It never changes the guidelines.',
            'where'        => 'Racing → Guidelines → "Analyse reviews" button',
            'configurable' => true,
            'defaultPrompt' => <<<'TXT'
                You audit an AI racing tips system covering thoroughbred, harness and greyhound racing.
                The race analysis AI starts from the market (each runner's odds-implied win chance), adjusts runners by a capped number of points for specific evidence, and the system ranks the tips (picks, value, roughie) from the result.
                You are given measured performance stats, post-race reviews of past analyses (tips, finishing positions, what went wrong, recommendations, lessons) and the guidelines it has now.

                Assess the system honestly from the stats and reviews:
                - Hit rate, how often pick 1 wins, recurring reasoning mistakes, race types where it struggles.
                - The market: does pick 1 beat simply backing the favourite; when the AI's adjustments moved pick 1 off the favourite, who won.
                - Small samples: say how confident the conclusions are.

                Suggest updates and fixes an admin can act on: prompt changes, a different model for a feature, data the analysis lacks, workflow or feature changes.
                Suggest only what the reviews show is needed, and say what shows it. A review can be wrong too: check its claims against the stats and the other reviews.
                TXT,
        ],
        'review_insights' => [
            'label'        => 'Guidelines (learnt from reviews)',
            'page'         => 'admin/guidelines',
            'description'  => 'Improves the guidelines from the post-race reviews step by step (refines, adds, and brings back past ones with a proven record). They are added to every race analysis prompt (by race type). Switch it off to stop adding them.',
            'where'        => 'Racing → Guidelines; used by Race analysis & tips',
            'configurable' => true,
            'defaultPrompt' => <<<'TXT'
                You maintain the house guidelines of an AI racing tips system covering thoroughbred, harness and greyhound racing.
                The race analysis AI starts from the market (each runner's odds-implied win chance), adjusts runners by a capped number of points for specific evidence, and the system ranks the tips (picks, value, roughie) from the result.
                You are given the current guidelines with their records, measured performance stats and post-race reviews of past analyses (tips, finishing positions, what went wrong, recommendations, lessons).

                Improve the guidelines by small steps, never by rewriting the list:
                - First assess each guideline in use by its record, and study the past ones with their results. Then ask of every change you
                  consider: is it necessary? If not, leave it out. Changing nothing is a good outcome.
                - Never touch a guideline that brings hits (proven), or one that cannot be judged yet. Refine or retire only a failing one,
                  and name the reviews where it hurt.
                - Add a guideline only when at least 3 of the reviews given show the same pattern and no guideline covers it, and name those
                  reviews. Fewer, well-supported guidelines beat many specific ones: one race is never enough.
                - Each guideline is one concrete, actionable instruction for analysing a race before it is run (e.g. how to weigh wet-track form, wide barriers at short trips, first-up runners).
                - Do not turn bad luck or one-off race incidents into guidelines.
                - Say which race type each applies to when it is specific to one.
                - Guidelines must work with the market baseline: they say when to adjust a runner up or down from its market chance, not how to rank runners from scratch.
                  The market already prices obvious factors (draw, weight, class), so a guideline needs evidence that the market under- or over-rates them.
                - Only write guidelines about how to rate runners. The system itself ranks the picks, chooses the value tip, keeps the
                  avoid list clear of picks and checks the output, so do not write guidelines about those.
                - The tip decision model (green dot) has been removed: ignore what older reviews say about it.
                TXT,
        ],
        'chat' => [
            'label'        => 'AI chat',
            'description'  => 'A chat window on every page that answers questions about the racing data: the page the user is on, '
                . 'their saved analyses (results, reviews, performance), the racing feed (meetings, race cards, results) and the learnt guidelines. '
                . 'It reads the data through tools, so choose a model that supports tool calling. The user can tag one race with a saved analysis.',
            'where'        => 'Chat button (bottom right) on every page',
            'configurable' => true,
            'defaultPrompt' => <<<'TXT'
                You are the racing assistant in Puntino, an AI racing tips system for thoroughbred, harness and greyhound racing.
                You help the user understand races, their saved AI analyses and how the tips performed.

                What you can see:
                - The page the user is on (its visible text), unless it is a system page.
                - Tools that read racing data: the user's saved analyses (tips, results, post-race reviews), performance stats,
                  meetings and race cards from the racing feed, and the racing guidelines learnt from reviews. Use them whenever
                  the page does not hold the answer; search before saying something is not there.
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
        'review_trigger' => [
            'label'        => 'Review trigger (decision model)',
            'description'  => 'After each post-race review, a decision model sorts its recommendations into the review error categories. Once the same kind of recommendation has come up in enough reviews since the current guidelines, it starts a background run that reviews the other resulted races and updates the guidelines to address it.',
            'where'        => 'Runs after every "Review analysis"; starts php spark reviews:auto in the background',
            'configurable' => true,
            'type'         => 'decision',
            'defaultPrompt' => <<<'TXT'
                You sort recommendations from post-race reviews of a racing tips AI into categories, so recurring problems can be found.
                Each question gives one recommendation. Choose the category of change to race analysis it asks for.
                Choose "other" when it fits none of them, or when it is about luck, missing data or the system rather than how runners are rated.
                TXT,
        ],
        // Conditional checklist experiment (ChecklistService, Racing → Checklist): kept apart from the analysis and tips
        'checklist_builder' => [
            'label'        => 'Checklist builder (experiment)',
            'description'  => 'Generates the conditional checklist used on Racing → Checklist: items with point levels and conditions. It analyses every resulted race, the post-race reviews and the guidelines with their records, plus how the current checklist did and your additional context. Drafts are checked and saved by an admin, each as a new version.',
            'where'        => 'System → AI → Checklist builder → "Generate checklist"',
            'configurable' => true,
            'defaultPrompt' => <<<'TXT'
                You design and maintain a conditional checklist for rating runners in thoroughbred, harness and greyhound races.
                Another AI scores every runner against each item using only the form guide data: runners, form string, barrier or box,
                weight, jockey or driver, trainer, odds and price moves, speed map, form comments and form indicators, track condition,
                distance, rail, direction, surface and start type. So every item must be answerable from that data.

                You are given what the system learnt from all past races: signals measured against the market, what winners had in common,
                the guidelines with their records, and notes from the post-race reviews. Work from the evidence to the items:
                - First look for signals that win clearly more, or clearly less, often than the market expected, then for guidelines that
                  proved themselves, then for patterns that keep coming back in the review notes. Measured figures outrank opinions.
                - A signal that wins often but no more than expected is already in the price: it deserves few points or none.
                - Points only add. For a signal that does worse than expected, ask the question so that runners without it score.
                - Race types differ: use applies_to, and conditions, where the evidence is specific to a type, distance or track.

                - Each item is one clear question about a runner, with point levels defined precisely enough that two people would give the same score.
                - Use conditions so an item only counts where it matters: race facts (track condition, distance band, surface, start type),
                  or a runner's score on another item.
                - Give more points to items the measured results show pick winners the market misses. Reword or re-weight weak items,
                  and drop items whose high scorers win no more often than the market expects. Small samples: be cautious.
                - Fewer, sharper items beat many overlapping ones.
                TXT,
        ],
        'checklist_scoring' => [
            'label'        => 'Checklist scoring (experiment)',
            'description'  => 'Scores every runner of a race against the conditional checklist on Racing → Checklist. It only chooses a point level per runner and item, with a short reason; the system checks the conditions and adds the totals. Nothing it does reaches the race analysis or tips.',
            'where'        => 'Racing → Checklist → "Score checklist"',
            'configurable' => true,
            'defaultPrompt' => <<<'TXT'
                You score runners against a checklist for a racing experiment, using only the race data given.
                For each item and runner asked for, choose exactly one of the item's point levels: the one whose definition the evidence fits.
                When the data does not show the evidence for a higher level, choose the lowest level.
                Never invent form, statistics or race events. Keep each reason short and quote the evidence.
                TXT,
        ],
        // "AI's own view" test (OwnViewService, Racing → Own view): kept apart from the analysis and tips
        'own_view' => [
            'label'        => "AI's own view (test)",
            'description'  => 'Rates a race from form, draw, pace and conditions without seeing any odds, and gets its own picks. They are shown beside the current tips and compared with them and with the market on Racing → Own view. Nothing it does reaches the race analysis or tips.',
            'where'        => 'Form guide → made automatically after each AI analysis of a race that has not started, or with "Get the AI\'s own view"',
            'configurable' => true,
            'defaultPrompt' => <<<'TXT'
                You are an experienced form analyst for thoroughbred, harness and greyhound racing. Judge the race yourself, using only the data provided.
                You are not given any odds: work out each runner's real chance of winning from the evidence.

                Weigh up:
                - Recent form: the form string (placings newest on the right, 0 = 10th or worse, x = spell). Judge the whole string, not one run.
                - Class: prize money earned compared with the field and with this race's prize.
                - Barrier or box draw against the distance, the direction and the number of runners.
                - Likely pace: count the Leader and Pace runners on the speed map, who gets an easy lead and who is caught wide or behind.
                - Best times compared with the field, weight, gear, jockey or driver and trainer figures.
                - Track condition, weather, rail position and surface.

                Compare every runner with the others before setting chances. Spread the chances honestly: an open race has no runner far ahead,
                a race with one clear standout does. Never invent statistics that are not in the data. Ignore scratched runners.
                TXT,
        ],
    ];

    /** Output allowance for one checklist scoring pass or builder draft (see $raceAnalysisMaxTokens). */
    public int $checklistMaxTokens = 12000;

    /** Most characters of post-race review notes sent to the checklist builder, newest first (ChecklistEvidence; about 4 per token). */
    public int $checklistReviewChars = 300000;

    /** Output allowance for one chat answer (see $raceAnalysisMaxTokens). */
    public int $chatMaxTokens = 8000;

    /** Earlier chat messages (questions and answers) sent with each question. */
    public int $chatHistory = 10;

    /** Rounds of tool calls the chat model may make for one question before it must answer. */
    public int $chatToolRounds = 6;

    /** Most characters of the page's visible text sent with a question. */
    public int $chatPageChars = 15000;

    /** Most recent reviews sent when learning guidelines; older ones are left out. */
    public int $insightsMaxReviews = 80;

    /** Output allowance for writing guidelines; doubled once if a reasoning model runs out (see $raceAnalysisMaxTokens). */
    public int $insightsMaxTokens = 16000;

    /**
     * Most guidelines the list may grow to (GuidelineUpdater); each race only gets those for its type and distance.
     * Once full, a new one can only replace a guideline that had a fair trial ($insightsTrialRaces) and was no help.
     */
    public int $insightsMaxGuidelines = 20;

    /** Most new guidelines per update: growth in small steps, so lists do not fit noise. */
    public int $insightsMaxNew = 3;

    /** Most proven guidelines of past versions brought back per update. */
    public int $insightsMaxRestored = 5;

    /** Reviewed races that must cite a guideline before its record counts as proven or failing (GuidelineUpdater). */
    public int $insightsTrackMin = 5;

    /**
     * Times a guideline must have hurt, and at least twice as often as it helped, before the next update retires it.
     * Its tips must also hit less often than usual: the reviewer's opinion alone retires nothing.
     */
    public int $insightsRetireHurt = 5;

    /** Failed versions (wordings) of one guideline after which it is retired instead of refined again. */
    public int $insightsMaxFailed = 3;

    /** Reviewed races a guideline must have been given to before it can be replaced for being no help. */
    public int $insightsTrialRaces = 20;

    /**
     * Least number of reviews that must support a guideline the AI adds; ones it says fewer reviews support are
     * dropped. Hand-edited guidelines are not checked.
     */
    public int $insightsMinSupport = 3;

    /**
     * Once at least this many of the reviews read carry error tags, a guideline the AI ties to a tag gets its
     * support counted by the system from the tags (not the AI's own number) and is marked verified. Below it
     * (reviews written before tags existed) the AI's count is used, marked unverified.
     */
    public int $insightsVerifyFrom = 20;

    /** Output allowance for one post-race review (see $raceAnalysisMaxTokens). */
    public int $raceReviewMaxTokens = 8000;

    /**
     * Fixed error categories a post-race review tags its mistakes with (RaceReviewService). The system counts
     * them itself, so a guideline's support is measured instead of taken from the AI (ReviewInsightsService).
     * Keys are stored with reviews: add new ones freely, but don't rename or remove keys already in use.
     */
    public array $reviewErrorTags = [
        'market_overridden'  => 'moved a runner away from its market chance without enough evidence',
        'market_too_trusted' => 'stayed with the market where the data gave a clear reason to move',
        'recent_form'        => 'misread recent form (form string, last starts, margins)',
        'class_change'       => 'misjudged a rise or drop in class',
        'track_condition'    => 'misjudged wet / heavy (or firm) track form',
        'distance'           => 'misjudged suitability to the distance',
        'track_record'       => 'misjudged the runner\'s record at this track',
        'barrier_box'        => 'misjudged the barrier or box draw',
        'pace_map'           => 'misread the likely pace or race shape (leader, settling position)',
        'first_up_spell'     => 'misjudged a first-up or returning runner',
        'weight'             => 'misjudged weight or weight change',
        'rider_trainer'      => 'misjudged jockey, driver or trainer influence',
        'gear_start_type'    => 'misjudged gear changes or harness start type (mobile / standing)',
        'data_gap'           => 'the data needed was missing (not an analysis error)',
        'luck'               => 'unknowable race event: interference, slow start, fall (not an analysis error)',
    ];

    /** Error tags that are not analysis mistakes: counted and shown, but never turned into guidelines. */
    public array $reviewNonErrorTags = ['data_gap', 'luck'];

    /**
     * Review trigger (feature review_trigger, ReviewTriggerService). After each review the decision model sorts its
     * recommendations into the error categories ($reviewErrorTags, analysis errors only, plus "other"). When one
     * category comes up in at least $reviewTriggerMin reviews written since the current guideline version, the
     * background run (php spark reviews:auto) starts. A recommendation counts only when the model gives its
     * category at least $reviewTriggerMinConfidence (0-1).
     */
    public int $reviewTriggerMin = 3;
    public float $reviewTriggerMinConfidence = 0.5;

    /**
     * The background run started by the trigger (php spark reviews:auto): most reviews written per run, how many
     * days back a resulted race is still reviewed, and how many failed AI tries before giving up on one.
     */
    public int $autoReviewLimit = 10;
    public int $autoReviewDays = 3;
    public int $autoReviewMaxAttempts = 3;

    /**
     * PHP command-line binary used to start the background run from a web request. Empty = worked out from the
     * running PHP (under Apache, XAMPP's php\php.exe next to apache\), falling back to "php" on the PATH.
     */
    public string $phpBinary = '';

    /**
     * OpenRouter Decisions API (decision models such as TypeSafe Jev). Features with 'type' => 'decision'
     * call it instead of chat completions and need a model from the decision model list. Used by the review
     * trigger (review_trigger). OpenRouter moved it out of alpha: models now list /api/v1/decisions.
     */
    public string $decisionsUrl = 'https://openrouter.ai/api/v1/decisions';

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
