# GEMVC APM Guide (Application Performance Monitoring)

**Related:** [ecosystem.md](ecosystem.md) · [api.md](api.md) · [controller.md](controller.md) · [database.md](database.md) · `src/core/Apm/ApmTracingTrait.php`

GEMVC APM is **contract-based and pluggable**: `gemvc/apm-contracts` (`ApmInterface`, `AbstractApm`, `ApmFactory`) decouples the framework from any vendor. `gemvc/apm-tracekit` is the default provider (`APM_NAME=TraceKit`), not the framework abstraction — swap providers via `.env` without changing `app/`.

---

## Architecture & Context Propagation

```
HTTP Request
  └─ Bootstrap / FrankenPhpBootstrap / SwooleBootstrap
       └─ ApmFactory::create($request) → $request->apm (root span, automatic)
            └─ ApiService::callController($controller) → optional controller span
                 └─ Controller::createModel($model) → $model->setRequest($this->request)
                      └─ UniversalQueryExecuter → automatic DB query spans
```

All spans share the same `trace_id` because `$request->apm` propagates through `callController()` and `createModel()`.

---

## Environment Configuration

### Unified Flags (`gemvc/apm-contracts`)

```env
# Required to enable APM
APM_NAME=TraceKit          # Provider class: Gemvc\Core\Apm\Providers\{Name}\{Name}Provider
APM_ENABLED=true           # true|1|false|0 (default: true when APM_NAME is set)

# Sampling & span toggles
APM_SAMPLE_RATE=1.0        # 0.0–1.0 (e.g. 0.1 = 10% in high-traffic prod)
APM_TRACE_CONTROLLER=0     # 1 to wrap callController() calls in spans
APM_TRACE_DB_QUERY=1       # 1 to trace SQL queries in UniversalQueryExecuter
APM_TRACE_RESPONSE=0       # 1 to include response payloads (avoid PII in prod)
APM_TRACE_REQUEST_BODY=0   # 1 to include request bodies (avoid PII in prod)
```

### TraceKit Provider (`gemvc/apm-tracekit`)

```env
TRACEKIT_API_KEY=your-key
TRACEKIT_ENDPOINT=https://app.tracekit.dev/v1/traces
TRACEKIT_SERVICE_NAME=my-service
```

Run `php vendor/bin/tracekit init` for interactive setup. See `vendor/gemvc/apm-tracekit/README.md` for provider-specific options.

---

## Automatic Tracing

| Layer | How it works | App code needed |
|---|---|---|
| **Root HTTP span** | Created & flushed by `Bootstrap` / `FrankenPhpBootstrap` / `SwooleBootstrap` | None |
| **Controller span** | `ApiService::callController(new UserController($this->request))->create()` (or magic `$this->UserController->create()`) when `APM_TRACE_CONTROLLER=1` | Use `callController()` |
| **DB query spans** | `UniversalQueryExecuter` traces queries when `APM_TRACE_DB_QUERY=1` and the Table has `$request`. `db.system` is the live driver name: `mysql`, `pgsql`, or `sqlite` | Use `$this->createModel(new UserModel())` |
| **Exceptions** | Recorded on active/root span automatically on uncaught errors | None (or `$this->recordApmException(...)`) |

---

## Manual Tracing (`ApmTracingTrait`)

Available in `ApiService`, `Controller`, and any class using `Gemvc\Core\Apm\ApmTracingTrait` (full signatures in `src/core/Apm/ApmTracingTrait.php`):

```php
// Preferred: automatic start/end + exception recording
$result = $this->traceApm('payment.charge', function () use ($amount) {
    return $this->gateway->charge($amount);
}, ['currency' => 'EUR']);

// Manual span control
$span = $this->startApmSpan('custom.step', ['key' => 'val'], ApmInterface::SPAN_KIND_INTERNAL);
try {
    $out = $this->work();
    $this->endApmSpan($span, ['ok' => true], 'OK');
    return $out;
} catch (\Throwable $e) {
    $this->recordApmException($span, $e);
    $this->endApmSpan($span, [], 'ERROR');
    throw $e;
}
```

---

## Custom APM Providers

Implement `Gemvc\Core\Apm\ApmInterface` (or extend `Gemvc\Core\Apm\AbstractApm`) in a separate package under `Gemvc\Core\Apm\Providers\{Name}\{Name}Provider` and set `APM_NAME={Name}`. Never hardcode provider classes in `app/`.

---

## Troubleshooting

- **No traces appearing:** check `APM_NAME`, `APM_ENABLED=true`, `APM_SAMPLE_RATE > 0`, and provider API key/endpoint.
- **Missing DB query spans:** ensure `APM_TRACE_DB_QUERY=1` and Models are instantiated with `$this->createModel(new XModel())` (or `$model->setRequest($this->request)`).
- **Split trace IDs:** always pass `$this->request` into Controllers and use `callController()` + `createModel()` instead of instantiating APM manually.
- **High overhead in prod:** lower `APM_SAMPLE_RATE` (e.g. `0.05`–`0.1`) and keep `APM_TRACE_RESPONSE=0` / `APM_TRACE_REQUEST_BODY=0`.
