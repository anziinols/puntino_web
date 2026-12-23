<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\AiFeatureService;
use App\Libraries\ChecklistService;
use App\Models\AuditLogModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * AI management: OpenRouter key, model catalogue, model per feature, test console.
 * Audit rows never contain prompts, replies or the key.
 */
class Ai extends BaseController
{
    private AuditLogModel $audit;

    public function __construct()
    {
        $this->audit = new AuditLogModel();
    }

    public function index()
    {
        $settings = service('aiSettings');
        $keys     = service('openRouterKey');

        return view('admin_ai_index', [
            'hasKey'          => $keys->exists(),
            'keySavedAt'      => $keys->savedAt(),
            'features'        => $settings->features(),
            'models'          => $settings->models(),
            'catalog'         => $settings->catalog(),
            'catalogLoadedAt' => $settings->catalogLoadedAt(),
            'history'         => $this->audit->recent(AuditLogModel::AI_ACTIONS, 100),
            'test'            => session()->getFlashdata('ai_test'),
            'featureStatus'   => $this->featureStatus($settings->features()),
        ]);
    }

    /** Configuration page of one AI feature: on/off, prompt, context files. */
    public function feature(string $key)
    {
        $features = new AiFeatureService();

        if (! $features->exists($key)) {
            throw PageNotFoundException::forPageNotFound();
        }

        if (isset(config('Ai')->features[$key]['page'])) {
            return redirect()->to(AiFeatureService::page($key)); // configured on a page of its own
        }

        return view('admin_ai_feature_form', [
            'key'      => $key,
            'feature'  => config('Ai')->features[$key],
            'settings' => $features->settings($key),
            'files'    => $features->files($key),
            'model'    => service('aiSettings')->modelFor($key),
            'config'   => config('Ai'),
            // Checklist builder (experiment): the checklist in use, its versions and how its items did; plus an AI draft
            'checklist'      => $key === ChecklistService::BUILDER ? (new ChecklistService())->adminData() : null,
            'checklistDraft' => $key === ChecklistService::BUILDER ? session()->getFlashdata('checklist_draft') : null,
        ]);
    }

    /**
     * POST admin/ai/checklist/draft — saves the builder's additional context; with next_step "draft" the builder AI
     * then drafts a checklist, which opens in the editor and is used only once saved.
     */
    public function draftChecklist()
    {
        $key = ChecklistService::BUILDER;

        try {
            (new AiFeatureService())->saveContext($key, (string) $this->request->getPost('context'));
        } catch (InvalidArgumentException $e) {
            return $this->backTo($key, 'error', $e->getMessage())->withInput();
        } catch (RuntimeException $e) {
            return $this->backTo($key, 'error', 'The context could not be saved. Check that writable/ is writable.')->withInput();
        }
        $this->audit->record('ai_feature', true, 'Checklist builder: additional context saved.', $key);

        if ($this->request->getPost('next_step') !== 'draft') {
            return $this->backTo($key, 'success', 'Additional context saved.');
        }
        if ($this->throttled('ai-checklist-draft', 3)) {
            return $this->backTo($key, 'error', 'Context saved, but no draft was made: too many attempts. Wait a minute and try again.');
        }

        try {
            $draft = (new ChecklistService())->draft();
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Details are in the application log.';
            log_message('error', 'Checklist draft failed: {msg}', ['msg' => $e->getMessage()]);
            $this->audit->record('ai_checklist', false, "Checklist draft failed: {$message}");

            return $this->backTo($key, 'error', 'Context saved, but no draft was made. ' . $message);
        }

        $used = "{$draft['used']['races']} races, {$draft['used']['reviews']} reviews and {$draft['used']['guidelines']} guidelines";
        $this->audit->record('ai_checklist', true, "Checklist drafted by {$draft['model']} from {$used} (not saved yet): {$draft['tokens']} tokens"
            . ($draft['cost'] !== null ? ', $' . $draft['cost'] : '') . '.');

        return $this->backTo($key, 'success', "Checklist generated from {$used}. Check it below and save it to use it.")->with('checklist_draft', $draft);
    }

