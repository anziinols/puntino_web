# AI Management — Feature Documentation & Porting Guide

> Source app: PMA (CodeIgniter 4) · Page: `GET /dakoii/ai` · Provider: [OpenRouter](https://openrouter.ai)
> Purpose of this document: describe the feature completely enough to rebuild it in another application.

---

## 1. What the feature is

**AI Management** is an admin-only control panel that makes AI a *configurable platform service* instead of
something hard-coded into each feature. It manages:

1. **One API key** (OpenRouter), stored outside the database, verified before it is saved, never shown again.
2. **A model catalogue** loaded on demand from OpenRouter (name, context size, price, input modalities).
3. **A feature registry**: every AI feature in the app has a key (e.g. `payee_extract`). The admin picks a model
   per feature, or lets it follow the **default** model.
4. **A separate image-editing registry**: image-to-image features (e.g. `signature_refine`) with their own model
   catalogue (OpenRouter Images API), **no default fallback** — a feature is *off* until a model is chosen.
5. **A test console**: send a prompt through any feature's model and see reply, model, tokens and cost.
6. **An audit trail**: every key/model/test action is logged (never prompts, replies or the key).

Application code never names a model. It calls:

```php
service('openRouter')->chat('payee_extract', $messages);              // text / vision
service('openRouter')->editImage('signature_refine', $prompt, $dataUrl); // image → image
```

…and the model chosen on the AI Management page is used. Swapping models = no deploy.

Why OpenRouter: one key gives access to OpenAI, Anthropic, Google, Meta, Mistral, etc. through one
OpenAI-compatible API, with a public model list that includes prices and modalities.

---

## 2. Architecture

```
┌──────────────────────── Admin UI (/dakoii/ai) ───────────────────────┐
│ API key card │ Model catalogue │ Model per feature │ Image models │ Test │ History │
└───────┬──────────────┬──────────────────┬───────────────┬─────────┬─────┘
        │  AJAX POST (JSON reply → flash → page reload = POST-redirect-GET)
        ▼
  Controllers\Dakoii\Ai  ──throttle──audit──►  dakoii_audit_logs (DB)
        │
        ├── OpenRouterKeyService   → writable/credentials/openrouter-key   (0600, dir 0700, Deny all)
        ├── AiSettingsService      → writable/ai-settings.json             (atomic write)
        │        ▲ registry: Config\Ai::$features / $imageFeatures
        └── OpenRouterService  (HTTP client; the ONLY class that talks to OpenRouter)
                 ▲
   ┌─────────────┼──────────────────────────────┐
   │ Consumers (feature code)                   │
   │  • BaseController::aiAssist() → AiFormAssistService::fill()  (document → form fields)
   │  • Admin\Profile::refine()    → editImage() → SignatureImage::finish()
   └────────────────────────────────────────────┘
```

### File map (PMA)

| Layer | File | Role |
|---|---|---|
| Config | `app/Config/Ai.php` | Base URL, timeouts, app title, **feature registries** |
| Service locator | `app/Config/Services.php` | `openRouterKey()`, `aiSettings()`, `openRouter()` shared instances |
| Key store | `app/Services/OpenRouterKeyService.php` | Read/validate/save/forget the key file |
| Settings store | `app/Services/AiSettingsService.php` | Catalogues + feature→model maps in JSON |
| API client | `app/Services/OpenRouterService.php` | `models()`, `keyInfo()`, `chat()`, `imageModels()`, `editImage()` |
| Form assist | `app/Services/AiFormAssistService.php` | Generic "documents → form values" engine |
| Controller | `app/Controllers/Dakoii/Ai.php` | Admin page + 8 POST actions |
| Base helpers | `app/Controllers/BaseController.php` | `jsonSuccess/jsonError`, `throttle()`, `aiAssist()` |
| Audit | `app/Models/AuditLogModel.php` (`AI_ACTIONS`) + migration `CreateDakoiiAuditLogs` | History table |
| View | `app/Views/dakoii/dakoii_ai_index.php` | Admin page (Bootstrap 5, Select2, DataTables) |
| Assist modal | `app/Views/admin/admin_ai_assist_modal.php` + `public/js/pma_app.js` (AI assist block) | Reusable upload-and-fill modal |
| Image post-process | `app/Libraries/SignatureImage.php` | Make background transparent, trim, recolour |
| Routes | `app/Config/Routes.php` (group `dakoii`, filter `dakoiiauth:admin`) | |

---

## 3. Configuration & feature registry

`app/Config/Ai.php` (overridable from `.env` with the `ai.` prefix, e.g. `ai.timeout = 90`):

| Setting | Default | Meaning |
|---|---|---|
| `baseUrl` | `https://openrouter.ai/api/v1/` | API base (trailing slash required) |
| `timeout` | `60` | Seconds per text request |
| `imageTimeout` | `180` | Seconds per image-edit request (image models are slow) |
| `appTitle` | `PMA` | Sent as `X-OpenRouter-Title` so usage is attributed on openrouter.ai |
| `features` | see below | Text/vision features. **`default` is mandatory.** |
| `imageFeatures` | see below | Image-to-image features. No default. |

```php
public array $features = [
    'default'       => ['label' => 'Default model',          'description' => 'Used by every AI feature that has no model of its own.'],
    'payee_extract' => ['label' => 'Payee AI assist',         'description' => 'Reads uploaded documents… Choose a model that accepts images and files.'],
    'claim_extract' => ['label' => 'Funding claim AI assist', 'description' => '…'],
];

public array $imageFeatures = [
    'signature_refine' => ['label' => 'Signature & stamp refine', 'description' => '…Choose a model that accepts an input image.'],
];
```

**The registry is the single source of truth.** The admin page renders one row per entry; the settings
service drops any saved assignment whose key is no longer registered; the test endpoint rejects unknown keys.
Adding an AI feature = add a key here + call the client with that key. Nothing else.

---

## 4. Storage

Deliberately **not in the database**: a DB restore/clone (e.g. prod → staging) must not change or leak the
AI key or model choices. Both files are `.gitignore`d.

### 4.1 API key — `writable/credentials/openrouter-key`

- Plain text, one line. Directory `0700`, file `0600` (chmod applied to the temp file **before** writing the secret).
- Directory contains `.htaccess` → `Require all denied` and an `index.html`.
- Atomic save: write `openrouter-key.tmp` → `rename()`.
- Format validation: `/^sk-or-[A-Za-z0-9_-]{16,200}$/`. A file that fails validation is treated as "no key".
- Only `filemtime()` is ever displayed ("Saved 2026-11-20 10:14"). The key never goes to a view, log, JSON, or exception message.

### 4.2 Settings — `writable/ai-settings.json`

```json
{
  "models":       { "default": "openai/gpt-4o-mini", "payee_extract": "google/gemini-2.5-flash" },
  "catalog":      [ { "id": "openai/gpt-4o-mini", "name": "OpenAI: GPT-4o-mini", "context_length": 128000,
                      "prompt_price": 1.5e-7, "completion_price": 6e-7, "input_modalities": ["text","image","file"] } ],
  "catalogLoadedAt": "2026-11-25 03:10:00",
  "imageModels":  { "signature_refine": "openai/gpt-image-1" },
  "imageCatalog": [ { "id": "openai/gpt-image-1", "name": "…", "params": { "output_format": ["png","jpeg"], "quality": true },
                      "pricing": [ { "billable": "output_image", "unit": "image", "cost": 0.04 } ] } ],
  "imageCatalogLoadedAt": "2026-11-25 03:12:00"
}
```

- Atomic write (`.tmp` + `rename`, `LOCK_EX`). Missing/corrupt file ⇒ empty array ⇒ "nothing chosen" (fails safe).
- Times stored in UTC; the view converts to local time.
- Model id validation (used everywhere): `^[A-Za-z0-9][A-Za-z0-9._-]*/[A-Za-z0-9][A-Za-z0-9._:-]*$`, max 200 chars
  (`author/slug` with optional `:variant`, e.g. `meta-llama/llama-3.1-8b-instruct:free`).

### 4.3 Resolution rules

| Call | Rule | Nothing set ⇒ |
|---|---|---|
| `modelFor($feature)` | own model → `default` model | `null` → `chat()` throws "No AI model is chosen yet…" |
| `imageModelFor($feature)` | own model only | `null` → feature is **off** (UI hides the button) |

### 4.4 Save rules (`setAssignments` / `setImageAssignments`)

- Only registered keys are kept; empty value = "follow default" (text) or "off" (image).
- Each value must be a valid model id **and**, if a catalogue is loaded, present in it
  ("not in the loaded model list. Reload the models and try again.").
- Text map must contain `default` ("Choose a default model.").
- A model that disappears from a newer catalogue stays assigned; the UI shows it as
  "*id* (no longer listed by OpenRouter)" so the admin notices.

---

## 5. OpenRouter client (`OpenRouterService`)

All HTTP goes through one private `request($method, $path, $key, $body, $keyRequired, $timeout)`:

- Headers: `Accept: application/json`, `Authorization: Bearer <key>`, `HTTP-Referer: <base_url>`, `X-OpenRouter-Title: <appTitle>`.
- `http_errors => false`; status mapped to **user-safe** messages:
  - 401 → "OpenRouter rejected the API key…"
  - 402 → "The OpenRouter account has no credits left…"
  - 429 → "OpenRouter rate limit reached…"
  - other → "OpenRouter error (HTTP n): <provider message, max 300 chars>"
  - network failure → logged server-side; user sees "OpenRouter could not be reached…"
- Every failure is a `RuntimeException` whose message is safe to show; the key never appears in it.

| Method | Endpoint | Notes |
|---|---|---|
| `models()` | `GET models` | Key optional. Keeps `id, name (≤150), context_length, prompt_price, completion_price, input_modalities`. Price `-1` (variable, e.g. `openrouter/auto`) → `null`. Invalid ids skipped. Sorted by name. |
| `keyInfo(?key)` | `GET key` | Returns usage / `limit_remaining` / `is_free_tier`. Used to **verify a key before saving**. |
| `chat($feature, $messages, $options)` | `POST chat/completions` | Body `{model, messages} + options` (`temperature`, `max_tokens`…). Checks `choices[0].error`. Returns `{content, model, usage, id}` — `model` is what OpenRouter actually used. |
| `imageModels()` | `GET images/models` | Keeps models whose `input_modalities` include `image`. Stores `supported_parameters` (enum values or `true`). Then fetches prices. |
| *(private)* `imagePricing(ids)` | `GET images/models/{id}/endpoints` | `curl_multi`, batches of 10, 20 s timeout each. Keeps the **cheapest provider's** base prices (no variants). Failure ⇒ no price, not an error. |
| `editImage($feature, $prompt, $dataUrl)` | `POST images` | Body `{model, prompt, input_references:[{type:image_url,image_url:{url}}], response_format:"b64_json"}`; adds `output_format=png`, `quality=high` **only if the model lists them**. Uses `imageTimeout`. Returns `{bytes, mime, model, cost}`. |

Design notes:
- No transparency/background parameter is sent for images (providers reject it inconsistently); the prompt asks
  for background removal and the app makes it transparent locally.
- Cost is read from `usage.cost` when OpenRouter returns it.

---

## 6. Admin controller & endpoints

All routes are inside the admin portal group with an **admin-only** auth filter (`dakoiiauth:admin`) and CSRF.

| Method | Route | Action | Throttle (per admin/min) | Audit action |
|---|---|---|---|---|
| GET | `dakoii/ai` | Render page | – | – |
| POST | `dakoii/ai/key` | Validate format → `keyInfo($key)` → save | 10 (`dakoii-ai-key`) | `ai_key` ✓/✗ |
| POST | `dakoii/ai/key/check` | `keyInfo()` of saved key, show usage/limit | 10 (shared bucket) | – |
| POST | `dakoii/ai/key/delete` | Delete key file | 10 (shared bucket) | `ai_key` |
| POST | `dakoii/ai/models` | `models()` → `setCatalog()` (empty list ⇒ keep old) | 5 (`dakoii-ai-models`) | `ai_models` ✓/✗ |
| POST | `dakoii/ai/assignments` | `setAssignments(models[...])`, diff before/after | – | `ai_model` (only if changed) |
| POST | `dakoii/ai/image-models` | `imageModels()` → `setImageCatalog()` | 5 (shared bucket) | `ai_models` |
| POST | `dakoii/ai/image-assignments` | `setImageAssignments(image_models[...])` | – | `ai_model` |
| POST | `dakoii/ai/test` | `chat(feature, [prompt], max_tokens 500)` | 5 (`dakoii-ai-test`) | `ai_test` (model + tokens only) |

### Response pattern

- JSON envelope everywhere: `{success, message, errors?, csrf_token, ...}` (fresh CSRF token on every reply).
- Most actions use **flash + reload**: `back()` stores `{success, message}` in flashdata `ai_result` and returns
  `{redirect: site_url('dakoii/ai')}`; the generic AJAX handler follows it. Failures use HTTP 409 with the same redirect.
- Validation errors → 422 with `errors[field]`; rate limit → 429; AI failure on test → 502.
- `test` is the exception: it replies with `{reply, model, tokens, cost}` and the page renders it in place.

### Key flow

```
admin pastes key ─► format regex ─► GET /key with that key ─► OK? save file (atomic, 0600) ─► audit ✓
                                                       └─► 401/402/... ─► audit ✗, show reason, nothing saved
```

Message after save/check, built by `describeKey()`: `Usage: $1.23, remaining limit: $8.77, free tier.`

### Assignment diff audit

`"AI models changed. Payee AI assist: default → google/gemini-2.5-flash; Default model: a/b → c/d"`
(`subject` column = comma list of features that now have a model).

---

## 7. Admin page UI (`dakoii_ai_index.php`)

Sections, top to bottom:

1. **Intro + flash result** alert; **"AI is not set up yet"** warning when key or default model is missing.
2. **API key card** — password input (`autocomplete=new-password`), *Save/Replace key*, *Check key & usage*,
   *Remove key* (confirm dialog). Shows "Saved <date>. The key is stored on the server only and is never shown again."
   Links to `openrouter.ai/settings/keys` and recommends a credit limit.
3. **Available models card** — "N text models from M providers, loaded <date>", *Load/Reload models*.
4. **Model per feature** — one row per registry entry (label, description, picker). Default is required
   (`*`); others show placeholder "Use the default model (current/default-id)" and are clearable.
   - With a catalogue: **Select2** dropdown grouped by provider (`id` prefix before `/`), each option shows
     `id · 128K context · $0.15 in / $0.6 out per 1M` (or `Free` / `variable`).
     Custom matcher: **every typed word** must appear in name, id, provider or price line.
   - Without a catalogue: plain monospace text input for a raw model id (so the feature works even if listing fails).
5. **Image editing models** — same pattern, On/Off badge per feature, price line such as
   `out $0.04/image, image in $0.01/image` (token prices shown per 1M), cheapest provider.
6. **Test** — feature select (shows the resolved model), prompt textarea (max 2000), *Send test* (disabled
   until key + default exist). Result: `model · tokens · $cost` and the reply in a pre-wrap box. Not stored.
7. **Recent AI activity** — last 100 audit rows for `AI_ACTIONS` in a DataTable (When, Action, Result, Details, By).

---

## 8. Consumers — how features use the service

### 8.1 Pattern A — raw chat

```php
$reply = service('openRouter')->chat('my_feature', [
    ['role' => 'system', 'content' => '…'],
    ['role' => 'user',   'content' => '…'],
], ['temperature' => 0, 'max_tokens' => 800]);
$reply['content']; $reply['model']; $reply['usage']['total_tokens'];
```

### 8.2 Pattern B — "AI assist" (documents → form fields)

Used by Payees and Funding Claims. Generic, reusable engine: **one controller line per form.**

**Controller:**
```php
// Routes: $routes->post('payees/ai-extract', 'Payees::aiExtract');
public function aiExtract()
{
    return $this->aiAssist('payee_extract',
        'You extract payee (supplier) details … from registration forms, invoices, bank letters and IDs.',
        [
            'name'       => ['text',   'Payee display name.'],
            'form_date'  => ['date',   'Date on the form.'],                    // YYYY-MM-DD
            'amount'     => ['number', 'Amount in kina.'],                       // "1234.50"
            'gst'        => ['bool',   'true when GST is charged.'],
            'payee_type' => ['enum',   'Kind of payee.', ['entity' => 'Business', 'employee' => 'Staff', 'other' => 'Other']],
        ]);
}
```
Schema keys **are the HTML input names** of the form.

**Request** (browser → server, JSON): `{ files: [{name, data: "data:<mime>;base64,..."}], notes: "..." }`
**Response:** `{ success, message: "5 field(s) filled. Please check them before saving.", fields: {name: value} }`

**`AiFormAssistService::fill()` steps:**
1. Limits: ≤10 files, ≤20 MB total decoded, notes ≤5000 chars; need files *or* notes.
2. Convert each data URL to a message part:
   - `image/*` → `{type: image_url, image_url: {url: dataUrl}}`
   - `application/pdf` → `{type: file, file: {filename, file_data: dataUrl}}`
   - `text/*` → `{type: text, text: "Document \"name\":\n<≤100k chars>"}`
   - anything else → 422 "not a supported type".
3. Notes appended as text part "Additional information typed by the user".
4. Prompt part prepended:
   *task* + "Sources: documents and typed info (typed info wins on conflict). Reply with ONE JSON object only — no
   prose, no code fences. Use only these keys; omit any key whose value is not clearly present. Never guess.
   Enum keys must use exactly one of the listed values." + pretty JSON of `{key: description + format hint}`.
5. `chat(feature, [user message with parts], temperature 0)`.
6. Parse: first `{` … last `}` → `json_decode` (tolerates fences/prose).
7. **Clean** (never trust the model): keep only schema keys; `bool` must be real bool; `date` must match
   `YYYY-MM-DD`; `number` strips `, space K k` and must be ≥ 0; `enum` lowercased and must be an allowed
   key; `text` trimmed, ≤5000 chars.
8. Nothing left → 422 "No matching details were found". User-input errors = `InvalidArgumentException` (422),
   AI/provider errors = `RuntimeException` (502).

**Nothing is persisted** — files live only in browser memory and the request.

**Front end (reusable modal):**
```php
<button type="button" data-bs-toggle="modal" data-bs-target="#aiAssistModal">AI assist</button>
<?= view('admin/admin_ai_assist_modal', [
    'url' => site_url('admin/payees/ai-extract'), 'form' => '#payeeForm',
    'intro' => 'Upload the supplier registration form, certificates or invoices.',
    'notesHint' => 'Paste any extra details…',
]) ?>
```
JS (`pma_app.js`, auto-wired on `[data-ai-assist]`):
- Drop zone covering the whole modal (drag depth counter keeps highlight steady) + file picker.
- Accepts PDF, PNG/JPEG/WebP/GIF, TXT/CSV; falls back to extension when the browser gives no MIME and
  **rewrites the data-URL MIME** so the server sees the right type.
- Client-side limits mirror the server (10 files / 20 MB). File list with remove buttons; button disabled while reading.
- On success: `PMA.fillFields($form, fields)` — radios by value, checkboxes by truthiness, others `.val()`,
  fires `change`, highlights filled inputs (`border-info`) until edited; then triggers
  `pma:ai-filled` on the form for page-specific extras (e.g. adding claim lines); closes modal; toast.
- Modal reset on close (files and notes cleared).

### 8.3 Pattern C — image editing (signature/stamp refine)

1. View shows *Refine with AI* only if `service('aiSettings')->imageModelFor('signature_refine') !== null`.
2. `POST admin/profile/{kind}/refine`: throttle 5/min/user; `set_time_limit(imageTimeout + 60)`; read the saved
   image → data URL → `editImage('signature_refine', refinePrompt($kind), $dataUrl)`.
3. Post-process locally (`SignatureImage::finish`): key out near-white background to transparency, trim, cap size → PNG.
4. Return **preview only** (`data:image/png;base64,…`). Audit includes model and cost.
5. `POST …/refine/save`: re-validate the PNG server-side (real PNG, size and dimension caps), apply ink colour
   server-side (never trust the browser's recolour), store, delete the old file.

Prompt principle: be explicit about what must **not** change ("keep every stroke exactly as written… do not
redraw, restyle, neaten or add anything"), what to remove, cropping, and "output only the cleaned image".

---

## 9. Security & privacy checklist

- [x] Admin-only routes (filter) + CSRF on every POST; fresh CSRF token returned in every JSON reply.
- [x] Key never rendered, logged, returned or included in exception text; file lives in `writable/` (outside `public/`) with `Require all denied`; 0600/0700.
- [x] Key verified with the provider before saving (no broken keys stored).
- [x] Settings and key outside the DB (DB restores/clones don't carry them); both git-ignored.
- [x] Per-user rate limits on everything that costs money or calls out (key, catalogue, test, refine).
- [x] Model ids regex-validated and checked against the loaded catalogue.
- [x] AI output treated as untrusted: strict schema cleaning; images re-validated before storage.
- [x] Audit log records action, result, model, token count, cost — **never** prompts, replies or documents.
- [x] Uploaded documents are not stored anywhere.
- [x] All provider errors mapped to friendly messages; raw transport errors only in server logs.
- [x] UI recommends a **credit limit on the OpenRouter key** (spend cap lives at the provider).

---

## 10. Porting guide (step by step)

Framework-agnostic; names in parentheses are the PMA equivalents.

1. **Config** (`Config\Ai`): base URL, timeouts, app title, `features` (with `default`), `imageFeatures`.
2. **Secret store** (`OpenRouterKeyService`): file in a private writable dir; `key()`, `exists()`, `savedAt()`,
   `validate()`, `save()` (atomic, chmod before write), `forget()`. Alternatives: OS secret manager / KMS-encrypted
   column — keep the rule "write-only from the UI".
3. **Settings store** (`AiSettingsService`): JSON file (or a single key-value row) with the structure in §4.2;
   implement resolution and save rules from §4.3–4.4 exactly.
4. **API client** (`OpenRouterService`): one `request()` with headers + error mapping; then `models`, `keyInfo`,
   `chat`, and if needed `imageModels` (+ pricing) and `editImage`. Register as a shared/singleton service so tests can inject fakes.
5. **Audit table**: `id, user_id, action(32), subject(255), result(success|error), message(text), ip_address, created_at`.
   Actions: `ai_key`, `ai_models`, `ai_model`, `ai_test`.
6. **Rate limiter**: token bucket keyed `bucket-userId` (CI4 `Throttler`; Laravel `RateLimiter`; Express `rate-limiter-flexible`).
7. **Admin controller + routes** from §6; JSON envelope + flash/redirect pattern.
8. **Admin page** from §7 (any UI kit; a searchable grouped select is the key UX element).
9. **Consumers**: add a feature key to the registry, then call `chat()` / `editImage()`. For form filling, port
   `AiFormAssistService` + the modal/JS as a unit — it is self-contained.
10. **Ignore files**: `writable/credentials/*`, `writable/ai-settings.json`.

### Adding a new AI feature later

```php
// 1. Config\Ai::$features
'invoice_summary' => ['label' => 'Invoice summary', 'description' => 'Summarises invoices on the claim page.'],
// 2. Code
$out = service('openRouter')->chat('invoice_summary', $messages, ['max_tokens' => 400]);
```
It appears on the AI Management page automatically and uses the default model until an admin picks one.

---

## 11. Gotchas & lessons learned

- **Pick vision/file-capable models for extraction features** — the registry description says so, and the
  catalogue's `input_modalities` (`text`, `image`, `file`) is shown so admins can tell.
- **Models disappear** from OpenRouter; keep the assignment and flag it rather than silently resetting.
- **Never wipe the catalogue on an empty/failed reload** — keep the previous list.
- **Allow manual id entry** when no catalogue is loaded (listing may fail; chat may still work).
- **Variable pricing** (`-1`) must not render as negative money.
- **Image endpoints are slow** (up to minutes): separate timeout and raise PHP's execution limit for that request.
- **Only send image parameters the model declares** in `supported_parameters`; providers reject unknown ones.
- **LLMs wrap JSON in prose/fences** — slice from first `{` to last `}`; use `temperature: 0`.
- **Browsers mislabel dropped files' MIME** — fall back to extension and rewrite the data URL prefix.
- **Throttle by user, not IP**, for admin actions behind shared NAT.
- `usage.cost` is not always returned — treat cost as optional everywhere.

---

## 12. Testing suggestions

- Unit: `AiSettingsService` with a temp path (resolution, default required, unknown keys dropped, catalogue
  membership, corrupt JSON ⇒ empty). `OpenRouterKeyService` with a temp dir (validate, atomic save, forget).
- Unit: `AiFormAssistService` with a fake `OpenRouterService` returning canned content (fenced JSON, bad
  enum, comma numbers, bad dates, empty result ⇒ exception).
- Feature: controller endpoints with the shared services replaced (`Services::injectMock('openRouter', $fake)`):
  key rejected (401) ⇒ nothing saved + error audit; test endpoint returns reply/tokens; throttling returns 429.
- Manual: no key → warning; save invalid key; load models; assign; test prompt; remove key → features error clearly.
