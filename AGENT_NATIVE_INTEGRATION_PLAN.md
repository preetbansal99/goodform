# Goodform Agent-Native Integration Plan & 10-Domain Edge-Case Audit

**Repository Baseline:** `goodform/` at commit `8749ffc` (`feat(goodform): complete remediation and upgrade WP-1 through WP-8`)
**Stack:** Laravel 13, Inertia.js, Vue 3, PostgreSQL, Laravel Reverb, Laravel Horizon, Swift macOS Desktop Pilot (`GoodformMacPilot`)
**Execution Model:** Dual-runtime — supports both **in-process Laravel/PHP step workers** and **external agent sidecars/clients** over `/mcp/goodform` and `/api/v1/goodform/*`.

## 1. Architectural Invariants & Baseline

### Non-Negotiable Invariant
**Exact revision-bound human approval (`PostApproval::digest()`).**
Agents may research, draft, repurpose, attach media, score posts, update learning journals, and request review. Agents **must never** self-approve, mutate an already-approved revision without invalidating approval, or bypass `PendingApproval` on any publishing path (MCP, REST API, queued job, webhook, or Inertia).

## 2. WP-9 Pre-Agent Hardening Status

- [x] **Stripe Webhook 24h Lockout (`StripeEventListener`, `StripeBillingSignalListener`):** Release idempotency cache key inside `catch (Throwable)` so transient failures never lock out Stripe retries.
- [x] **Repurpose Publication Deadlock (`FinalizePostPublication`):** Transition `RepurposeItem` to `Published` or `Failed` once all sibling posts reach settled states.
- [x] **Repurpose Caption & Media Bugs (`ProcessRepurposeItem`):** Removed `e()` HTML-escaping on plain captions, validated media types across all target platforms, and guarded `NotifyApprovalRequested` against duplicate retry notifications.
- [x] **Stranded `Publishing` Posts (`PublishPost`, `PublishToSocialPlatform`, `ProcessScheduledPosts`):** Atomically revert revoked-approval posts to `PendingApproval` with `publish_abort_reason = 'approval_revoked'` (and clear `retry_at` on limit retries).
- [x] **Trend Refresh Scheduler (`routes/console.php`, `RefreshGoodformPublicTrends`):** Added `->withoutOverlapping(14)` and `ShouldBeUnique` (`$uniqueFor = 900`).
- [x] **Webhook Retry Signature Freeze (`DispatchWebhook`):** Froze `created_at` in `__construct()` so retries send identical payload bytes and `X-Webhook-Signature`.
- [x] **Dedicated Agent Queue Connection (`config/queue.php`):** Added `database_agents` connection (`retry_after => 960`, `after_commit => true`).
- [x] **Runtime Reverb Config & Placeholder Blocklist (`resources/views/app.blade.php`, `resources/js/echo.ts`):** Injected `window.__GOODFORM_REVERB__` at runtime and blocklisted `'trypost-reverb-key'` / `'change-me-reverb-key'`.
- [x] **Production Docker Config (`compose.prod.yaml`):** Replaced hardcoded secrets and `TryPost` branding, added `host.docker.internal:host-gateway` for Ollama, and set `stop_grace_period: 360s`.
- [x] **Approval UI Meta Coverage (`PostApprovalActions.vue`):** Added fallback inspector so every non-system `meta` key hashed by `PostApproval::digest()` renders visibly in the human review dialog.

## 3. Execution Roadmap (Version 1 & Version 2)

| WP | Version | Scope | Primary Deliverables |
| --- | --- | --- | --- |
| **WP-9** | Current | Pre-Agent Hardening | Core reliability, approval-revocation, webhook, queue, Reverb, Docker, and approval UI fixes (**Completed**). |
| **WP-10** | V1 | MCP & REST Parity | `App\Actions\Goodform\*`, `GoodformIntelligenceServer` + `$resources`, `/api/v1/goodform/*`, `RequestHumanReviewTool`, `Idempotency` (**Completed**). |
| **WP-11** | V1 | Async Agent Runtime | Migrations (`agent_runs`, `agent_steps`, `agent_run_events`), `ExecuteAgentStepJob`, `database_agents` + Horizon `agents` supervisor, `RecoverStuckAgentRuns` + `RecoverStuckBrainRuns` (**Completed**). |
| **WP-12** | V2 | Gateway, Context & Triggers | `ModelGateway`, `ThinkTagNormalizer`, `MessageAdapter`, `OllamaAdapter`, `ChatGptPlan` 90s proactive refresh, `ContextPreconditionGuard`, `ProspectiveMemoryGate`, `CausalEnvelope` (**Completed**). |
| **WP-13** | V2 | Real-Time UI & Approval Contract | `RealtimeConfig` runtime negotiation, persistent `useAgentRunStore` + `AgentRunDrawer`, `seq` catch-up, `<2KB` Claim-Check frames, `PostApproval::digestedFields()` (**Completed**). |
| **WP-14** | V2 | Evals, Invariants & Infra | `AgentReplayFake`, `BrainPlaybookEvalTest` (8 cases), `ApprovalGateInvariantTest`, `ApprovalDigestVisibilityTest`, `TraceSanitizerTest`, `AgentCrashIdempotencyTest`, `supervisord.prod.conf` + `start-pilot.sh` hardening (**Completed**). |