    /** POST admin/ai/checklist — saves the edited checklist (JSON) as a new version. */
    public function saveChecklist()
    {
        $key  = ChecklistService::BUILDER;
        $json = (string) $this->request->getPost('items');

        if (mb_strlen($json) > 60000) {
            return $this->backTo($key, 'error', 'The checklist is too long.')->withInput();
        }

        try {
            $saved = (new ChecklistService())->saveVersion($json, (string) session()->get('user_id'),
                (string) $this->request->getPost('summary') ?: 'Edited by hand.', ((string) $this->request->getPost('model')) ?: null);
        } catch (InvalidArgumentException $e) {
            return $this->backTo($key, 'error', 'Not saved. ' . $e->getMessage())->withInput();
        } catch (Throwable $e) {
            log_message('error', 'Saving the checklist failed: {msg}', ['msg' => $e->getMessage()]);

            return $this->backTo($key, 'error', 'The checklist could not be saved. Details are in the application log.')->withInput();
        }

        $this->audit->record('ai_checklist', true, 'Checklist saved as a new version: ' . count($saved['list']) . ' items.');

        return $this->backTo($key, 'success', 'Checklist saved: ' . count($saved['list']) . ' items.');
    }

    public function saveFeature(string $key)
    {
        try {
            (new AiFeatureService())->save($key, (bool) $this->request->getPost('enabled'), (string) $this->request->getPost('prompt'));
        } catch (InvalidArgumentException $e) {
            return $this->backTo($key, 'error', $e->getMessage());
        } catch (RuntimeException $e) {
            return $this->backTo($key, 'error', 'The settings could not be saved. Check that writable/ is writable.');
        }

        $label = config('Ai')->features[$key]['label'];
        $this->audit->record('ai_feature', true, "{$label}: settings saved (" . ($this->request->getPost('enabled') ? 'on' : 'off') . ').', $key);

        return $this->backTo($key, 'success', 'Settings saved.');
    }

