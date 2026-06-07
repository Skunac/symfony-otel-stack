# Implementation Plan

Phased roadmap for the Symfony Observability POC. This covers the **development track**;
the **devops track** (Kubernetes via Terraform + Ansible, no ArgoCD) is planned after the
dev work is validated locally.

See [`README.md`](../README.md) for the project goal and overview.

---

## Core pattern — identity tagging

The principle is **set once, attach everywhere**:

1. A `kernel.request` listener resolves the authenticated user and their company once,
   early, and stores the IDs in a request-scoped holder (and OTel baggage).
2. A custom OTel processor (span + log-record) reads that context and stamps `enduser.id`
   and `company.id` onto every signal automatically.
3. Controllers never pass identity around manually.
4. Logs + traces (Quickwit) and metrics (Prometheus) carry the same `company` value, so
   Grafana's `$company` dropdown filters all three consistently.

Notes:
- Resolve identity at `kernel.request` (early), not `kernel.terminate` (too late).
- Normal 500s (thrown exceptions) are logged after identity is set, so they are tagged.
- Edge cases degrade to `unknown` instead of disappearing: hard PHP fatals (captured as
  raw container stderr), pre-auth errors, and non-HTTP contexts (CLI / workers — set
  identity at job start from the payload).
- Span attributes do not inherit to children → identity lives in baggage, re-read per
  signal by the processor.
- **Why baggage, not the DI holder**: the OTel SDK is bootstrapped by the autoloader
  (`OTEL_PHP_AUTOLOAD_ENABLED`) *outside* Symfony's service container, so the custom
  processors cannot inject `RequestIdentity`. A `kernel.request` listener copies the holder's
  IDs into OTel baggage; the processors read baggage. Under FrankenPHP **worker mode** the
  baggage scope must be **detached at `kernel.terminate`** so identity never leaks between
  requests in the long-lived process.

---

## RGPD posture

- Attach deliberately and minimally: only `user_id` and `company_id`.
  - A user ID is pseudonymised personal data (re-linkable via DB) → RGPD still applies:
    enforce retention limits and access control.
  - A company ID is generally not personal data (except sole traders).
- The real risk is auto-captured data: client IP, full URLs with query params, headers,
  bodies, and PII inside exception messages / stack traces.
- Two controls:
  1. Conservative instrumentation (no header/body capture; strip query strings, keep the
     route template like `/users/{id}`).
  2. Collector-side redaction as the central enforcement point (drop/hash IP and
     PII-shaped fields before backends). Config-driven, no app rebuild.

> Not legal advice — engineering guidance for a privacy-conscious POC.

---

## Phases

### Phase 1 — App, domain & authentication
- Minimal Symfony app.
- Entities: `Company`, `User` and `Task` (a user belongs to a company; a task is
  linked to a user and a company). `User` implements the Symfony Security user
  interface.
- Symfony Security: a simple login — best-practice auth, no custom crypto.
- Fixtures: seed a couple of companies and a few users with stable IDs.
- Endpoints: some working, plus several broken on purpose:
  - throws an uncaught exception (clean 500),
  - deliberately slow,
  - triggers a PHP warning/notice,
  - returns a 4xx.
- **Done when**: you can log in as different users (in different companies) and hit each
  endpoint to get the intended behavior.

### Phase 2 — Request context
- `kernel.request` listener resolves the authenticated user and company into a
  request-scoped holder.
- Defensive fallback to `unknown` for unauthenticated / pre-auth requests.
- **Done when**: the holder reliably carries the right IDs and degrades gracefully.

### Phase 3 — OpenTelemetry instrumentation + local observability stack

Instrumentation and the backend stack land **together** — the app can't be verified
end-to-end ("exported over OTLP") without a Collector and backends to receive the signals.

**App instrumentation:**
- Install the OTel PHP SDK + auto-instrumentation (Composer):
  `open-telemetry/sdk`, `open-telemetry/exporter-otlp`, `open-telemetry/transport-grpc`,
  `open-telemetry/opentelemetry-auto-symfony` (`^1.3` — installs on Symfony 8.1; the older
  `beta` line was Symfony 7.x), `open-telemetry/opentelemetry-logger-monolog`, plus
  `symfony/monolog-bundle` and `nyholm/psr7`. The `opentelemetry` / `grpc` / `protobuf`
  PECL extensions are already in the Dockerfile; export is OTLP over **gRPC**.
