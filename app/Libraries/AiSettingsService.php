<?php

namespace App\Libraries;

use InvalidArgumentException;

/**
 * Model catalogue and feature → model assignments, in writable/ai-settings.json.
 * Kept out of the database so a restore or clone does not change model choices.
 * Missing or corrupt file means "nothing chosen" (fails safe).
 */
class AiSettingsService
{
    /** author/model, optionally ~author/model (OpenRouter "latest" aliases, e.g. ~typesafe/jev-latest). */
    public const MODEL_PATTERN = '#^~?[A-Za-z0-9][A-Za-z0-9._-]*/[A-Za-z0-9][A-Za-z0-9._:-]*$#';

    private string $path;
    private array $features;

    public function __construct(?string $path = null, ?array $features = null)
    {
        helper('secure_file');
        $this->path     = $path ?? WRITEPATH . 'ai-settings.json';
        $this->features = $features ?? config('Ai')->features;
    }

    public function features(): array
    {
        return $this->features;
    }

    /** Saved assignments, limited to features that are still registered. */
    public function models(): array
    {
        return array_intersect_key($this->read()['models'] ?? [], $this->features);
    }

    public function catalog(): array
    {
        return $this->read()['catalog'] ?? [];
    }

    public function catalogLoadedAt(): ?string
    {
        return $this->read()['catalogLoadedAt'] ?? null;
    }

    /**
     * The feature's own model, else the default model, else null.
     * Decision features never fall back: the default is a chat model, which the Decisions API cannot use.
     */
    public function modelFor(string $feature): ?string
    {
        $models = $this->models();

        return $models[$feature] ?? ($this->isDecision($feature) ? null : $models['default'] ?? null);
    }

    /** True for features that use a decision model (Config\Ai 'type' => 'decision'). */
    public function isDecision(string $feature): bool
    {
        return ($this->features[$feature]['type'] ?? '') === 'decision';
    }

    /** Replaces the catalogue. An empty list keeps the old one (a failed reload must not wipe it). */
    public function setCatalog(array $models): void
    {
        if ($models === []) {
            return;
        }

        $data                    = $this->read();
        $data['catalog']         = array_values($models);
        $data['catalogLoadedAt'] = gmdate('Y-m-d H:i:s');
        json_file_write($this->path, $data);
    }

    /**
     * Saves feature → model choices. Empty value = follow the default.
     *
     * @return array<string, array{0: ?string, 1: ?string}> changed features: [before, after]
     */
    public function setAssignments(array $input): array
    {
        $catalogTypes = [];
        foreach ($this->catalog() as $m) {
            $catalogTypes[$m['id']] = $m['type'] ?? 'text'; // catalogues loaded before decision models existed are all text
        }
        $catalogIds = array_keys($catalogTypes);
        $before       = $this->models();
        $models     = [];

        foreach ($this->features as $key => $feature) {
            $id = trim((string) ($input[$key] ?? ''));

            if ($id === '') {
                continue;
            }

            if (strlen($id) > 200 || ! preg_match(self::MODEL_PATTERN, $id)) {
                throw new InvalidArgumentException("{$feature['label']}: \"{$id}\" is not a valid model id (author/model).");
            }

            // A model that is already assigned may stay even if OpenRouter stopped listing it.
            if ($catalogIds && ! in_array($id, $catalogIds, true) && ($before[$key] ?? null) !== $id) {
                throw new InvalidArgumentException("{$feature['label']}: \"{$id}\" is not in the loaded model list. Reload the models and try again.");
            }

            // Chat and decision models use different APIs: a feature only takes its own kind.
            $type = $catalogTypes[$id] ?? null;
            if ($type !== null && ($type === 'decision') !== $this->isDecision($key)) {
                throw new InvalidArgumentException($this->isDecision($key)
                    ? "{$feature['label']}: \"{$id}\" is a chat model. Choose a decision model, such as ~typesafe/jev-latest."
                    : "{$feature['label']}: \"{$id}\" is a decision model. Choose a chat (text) model.");
            }

            $models[$key] = $id;
        }

        if (! isset($models['default'])) {
            throw new InvalidArgumentException('Choose a default model.');
        }

        $data           = $this->read();
        $data['models'] = $models;
        json_file_write($this->path, $data);

        $changed = [];

        foreach (array_keys($this->features) as $key) {
            if (($before[$key] ?? null) !== ($models[$key] ?? null)) {
                $changed[$key] = [$before[$key] ?? null, $models[$key] ?? null];
            }
        }

        return $changed;
    }

    private function read(): array
    {
        return json_file_read($this->path);
    }
}
