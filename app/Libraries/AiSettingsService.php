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
    /** author/model, optionally ~author/model (OpenRouter "latest" aliases). */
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

    /** The loaded models. Lists loaded before 2026-12-28 also hold decision models, which no feature uses: those are left out. */
    public function catalog(): array
    {
        return array_values(array_filter($this->read()['catalog'] ?? [], static fn ($m) => ($m['type'] ?? 'text') === 'text'));
    }

    public function catalogLoadedAt(): ?string
    {
        return $this->read()['catalogLoadedAt'] ?? null;
    }

    /** The feature's own model, else the default model, else null. */
    public function modelFor(string $feature): ?string
    {
        $models = $this->models();

        return $models[$feature] ?? $models['default'] ?? null;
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
        $catalogIds = array_column($this->catalog(), 'id');
        $before     = $this->models();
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
