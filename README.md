# Lapis A/B Testing (`lapis/ab-test`)

Test which version of a heading, button or other element leads to more conversions on your [Lapis CMS](https://lapis-cms.dev) site. The plugin uses a cookie to show returning visitors the same version. It requires no additional PHP or JavaScript packages.

Run `composer require lapis/ab-test` in your project folder. Open **More → A/B Testing** to create an experiment and copy the template code.

## Features

- **`<x-ab>` template component** — conditionally renders only the assigned variant with sticky cookies and automatic page-cache bleed protection while an experiment is running.
- **Conversion tracking** — lightweight `POST /lapis-ab/convert` endpoint (`204 No Content`) plus automatic conversion tracking on Lapis form submissions (`FormSubmitted`).
- **Pure-PHP statistical significance** — two-proportion z-test (`Significance::evaluate()`) requiring at least 30 impressions per variant and 95% confidence (`|z| >= 1.96`).
- **Editor panel (`More → A/B Testing`)** — create, pause, resume, declare a winner, delete experiments, inspect metrics and confidence, and copy ready-to-use `<x-ab>` snippets.
- **MCP tools** — exposes `ab_tests_list`, `ab_test_results`, `ab_test_create`, and `ab_test_status` to local (`./lapis mcp`) and remote (`POST /_lapis/mcp`) AI assistants with read-only and role-ability enforcement.

## Template Usage (`<x-ab>`)

Wrap each competing variant in `<x-ab>`:

```html
<x-ab experiment="hero-cta" variant="a">
    <a href="/signup" class="btn">Start free trial</a>
</x-ab>

<x-ab experiment="hero-cta" variant="b">
    <a href="/signup" class="btn btn-accent">Get started in 60 seconds</a>
</x-ab>
```

How variant resolution works:

1. **Running:** The plugin randomly assigns each new visitor a version, counts one impression and saves the choice in the `lapis_ab` cookie for 30 days. Returning visitors with that cookie see the same version without another impression. The plugin bypasses the shared page cache and sends `Cache-Control: private, no-store`.
2. **Paused:** The plugin stops counting impressions. Returning visitors keep their version. New visitors see the first version.
3. **Completed** — every visitor sees the declared winner (ignoring any older cookie), and normal page caching resumes when no experiments are running.

## Conversion Tracking

### 1. Automatic form conversions

When any verified Lapis form is submitted (`Lapis\Events\FormSubmitted`), the plugin automatically records a conversion for:

- Every running experiment assigned in the visitor's `lapis_ab` cookie.
- Any running experiment whose slug matches `form:<form-name>` (for example, slug `form:contact` tracks submissions of the `contact` form).

### 2. Custom conversion beacon (`POST /lapis-ab/convert`)

Record click or checkout conversions from the browser without reloading the page:

```js
// Uses the visitor's sticky lapis_ab cookie for a specific experiment:
navigator.sendBeacon(
    '/lapis-ab/convert',
    new Blob([JSON.stringify({ experiment: 'hero-cta' })], { type: 'application/json' }),
);

// Or convert all running experiments in the visitor's cookie:
navigator.sendBeacon('/lapis-ab/convert');

// Or pass an explicit experiment + variant:
fetch('/lapis-ab/convert', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ experiment: 'hero-cta', variant: 'b' }),
});
```

The endpoint always responds with `204 No Content`.

## Statistical Significance

Use `Lapis\AbTest\Significance::evaluate()` directly in PHP or inspect the confidence indicator in the editor panel:

```php
use Lapis\AbTest\Significance;

$result = Significance::evaluate(
    impA: 200,
    convA: 20,
    impB: 200,
    convB: 42,
);

// [
//     'zScore' => -2.9999,
//     'confidence' => 99.7,
//     'significant' => true,
//     'leader' => 'b',
// ]
```

Significance requires:
- At least `30` impressions per variant (`Significance::MIN_IMPRESSIONS`).
- Two-tailed 95% confidence (`|z| >= 1.96`, `Significance::Z_THRESHOLD`).

## Editor Panel & API

Open **More → A/B Testing** in the Lapis editor toolbar to manage experiments, monitor conversion rates and confidence, declare winners, and copy `<x-ab>` snippets.

Protected editor API endpoints (session auth + `X-Lapis-Token` CSRF on writes):

- `GET /_lapis/api/ab-test`
- `POST /_lapis/api/ab-test/create`
- `POST /_lapis/api/ab-test/status`
- `POST /_lapis/api/ab-test/delete`

## MCP Tools

When running on Lapis CMS 1.3+, the plugin automatically registers four tools via `Lapis\Events\McpRegistering`:

| Tool | Access | Description |
|---|---|---|
| `ab_tests_list` | Read-only | Lists all experiments with variants, metrics, and statistical significance. |
| `ab_test_results` | Read-only | Returns per-variant stats and significance for a single experiment (`slug`). |
| `ab_test_create` | Write (admin / `settings`) | Creates a new running experiment (`slug`, `name`, optional `variants` defaulting to `['a', 'b']`). |
| `ab_test_status` | Write (admin / `settings`) | Updates status (`running`, `paused`, or `completed`) and optional `winner` for `slug`. |