    public function uploadContext(string $key)
    {
        $features = new AiFeatureService();
        $saved    = [];

        try {
            foreach ($this->request->getFileMultiple('files') ?? [] as $file) {
                if ($file->getError() === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $saved[] = $features->addFile($key, $file);
            }
        } catch (InvalidArgumentException|RuntimeException $e) {
            $done = $saved ? ' Uploaded before the error: ' . implode(', ', $saved) . '.' : '';

            return $this->backTo($key, 'error', $e->getMessage() . $done);
        }

        if ($saved === []) {
            return $this->backTo($key, 'error', 'Choose at least one file.');
        }

        $this->audit->record('ai_feature', true, 'Context file(s) uploaded: ' . implode(', ', $saved) . '.', $key);

        return $this->backTo($key, 'success', 'Uploaded: ' . implode(', ', $saved) . '.');
    }

    public function deleteContext(string $key)
    {
        $name = (string) $this->request->getPost('name');

        try {
            (new AiFeatureService())->deleteFile($key, $name);
        } catch (InvalidArgumentException $e) {
            return $this->backTo($key, 'error', $e->getMessage());
        }

        $this->audit->record('ai_feature', true, "Context file deleted: {$name}.", $key);

        return $this->backTo($key, 'success', "Deleted {$name}.");
    }

    /** Status line per feature for the AI page: model in use, on/off, context file count. */
    private function featureStatus(array $features): array
    {
        $service = new AiFeatureService();
        $status  = [];

        foreach ($features as $key => $feature) {
            if ($key === 'default') {
                continue;
            }

            $configurable = $service->exists($key);
            $status[$key] = [
                'model'   => service('aiSettings')->modelFor($key),
                'enabled' => $configurable ? $service->settings($key)['enabled'] : true,
                'files'   => $configurable ? count($service->files($key)) : 0,
                'custom'  => $configurable && $service->settings($key)['customPrompt'],
                'configurable' => $configurable,
            ];
        }

        return $status;
    }

    private function backTo(string $key, string $type, string $message)
    {
        return redirect()->to(AiFeatureService::page($key))->with($type, $message);
    }

    public function saveKey()
    {
        if ($this->throttled('ai-key', 10)) {
            return $this->back('error', 'Too many attempts. Wait a minute and try again.');
        }

        $keys = service('openRouterKey');
        $key  = trim((string) $this->request->getPost('api_key'));

        if ($error = $keys->validate($key)) {
            return $this->back('error', $error);
        }

        try {
            $info = service('openRouter')->keyInfo($key); // verify with OpenRouter before saving
            $keys->save($key);
        } catch (RuntimeException $e) {
            $this->audit->record('ai_key', false, 'Key not saved: ' . $e->getMessage());

            return $this->back('error', 'Key not saved. ' . $e->getMessage());
        }

        $this->audit->record('ai_key', true, 'API key saved.');

        return $this->back('success', 'API key verified and saved. ' . $this->describeKey($info));
    }

    public function checkKey()
    {
        if ($this->throttled('ai-key', 10)) {
            return $this->back('error', 'Too many attempts. Wait a minute and try again.');
        }

        try {
            return $this->back('success', 'The key works. ' . $this->describeKey(service('openRouter')->keyInfo()));
        } catch (RuntimeException $e) {
            return $this->back('error', $e->getMessage());
        }
    }

    public function forgetKey()
    {
        if ($this->throttled('ai-key', 10)) {
            return $this->back('error', 'Too many attempts. Wait a minute and try again.');
        }

        try {
            service('openRouterKey')->forget();
        } catch (RuntimeException $e) {
            return $this->back('error', $e->getMessage());
        }

        $this->audit->record('ai_key', true, 'API key removed.');

        return $this->back('success', 'API key removed. AI features are off until a new key is saved.');
    }

    public function loadModels()
    {
        if ($this->throttled('ai-models', 5)) {
            return $this->back('error', 'Too many attempts. Wait a minute and try again.');
        }

        try {
            $models = service('openRouter')->models();
            service('aiSettings')->setCatalog($models);
        } catch (RuntimeException $e) {
            $this->audit->record('ai_models', false, $e->getMessage());

            return $this->back('error', 'Models not loaded. ' . $e->getMessage());
        }

        if ($models === []) {
            return $this->back('error', 'OpenRouter returned no models. The previous list was kept.');
        }

        $this->audit->record('ai_models', true, count($models) . ' models loaded.');

        return $this->back('success', count($models) . ' models loaded.');
    }

    public function saveAssignments()
    {
        $settings = service('aiSettings');

        try {
            $changed = $settings->setAssignments((array) $this->request->getPost('models'));
        } catch (InvalidArgumentException $e) {
            return $this->back('error', $e->getMessage());
        } catch (RuntimeException $e) {
            log_message('error', 'AI settings write failed: {msg}', ['msg' => $e->getMessage()]);

            return $this->back('error', 'The settings could not be saved. Check that writable/ is writable.');
        }

        if ($changed === []) {
            return $this->back('success', 'No changes.');
        }

        $features = $settings->features();
        $parts    = [];

        foreach ($changed as $key => [$before, $after]) {
            $parts[] = $features[$key]['label'] . ': ' . ($before ?? 'default') . ' → ' . ($after ?? 'default');
        }

        $this->audit->record('ai_model', true, 'AI models changed. ' . implode('; ', $parts), implode(', ', array_keys($settings->models())));

        return $this->back('success', 'AI models saved.');
    }

    public function test()
    {
        if ($this->throttled('ai-test', 5)) {
            return $this->back('error', 'Too many tests. Wait a minute and try again.');
        }

        $feature = (string) $this->request->getPost('feature');
        $prompt  = trim((string) $this->request->getPost('prompt'));

        if (! isset(config('Ai')->features[$feature]) || service('aiSettings')->isDecision($feature)) {
            return $this->back('error', 'Unknown AI feature.');
        }

        if ($prompt === '' || mb_strlen($prompt) > 2000) {
            return $this->back('error', 'Enter a prompt of up to 2000 characters.');
        }

        try {
            $reply = service('openRouter')->chat($feature, [['role' => 'user', 'content' => $prompt]], ['max_tokens' => 500]);
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'The test failed. Details are in the application log.';
            log_message('error', 'AI test failed: {msg}', ['msg' => $e->getMessage()]);
            $this->audit->record('ai_test', false, "Test via {$feature} failed: {$message}", $feature);

            return $this->back('error', $message);
        }

        $tokens = (int) ($reply['usage']['total_tokens'] ?? 0);
        $cost   = $reply['usage']['cost'] ?? null;

        $this->audit->record('ai_test', true, "Test via {$feature}: {$reply['model']}, {$tokens} tokens" . ($cost !== null ? ', $' . $cost : '') . '.', $feature);

        return redirect()->to('admin/ai')->with('ai_test', [
            'feature' => $feature,
            'prompt'  => $prompt,
            'reply'   => $reply['content'],
            'model'   => $reply['model'],
            'tokens'  => $tokens,
            'cost'    => $cost,
        ]);
    }

    private function describeKey(array $info): string
    {
        $parts = ['Usage: $' . number_format((float) ($info['usage'] ?? 0), 2)];

        if (isset($info['limit_remaining'])) {
            $parts[] = 'remaining limit: $' . number_format((float) $info['limit_remaining'], 2);
        } else {
            $parts[] = 'no credit limit set (consider adding one on openrouter.ai)';
        }

        if (! empty($info['is_free_tier'])) {
            $parts[] = 'free tier';
        }

        return implode(', ', $parts) . '.';
    }

    private function back(string $type, string $message)
    {
        return redirect()->to('admin/ai')->with($type, $message);
    }
}