- Resource attributes: `service.name`, `service.version`, `deployment.environment`
  (via `OTEL_RESOURCE_ATTRIBUTES`).
- Conservative auto-instrumentation: strip query strings, no header/body capture.
- Custom span + log-record processors stamping `enduser.id` and `company.id` from baggage.
  Registered through the SDK autoload SPI (Composer `extra.spi`), with a manual SDK
  bootstrap file as fallback — they can't be Symfony services (see baggage note above).
- Bridge Monolog → OTel (`opentelemetry-logger-monolog` handler) so app logs export as
  OTLP; keep a stderr handler so `docker compose logs php` still works.

**Local observability stack (docker-compose):**
- Spin up locally: OTel Collector, Quickwit, Prometheus, Grafana (added to `app/compose.yaml`).
- Backend split: **Quickwit stores logs *and* traces** (single OTLP endpoint, `otel-logs` /
  `otel-traces` indexes) — chosen over Loki+Tempo to keep the stack lean; metrics →
  Prometheus.
- Collector pipelines: traces → Quickwit (OTLP), logs → Quickwit (OTLP), metrics →
  Prometheus (`prometheusremotewrite`; Prometheus run with
  `--web.enable-remote-write-receiver`).
- Grafana: Quickwit datasource (`GF_INSTALL_PLUGINS=quickwit-quickwit-datasource`) for
  logs + traces, Prometheus datasource for metrics; provisioned per-company dashboard with a
  `$company` template variable (`label_values(company_id)` or the Quickwit terms equivalent)
  wired into log, trace and metric panels.
- Local only — not the kube cluster — but the Collector config and Grafana dashboards
  carry over almost unchanged to the devops phase.
- **Done when**: a request to a broken endpoint produces a log and a trace carrying both
  IDs, exported over OTLP and visible in Grafana, filtered by company.

### Phase 4 — Validation & RGPD check
- End-to-end pass: tagged logs in Quickwit, metrics in Prometheus, dashboard filters per
  company, `unknown` fallback behaves.
- Set retention windows in Quickwit and Prometheus.
- **Done when**: the pipeline is clean and demonstrably RGPD-conscious.

### Phase 5 — Log / traffic generation
- Use the broken endpoints plus a generator (Symfony console command, or k6 / Artillery)
  to drive varied traffic: mixed endpoints, status codes, latencies, log levels.
- **Done when**: you can produce a steady, varied stream of logs and errors on demand.

---

## Then: devops track (planned later)

- Provision the Kubernetes control plane with Terraform + Ansible.
- Deploy the known-good Collector / Prometheus / Grafana configs proven locally.
- No ArgoCD (the app is not permanently online).

---

## Decisions to lock early

- **Canonical company identifier**: pick a stable slug or ID (names change); use it
  everywhere.
- **Attribute naming**: OTel semantic conventions where they exist (`enduser.id`);
  namespace custom ones (`company.id` / `company.slug`).
- **Identity timing**: resolve at `kernel.request`; optional per-request summary log at
  `kernel.terminate`.

## Locked decisions (this iteration)

- **Backends**: Quickwit (logs + traces) + Prometheus (metrics) + Grafana. Chosen over the
  reference stack's Loki + Tempo + Mimir to keep the local footprint small (two stores cover
  all three signals).
- **Identity transport**: OTel **baggage** (not the DI holder) — see the "Why baggage" note
  in *Core pattern*.
- **Log bridge**: `symfony/monolog-bundle` + `open-telemetry/opentelemetry-logger-monolog`
  (Monolog was not previously installed).
- **Auto-instrumentation**: `open-telemetry/opentelemetry-auto-symfony` `^1.3` (confirmed
  Symfony 8.1-compatible), augmented by a manual `ConsoleListener` for CLI/worker spans.
- **Build sequencing**: instrumentation and the local stack are a **single phase** (Phase 3)
  — instrumentation needs a Collector + backends to verify against. A dedicated traffic
  generator is the **final phase** (Phase 5), after validation.